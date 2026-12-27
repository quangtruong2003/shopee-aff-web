<?php

namespace Tests\Feature;

use App\Exceptions\ShopeeLinkException;
use App\Models\AffiliateAccount;
use App\Models\AppSetting;
use App\Models\ConvertedLink;
use App\Models\User;
use App\Services\ShopeeAffiliateService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ShopeeAffiliateTest extends TestCase
{
    use RefreshDatabase;

    public function test_matches_exact_2026_spec_example_byte_for_byte(): void
    {
        $service = app(ShopeeAffiliateService::class);
        $res = $service->buildAffiliateLink(
            'https://shopee.vn/product/1608621545/43363310862',
            '12345678901',
            ['kolA', 'summer26', 'fb', 'post123', 'note']
        );

        $this->assertSame(
            'https://s.shopee.vn/an_redir?origin_link=https%3A%2F%2Fshopee.vn%2Fproduct%2F1608621545%2F43363310862&affiliate_id=12345678901&sub_id=kolA-summer26-fb-post123-note',
            $res['affiliate_link']
        );
    }

    public function test_strips_utm_gads_and_supports_all_11_countries(): void
    {
        $service = app(ShopeeAffiliateService::class);

        foreach (config('shopee.countries') as $code => $cfg) {
            $res = $service->buildAffiliateLink(
                "https://{$cfg['storefront']}/Ao-Thun-i.111.222?utm_source=fb&gads_t_sig=abc&sp_atk=xyz",
                '9999999'
            );
            $this->assertSame($code, $res['country']);
            $this->assertSame("https://{$cfg['storefront']}/product/111/222", $res['clean_landing_url']);
            $this->assertStringStartsWith("{$cfg['redir']}?origin_link=", $res['affiliate_link']);
        }
    }

    public function test_unwraps_an_redir_and_universal_links(): void
    {
        $service = app(ShopeeAffiliateService::class);

        $otherKol = 'https://s.shopee.vn/an_redir?origin_link=https%3A%2F%2Fshopee.vn%2Fproduct%2F100%2F200%3Futm_source%3Dother&affiliate_id=99999999';
        $this->assertSame('https://shopee.vn/product/100/200', $service->parseCleanProductUrl($otherKol)['clean_landing_url']);

        $universalQuery = 'https://shopee.vn/universal-link?redir=https%3A%2F%2Fshopee.vn%2FTest-i.300.400%3Fsmtt%3D0.1';
        $this->assertSame('https://shopee.vn/product/300/400', $service->parseCleanProductUrl($universalQuery)['clean_landing_url']);

        $universalPath = 'https://shopee.vn/universal-link/product/500/600?deep_and_deferred=1';
        $this->assertSame('https://shopee.vn/product/500/600', $service->parseCleanProductUrl($universalPath)['clean_landing_url']);
    }

    public function test_formats_sub_id_and_rejects_invalid_values(): void
    {
        $service = app(ShopeeAffiliateService::class);

        $this->assertSame('user123--web', $service->formatSubId(['user123', '', 'web', '', '']));
        $this->assertSame('--web', $service->formatSubId(['', '', 'web']));
        $this->assertSame('', $service->formatSubId(['', '', '']));

        $this->expectException(ShopeeLinkException::class);
        $service->formatSubId(['bad-part']);
    }

    public function test_resolves_short_link_and_blocks_ssrf_redirects(): void
    {
        Http::fake([
            'https://vn.shp.ee/abc123' => Http::response('', 302, [
                'Location' => 'https://shopee.vn/universal-link/product/1608621545/43363310862?smtt=0.9',
            ]),
            'https://s.shopee.vn/evil' => Http::response('', 302, [
                'Location' => 'http://127.0.0.1:8080/product/1/2',
            ]),
        ]);

        $service = app(ShopeeAffiliateService::class);
        $res = $service->convert('Deal hot https://vn.shp.ee/abc123', '12345678901', ['u42', '', 'web']);

        $this->assertTrue($res['was_short_link']);
        $this->assertSame(
            'https://s.shopee.vn/an_redir?origin_link=https%3A%2F%2Fshopee.vn%2Fproduct%2F1608621545%2F43363310862&affiliate_id=12345678901&sub_id=u42--web',
            $res['affiliate_link']
        );

        $this->expectException(ShopeeLinkException::class);
        $service->convert('https://s.shopee.vn/evil', '12345678901');
    }

    public function test_convert_endpoint_locks_active_account_and_prevents_guest_tracking_spoofing(): void
    {
        $first = AffiliateAccount::create([
            'name' => 'Old Acc',
            'affiliate_id' => '11111111111',
            'is_active' => true,
        ]);

        $active = AffiliateAccount::create([
            'name' => 'Main Acc',
            'affiliate_id' => '17300001111',
            'default_sub3' => 'messenger',
            'is_active' => true,
        ]);

        $this->assertFalse($first->fresh()->is_active);

        $response = $this->postJson(route('converter.convert'), [
            'input' => 'https://shopee.vn/San-Pham-i.1608621545.43363310862?utm_source=spoof',
            'affiliate_id' => '99999999999', // must be ignored
            'sub_ids' => ['u99', 'cb', 'tg', 'c999'], // must be ignored
        ]);

        $response->assertOk()
            ->assertJson([
                'ok' => true,
                'affiliate_id' => '17300001111',
                'affiliate_link' => 'https://s.shopee.vn/an_redir?origin_link=https%3A%2F%2Fshopee.vn%2Fproduct%2F1608621545%2F43363310862&affiliate_id=17300001111&sub_id=guest-cb-messenger-c'.$response->json('converted_link_id'),
            ]);

        $this->assertDatabaseHas('converted_links', [
            'affiliate_account_id' => $active->id,
            'affiliate_id' => '17300001111',
            'shop_id' => '1608621545',
            'item_id' => '43363310862',
            'user_id' => null,
            'sub_id' => 'guest-cb-messenger-c'.$response->json('converted_link_id'),
        ]);
        $this->assertSame(1, ConvertedLink::count());
    }

    public function test_web_source_assigns_random_non_web_channel_sub3(): void
    {
        AffiliateAccount::create([
            'name' => 'Main Acc',
            'affiliate_id' => '17300001111',
            'default_sub3' => 'web',
            'is_active' => true,
        ]);
        AppSetting::current()->applySectionPayload('cashback', ['default_sub3_source' => 'web']);

        $service = app(ShopeeAffiliateService::class);
        for ($i = 0; $i < 12; $i++) {
            $result = $service->convertForUser('https://shopee.vn/product/100/'.(200 + $i));
            $channel = ShopeeAffiliateService::parseSubIds($result['sub_id'])['sub3'];

            $this->assertNotSame('web', $channel);
            $this->assertContains($channel, ShopeeAffiliateService::TRACKING_CHANNELS);
        }
    }

    public function test_preview_returns_product_info_without_persisting_or_shortening(): void
    {
        AffiliateAccount::create([
            'name' => 'Main Acc',
            'affiliate_id' => '17300001111',
            'is_active' => true,
        ]);
        AppSetting::current()->update(['default_cashback_rate' => 70]);
        Http::fake();

        $response = $this->postJson(route('converter.preview'), [
            'input' => 'https://shopee.vn/Ao-Thun-i.1608621545.43363310862?spm=x',
        ]);

        $response->assertOk()
            ->assertJson([
                'ok' => true,
                'country' => 'vn',
                'shop_id' => '1608621545',
                'item_id' => '43363310862',
                'product_name' => 'Ao Thun',
                'affiliate_id' => '17300001111',
                'affiliate_link' => null,
                'short_link' => null,
                'converted_link_id' => null,
            ]);
        $this->assertSame(0, ConvertedLink::count());
        Http::assertNothingSent();

        $this->postJson(route('converter.preview'), ['input' => 'https://example.com/not-shopee'])
            ->assertStatus(422)
            ->assertJsonPath('ok', false);

        $this->get(route('converter.index'))
            ->assertOk()
            ->assertSee('data-preview-url="'.route('converter.preview').'"', false)
            ->assertSee('id="resultLinkPending"', false);
    }

    public function test_filament_admin_panel_requires_admin_user_and_renders_resources(): void
    {
        $this->get('/admin')->assertRedirect('/admin/login');

        $member = User::factory()->create(['is_admin' => false]);
        $this->actingAs($member, 'admin')->get('/admin')->assertForbidden();

        $admin = User::factory()->create(['is_admin' => true]);
        $this->actingAsVerifiedAdmin($admin)->get('/admin')->assertOk();
        $this->actingAsVerifiedAdmin($admin)->get('/admin/affiliate-accounts')->assertOk();
        $this->actingAsVerifiedAdmin($admin)->get('/admin/converted-links')->assertOk();
    }
}
