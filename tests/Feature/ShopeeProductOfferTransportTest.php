<?php

namespace Tests\Feature;

use App\Models\AffiliateAccount;
use App\Models\AppSetting;
use App\Services\ShopeePortalShortlinkClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ShopeeProductOfferTransportTest extends TestCase
{
    use RefreshDatabase;

    private const PORTAL = 'https://affiliate.shopee.vn/api/v3/offer/product*';

    private const WORKER = 'http://127.0.0.1:8767/v1/product-offers';

    private string $tokenFile;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        AffiliateAccount::create(['name' => 'Fixture', 'affiliate_id' => '123456', 'is_active' => true]);
        $this->tokenFile = tempnam(sys_get_temp_dir(), 'offer-transport-test-');
        file_put_contents($this->tokenFile, str_repeat('f', 64));
        config()->set('shopee.browser_shortlink.lg_token_path', $this->tokenFile);
    }

    protected function tearDown(): void
    {
        if (isset($this->tokenFile) && is_file($this->tokenFile)) {
            unlink($this->tokenFile);
        }
        parent::tearDown();
    }

    private function direct(string $status = 'ready'): void
    {
        AppSetting::current()->saveShopeePortalCookie('SPC_EC=fixture; csrftoken=fixture', ['status' => $status, 'affiliate_id' => '123456']);
    }

    private function offer(string $itemId = '123'): ?array
    {
        return app(ShopeePortalShortlinkClient::class)->productOffer(AppSetting::current(fresh: true), '123456', $itemId);
    }

    public static function portalBarriers(): array
    {
        return [
            'unauthorized' => [401, [], []],
            'forbidden' => [403, [], []],
            'rate limited' => [429, [], ['Retry-After' => '1800']],
            'login redirect' => [302, '', ['Location' => '/buyer/login']],
            'challenge in successful response' => [200, ['error' => 90309999], []],
            'expired business session' => [200, ['code' => 30001], []],
        ];
    }

    #[DataProvider('portalBarriers')]
    public function test_portal_denial_stops_both_transports_for_other_items(int $status, array|string $body, array $headers): void
    {
        $this->direct();
        Http::fake([
            self::PORTAL => Http::response($body, $status, $headers),
            self::WORKER => Http::response(['ok' => true]),
        ]);
        $this->assertNull($this->offer());
        $this->assertNull($this->offer('124'));
        Http::assertSentCount(1);
        Http::assertNotSent(fn ($request) => $request->url() === self::WORKER);
        $this->assertSame(0, app(ShopeePortalShortlinkClient::class)->cooldownRemainingSeconds());
    }

    public function test_429_preserves_the_full_retry_after_for_the_account(): void
    {
        $this->direct();
        Http::fake([self::PORTAL => Http::response([], 429, ['Retry-After' => '1800'])]);
        $this->assertNull($this->offer());
        $this->travel(10)->minutes();
        $this->assertNull($this->offer('124'));
        Http::assertSentCount(1);
    }

    public function test_client_does_not_use_worker_for_unverified_configured_cookie(): void
    {
        $this->direct('unverified');
        Http::fake([self::WORKER => Http::response(['ok' => false])]);
        $this->assertNull($this->offer());
        Http::assertNothingSent();
    }

    public function test_shortlink_verification_cooldown_blocks_an_offer_using_only_the_worker(): void
    {
        Cache::put(ShopeePortalShortlinkClient::VERIFICATION_COOLDOWN_KEY, time() + 120, 120);
        Http::fake([self::WORKER => Http::response(['ok' => false])]);
        $this->assertNull($this->offer());
        Http::assertNothingSent();
    }

    public static function workerBarriers(): array
    {
        return [
            'preflight login' => [['status' => 'login_required'], 503],
            'preflight busy' => [['status' => 'busy'], 503],
            'expired worker session' => [['error_code' => 'cookie_expired'], 502],
            'wrong account' => [['error_code' => 'account_mismatch'], 502],
            'provider challenge' => [['error_code' => 'verification_required'], 502],
            'provider rate limit' => [['error_code' => 'rate_limited'], 502],
        ];
    }

    #[DataProvider('workerBarriers')]
    public function test_worker_status_or_error_code_does_not_flood_the_occupied_browser(array $error, int $status): void
    {
        Http::fake([self::WORKER => Http::response(['ok' => false] + $error, $status)]);
        $this->assertNull($this->offer());
        $this->assertNull($this->offer('124'));
        Http::assertSentCount(1);
    }

    public function test_missing_csrf_cache_does_not_trigger_a_new_session_or_shortlink_request(): void
    {
        $this->direct();
        $detail = ['item_id' => '123', 'commission_rate_detail' => []];
        Http::fake([self::PORTAL => Http::response(['code' => 0, 'data' => $detail])]);
        $this->assertSame(['source' => 'portal_cookie', 'offer' => $detail], $this->offer());
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request->method() === 'GET'
            && $request->hasHeader('CSRF-token', 'fixture')
            && $request->hasHeader('User-Agent', 'ShopeeAffiliateWeb/1.0')
            && ! $request->hasHeader('Sec-Fetch-Mode') && ! $request->hasHeader('Sec-CH-UA'));
        Http::assertNotSent(fn ($request) => $request->hasHeader('Authorization'));
    }

    public function test_worker_challenge_still_blocks_a_newly_configured_cookie(): void
    {
        Http::fake([self::WORKER => Http::response(['ok' => false, 'error_code' => 'verification_required'], 502)]);
        $this->assertNull($this->offer());
        $this->direct();
        $this->assertNull($this->offer('124'));
        Http::assertSentCount(1);
    }

    public function test_invalid_item_id_never_reaches_a_provider(): void
    {
        $this->direct();
        Http::fake();
        foreach (['0', '1&other=2', '123456789012345678901'] as $invalid) {
            $this->assertNull($this->offer($invalid));
        }
        Http::assertNothingSent();
    }

    public function test_busy_worker_can_resume_after_the_short_backoff_without_touching_shortlinks(): void
    {
        Http::fake([self::WORKER => Http::sequence()
            ->push(['ok' => false, 'status' => 'busy'], 503)
            ->push(['ok' => true, 'affiliate_id' => '123456', 'offers' => [['item_id' => '124', 'commission_rate_detail' => []]]])]);
        $this->assertNull($this->offer());
        $this->travel(3)->seconds();
        $this->assertSame('lg_worker', $this->offer('124')['source'] ?? null);
        Http::assertSentCount(2);
        $this->assertSame(0, app(ShopeePortalShortlinkClient::class)->cooldownRemainingSeconds());
    }

    #[DataProvider('transports')]
    public function test_exhausted_deadline_makes_no_request_or_cooldown(bool $direct): void
    {
        if ($direct) {
            $this->direct();
        }
        $client = app(ShopeePortalShortlinkClient::class);
        $fixtures = ['item_id' => '123', 'commission_rate_detail' => []];
        Http::fake([
            self::PORTAL => Http::response(['data' => $fixtures, 'code' => 0]),
            self::WORKER => Http::response(['ok' => true, 'affiliate_id' => '123456', 'offers' => [$fixtures]]),
        ]);
        $this->assertNull($client->productOffer(AppSetting::current(fresh: true), '123456', '123', hrtime(true) - 1));
        Http::assertNothingSent();
        $this->assertSame($direct ? 'portal_cookie' : 'lg_worker', $this->offer()['source'] ?? null);
        Http::assertSentCount(1);
    }

    public static function transports(): array
    {
        return ['portal' => [true], 'lg' => [false]];
    }

    #[DataProvider('transports')]
    public function test_transport_timeouts_are_bounded_by_the_shared_deadline(bool $direct): void
    {
        if ($direct) {
            $this->direct();
        }
        $timeouts = [];
        Http::globalMiddleware(function (callable $handler) use (&$timeouts) {
            return function ($request, array $options) use ($handler, &$timeouts) {
                $timeouts[] = [$options['timeout'], $options['connect_timeout']];

                return $handler($request, $options);
            };
        });
        $fixtures = ['item_id' => '123', 'commission_rate_detail' => []];
        Http::fake([
            self::PORTAL => Http::response(['data' => $fixtures, 'code' => 0]),
            self::WORKER => Http::response(['ok' => true, 'affiliate_id' => '123456', 'offers' => [$fixtures]]),
        ]);
        $client = app(ShopeePortalShortlinkClient::class);
        $deadline = hrtime(true) + 500_000_000;
        $this->assertSame($direct ? 'portal_cookie' : 'lg_worker', $client->productOffer(AppSetting::current(fresh: true), '123456', '123', $deadline)['source'] ?? null);
        Http::assertSentCount(1);
        $this->assertCount(1, $timeouts);
        [$total, $connect] = $timeouts[0];
        $this->assertGreaterThan(0.05, $total);
        $this->assertLessThanOrEqual(0.5, $total);
        $this->assertGreaterThan(0.05, $connect);
        $this->assertLessThanOrEqual($total, $connect);
    }

    public function test_worker_cannot_substitute_an_offer_for_a_different_item(): void
    {
        Http::fake([self::WORKER => Http::response([
            'ok' => true, 'affiliate_id' => '123456',
            'offers' => [['item_id' => '456', 'commission_rate_detail' => []]],
        ])]);
        $this->assertNull($this->offer());
        Http::assertSentCount(1);
    }

    public function test_lg_provider_uses_signed_browser_offers_instead_of_unsigned_portal_rest(): void
    {
        $this->direct();
        AppSetting::current()->update(['shopee_browser_worker_location' => 'lg']);
        $detail = ['item_id' => '123', 'commission_rate_detail' => []];
        Http::fake([
            self::PORTAL => Http::response(['error' => 90309999], 403),
            self::WORKER => Http::response(['ok' => true, 'affiliate_id' => '123456', 'offers' => [$detail]]),
        ]);

        $this->assertSame(['source' => 'lg_worker', 'offer' => $detail], $this->offer());
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request->url() === self::WORKER);
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/api/v3/offer/product'));
    }
}
