<?php

namespace Tests\Feature;

use App\Filament\Pages\ShopeeCommissionCheck;
use App\Models\AffiliateAccount;
use App\Models\AppSetting;
use App\Models\User;
use App\Services\ShopeeCommissionInspectionService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class ShopeeCommissionInspectionTest extends TestCase
{
    use RefreshDatabase;

    private const ACCOUNT = '76543210987';

    private const SHOP = '12345678901';

    private const ITEM = '98765432101';

    private const PRODUCT = 'https://shopee.vn/product/'.self::SHOP.'/'.self::ITEM;

    private const PORTAL = 'https://affiliate.shopee.vn/api/v3/offer/product*';

    private const WORKER = 'http://127.0.0.1:8767/v1/product-offers';

    private const REFERENCE = 'https://data.addlivetag.com/product-data/product-data.php*';

    private const SECRET = 'commission-inspector-fixture-secret';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    private function admin(): User
    {
        return User::factory()->create(['is_admin' => true]);
    }

    private function account(bool $direct = true, string $status = 'ready', ?string $accountId = null): void
    {
        AffiliateAccount::create(['name' => 'Fixture', 'affiliate_id' => self::ACCOUNT, 'is_active' => true]);
        $settings = AppSetting::current(fresh: true);
        $settings->update(['default_cashback_rate' => 70]);
        if ($direct) {
            $settings->saveShopeePortalCookie('SPC_EC='.self::SECRET.'; csrftoken='.self::SECRET, [
                'status' => $status, 'affiliate_id' => $accountId ?? self::ACCOUNT, 'last_checked_at' => '2026-12-30T12:00:00+00:00',
            ]);
        }
    }

    private function offer(int $price = 2000000, int $sellerRate = 5000): array
    {
        return [
            'item_id' => self::ITEM,
            'batch_item_for_item_card_full' => [
                'itemid' => self::ITEM, 'shopid' => self::SHOP,
                'name' => '<script>alert("unsafe")</script> Product', 'price' => $price * 100000, 'stock' => 5,
            ],
            'commission_rate_detail' => [
                'shopee_commission_detail' => ['social_media_shop_base_exist_commission_rate' => 2500],
                'seller_commission_detail' => ['social_media_default_exist_commission_rate' => $sellerRate],
                'channel_cap' => ['exist_user' => ['social_media_cap' => 4000000000]],
            ],
            'csrf_token' => self::SECRET, 'cookie_header' => self::SECRET,
        ];
    }

    public function test_admin_page_is_discoverable_and_does_not_make_any_provider_request_on_mount(): void
    {
        $this->account();
        $admin = $this->admin();

        $this->actingAsVerifiedAdmin($admin)->get('/admin/shopee-commission-check')
            ->assertOk()->assertSee('Kiểm tra hoa hồng')->assertSee('••••0987')
            ->assertDontSee(self::ACCOUNT)->assertDontSee(self::SECRET);

        $groups = collect(Filament::getNavigation());
        $group = $groups->first(fn ($group) => $group->getLabel() === 'Affiliate & Công cụ');
        $this->assertNotNull($group);
        $items = collect($group->getItems());
        $this->assertNotNull($items->first(fn ($item) => $item->getLabel() === 'Shopee Browser Worker'));
        $this->assertTrue($items->contains(fn ($item) => $item->getLabel() === 'Kiểm tra hoa hồng'));
        Http::assertNothingSent();
    }

    public function test_guest_and_web_only_admin_cannot_open_the_admin_lookup_page(): void
    {
        $this->get('/admin/shopee-commission-check')->assertRedirect();
        $this->actingAs($this->admin(), 'web')->get('/admin/shopee-commission-check')->assertRedirect();

        Http::assertNothingSent();
    }

    public function test_non_admin_cannot_open_or_invoke_the_admin_lookup(): void
    {
        $member = User::factory()->create(['is_admin' => false]);
        $this->actingAs($member, 'admin')->get('/admin/shopee-commission-check')->assertForbidden();

        try {
            app(ShopeeCommissionInspectionService::class)->inspect(self::PRODUCT);
            $this->fail('Non-admin service call was not denied.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }

        Http::assertNothingSent();
    }

    public function test_admin_action_rechecks_authorization_after_mount(): void
    {
        $admin = $this->admin();
        $page = Livewire::actingAs($admin, 'admin')->test(ShopeeCommissionCheck::class)
            ->set('productInput', self::PRODUCT);
        auth('admin')->setUser(User::factory()->create(['is_admin' => false]));

        $page->call('testCommission')->assertStatus(403);

        Http::assertNothingSent();
    }

    public static function invalidLinks(): array
    {
        return [
            'missing' => [''],
            'too long' => [str_repeat('x', 2049)],
            'loopback' => ['http://127.0.0.1/product/123/456'],
            'other host' => ['https://example.com/product/123/456'],
            'foreign Shopee' => ['https://shopee.sg/product/123/456'],
            'short product link' => ['https://s.shopee.vn/fixture123'],
            'unknown product path' => ['https://shopee.vn/shop/123'],
            'malformed identifiers' => ['https://shopee.vn/product/0/456'],
            'malicious redirect' => ['https://s.shopee.vn/an_redir?origin_link=https%3A%2F%2F127.0.0.1%2Fproduct%2F123%2F456'],
            'credential-bearing URL' => ['https://user:pass@shopee.vn/product/123/456'],
            'nonstandard port' => ['https://shopee.vn:8767/product/123/456'],
        ];
    }

    #[DataProvider('invalidLinks')]
    public function test_invalid_links_are_rejected_without_any_url_resolution_or_account_request(string $input): void
    {
        $this->account();

        Livewire::actingAs($this->admin(), 'admin')->test(ShopeeCommissionCheck::class)
            ->set('productInput', $input)->call('testCommission')
            ->assertHasErrors('productInput')->assertSet('commissionResult', null);

        Http::assertNothingSent();
        $this->assertDatabaseCount('converted_links', 0);
    }

    public function test_verified_account_displays_the_actual_platform_cap_xtra_and_default_share_without_writes(): void
    {
        $this->account();
        $admin = $this->admin();
        Http::fake([self::PORTAL => Http::response(['code' => 0, 'data' => $this->offer()])]);

        $page = Livewire::actingAs($admin, 'admin')->test(ShopeeCommissionCheck::class)
            ->set('productInput', self::PRODUCT)->call('testCommission')
            ->assertHasNoErrors()
            ->assertSet('commissionError', null)
            ->assertSet('commissionResult.status', 'verified')
            ->assertSet('commissionResult.source', 'portal_cookie')
            ->assertSet('commissionResult.reason', null)
            ->assertSet('commissionResult.affiliate_masked', '••••0987')
            ->assertSet('commissionResult.cache_hit', false)
            ->assertSet('commissionResult.price_vnd', 2000000)
            ->assertSet('commissionResult.platform_rate_percent', 2.5)
            ->assertSet('commissionResult.platform_amount_vnd', 40000)
            ->assertSet('commissionResult.seller_rate_percent', 5.0)
            ->assertSet('commissionResult.seller_amount_vnd', 100000)
            ->assertSet('commissionResult.cap_vnd', 40000)
            ->assertSet('commissionResult.total_rate_percent', 7.5)
            ->assertSet('commissionResult.total_commission_vnd', 140000)
            ->assertSet('commissionResult.cashback_rate_percent', 70)
            ->assertSet('commissionResult.cashback_vnd', 98000)
            ->assertSet('commissionResult.retained_vnd', 42000)
            ->assertSet('commissionResult.is_capped', true)
            ->assertDontSeeHtml('<script>alert("unsafe")</script>');

        $result = $page->get('commissionResult');
        $encoded = json_encode($result, JSON_THROW_ON_ERROR);
        foreach ([self::SECRET, self::ACCOUNT, 'cookie_header', 'csrf_token', 'commission_rate_detail'] as $sensitive) {
            $this->assertStringNotContainsString($sensitive, $encoded);
        }
        $this->assertMatchesRegularExpression('/^\d{2}\/\d{2}\/\d{4} \d{2}:\d{2}:\d{2}$/D', $result['checked_at']);
        $this->assertSame('ready', AppSetting::current(fresh: true)->shopeePortalCookieMeta()['status']);
        $this->assertSame(70, AppSetting::current()->default_cashback_rate);
        $this->assertDatabaseCount('converted_links', 0);
        $this->assertDatabaseCount('cashback_orders', 0);
        $this->assertDatabaseCount('wallet_transactions', 0);
        $this->assertSame(0, (int) $admin->fresh()->available_balance);
        Http::assertSentCount(1);
        Http::assertNotSent(fn ($request) => $request->url() === self::WORKER);
    }

    public function test_repeated_click_is_blocked_and_cached_alias_does_not_issue_a_second_account_request(): void
    {
        $this->account();
        Http::fake([self::PORTAL => Http::response(['code' => 0, 'data' => $this->offer()])]);
        $page = Livewire::actingAs($this->admin(), 'admin')->test(ShopeeCommissionCheck::class)
            ->set('productInput', self::PRODUCT)->call('testCommission')
            ->assertSet('commissionResult.cache_hit', false);

        $page->call('testCommission')
            ->assertSet('commissionError', 'Sản phẩm vừa được kiểm tra. Vui lòng chờ trước khi kiểm tra lại.')
            ->assertSet('commissionResult.total_commission_vnd', 140000);
        $page->set('productInput', self::PRODUCT.'?fixture=alias')
            ->assertSet('commissionResult', null)
            ->call('testCommission')
            ->assertSet('commissionError', null)
            ->assertSet('commissionResult.cache_hit', true)
            ->assertSet('commissionResult.total_commission_vnd', 140000);

        Http::assertSentCount(1);
    }

    public static function directDenials(): array
    {
        return [
            '403 generic' => [403, ['tracking_id' => self::SECRET], [], 'access_refused'],
            '403 verified challenge' => [403, ['error' => 90309999], [], 'verification_required'],
            '200 compact challenge' => [200, ['0' => 2, '9' => true], [], 'verification_required'],
            'redirect verify' => [302, [], ['Location' => '/verify/traffic?token='.self::SECRET], 'verification_required'],
            'untrusted redirect text' => [302, [], ['Location' => 'https://example.com/verify/captcha'], 'verification_or_access_refused'],
            '401 denial' => [401, [], [], 'authentication_required'],
            'csrf rejection' => [200, ['code' => 9, 'msg' => 'csrf '.self::SECRET], [], 'csrf_rejected'],
            '429 rate limit' => [429, [], ['Retry-After' => '60'], 'rate_limited'],
        ];
    }

    #[DataProvider('directDenials')]
    public function test_provider_denial_displays_only_reference_amounts_and_never_switches_account_transport(int $status, array $body, array $headers, string $reason): void
    {
        $this->account();
        AppSetting::current(fresh: true)->update(['shopee_data_api_key' => self::SECRET]);
        Http::fake([
            self::PORTAL => Http::response($body, $status, $headers),
            self::REFERENCE => Http::response(['status' => 'success', 'productInfo' => [
                'itemId' => self::ITEM, 'productName' => 'Reference product', 'price' => 100000, 'commission' => 10000,
                'totalRatePercent' => 10, 'sellerRatePercent' => 5, 'shopeeRatePercent' => 5,
                'sellerComFinal' => 5000, 'shopeeComFinal' => 5000,
            ]]),
        ]);

        $page = Livewire::actingAs($this->admin(), 'admin')->test(ShopeeCommissionCheck::class)
            ->set('productInput', self::PRODUCT)->call('testCommission')
            ->assertSet('commissionResult.status', 'reference')
            ->assertSet('commissionResult.reason', $reason)
            ->assertSet('commissionResult.reason_stage', 'direct')
            ->assertSet('commissionResult.source', 'data_api')
            ->assertSet('commissionResult.price_vnd', 100000)
            ->assertSet('commissionResult.total_commission_vnd', 10000)
            ->assertSet('commissionResult.cache_hit', false);

        foreach (['platform_rate_percent', 'platform_amount_vnd', 'seller_rate_percent', 'seller_amount_vnd', 'cap_vnd', 'cashback_vnd', 'retained_vnd', 'is_capped'] as $unknown) {
            $page->assertSet('commissionResult.'.$unknown, null);
        }
        $this->assertStringNotContainsString(self::SECRET, json_encode($page->get('commissionResult'), JSON_THROW_ON_ERROR));
        Http::assertSentCount(2);
        Http::assertNotSent(fn ($request) => $request->url() === self::WORKER);
        $this->assertDatabaseCount('converted_links', 0);
    }

    public function test_cached_negative_observation_is_neutral_and_never_repeats_provider_request(): void
    {
        $this->account();
        $this->actingAs($this->admin(), 'admin');
        Http::fake([self::PORTAL => Http::response([], 403)]);
        $service = app(ShopeeCommissionInspectionService::class);

        $first = $service->inspect(self::PRODUCT);
        $second = $service->inspect(self::PRODUCT);

        $this->assertSame('access_refused', $first['reason']);
        $this->assertSame('unavailable', $first['status']);
        $this->assertSame('negative_cache', $second['reason']);
        $this->assertTrue($second['cache_hit']);
        $this->assertNull($second['total_commission_vnd']);
        Http::assertSentCount(1);
    }

    public function test_verified_worker_preserves_known_zero_xtra_and_does_not_apply_platform_cap_when_not_reached(): void
    {
        $this->account(direct: false);
        $tokenFile = tempnam(sys_get_temp_dir(), 'commission-inspector-worker-');
        file_put_contents($tokenFile, str_repeat('c', 64));
        config()->set('shopee.browser_shortlink.lg_token_path', $tokenFile);
        try {
            Http::fake([self::WORKER => Http::response([
                'ok' => true, 'affiliate_id' => self::ACCOUNT, 'offers' => [$this->offer(100000, 0)],
            ])]);

            Livewire::actingAs($this->admin(), 'admin')->test(ShopeeCommissionCheck::class)
                ->set('productInput', self::PRODUCT)->call('testCommission')
                ->assertSet('commissionResult.status', 'verified')
                ->assertSet('commissionResult.source', 'lg_worker')
                ->assertSet('commissionResult.platform_amount_vnd', 2500)
                ->assertSet('commissionResult.seller_amount_vnd', 0)
                ->assertSet('commissionResult.seller_rate_percent', 0.0)
                ->assertSet('commissionResult.is_capped', false)
                ->assertSet('commissionResult.cap_vnd', 40000)
                ->assertSet('commissionResult.total_commission_vnd', 2500);
            Http::assertSentCount(1);
        } finally {
            unlink($tokenFile);
        }
    }

    public function test_account_mismatch_and_missing_reference_cannot_look_like_zero_commission(): void
    {
        $this->account(accountId: '76543210988');

        Livewire::actingAs($this->admin(), 'admin')->test(ShopeeCommissionCheck::class)
            ->set('productInput', self::PRODUCT)->call('testCommission')
            ->assertSet('commissionResult.status', 'unavailable')
            ->assertSet('commissionResult.reason', 'account_mismatch')
            ->assertSet('commissionResult.total_commission_vnd', null)
            ->assertSet('commissionResult.platform_amount_vnd', null)
            ->assertSet('commissionResult.seller_amount_vnd', null)
            ->assertSet('commissionResult.cashback_vnd', null);

        Http::assertNothingSent();
    }

    public function test_parallel_admin_action_lock_prevents_provider_requests(): void
    {
        $this->account();
        $admin = $this->admin();
        $lock = Cache::lock('admin.shopee-commission-test.'.$admin->id.'.lock', 60);
        $this->assertTrue($lock->get());
        try {
            Livewire::actingAs($admin, 'admin')->test(ShopeeCommissionCheck::class)
                ->set('productInput', self::PRODUCT)->call('testCommission')
                ->assertSet('commissionResult', null)
                ->assertSet('commissionError', 'Đang có lần kiểm tra hoa hồng khác. Vui lòng chờ kết quả.');
        } finally {
            $lock->release();
        }
        Http::assertNothingSent();
    }

    public function test_rate_gate_blocks_new_inspections_without_provider_requests(): void
    {
        $this->account();
        $admin = $this->admin();
        $key = 'admin.shopee-commission-test.'.$admin->id.'.rate';
        for ($i = 0; $i < 6; $i++) {
            RateLimiter::hit($key, 60);
        }

        Livewire::actingAs($admin, 'admin')->test(ShopeeCommissionCheck::class)
            ->set('productInput', self::PRODUCT)->call('testCommission')
            ->assertSet('commissionResult', null)
            ->assertSet('commissionError', 'Đã đến giới hạn kiểm tra. Vui lòng chờ trước khi thử lại.');

        Http::assertNothingSent();
    }

    public function test_client_cannot_inject_a_fabricated_inspection_result(): void
    {
        Http::assertNothingSent();
        $this->expectException(CannotUpdateLockedPropertyException::class);

        Livewire::actingAs($this->admin(), 'admin')->test(ShopeeCommissionCheck::class)
            ->set('commissionResult', ['status' => 'verified', 'total_commission_vnd' => 9999999]);
    }

    public function test_reference_failure_does_not_write_provider_error_or_secret_to_admin_output_or_app_log(): void
    {
        $this->account();
        AppSetting::current(fresh: true)->update(['shopee_data_api_key' => self::SECRET]);
        Log::spy();
        Log::shouldReceive('warning')->with('Shopee product metadata API unavailable.', \Mockery::any())->never();
        Http::fake([
            self::PORTAL => Http::response([], 403),
            self::REFERENCE => Http::response(['message' => self::SECRET], 500),
        ]);

        $page = Livewire::actingAs($this->admin(), 'admin')->test(ShopeeCommissionCheck::class)
            ->set('productInput', self::PRODUCT)->call('testCommission')
            ->assertSet('commissionResult.status', 'unavailable')
            ->assertSet('commissionResult.reason', 'access_refused');
        $this->assertStringNotContainsString(self::SECRET, json_encode($page->get('commissionResult'), JSON_THROW_ON_ERROR));
        Http::assertSentCount(2);
    }

    public function test_public_guest_and_member_responses_do_not_reveal_inspector_breakdown_or_observation(): void
    {
        $this->account();
        Http::fake([self::PORTAL => Http::response(['code' => 0, 'data' => $this->offer()])]);

        foreach ([null, User::factory()->create(['is_admin' => false])] as $member) {
            if ($member !== null) {
                $this->actingAs($member, 'web');
            }
            $response = $this->postJson(route('converter.preview'), ['input' => self::PRODUCT])->assertOk();
            foreach (['reason', 'reason_stage', 'affiliate_masked', 'cap_vnd', 'platform_rate_percent', 'estimated_commission_rate', 'estimated_commission_vnd', 'shopee_rate_percent', 'seller_rate_percent', 'shopee_com_vnd', 'seller_com_vnd', 'estimated_retained_vnd'] as $path) {
                $response->assertJsonMissingPath($path);
            }
        }

        Http::assertSentCount(1);
    }
}
