<?php

namespace Tests\Feature;

use App\Models\AffiliateAccount;
use App\Models\ConvertedLink;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class InternalShortLinkTest extends TestCase
{
    use RefreshDatabase;

    private const PRODUCT = 'https://shopee.vn/product/1608621545/43363310862';

    private const ACCOUNT = '17300001111';

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        AffiliateAccount::create([
            'name' => 'Main VN',
            'affiliate_id' => self::ACCOUNT,
            'is_active' => true,
        ]);
    }

    public function test_convert_generates_internal_go_short_link_and_redirects_302_preserving_affiliate_id_and_five_sub_ids(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);

        $response = $this->actingAs($admin)->postJson(route('converter.convert'), [
            'input' => self::PRODUCT,
            'sub_ids' => ['u1', '', 'messenger', 'c99', 'note5'],
        ]);

        $expectedDestination = 'https://s.shopee.vn/an_redir?origin_link=https%3A%2F%2Fshopee.vn%2Fproduct%2F1608621545%2F43363310862&affiliate_id='.self::ACCOUNT.'&sub_id=u1--messenger-c99-note5';

        $response->assertOk()
            ->assertJsonPath('affiliate_link', $expectedDestination)
            ->assertJsonPath('is_short_affiliate_link', false);

        $link = ConvertedLink::findOrFail($response->json('converted_link_id'));
        $this->assertNotNull($link->short_code);
        $this->assertMatchesRegularExpression('/^[a-z0-9]{10}$/', $link->short_code);
        $this->assertNotSame((string) $link->id, $link->short_code);
        $this->assertStringNotContainsString(self::ACCOUNT, $link->short_code);

        $expectedShortUrl = route('shortlink.redirect', ['code' => $link->short_code]);
        $response->assertJsonPath('short_link', $expectedShortUrl)
            ->assertJsonPath('share_link', $expectedShortUrl);

        $redirect = $this->get($expectedShortUrl);

        $redirect->assertStatus(302)
            ->assertRedirect($expectedDestination)
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow')
            ->assertHeader('Referrer-Policy', 'no-referrer');
        $cacheControl = (string) $redirect->headers->get('Cache-Control');
        $this->assertStringContainsString('no-store', $cacheControl);
        $this->assertStringContainsString('private', $cacheControl);

        // Uppercase path segment must resolve identically across case-sensitive and case-insensitive DB collations.
        $this->get('/go/'.strtoupper($link->short_code))
            ->assertStatus(302)
            ->assertRedirect($expectedDestination);
    }

    public function test_guest_and_member_conversions_generate_unique_codes_and_render_in_recent_links(): void
    {
        $guestResponse = $this->postJson(route('converter.convert'), [
            'input' => self::PRODUCT,
        ])->assertOk();

        $guestLink = ConvertedLink::findOrFail($guestResponse->json('converted_link_id'));
        $guestShortUrl = route('shortlink.redirect', ['code' => $guestLink->short_code]);

        $guestResponse->assertJsonPath('short_link', $guestShortUrl)
            ->assertJsonPath('share_link', $guestShortUrl);

        $this->get($guestShortUrl)
            ->assertStatus(302)
            ->assertRedirect($guestLink->affiliate_link);

        $member = User::factory()->create();
        $memberResponse = $this->actingAs($member)->postJson(route('converter.convert'), [
            'input' => self::PRODUCT,
        ])->assertOk();

        $memberLink = ConvertedLink::findOrFail($memberResponse->json('converted_link_id'));
        $memberShortUrl = route('shortlink.redirect', ['code' => $memberLink->short_code]);

        $this->assertNotSame($guestLink->short_code, $memberLink->short_code);
        $this->assertStringNotContainsString((string) $member->attribution_code, (string) $memberLink->short_code);
        $this->assertStringNotContainsString((string) $memberLink->attribution_code, (string) $memberLink->short_code);

        $this->get($memberShortUrl)
            ->assertStatus(302)
            ->assertRedirect($memberLink->affiliate_link);

        // Legacy record with null short_code falls back cleanly to affiliate_link.
        $legacyId = DB::table('converted_links')->insertGetId([
            'user_id' => $member->id,
            'affiliate_id' => self::ACCOUNT,
            'country' => 'vn',
            'shop_id' => '1608621545',
            'item_id' => '99999999999',
            'product_name' => 'Legacy Product',
            'raw_input' => 'https://shopee.vn/product/1608621545/99999999999',
            'clean_landing_url' => 'https://shopee.vn/product/1608621545/99999999999',
            'affiliate_link' => 'https://s.shopee.vn/an_redir?origin_link=https%3A%2F%2Fshopee.vn%2Fproduct%2F1608621545%2F99999999999&affiliate_id='.self::ACCOUNT,
            'short_code' => null,
            'source' => ConvertedLink::SOURCE_WEB,
            'cashback_rate_snapshot' => 70,
            'was_short_link' => false,
            'created_at' => now()->subMinute(),
            'updated_at' => now()->subMinute(),
        ]);
        $legacy = ConvertedLink::findOrFail($legacyId);

        $this->assertNull($legacy->shortUrl());
        $this->assertSame($legacy->affiliate_link, $legacy->shareUrl());

        $recent = $this->actingAs($member)->get(route('converter.recent'));
        $recent->assertOk()
            ->assertSee($memberShortUrl)
            ->assertSee($legacy->affiliate_link);
    }

    public function test_external_shopee_short_link_is_preferred_for_share_link_while_internal_go_still_redirects(): void
    {
        $externalShort = 'https://s.shopee.vn/Ab123';
        config([
            'shopee.browser_shortlink.enabled' => true,
            'shopee.browser_shortlink.activation_required' => false,
            'shopee.browser_shortlink.url' => 'http://127.0.0.1:8765',
            'shopee.browser_shortlink.token' => str_repeat('a', 32),
        ]);

        $slots = [];
        Http::fake([
            'http://127.0.0.1:8765/v1/short-links' => function ($request) use (&$slots, $externalShort) {
                $slots = $request['sub_ids'];

                return Http::response(['ok' => true, ...$request->data(), 'short_link' => $externalShort]);
            },
            $externalShort => function () use (&$slots) {
                $sub = rtrim(implode('-', $slots), '-');

                return Http::response('', 302, [
                    'Location' => self::PRODUCT.'?utm_source=an_'.self::ACCOUNT.'&utm_content='.$sub,
                ]);
            },
        ]);

        $response = $this->postJson(route('converter.convert'), [
            'input' => self::PRODUCT,
        ])->assertOk();

        $link = ConvertedLink::findOrFail($response->json('converted_link_id'));
        $internalShortUrl = route('shortlink.redirect', ['code' => $link->short_code]);

        $response->assertJsonPath('affiliate_link', $externalShort)
            ->assertJsonPath('is_short_affiliate_link', true)
            ->assertJsonPath('short_link', $internalShortUrl)
            ->assertJsonPath('share_link', $externalShort);

        $this->get($internalShortUrl)
            ->assertStatus(302)
            ->assertRedirect($externalShort);
    }

    public function test_deals_go_json_exposes_internal_short_link_while_browser_get_redirects_directly(): void
    {
        $json = $this->getJson(route('deals.go', ['shop_id' => '1608621545', 'item_id' => '43363310862']))
            ->assertOk();

        $affiliateLink = (string) $json->json('affiliate_link');
        $shortLink = (string) $json->json('short_link');
        $shareLink = (string) $json->json('share_link');

        $this->assertStringStartsWith('https://s.shopee.vn/an_redir?', $affiliateLink);
        $this->assertSame($shortLink, $shareLink);
        $this->assertMatchesRegularExpression('~/go/[a-z0-9]{10}$~', $shortLink);

        $this->get($shortLink)
            ->assertStatus(302)
            ->assertRedirect($affiliateLink);

        $direct = $this->get(route('deals.go', ['shop_id' => '1608621545', 'item_id' => '43363310862']));
        $direct->assertStatus(302);
        $this->assertStringStartsWith('https://s.shopee.vn/an_redir?', (string) $direct->headers->get('Location'));
    }

    #[TestWith(['zzzzzzzzzz'])]
    #[TestWith(['short'])]
    #[TestWith(['bad-code!'])]
    #[TestWith(['waytoolongcode123456'])]
    public function test_unknown_or_invalid_short_codes_return_not_found(string $code): void
    {
        $response = $this->get('/go/'.$code);

        $response->assertNotFound();
    }

    #[TestWith(['https://evil.example/phish'])]
    #[TestWith(['http://s.shopee.vn/an_redir?origin_link=https%3A%2F%2Fshopee.vn%2Fproduct%2F1%2F2&affiliate_id=17300001111'])]
    #[TestWith(['https://hoantienshopee.online/go/selfloop12'])]
    #[TestWith(['https://user:pass@s.shopee.vn/an_redir?origin_link=x'])]
    #[TestWith(['https://s.shopee.vn:8443/an_redir?origin_link=x'])]
    #[TestWith(["https://s.shopee.vn/an_redir\r\nSet-Cookie: evil=1"])]
    public function test_redirect_blocks_non_shopee_or_unsafe_stored_destinations(string $unsafeDestination): void
    {
        $link = ConvertedLink::create([
            'affiliate_id' => self::ACCOUNT,
            'country' => 'vn',
            'shop_id' => '1608621545',
            'item_id' => '43363310862',
            'raw_input' => self::PRODUCT,
            'clean_landing_url' => self::PRODUCT,
            'affiliate_link' => $unsafeDestination,
            'short_code' => 'unsafecode',
            'source' => ConvertedLink::SOURCE_WEB,
            'cashback_rate_snapshot' => 70,
            'was_short_link' => false,
        ]);

        $this->get(route('shortlink.redirect', ['code' => $link->short_code]))
            ->assertNotFound();
    }

    public function test_web_form_conversion_displays_internal_short_link_in_converter_result(): void
    {
        $response = $this->followingRedirects()->post(route('converter.convert'), [
            'input' => self::PRODUCT,
        ]);

        $link = ConvertedLink::query()->latest('id')->firstOrFail();
        $expectedShortUrl = route('shortlink.redirect', ['code' => $link->short_code]);

        $response->assertOk()
            ->assertSee('value="'.$expectedShortUrl.'"', false)
            ->assertSee('href="'.$expectedShortUrl.'"', false);
    }
}
