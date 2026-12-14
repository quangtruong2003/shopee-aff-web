<?php

namespace Tests\Feature;

use App\Models\AffiliateAccount;
use App\Models\ConvertedLink;
use App\Models\User;
use App\Services\ShopeeBrowserShortlinkClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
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
            self::SHORT => Http::response('', 302, ['Location' => self::PRODUCT]),
        ]);
        $this->assertSame(self::SHORT, app(ShopeeBrowserShortlinkClient::class)->create(self::PRODUCT, self::ACCOUNT, self::SLOTS));
        Http::assertSent(fn ($r) => str_contains($r->url(), '/v1/short-links') && $r['sub_ids'] === self::SLOTS && $r['affiliate_id'] === self::ACCOUNT && $r->hasHeader('Authorization', 'Bearer '.str_repeat('a', 32)));
    }

    public function test_rejects_wrong_destination(): void
    {
        Http::fake([
            'http://127.0.0.1:8765/v1/short-links' => Http::response($this->payload()),
            self::SHORT => Http::response('', 302, ['Location' => 'https://shopee.vn/product/123/999']),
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
        Http::fake([
            'http://127.0.0.1:8765/v1/short-links' => fn ($request) => Http::response([
                'ok' => true,
                ...$request->data(),
                'short_link' => self::SHORT,
            ]),
            self::SHORT => Http::response('', 302, ['Location' => self::PRODUCT]),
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
            ->assertOk()->assertSee('Mở Shopee Browser Worker')->assertSee('shopee-aff-worker://open');
    }

    private function payload(): array
    {
        return ['ok' => true, 'product_url' => self::PRODUCT, 'affiliate_id' => self::ACCOUNT, 'sub_ids' => self::SLOTS, 'short_link' => self::SHORT];
    }
}
