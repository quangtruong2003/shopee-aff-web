<?php

namespace Tests\Feature;

use App\Models\AffiliateAccount;
use App\Models\AppSetting;
use App\Services\ShopeePortalShortlinkClient;
use App\Services\ShopeeProductOfferService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

use function Illuminate\Support\defer;

class ShopeeOfferDiagnosticsTest extends TestCase
{
    use RefreshDatabase;

    private const PORTAL = 'https://affiliate.shopee.vn/api/v3/offer/product*';

    private const WORKER = 'http://127.0.0.1:8767/v1/product-offers';

    private const ACCOUNT = '76543210987';

    private const SHOP = '12345678901';

    private const ITEM = '98765432101';

    private const SECRET = 'diagnostics-fixture-secret';

    private string $fixtureRoot;

    private string $originalStorage;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fixtureRoot = tempnam(sys_get_temp_dir(), 'offer-miss-log-');
        unlink($this->fixtureRoot);
        mkdir($this->fixtureRoot);
        $this->originalStorage = storage_path();
        $this->app->useStoragePath($this->fixtureRoot);
        config()->set('cache.stores.file.path', $this->fixtureRoot.'/rate-limit');
        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        if (isset($this->originalStorage)) {
            $this->app->useStoragePath($this->originalStorage);
            File::deleteDirectory($this->fixtureRoot);
        }
        parent::tearDown();
    }

    private function configureAccount(bool $direct = true, string $status = 'ready', ?string $metaAccount = null): void
    {
        AffiliateAccount::create(['name' => 'Fixture', 'affiliate_id' => self::ACCOUNT, 'is_active' => true]);
        if ($direct) {
            AppSetting::current()->saveShopeePortalCookie('SPC_EC='.self::SECRET.'; csrftoken='.self::SECRET, [
                'affiliate_id' => $metaAccount ?? self::ACCOUNT, 'status' => $status,
            ]);
        } else {
            $path = $this->fixtureRoot.'/worker-token';
            file_put_contents($path, str_repeat('a', 64));
            config()->set('shopee.browser_shortlink.lg_token_path', $path);
        }
    }

    private function offer(?int $deadline = null, string $item = self::ITEM): ?array
    {
        return app(ShopeePortalShortlinkClient::class)->productOffer(AppSetting::current(fresh: true), self::ACCOUNT, $item, $deadline);
    }

    private function detail(): array
    {
        return [
            'item_id' => self::ITEM,
            'batch_item_for_item_card_full' => [
                'itemid' => self::ITEM, 'shopid' => self::SHOP, 'name' => self::SECRET,
                'price' => 10000000000, 'stock' => 7,
            ],
            'commission_rate_detail' => [
                'shopee_commission_detail' => ['social_media_shop_base_exist_commission_rate' => 2500],
                'seller_commission_detail' => ['social_media_default_exist_commission_rate' => 5000],
                'channel_cap' => ['exist_user' => ['social_media_cap' => 4000000000]],
            ],
        ];
    }

    /** @return list<array{stage: string, reason: string}> */
    private function categories(): array
    {
        $records = [];
        foreach (glob($this->fixtureRoot.'/logs/shopee-offer-miss-*.log') ?: [] as $path) {
            foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
                $decoded = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
                $this->assertSame('Shopee account offer unavailable.', $decoded['message']);
                $this->assertSame(['stage', 'reason'], array_keys($decoded['context']));
                $this->assertEmpty($decoded['extra'] ?? []);
                foreach ([self::SECRET, self::ACCOUNT, self::SHOP, self::ITEM, str_repeat('a', 64), 'https://', 'SPC_EC', 'csrftoken'] as $sensitive) {
                    $this->assertStringNotContainsString($sensitive, $line);
                }
                $records[] = $decoded['context'];
            }
        }

        return $records;
    }

    public static function directFailures(): array
    {
        return [
            '401' => [401, ['message' => self::SECRET], [], 'authentication_required'],
            '403' => [403, ['tracking_id' => self::SECRET], [], 'access_refused'],
            '403 explicit code' => [403, ['error' => 90309999], [], 'verification_required'],
            '403 verification payload' => [403, ['is_login' => true, 'action_type' => 2, 'error' => 90309999, 'redirect_to_error_page' => true, 'tracking_id' => self::SECRET], [], 'verification_required'],
            '403 malformed challenge code' => [403, ['error' => '90309999bogus'], [], 'access_refused'],
            '403 session payload' => [403, ['is_login' => false, 'message' => self::SECRET], [], 'authentication_required'],
            '403 csrf payload' => [403, ['code' => 9, 'msg' => 'csrf '.self::SECRET], [], 'csrf_rejected'],
            'explicit action' => [200, ['action_type' => 2, 'redirect_to_error_page' => true], [], 'verification_required'],
            'explicit redirect' => [302, [], ['Location' => '/verify/captcha?fixture='.self::SECRET], 'verification_required'],
            'external verify-looking redirect' => [302, [], ['Location' => 'https://example.com/verify/captcha'], 'verification_or_access_refused'],
            '429' => [429, [], ['Retry-After' => '60'], 'rate_limited'],
            'verification payload' => [200, ['error' => 90309999, 'tracking_id' => self::SECRET], [], 'verification_required'],
            'expired session' => [200, ['code' => 30001, 'msg' => self::SECRET], [], 'authentication_required'],
            'csrf error' => [200, ['code' => 9, 'msg' => 'csrf '.self::SECRET], [], 'csrf_rejected'],
            'provider rejection' => [200, ['code' => 99, 'message' => self::SECRET], [], 'provider_rejected'],
            'login redirect' => [302, [], ['Location' => '/buyer/login?secret='.self::SECRET], 'authentication_required'],
            'other redirect' => [302, [], ['Location' => 'https://example.com/'.self::SECRET], 'http_redirect'],
            'client failure' => [404, ['message' => self::SECRET], [], 'http_client_error'],
            'server failure' => [500, ['message' => self::SECRET], [], 'http_server_error'],
            'invalid JSON' => [200, self::SECRET, [], 'malformed_envelope'],
            'malformed offer' => [200, ['code' => 0, 'data' => ['item_id' => self::SECRET]], [], 'malformed_offer'],
            'wrong product' => [200, ['code' => 0, 'data' => ['item_id' => '98765432102', 'commission_rate_detail' => []]], [], 'item_mismatch'],
            'missing commission' => [200, ['code' => 0, 'data' => ['item_id' => self::ITEM]], [], 'commission_detail_missing'],
        ];
    }

    #[DataProvider('directFailures')]
    public function test_direct_failure_preserves_fallback_and_emits_only_the_fixed_reason(int $httpStatus, array|string $body, array $headers, string $reason): void
    {
        $this->configureAccount();
        Log::shareContext(['url' => 'https://example.com/'.self::SECRET, 'affiliate_id' => self::ACCOUNT]);
        Context::add('request-secret', self::SECRET);
        Http::fake([self::PORTAL => Http::response($body, $httpStatus, $headers)]);

        $this->assertNull($this->offer());
        // Diagnostics must not perform storage I/O until response/command termination.
        $this->assertSame([], $this->categories());
        defer()->invoke();

        $this->assertSame([['stage' => 'direct', 'reason' => $reason]], $this->categories());
        Http::assertSentCount(1);
    }

    public static function workerFailures(): array
    {
        return [
            'login' => [503, ['status' => 'login_required'], 'authentication_required'],
            'cookie rejected' => [502, ['error_code' => 'cookie_expired'], 'authentication_required'],
            'verification' => [502, ['error_code' => 'verification_required'], 'verification_required'],
            'forbidden' => [502, ['error_code' => 'forbidden'], 'access_refused'],
            'csrf' => [502, ['error_code' => 'csrf_invalid'], 'csrf_rejected'],
            'rate' => [502, ['error_code' => 'rate_limited'], 'rate_limited'],
            'busy' => [503, ['status' => 'busy'], 'worker_busy'],
            'connecting' => [503, ['status' => 'connecting'], 'worker_connecting'],
            'account mismatch' => [502, ['error_code' => 'account_mismatch'], 'account_mismatch'],
            'operator required' => [503, ['status' => 'operator_required'], 'operator_required'],
            'session changed' => [503, ['status' => 'operator_required', 'error_code' => 'offer_session_changed'], 'session_changed'],
            'no offer' => [502, ['error_code' => 'no_offer'], 'no_offer'],
            'untrusted string' => [503, ['error_code' => self::SECRET], 'http_server_error'],
            'wrong account success envelope' => [200, ['ok' => true, 'affiliate_id' => self::SECRET], 'account_mismatch'],
        ];
    }

    #[DataProvider('workerFailures')]
    public function test_worker_failure_reports_a_bounded_reason_without_switching_transport(int $httpStatus, array $body, string $reason): void
    {
        $this->configureAccount(direct: false);
        Http::fake([self::WORKER => Http::response($body + ['ok' => false], $httpStatus)]);

        $this->assertNull($this->offer());
        defer()->invoke();

        $this->assertSame([['stage' => 'worker', 'reason' => $reason]], $this->categories());
        Http::assertSentCount(1);
    }

    public function test_cooldown_prevents_new_requests_and_limits_duplicate_logs_across_items(): void
    {
        $this->configureAccount();
        Http::fake([self::PORTAL => Http::response([], 429)]);

        $this->assertNull($this->offer());
        $this->assertNull($this->offer(item: '98765432102'));
        defer()->invoke();
        $this->assertNull($this->offer(item: '98765432103'));
        defer()->invoke();

        $this->assertSame([
            ['stage' => 'direct', 'reason' => 'rate_limited'],
            ['stage' => 'transport', 'reason' => 'cooldown'],
        ], $this->categories());
        Http::assertSentCount(1);
    }

    public function test_lookup_cache_and_deadline_reasons_are_distinct_and_have_no_http_side_effects(): void
    {
        $this->configureAccount();
        $settings = AppSetting::current(fresh: true);
        $service = app(ShopeeProductOfferService::class);
        $key = 'shopee.offer.v2.'.self::ACCOUNT.'.'.self::SHOP.'.'.self::ITEM;
        $this->assertNull($service->find($settings, self::SHOP, self::ITEM, cacheOnly: true));
        $this->assertNull($service->find($settings, self::SHOP, self::ITEM, hrtime(true) - 1));

        Cache::put($key, [], 8);
        $this->assertNull($service->find($settings, self::SHOP, self::ITEM));
        Cache::forget($key);
        $lock = Cache::lock($key.'.lock', 20);
        $this->assertTrue($lock->get());
        try {
            $this->assertNull($service->find($settings, self::SHOP, self::ITEM));
        } finally {
            $lock->release();
        }
        defer()->invoke();

        $this->assertSame([
            ['stage' => 'lookup', 'reason' => 'cache_only_miss'],
            ['stage' => 'lookup', 'reason' => 'deadline_exhausted'],
            ['stage' => 'lookup', 'reason' => 'negative_cache'],
            ['stage' => 'lookup', 'reason' => 'lock_busy'],
        ], $this->categories());
        Http::assertNothingSent();
    }

    public static function detailFailures(): array
    {
        return [
            'missing cap' => ['commission_rate_detail.channel_cap', null, 'cap_unverified'],
            'bad cap' => ['commission_rate_detail.channel_cap.exist_user.social_media_cap', self::SECRET, 'cap_malformed'],
            'wrong shop' => ['batch_item_for_item_card_full.shopid', '12345678902', 'shop_mismatch'],
            'wrong card item' => ['batch_item_for_item_card_full.itemid', '98765432102', 'item_mismatch'],
            'bad price' => ['batch_item_for_item_card_full.price', self::SECRET, 'malformed_product'],
            'invalid rate' => ['commission_rate_detail.seller_commission_detail.social_media_default_exist_commission_rate', 999999, 'invalid_rates'],
            'empty detail' => ['commission_rate_detail', [], 'commission_detail_missing'],
        ];
    }

    #[DataProvider('detailFailures')]
    public function test_rejected_offer_detail_does_not_change_the_existing_public_fallback(string $key, mixed $value, string $reason): void
    {
        $this->configureAccount();
        $detail = $this->detail();
        data_set($detail, $key, $value);
        Http::fake([self::PORTAL => Http::response(['code' => 0, 'data' => $detail])]);

        $this->postJson(route('converter.preview'), ['input' => 'https://shopee.vn/product/'.self::SHOP.'/'.self::ITEM])
            ->assertOk()->assertJsonPath('estimated_cashback_vnd', null)
            ->assertJsonMissingPath('reason')->assertJsonMissingPath('stage');
        // Actual HTTP middleware termination flushes diagnostics; no explicit invoke.
        $this->assertSame([
            ['stage' => 'lookup', 'reason' => $reason],
            ['stage' => 'metadata', 'reason' => 'reference_unavailable'],
        ], $this->categories());
        Http::assertSentCount(1);
        $this->assertDatabaseCount('converted_links', 0);
    }

    public function test_valid_account_offer_does_not_emit_miss_diagnostics(): void
    {
        $this->configureAccount();
        Http::fake([self::PORTAL => Http::response(['code' => 0, 'data' => $this->detail()])]);

        $this->postJson(route('converter.preview'), ['input' => 'https://shopee.vn/product/'.self::SHOP.'/'.self::ITEM])
            ->assertOk()->assertJsonPath('metadata_source', 'portal_cookie');
        $this->assertSame([], $this->categories());
        Http::assertSentCount(1);
    }

    public function test_connection_exception_is_not_logged_and_existing_cooldown_is_preserved(): void
    {
        $this->configureAccount();
        Http::fake([self::PORTAL => Http::failedConnection(self::SECRET)]);

        $this->assertNull($this->offer());
        defer()->invoke();
        $this->assertNull($this->offer(item: '98765432102'));
        defer()->invoke();

        $this->assertSame([
            ['stage' => 'direct', 'reason' => 'connection_failure'],
            ['stage' => 'transport', 'reason' => 'cooldown'],
        ], $this->categories());
        Http::assertSentCount(1);
    }

    public function test_lookup_requires_a_configured_affiliate_and_valid_identifiers(): void
    {
        config()->set('shopee.affiliate_id', '');
        $service = app(ShopeeProductOfferService::class);
        $this->assertNull($service->find(AppSetting::current(fresh: true), self::SHOP, self::ITEM));
        $this->configureAccount();
        $this->assertNull($service->find(AppSetting::current(fresh: true), 'not-a-shop-id', self::ITEM));
        defer()->invoke();

        $this->assertSame([
            ['stage' => 'lookup', 'reason' => 'account_unconfigured'],
            ['stage' => 'lookup', 'reason' => 'invalid_input'],
        ], $this->categories());
        Http::assertNothingSent();
    }

    public function test_lookup_exception_records_no_exception_details(): void
    {
        $this->configureAccount();
        $this->mock(ShopeePortalShortlinkClient::class)->shouldReceive('productOffer')->once()
            ->andThrow(new \RuntimeException('https://example.com/'.self::SECRET));

        $this->assertNull(app(ShopeeProductOfferService::class)->find(AppSetting::current(fresh: true), self::SHOP, self::ITEM));
        defer()->invoke();

        $this->assertSame([['stage' => 'lookup', 'reason' => 'lookup_exception']], $this->categories());
        Http::assertNothingSent();
    }

    public function test_comparison_lock_miss_records_the_stage_and_does_not_repeat_lookup(): void
    {
        $this->configureAccount();
        Http::fake([self::PORTAL => Http::response(['code' => 0, 'data' => $this->detail()])]);
        $settings = AppSetting::current(fresh: true);
        $service = app(ShopeeProductOfferService::class);
        $original = $service->find($settings, self::SHOP, self::ITEM);
        $this->assertIsArray($original);
        $revision = hash('sha256', serialize([$original['estimated_commission_vnd'], $original['similar'], $original['list_partial']]));
        $key = 'shopee.comparison.v2.'.self::ACCOUNT.'.'.self::SHOP.'.'.self::ITEM.'.50.'.$revision;
        $lock = Cache::lock($key.'.lock', 25);
        $this->assertTrue($lock->get());
        try {
            $this->assertNull($service->compare($settings, self::SHOP, self::ITEM, 50, 1));
        } finally {
            $lock->release();
        }
        defer()->invoke();

        $this->assertSame([['stage' => 'comparison', 'reason' => 'lock_busy']], $this->categories());
        Http::assertSentCount(1);
    }

    public static function configuredSessionFailures(): array
    {
        return [
            'not verified' => ['unverified', null, 'session_unverified'],
            'wrong account' => ['ready', '76543210988', 'account_mismatch'],
            'expired' => ['cookie_expired', null, 'authentication_required'],
            'verification' => ['verification_required', null, 'verification_or_access_refused'],
            'unknown upstream metadata' => [self::SECRET, null, 'session_unverified'],
        ];
    }

    #[DataProvider('configuredSessionFailures')]
    public function test_configured_session_preconditions_emit_no_request(string $status, ?string $account, string $reason): void
    {
        $this->configureAccount(status: $status, metaAccount: $account);

        $this->assertNull($this->offer());
        defer()->invoke();

        $this->assertSame([['stage' => 'direct', 'reason' => $reason]], $this->categories());
        Http::assertNothingSent();
    }

    public function test_missing_worker_token_and_invalid_transport_input_are_distinct(): void
    {
        $this->configureAccount(direct: false);
        config()->set('shopee.browser_shortlink.lg_token_path', $this->fixtureRoot.'/missing-token');

        $this->assertNull($this->offer());
        $this->assertNull($this->offer(item: 'not-an-id'));
        defer()->invoke();

        $this->assertSame([
            ['stage' => 'worker', 'reason' => 'bridge_unconfigured'],
            ['stage' => 'transport', 'reason' => 'invalid_input'],
        ], $this->categories());
        Http::assertNothingSent();
    }

    public function test_offer_deadline_reaches_only_diagnostics_and_no_http(): void
    {
        $this->configureAccount();

        $this->assertNull($this->offer(hrtime(true) - 1));
        defer()->invoke();

        $this->assertSame([['stage' => 'direct', 'reason' => 'deadline_exhausted']], $this->categories());
        Http::assertNothingSent();
    }

    public function test_fixed_category_can_be_sampled_again_after_the_minute_window(): void
    {
        $this->configureAccount();
        $this->assertNull($this->offer(item: 'not-an-id'));
        defer()->invoke();
        $this->assertSame([['stage' => 'transport', 'reason' => 'invalid_input']], $this->categories());

        $this->travel(30)->seconds();
        $this->assertNull($this->offer(item: 'another-invalid-id'));
        defer()->invoke();
        $this->assertCount(1, $this->categories());

        $this->travel(31)->seconds();
        $this->assertNull($this->offer(item: 'third-invalid-id'));
        defer()->invoke();

        $this->assertSame([
            ['stage' => 'transport', 'reason' => 'invalid_input'],
            ['stage' => 'transport', 'reason' => 'invalid_input'],
        ], $this->categories());
        Http::assertNothingSent();
    }

    public static function referenceSources(): array
    {
        return ['data API' => ['data_api'], 'Open API' => ['open_api']];
    }

    #[DataProvider('referenceSources')]
    public function test_account_denial_retains_actual_reference_cashback_and_its_source(string $source): void
    {
        $this->configureAccount();
        $settings = AppSetting::current(fresh: true);
        $settings->update(['default_cashback_rate' => 50] + ($source === 'data_api'
            ? ['shopee_data_api_key' => self::SECRET]
            : ['shopee_open_api_app_id' => 'fixture-app', 'shopee_open_api_secret' => self::SECRET]));
        $responses = [self::PORTAL => Http::response([], 403)];
        if ($source === 'data_api') {
            $responses['https://data.addlivetag.com/product-data/product-data.php*'] = Http::response([
                'status' => 'success', 'productInfo' => ['itemId' => self::ITEM, 'productName' => self::SECRET, 'price' => 100000, 'commission' => 10000],
            ]);
        } else {
            $responses['https://open-api.affiliate.shopee.vn/graphql'] = Http::response([
                'data' => ['productOfferV2' => ['nodes' => [['productName' => self::SECRET, 'priceMin' => 100000, 'commissionRate' => 0.1]]]],
            ]);
        }
        Http::fake($responses);

        $this->postJson(route('converter.preview'), ['input' => 'https://shopee.vn/product/'.self::SHOP.'/'.self::ITEM])
            ->assertOk()->assertJsonPath('metadata_source', $source)
            ->assertJsonPath('product_price_vnd', 100000)->assertJsonPath('estimated_cashback_vnd', 5000)
            ->assertJsonMissingPath('reason')->assertJsonMissingPath('stage');

        $this->assertSame([
            ['stage' => 'direct', 'reason' => 'access_refused'],
            ['stage' => 'metadata', 'reason' => 'reference_'.$source],
        ], $this->categories());
        Http::assertSentCount(2);
        $this->assertDatabaseCount('converted_links', 0);
    }

    public function test_log_sink_failure_is_nonfatal_after_the_existing_lookup(): void
    {
        $this->configureAccount();
        file_put_contents($this->fixtureRoot.'/logs', 'fixture');
        Http::fake([self::PORTAL => Http::response([], 401)]);

        $this->assertNull($this->offer());
        defer()->invoke();

        $this->assertSame([], $this->categories());
        $this->assertNull($this->offer(item: '98765432102'));
        defer()->invoke();
        Http::assertSentCount(1);
    }

    public function test_rate_gate_failure_is_nonfatal_after_the_existing_lookup(): void
    {
        $this->configureAccount();
        config()->set('cache.stores.file.path', $this->fixtureRoot.'/not-a-directory');
        file_put_contents($this->fixtureRoot.'/not-a-directory', 'fixture');
        Http::fake([self::PORTAL => Http::response([], 403)]);

        $this->assertNull($this->offer());
        defer()->invoke();

        $this->assertSame([], $this->categories());
        $this->assertNull($this->offer(item: '98765432102'));
        defer()->invoke();
        Http::assertSentCount(1);
    }
}
