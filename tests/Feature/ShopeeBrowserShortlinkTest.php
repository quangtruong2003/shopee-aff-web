<?php

namespace Tests\Feature;

use App\Filament\Pages\ShopeeBrowserWorker;
use App\Http\Controllers\ShopeeWorkerPairController;
use App\Models\AffiliateAccount;
use App\Models\AppSetting;
use App\Models\ConvertedLink;
use App\Models\User;
use App\Services\ShopeeBrowserShortlinkClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

class ShopeeBrowserShortlinkTest extends TestCase
{
    use RefreshDatabase;

    private const PRODUCT = 'https://shopee.vn/product/123/456';

    private const SHORT = 'https://s.shopee.vn/Ab123';

    private const ACCOUNT = '12345678901';

    private const SLOTS = ['user_1', '', 'web', 'link123', ''];

    protected function setUp(): void
    {
        parent::setUp();
        config(['shopee.browser_shortlink.enabled' => true, 'shopee.browser_shortlink.activation_required' => false, 'shopee.browser_shortlink.url' => 'http://127.0.0.1:8765', 'shopee.browser_shortlink.token' => str_repeat('a', 32)]);
        Http::preventStrayRequests();
    }

    public function test_preserves_tracking_and_checks_product(): void
    {
        Http::fake([
            'http://127.0.0.1:8765/v1/short-links' => Http::response($this->payload()),
            self::SHORT => Http::response('', 302, ['Location' => $this->redirectUrl(self::PRODUCT, self::SLOTS)]),
        ]);
        $this->assertSame(self::SHORT, app(ShopeeBrowserShortlinkClient::class)->create(self::PRODUCT, self::ACCOUNT, self::SLOTS));
        Http::assertSent(fn ($r) => str_contains($r->url(), '/v1/short-links') && $r['sub_ids'] === self::SLOTS && $r['affiliate_id'] === self::ACCOUNT && $r->hasHeader('Authorization', 'Bearer '.str_repeat('a', 32)));
    }

    public function test_rejects_wrong_destination(): void
    {
        Http::fake([
            'http://127.0.0.1:8765/v1/short-links' => Http::response($this->payload()),
            self::SHORT => Http::response('', 302, ['Location' => $this->redirectUrl('https://shopee.vn/product/123/999', self::SLOTS)]),
        ]);
        $this->assertNull(app(ShopeeBrowserShortlinkClient::class)->create(self::PRODUCT, self::ACCOUNT, self::SLOTS));
    }

    public function test_rejects_wrong_tracking_and_long_link(): void
    {
        Http::fake(['http://127.0.0.1:8765/v1/short-links' => Http::sequence()
            ->push([...$this->payload(), 'sub_ids' => ['other', '', 'web', 'link123', '']])
            ->push([...$this->payload(), 'short_link' => 'https://s.shopee.vn/an_redir?origin_link=x'])
            ->push([...$this->payload(), 'affiliate_id' => '99999999999'])
            ->push([], 503)]);
        for ($i = 0; $i < 4; $i++) {
            $this->assertNull(app(ShopeeBrowserShortlinkClient::class)->create(self::PRODUCT, self::ACCOUNT, self::SLOTS));
        }
    }

    public function test_disabled_worker_does_not_send_requests(): void
    {
        config(['shopee.browser_shortlink.enabled' => false]);
        Http::fake();
        $this->assertNull(app(ShopeeBrowserShortlinkClient::class)->create(self::PRODUCT, self::ACCOUNT, self::SLOTS));
        Http::assertNothingSent();
    }

    public function test_converter_prefers_browser_worker_without_addlivetag_and_persists_tracking(): void
    {
        AffiliateAccount::create(['name' => 'Main', 'affiliate_id' => self::ACCOUNT, 'is_active' => true]);
        $slots = [];
        Http::fake([
            'http://127.0.0.1:8765/v1/short-links' => function ($request) use (&$slots) {
                $slots = $request['sub_ids'];

                return Http::response(['ok' => true, ...$request->data(), 'short_link' => self::SHORT]);
            },
            self::SHORT => function () use (&$slots) {
                return Http::response('', 302, ['Location' => $this->redirectUrl(self::PRODUCT, $slots)]);
            },
        ]);

        $response = $this->postJson(route('converter.convert'), ['input' => self::PRODUCT])
            ->assertOk()->assertJsonPath('affiliate_link', self::SHORT)
            ->assertJsonPath('is_short_affiliate_link', true);
        $link = ConvertedLink::findOrFail($response->json('converted_link_id'));
        $this->assertSame(self::SHORT, $link->affiliate_link);
        $this->assertSame(self::ACCOUNT, $link->affiliate_id);
        $this->assertStringContainsString('guest-cb-web-', $link->sub_id);
        Http::assertSent(fn ($r) => str_contains($r->url(), '/v1/short-links')
            && implode('-', array_slice($r['sub_ids'], 0, 4)) === $link->sub_id);
    }

    public function test_production_worker_requires_account_bound_activation(): void
    {
        config(['shopee.browser_shortlink.activation_required' => true]);
        $account = AffiliateAccount::create(['name' => 'Main', 'affiliate_id' => self::ACCOUNT, 'is_active' => true]);
        $client = app(ShopeeBrowserShortlinkClient::class);
        Http::fake();
        $this->assertFalse($client->enabled());
        $this->assertNull($client->create(self::PRODUCT, self::ACCOUNT, self::SLOTS));
        Http::assertNothingSent();
        Cache::forever($client::ACTIVE_KEY, self::ACCOUNT);
        $this->assertTrue($client->enabled());
        $account->update(['affiliate_id' => '99999999999']);
        $this->assertFalse($client->enabled());
    }

    public function test_admin_page_renders_launcher_and_is_not_public(): void
    {
        $this->get('/admin/shopee-browser-worker')->assertRedirect('/admin/login');
        $admin = User::factory()->create(['is_admin' => true]);
        $this->actingAsVerifiedAdmin($admin)->get('/admin/shopee-browser-worker')
            ->assertOk()->assertSee('Kết nối Shopee Affiliate')->assertSee('Kết nối');
    }

    public function test_rejects_actual_redirect_with_wrong_affiliate_or_tracking(): void
    {
        Http::fake([
            'http://127.0.0.1:8765/v1/short-links' => Http::response($this->payload()),
            self::SHORT => Http::sequence()
                ->push('', 301, ['Location' => $this->redirectUrl(self::PRODUCT, self::SLOTS, '99999999999')])
                ->push('', 301, ['Location' => $this->redirectUrl(self::PRODUCT, ['other', '', 'web', 'link123', ''])])
                ->push('', 301, ['Location' => $this->redirectUrl(self::PRODUCT, self::SLOTS).'&utm_source=an_99999999999']),
        ]);
        for ($i = 0; $i < 3; $i++) {
            $this->assertNull(app(ShopeeBrowserShortlinkClient::class)->create(self::PRODUCT, self::ACCOUNT, self::SLOTS));
        }
    }

    public function test_one_click_ticket_is_admin_issued_account_bound_and_single_use(): void
    {
        config(['shopee.browser_shortlink.enabled' => false]);
        AffiliateAccount::create(['name' => 'Main', 'affiliate_id' => self::ACCOUNT, 'is_active' => true]);
        $admin = User::factory()->create(['is_admin' => true]);
        $this->actingAsVerifiedAdmin($admin);
        $page = Livewire::test(ShopeeBrowserWorker::class)->callAction('connect')->assertSet('connectionStatus', 'connecting');
        $url = $page->get('launchUrl');
        $this->assertMatchesRegularExpression('~^shopee-aff-worker://connect/[0-9a-f]{64}$~D', $url);
        $ticket = basename($url);
        $token = str_repeat('b', 64);
        $this->assertSame(hash('sha256', $ticket), Cache::get(ShopeeWorkerPairController::TICKET_KEY)['hash']);
        $this->postJson('/api/shopee-worker/pair', ['ticket' => str_repeat('c', 64), 'token' => $token])->assertForbidden();
        $this->postJson('/api/shopee-worker/pair', compact('ticket', 'token'))->assertOk()->assertJsonPath('affiliate_id', self::ACCOUNT);
        $this->assertSame($token, AppSetting::current(fresh: true)->effectiveShopeeBrowserWorkerToken());
        $this->assertFalse(app(ShopeeBrowserShortlinkClient::class)->enabled());
        $this->assertSame('pending', Cache::get(ShopeeBrowserShortlinkClient::DIAGNOSTIC_KEY)['state']);
        $this->postJson('/api/shopee-worker/pair', compact('ticket', 'token'))->assertForbidden();
    }

    public function test_connection_auto_activates_only_after_verified_diagnostic(): void
    {
        config(['shopee.browser_shortlink.enabled' => false, 'shopee.browser_shortlink.diagnostic_product_url' => self::PRODUCT]);
        AffiliateAccount::create(['name' => 'Main', 'affiliate_id' => self::ACCOUNT, 'is_active' => true]);
        AppSetting::current(fresh: true)->update(['shopee_browser_worker_token' => str_repeat('b', 64)]);
        Cache::put(ShopeeBrowserShortlinkClient::DIAGNOSTIC_KEY, ['affiliate_id' => self::ACCOUNT, 'state' => 'pending', 'generation' => 'test'], 60);
        $slots = [];
        Http::fake([
            'http://127.0.0.1:8766/health' => Http::response(['ok' => true, 'busy' => false, 'status' => 'ready', 'affiliate_id' => self::ACCOUNT]),
            'http://127.0.0.1:8766/v1/short-links' => function ($request) use (&$slots) {
                $slots = $request['sub_ids'];

                return Http::response(['ok' => true, ...$request->data(), 'short_link' => self::SHORT]);
            },
            self::SHORT => function () use (&$slots) {
                return Http::response('', 301, ['Location' => $this->redirectUrl(self::PRODUCT, $slots)]);
            },
        ]);
        $this->actingAsVerifiedAdmin(User::factory()->create(['is_admin' => true]));
        Livewire::test(ShopeeBrowserWorker::class)->assertSet('connectionStatus', 'ready')->assertSet('diagnosticLink', self::SHORT);
        $this->assertTrue(app(ShopeeBrowserShortlinkClient::class)->enabled());
        $this->assertSame('passed', Cache::get(ShopeeBrowserShortlinkClient::DIAGNOSTIC_KEY)['state']);
    }

    public function test_lg_migration_keeps_windows_until_verified_then_routes_only_to_lg(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'lg-worker-');
        try {
            file_put_contents($file, str_repeat('d', 64));
            config(['shopee.browser_shortlink.lg_token_path' => $file, 'shopee.browser_shortlink.enabled' => false,
                'shopee.browser_shortlink.diagnostic_product_url' => self::PRODUCT]);
            AffiliateAccount::create(['name' => 'Main', 'affiliate_id' => self::ACCOUNT, 'is_active' => true]);
            AppSetting::current(fresh: true)->update(['shopee_browser_worker_token' => str_repeat('b', 64)]);
            Cache::forever(ShopeeBrowserShortlinkClient::ACTIVE_KEY, self::ACCOUNT);
            $client = app(ShopeeBrowserShortlinkClient::class);
            $this->assertSame('windows', $client->provider());
            $this->assertTrue($client->enabled());
            $slots = [];
            Http::fake([
                'http://127.0.0.1:8766/health' => Http::response(['ok' => true, 'busy' => false, 'status' => 'ready', 'affiliate_id' => self::ACCOUNT]),
                'http://127.0.0.1:8767/v1/connect' => Http::response(['ok' => true, 'status' => 'connecting'], 202),
                'http://127.0.0.1:8767/health' => Http::sequence()
                    ->push(['ok' => false, 'status' => 'login_required', 'location' => 'lg'], 503)
                    ->push(['ok' => true, 'busy' => false, 'status' => 'ready', 'affiliate_id' => self::ACCOUNT, 'location' => 'lg']),
                'http://127.0.0.1:8767/v1/short-links' => function ($request) use (&$slots) {
                    $slots = $request['sub_ids'];

                    return Http::response(['ok' => true, ...$request->data(), 'short_link' => self::SHORT]);
                },
                self::SHORT => function () use (&$slots) {
                    return Http::response('', 301, ['Location' => $this->redirectUrl(self::PRODUCT, $slots)]);
                },
            ]);
            $this->actingAsVerifiedAdmin(User::factory()->create(['is_admin' => true]));
            $page = Livewire::test(ShopeeBrowserWorker::class)->callAction('connect')
                ->assertSet('launchUrl', null)->assertSet('connectionStatus', 'connecting');
            $page->call('refreshConnection')->assertSet('connectionStatus', 'login_required');
            $this->assertSame('windows', $client->provider());
            $page->call('refreshConnection')->assertSet('connectionStatus', 'ready')->assertSet('diagnosticLink', self::SHORT);
            $this->assertSame('lg', $client->provider());
            $this->assertTrue($client->enabled());
            $this->assertSame(self::SHORT, $client->create(self::PRODUCT, self::ACCOUNT, self::SLOTS));
            Http::assertSent(fn ($r) => $r->url() === 'http://127.0.0.1:8767/v1/connect' && $r['affiliate_id'] === self::ACCOUNT);
            Http::assertNotSent(fn ($r) => $r->url() === 'http://127.0.0.1:8766/v1/short-links');
            $this->assertNull($client->create(self::PRODUCT, self::ACCOUNT, self::SLOTS, provider: 'windows'));
        } finally {
            unlink($file);
        }
    }

    public function test_lg_wrong_account_cannot_activate_or_fall_back_to_windows_after_switch(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'lg-worker-');
        try {
            file_put_contents($file, str_repeat('d', 64));
            config(['shopee.browser_shortlink.lg_token_path' => $file, 'shopee.browser_shortlink.enabled' => false]);
            AffiliateAccount::create(['name' => 'Main', 'affiliate_id' => self::ACCOUNT, 'is_active' => true]);
            AppSetting::current(fresh: true)->update(['shopee_browser_worker_location' => 'lg']);
            Http::fake([
                'http://127.0.0.1:8767/health' => Http::response(['ok' => true, 'busy' => false, 'status' => 'ready', 'affiliate_id' => '99999999999', 'location' => 'lg']),
            ]);
            $client = app(ShopeeBrowserShortlinkClient::class);
            $this->assertSame('account_mismatch', $client->health());
            $this->assertFalse($client->enabled());
            $this->assertNull($client->create(self::PRODUCT, self::ACCOUNT, self::SLOTS));
            Http::assertNotSent(fn ($r) => str_contains($r->url(), ':8766/'));
        } finally {
            unlink($file);
        }
    }

    public function test_lg_console_requires_verified_admin_session_and_explicit_connection(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'lg-console-');
        try {
            file_put_contents($file, str_repeat('d', 64));
            config(['shopee.browser_shortlink.lg_token_path' => $file]);
            $this->get('/admin/shopee-worker-console')->assertRedirect('/admin/login');
            $this->get('/admin/shopee-worker-console/authorize')->assertRedirect('/admin/login');
            $this->actingAsVerifiedAdmin(User::factory()->create(['is_admin' => true]));
            $this->get('/admin/shopee-worker-console')->assertForbidden();
            $this->withSession(['shopee_console_until' => now()->subMinute()->timestamp])
                ->get('/admin/shopee-worker-console')->assertForbidden();
            $this->withSession(['shopee_console_until' => now()->addMinutes(15)->timestamp])
                ->get('/admin/shopee-worker-console')->assertOk()->assertSee('Đăng nhập Shopee trên LG');
            $this->get('/admin/shopee-worker-console/authorize')->assertForbidden();
            $this->withHeaders(['Origin' => 'https://example.com'])->get('/admin/shopee-worker-console/authorize')->assertForbidden();
            $r = $this->withHeaders(['Origin' => 'https://hoantienshopee.online'])->get('/admin/shopee-worker-console/authorize')->assertNoContent();
            $grant = $r->headers->get('X-Shopee-Console-Grant');
            $parts = explode('.', $grant);
            $this->assertCount(3, $parts);
            $this->assertSame(hash_hmac('sha256', 'lg-console:'.$parts[0].'.'.$parts[1], str_repeat('d', 64)), $parts[2]);
            $this->assertLessThanOrEqual(now()->timestamp + 20, (int) $parts[0]);
        } finally {
            unlink($file);
        }
    }

    public function test_mobile_diagnostic_is_admin_only_and_does_not_preclick_or_persist_conversions(): void
    {
        Http::fake();
        AffiliateAccount::create(['name' => 'Main', 'affiliate_id' => self::ACCOUNT, 'is_active' => true]);
        $this->get('/admin/shopee-mobile-link-diagnostic')->assertRedirect('/admin/login');
        $this->actingAsVerifiedAdmin(User::factory()->create(['is_admin' => true]));
        $this->get('/admin/shopee-mobile-link-diagnostic?shop=123&item=456')->assertOk()
            ->assertSee('Kiểm thử mở Shopee trên mobile')
            ->assertSee('Universal Link');
        $response = $this->get('/admin/shopee-mobile-link-diagnostic?shop=123&item=456')->assertOk();
        $variants = $response->viewData('variants');
        $this->assertCount(3, $variants);
        foreach ([0, 2] as $index) {
            $this->assertSame('s.shopee.vn', parse_url($variants[$index]['url'], PHP_URL_HOST));
            parse_str(parse_url($variants[$index]['url'], PHP_URL_QUERY), $query);
            $this->assertSame(self::ACCOUNT, $query['affiliate_id']);
            $this->assertSame($variants[$index]['subId'], $query['sub_id']);
            $this->assertCount(5, explode('-', $query['sub_id']));
        }
        $this->assertSame('https://shopee.vn/universal-link/product/123/456', $query['origin_link']);
        $redirect = $this->get($variants[1]['url'])->assertStatus(302);
        $destination = $redirect->headers->get('Location');
        $this->assertSame('s.shopee.vn', parse_url($destination, PHP_URL_HOST));
        parse_str(parse_url($destination, PHP_URL_QUERY), $query);
        $this->assertSame(self::ACCOUNT, $query['affiliate_id']);
        $this->assertSame(self::PRODUCT, $query['origin_link']);
        $this->assertSame($variants[1]['subId'], $query['sub_id']);
        $this->assertCount(5, explode('-', $query['sub_id']));
        $this->get('/admin/shopee-mobile-link-diagnostic?shop=https://example.com&item=456')->assertStatus(422);
        $this->get('/admin/shopee-mobile-link-diagnostic/open/'.str_repeat('a', 24))->assertForbidden();
        $this->travel(31)->minutes();
        $this->get($variants[1]['url'])->assertForbidden();
        $this->assertDatabaseCount('converted_links', 0);
        Http::assertNothingSent();
    }

    private function redirectUrl(string $product, array $slots, string $affiliate = self::ACCOUNT): string
    {
        return $product.'?'.http_build_query(['utm_source' => 'an_'.$affiliate, 'utm_content' => implode('-', $slots)]);
    }

    private function payload(): array
    {
        return ['ok' => true, 'product_url' => self::PRODUCT, 'affiliate_id' => self::ACCOUNT, 'sub_ids' => self::SLOTS, 'short_link' => self::SHORT];
    }
}
