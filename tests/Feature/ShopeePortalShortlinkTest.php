<?php

namespace Tests\Feature;

use App\Filament\Pages\ShopeeBrowserWorker;
use App\Models\AffiliateAccount;
use App\Models\AppSetting;
use App\Models\ConvertedLink;
use App\Models\User;
use App\Services\AddLiveTagClient;
use App\Services\ShopeePortalShortlinkClient;
use GuzzleHttp\Handler\CurlFactory;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Psr\Http\Message\RequestInterface;
use Tests\TestCase;

class ShopeePortalShortlinkTest extends TestCase
{
    use RefreshDatabase;

    private const PRODUCT = 'https://shopee.vn/product/1608621545/43363310862';

    private const SHORT = 'https://s.shopee.vn/PortalOk12';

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

    public function test_cookie_parser_accepts_header_curl_and_json_formats(): void
    {
        $client = app(ShopeePortalShortlinkClient::class);

        $fromHeader = $client->parseCookieInput('Cookie: SPC_EC=enc123; SPC_ST=st456; Path=/; HttpOnly');
        $this->assertTrue($fromHeader['ok']);
        $this->assertSame('SPC_EC=enc123; SPC_ST=st456', $fromHeader['header']);
        $this->assertSame(['SPC_EC', 'SPC_ST'], $fromHeader['names']);

        $fromCurl = $client->parseCookieInput("curl 'https://affiliate.shopee.vn/api/v3/user/profile' -H 'cookie: SPC_EC=abc; SPC_U=999'");
        $this->assertTrue($fromCurl['ok']);
        $this->assertSame('SPC_EC=abc; SPC_U=999', $fromCurl['header']);

        $fromJson = $client->parseCookieInput(json_encode([
            ['name' => 'SPC_EC', 'value' => 'j1', 'domain' => '.shopee.vn'],
            ['name' => 'SPC_ST', 'value' => 'j2', 'domain' => 'affiliate.shopee.vn'],
            ['name' => 'OTHER', 'value' => 'skip', 'domain' => '.google.com'],
        ], JSON_THROW_ON_ERROR));
        $this->assertTrue($fromJson['ok']);
        $this->assertSame('SPC_EC=j1; SPC_ST=j2', $fromJson['header']);

        $empty = $client->parseCookieInput('   ');
        $this->assertFalse($empty['ok']);
    }

    public function test_admin_can_save_verify_refresh_and_clear_encrypted_portal_cookie(): void
    {
        Http::fake([
            'https://affiliate.shopee.vn/api/v3/config/website' => Http::response(
                ['code' => 0, 'msg' => 'success', 'data' => []],
                200,
                ['csrf-token' => 'csrf-cfg-1', 'Set-Cookie' => 'SPC_R_T_ID=rot1; Path=/; Secure'],
            ),
            'https://affiliate.shopee.vn/api/v3/user/profile' => Http::response(
                ['code' => 0, 'msg' => 'success', 'data' => ['shopee_user_name' => 'aff_owner']],
                200,
                ['csrf-token' => 'csrf-prof-2'],
            ),
            'https://affiliate.shopee.vn/api/v3/user/status' => Http::response(
                ['code' => 0, 'msg' => 'success', 'data' => ['affiliate_id' => self::ACCOUNT, 'status' => 1]],
                200,
            ),
        ]);

        $admin = User::factory()->create(['is_admin' => true]);
        $this->actingAsVerifiedAdmin($admin)
            ->get('/admin/shopee-browser-worker')
            ->assertOk()
            ->assertSee('API Short Link trực tiếp bằng Cookie Shopee (Portal API)');

        $page = Livewire::actingAs($admin, 'admin')
            ->test(ShopeeBrowserWorker::class)
            ->set('portalCookieInput', 'SPC_EC=secret_ec_value; SPC_ST=secret_st_value')
            ->call('savePortalCookie', false)
            ->assertSet('portalCookieInput', '')
            ->assertNotified('Đã lưu và xác minh Cookie Shopee Affiliate');

        $settings = AppSetting::current(fresh: true);
        $this->assertTrue($settings->hasShopeePortalCookie());
        $this->assertStringContainsString('SPC_EC=secret_ec_value', $settings->decryptedShopeePortalCookie());
        $this->assertStringContainsString('SPC_R_T_ID=rot1', $settings->decryptedShopeePortalCookie());
        $this->assertNotSame(
            $settings->decryptedShopeePortalCookie(),
            (string) $settings->extra(AppSetting::SHOPEE_PORTAL_COOKIE_ENCRYPTED_KEY),
        );

        $meta = $settings->shopeePortalCookieMeta();
        $this->assertSame('ready', $meta['status']);
        $this->assertSame(self::ACCOUNT, $meta['affiliate_id']);
        $this->assertSame('aff_owner', $meta['user_name']);
        $this->assertContains('SPC_R_T_ID', $meta['cookie_names']);
        $this->assertSame('csrf-prof-2', Cache::get(ShopeePortalShortlinkClient::CSRF_CACHE_KEY));

        // Clear cookie wipes ciphertext and transient caches.
        $page->call('clearPortalCookie')
            ->assertNotified('Đã xóa Cookie Shopee Affiliate');

        $this->assertFalse(AppSetting::current(fresh: true)->hasShopeePortalCookie());
        $this->assertNull(Cache::get(ShopeePortalShortlinkClient::CSRF_CACHE_KEY));
    }

    public function test_converter_uses_portal_cookie_v3_conversion_first_and_verifies_redirect(): void
    {
        AppSetting::current(fresh: true)->saveShopeePortalCookie('SPC_EC=valid_ec; SPC_ST=valid_st', [
            'status' => 'ready',
            'affiliate_id' => self::ACCOUNT,
            'cookie_names' => ['SPC_EC', 'SPC_ST'],
        ]);
        Cache::put(ShopeePortalShortlinkClient::CSRF_CACHE_KEY, 'csrf-live-token', 600);

        $capturedSubIds = [];
        Http::fake([
            // On a cold cache, creating a link must not wait on the offer transport.
            'https://affiliate.shopee.vn/api/v3/offer/product*' => Http::response([], 503),
            'https://affiliate.shopee.vn/api/v3/link/conversion' => function ($request) use (&$capturedSubIds) {
                $capturedSubIds = $request['sub_ids'];

                return Http::response([
                    'code' => 0,
                    'msg' => 'success',
                    'data' => [
                        'link' => self::SHORT,
                        'long_link' => self::PRODUCT.'?utm_source=an_'.self::ACCOUNT.'&utm_content='.implode('-', $capturedSubIds),
                    ],
                ], 200);
            },
            self::SHORT => function () use (&$capturedSubIds) {
                return Http::response('', 302, [
                    'Location' => self::PRODUCT.'?'.http_build_query([
                        'utm_source' => 'an_'.self::ACCOUNT,
                        'utm_content' => implode('-', $capturedSubIds),
                    ]),
                ]);
            },
        ]);

        $response = $this->postJson(route('converter.convert'), ['input' => self::PRODUCT])
            ->assertOk()
            ->assertJsonPath('affiliate_link', self::SHORT)
            ->assertJsonPath('share_link', self::SHORT)
            ->assertJsonPath('is_short_affiliate_link', true);

        $link = ConvertedLink::findOrFail($response->json('converted_link_id'));
        $this->assertSame(self::SHORT, $link->affiliate_link);
        Http::assertNotSent(fn ($request) => str_starts_with($request->url(), 'https://affiliate.shopee.vn/api/v3/offer/product?'));

        Http::assertSent(fn ($request) => $request->url() === 'https://affiliate.shopee.vn/api/v3/link/conversion'
            && $request->hasHeader('Affiliate-Program-Type', '1')
            && $request->hasHeader('CSRF-token', 'csrf-live-token')
            && $request['link'] === self::PRODUCT
            && $request['sub_client_channel'] === 'website');
    }

    public function test_verification_90309999_auto_refreshes_once_and_recovers_or_allows_admin_manual_refresh(): void
    {
        AppSetting::current(fresh: true)->saveShopeePortalCookie('SPC_EC=valid_ec; SPC_ST=valid_st', [
            'status' => 'ready',
            'affiliate_id' => self::ACCOUNT,
            'cookie_names' => ['SPC_EC', 'SPC_ST'],
        ]);
        Cache::put(ShopeePortalShortlinkClient::CSRF_CACHE_KEY, 'stale-csrf', 600);

        $slots = ['u1', 'camp', 'zalo', 'c10', ''];

        // Scenario A: First attempt hits Shopee 90309999 compact verification response, auto-refresh recovers on retry!
        Http::fake([
            'https://affiliate.shopee.vn/api/v3/link/conversion' => Http::sequence()
                ->push(['0' => 2, '1' => 'trk-123', '2' => false, '3' => 90309999, 'error' => 90309999, '9' => true], 200)
                ->push(['code' => 0, 'data' => ['link' => self::SHORT, 'long_link' => self::PRODUCT]], 200),
            'https://affiliate.shopee.vn/api/v1/link/gen_by_item' => Http::response(
                ['error' => 90309999, 'action_type' => 2, 'redirect_to_error_page' => true],
                403,
            ),
            'https://affiliate.shopee.vn/api/v1/link/gen_by_custom' => Http::response(
                ['error' => 90309999, 'action_type' => 2, 'redirect_to_error_page' => true],
                403,
            ),
            'https://affiliate.shopee.vn/api/v3/gql*' => Http::response(
                ['error' => 90309999, 'action_type' => 2, 'redirect_to_error_page' => true],
                403,
            ),
            'https://affiliate.shopee.vn/api/v3/config/website' => Http::response(['code' => 0, 'data' => []], 200, ['csrf-token' => 'fresh-csrf-2']),
            'https://affiliate.shopee.vn/api/v3/user/profile' => Http::response(['code' => 0, 'data' => ['shopee_user_name' => 'aff_owner']], 200, ['csrf-token' => 'fresh-csrf-2']),
            'https://affiliate.shopee.vn/api/v3/user/status' => Http::response(['code' => 0, 'data' => ['affiliate_id' => self::ACCOUNT]], 200),
            self::SHORT => Http::response('', 302, [
                'Location' => self::PRODUCT.'?'.http_build_query([
                    'utm_source' => 'an_'.self::ACCOUNT,
                    'utm_content' => implode('-', $slots),
                ]),
            ]),
        ]);

        $client = app(ShopeePortalShortlinkClient::class);
        $recovered = $client->create(self::PRODUCT, self::ACCOUNT, $slots);
        $this->assertSame(self::SHORT, $recovered);
        $this->assertSame('ready', AppSetting::current(fresh: true)->shopeePortalCookieMeta()['status']);
    }

    public function test_persistent_verification_lockout_falls_back_cleanly_and_admin_refresh_clears_it(): void
    {
        AppSetting::current(fresh: true)->saveShopeePortalCookie('SPC_EC=valid_ec; SPC_ST=valid_st', [
            'status' => 'ready',
            'affiliate_id' => self::ACCOUNT,
            'cookie_names' => ['SPC_EC', 'SPC_ST'],
        ]);
        Cache::put(ShopeePortalShortlinkClient::CSRF_CACHE_KEY, 'stale-csrf', 600);

        Http::fake([
            'https://affiliate.shopee.vn/api/v3/link/conversion' => Http::response(
                ['error' => 90309999, 'action_type' => 2, 'tracking_id' => 'trk-verify', 'redirect_to_error_page' => true],
                403,
            ),
            'https://affiliate.shopee.vn/api/v1/link/gen_by_item' => Http::response(
                ['error' => 90309999, 'action_type' => 2, 'redirect_to_error_page' => true],
                403,
            ),
            'https://affiliate.shopee.vn/api/v1/link/gen_by_custom' => Http::response(
                ['error' => 90309999, 'action_type' => 2, 'redirect_to_error_page' => true],
                403,
            ),
            'https://affiliate.shopee.vn/api/v3/gql*' => Http::response(
                ['error' => 90309999, 'action_type' => 2, 'redirect_to_error_page' => true],
                403,
            ),
            'https://affiliate.shopee.vn/api/v3/config/website' => Http::response(['code' => 0, 'data' => []], 200, ['csrf-token' => 'fresh-csrf-3']),
            'https://affiliate.shopee.vn/api/v3/user/profile' => Http::response(['code' => 0, 'data' => ['shopee_user_name' => 'aff_owner']], 200, ['csrf-token' => 'fresh-csrf-3']),
            'https://affiliate.shopee.vn/api/v3/user/status' => Http::response(['code' => 0, 'data' => ['affiliate_id' => self::ACCOUNT]], 200),
        ]);

        // Converter should smoothly fall back to internal /go/{code} instead of failing the customer!
        $convert = $this->postJson(route('converter.convert'), ['input' => self::PRODUCT])
            ->assertOk()
            ->assertJsonPath('is_short_affiliate_link', false);
        $this->assertNotNull($convert->json('short_link'));

        $client = app(ShopeePortalShortlinkClient::class);
        $this->assertGreaterThan(0, $client->verificationCooldownRemainingSeconds());
        $this->assertSame('verification_required', AppSetting::current(fresh: true)->shopeePortalCookieMeta()['status']);

        // Admin clicks "Làm mới phiên" -> clears lockout and restores ready status immediately!
        $admin = User::factory()->create(['is_admin' => true]);
        Livewire::actingAs($admin, 'admin')
            ->test(ShopeeBrowserWorker::class)
            ->call('refreshPortalCookie', false)
            ->assertNotified('Đã làm mới phiên Cookie Shopee');

        $this->assertSame(0, $client->verificationCooldownRemainingSeconds());
        $this->assertSame('ready', AppSetting::current(fresh: true)->shopeePortalCookieMeta()['status']);
    }

    public function test_cookie_expired_code_30001_marks_session_expired_and_disables_provider(): void
    {
        AppSetting::current(fresh: true)->saveShopeePortalCookie('SPC_EC=expired_ec', [
            'status' => 'ready',
            'affiliate_id' => self::ACCOUNT,
            'cookie_names' => ['SPC_EC'],
        ]);
        Cache::put(ShopeePortalShortlinkClient::CSRF_CACHE_KEY, 'csrf-1', 600);

        Http::fake([
            'https://affiliate.shopee.vn/api/v3/link/conversion' => Http::response(
                ['code' => 30001, 'msg' => 'no login', 'data' => null],
                200,
            ),
        ]);

        $client = app(ShopeePortalShortlinkClient::class);
        $this->assertNull($client->create(self::PRODUCT, self::ACCOUNT, ['u1', '', '', '', '']));
        $this->assertSame('cookie_expired', AppSetting::current(fresh: true)->shopeePortalCookieMeta()['status']);
        $this->assertFalse($client->enabled(AppSetting::current(fresh: true)));
    }

    public function test_shopee_compatible_shortlink_api_requires_bearer_token_and_supports_native_and_rest_shapes(): void
    {
        // 1. Fail-closed when no API token is configured.
        $this->postJson('/api/v1/shopee/short-links', ['url' => self::PRODUCT])
            ->assertUnauthorized();

        // Admin rotates token via Livewire UI.
        $admin = User::factory()->create(['is_admin' => true]);
        $page = Livewire::actingAs($admin, 'admin')
            ->test(ShopeeBrowserWorker::class)
            ->call('rotatePortalApiToken')
            ->assertNotified('Đã tạo Bearer Token mới cho API Short Link');

        $token = (string) $page->get('generatedPortalApiToken');
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $token);

        // Wrong token rejected.
        $this->withToken(str_repeat('0', 64))
            ->postJson('/api/v1/shopee/short-links', ['url' => self::PRODUCT])
            ->assertUnauthorized();

        AppSetting::current(fresh: true)->saveShopeePortalCookie('SPC_EC=valid_ec', [
            'status' => 'ready',
            'affiliate_id' => self::ACCOUNT,
            'cookie_names' => ['SPC_EC'],
        ]);
        Cache::put(ShopeePortalShortlinkClient::CSRF_CACHE_KEY, 'csrf-api', 600);

        $slots = ['u9', 'camp', 'telegram', 'c7', 'tag5'];

        Http::fake([
            'https://affiliate.shopee.vn/api/v3/link/conversion' => Http::response([
                'code' => 0,
                'msg' => 'success',
                'data' => [
                    'link' => self::SHORT,
                    'long_link' => self::PRODUCT.'?utm_source=an_'.self::ACCOUNT.'&utm_content='.implode('-', $slots),
                ],
            ], 200),
            self::SHORT => Http::response('', 302, [
                'Location' => self::PRODUCT.'?'.http_build_query([
                    'utm_source' => 'an_'.self::ACCOUNT,
                    'utm_content' => implode('-', $slots),
                ]),
            ]),
            'https://affiliate.shopee.vn/api/v3/config/website' => Http::response(['code' => 0, 'data' => []], 200, ['csrf-token' => 'csrf-api-2']),
            'https://affiliate.shopee.vn/api/v3/user/profile' => Http::response(['code' => 0, 'data' => ['shopee_user_name' => 'aff_owner']], 200, ['csrf-token' => 'csrf-api-2']),
            'https://affiliate.shopee.vn/api/v3/user/status' => Http::response(['code' => 0, 'data' => ['affiliate_id' => self::ACCOUNT]], 200),
        ]);

        // 2. Shopee native GraphQL `linkParams` contract.
        $this->withToken($token)
            ->postJson('/api/v1/shopee/short-links', [
                'linkParams' => [[
                    'originalLink' => self::PRODUCT,
                    'advancedLinkParams' => [
                        'subId1' => 'u9',
                        'subId2' => 'camp',
                        'subId3' => 'telegram',
                        'subId4' => 'c7',
                        'subId5' => 'tag5',
                    ],
                ]],
                'sourceCaller' => 'CUSTOM_LINK_CALLER',
            ])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('affiliate_id', self::ACCOUNT)
            ->assertJsonPath('data.batchCustomLink.0.shortLink', self::SHORT)
            ->assertJsonPath('data.batchCustomLink.0.failCode', 0);

        // 3. Simple REST contract.
        $this->withToken($token)
            ->postJson('/api/v1/shopee/short-links', [
                'urls' => [self::PRODUCT],
                'sub_ids' => $slots,
            ])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('data.batchCustomLink.0.shortLink', self::SHORT);

        // 4. API Refresh endpoint.
        $this->withToken($token)
            ->postJson('/api/v1/shopee/short-links/refresh')
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('status', 'ready')
            ->assertJsonPath('affiliate_id', self::ACCOUNT);

        // 5. Revoking token immediately blocks further calls.
        $page->call('revokePortalApiToken');
        $this->withToken($token)
            ->postJson('/api/v1/shopee/short-links', ['url' => self::PRODUCT])
            ->assertUnauthorized();
    }

    public function test_account_mismatch_cookie_is_rejected_on_verify(): void
    {
        Http::fake([
            'https://affiliate.shopee.vn/api/v3/config/website' => Http::response(['code' => 0, 'data' => []], 200, ['csrf-token' => 'c1']),
            'https://affiliate.shopee.vn/api/v3/user/profile' => Http::response(['code' => 0, 'data' => ['shopee_user_name' => 'other_acc']], 200),
            'https://affiliate.shopee.vn/api/v3/user/status' => Http::response(['code' => 0, 'data' => ['affiliate_id' => '99999999999']], 200),
        ]);

        $client = app(ShopeePortalShortlinkClient::class);
        $result = $client->saveAndVerifyCookie('SPC_EC=other_ec');

        $this->assertFalse($result['ok']);
        $this->assertSame('account_mismatch', $result['status']);
        $this->assertFalse($client->enabled(AppSetting::current(fresh: true)));
    }

    public function test_admin_can_login_via_shopee_qr_and_auto_capture_encrypted_cookie(): void
    {
        config(['shopee.browser_shortlink.diagnostic_product_url' => self::PRODUCT]);

        $capturedSubIds = [];
        Http::fake([
            'https://shopee.vn/api/v2/authentication/gen_qrcode' => Http::response(
                [
                    'error' => 0,
                    'data' => [
                        'qrcode_id' => 'QR_ID_LIVE_123',
                        'qrcode_base64' => base64_encode('fake-png-bytes'),
                    ],
                ],
                200,
                ['Set-Cookie' => ['SPC_F=init_f; Path=/; Secure', 'SPC_SI=init_si; Path=/; HttpOnly']],
            ),
            'https://shopee.vn/api/v2/authentication/qrcode_status*' => Http::sequence()
                ->push(['error' => 0, 'data' => ['status' => 'NEW', 'qrcode_token' => '']], 200)
                ->push(['error' => 0, 'data' => ['status' => 'SCANNED', 'qrcode_token' => '']], 200)
                ->push(['error' => 0, 'data' => ['status' => 'CONFIRMED', 'qrcode_token' => 'QR_TOK_OK']], 200),
            'https://shopee.vn/api/v2/authentication/qrcode_login' => Http::response(
                ['error' => 0, 'data' => ['userid' => 555]],
                200,
                ['Set-Cookie' => ['SPC_EC=qr_ec_secret; Path=/; HttpOnly', 'SPC_ST=qr_st_secret; Path=/; HttpOnly', 'SPC_U=555; Path=/']],
            ),
            'https://affiliate.shopee.vn/api/v3/config/website' => Http::response(['code' => 0, 'data' => []], 200, ['csrf-token' => 'csrf-qr-1']),
            'https://affiliate.shopee.vn/api/v3/user/profile' => Http::response(['code' => 0, 'data' => ['shopee_user_name' => 'qr_owner']], 200, ['csrf-token' => 'csrf-qr-2']),
            'https://affiliate.shopee.vn/api/v3/user/status' => Http::response(['code' => 0, 'data' => ['affiliate_id' => self::ACCOUNT]], 200),
            'https://affiliate.shopee.vn/api/v3/link/conversion' => function ($request) use (&$capturedSubIds) {
                $capturedSubIds = $request['sub_ids'];

                return Http::response([
                    'code' => 0,
                    'data' => [
                        'link' => self::SHORT,
                        'long_link' => self::PRODUCT,
                    ],
                ], 200);
            },
            self::SHORT => function () use (&$capturedSubIds) {
                return Http::response('', 302, [
                    'Location' => self::PRODUCT.'?'.http_build_query([
                        'utm_source' => 'an_'.self::ACCOUNT,
                        'utm_content' => implode('-', $capturedSubIds),
                    ]),
                ]);
            },
        ]);

        $admin = User::factory()->create(['is_admin' => true]);
        $page = Livewire::actingAs($admin, 'admin')
            ->test(ShopeeBrowserWorker::class)
            ->call('startPortalQrLogin')
            ->assertSet('portalQrStatus', 'NEW')
            ->assertSee('Đăng nhập Shopee tự động lấy Cookie');

        $this->assertNotNull($page->get('portalQrSessionId'));
        $this->assertStringStartsWith('data:image/png;base64,', (string) $page->get('portalQrImageDataUri'));

        // Poll 1: NEW
        $page->call('pollPortalQrLogin')->assertSet('portalQrStatus', 'NEW');

        // Poll 2: SCANNED
        $page->call('pollPortalQrLogin')->assertSet('portalQrStatus', 'SCANNED');

        // Poll 3: CONFIRMED -> exchanges token -> captures cookies -> verifies affiliate_id & diagnostic shortlink!
        $page->call('pollPortalQrLogin')
            ->assertSet('portalQrStatus', 'idle')
            ->assertSet('portalQrSessionId', null)
            ->assertSet('portalQrImageDataUri', null)
            ->assertSet('portalDiagnosticLink', self::SHORT)
            ->assertNotified('Đăng nhập Shopee & lấy Cookie thành công');

        $settings = AppSetting::current(fresh: true);
        $this->assertTrue($settings->hasShopeePortalCookie());
        $cookie = $settings->decryptedShopeePortalCookie();
        $this->assertStringContainsString('SPC_EC=qr_ec_secret', $cookie);
        $this->assertStringContainsString('SPC_ST=qr_st_secret', $cookie);
        $this->assertStringContainsString('SPC_F=init_f', $cookie);
        $this->assertSame('ready', $settings->shopeePortalCookieMeta()['status']);
        $this->assertSame(self::ACCOUNT, $settings->shopeePortalCookieMeta()['affiliate_id']);
        $this->assertSame('qr_owner', $settings->shopeePortalCookieMeta()['user_name']);

        Http::assertSent(fn ($r) => $r->url() === 'https://shopee.vn/api/v2/authentication/qrcode_login'
            && $r['qrcode_token'] === 'QR_TOK_OK'
            && $r['stay_logged_in'] === true
            && $r->hasHeader('X-CSRFToken'));
    }

    public function test_qr_login_expired_and_cross_admin_isolation_fail_closed(): void
    {
        Http::fake([
            'https://shopee.vn/api/v2/authentication/gen_qrcode' => Http::response(
                ['error' => 0, 'data' => ['qrcode_id' => 'QR_EXP_1', 'qrcode_base64' => base64_encode('png')]],
                200,
            ),
            'https://shopee.vn/api/v2/authentication/qrcode_status*' => Http::response(
                ['error' => 0, 'data' => ['status' => 'EXPIRED', 'qrcode_token' => '']],
                200,
            ),
        ]);

        $adminA = User::factory()->create(['is_admin' => true]);
        $adminB = User::factory()->create(['is_admin' => true]);
        $client = app(ShopeePortalShortlinkClient::class);

        $started = $client->startQrLogin($adminA->id);
        $this->assertTrue($started['ok']);
        $sessionId = (string) $started['qr_session_id'];

        // Admin B cannot poll Admin A's QR session.
        $wrongAdmin = $client->pollQrLogin($sessionId, $adminB->id);
        $this->assertFalse($wrongAdmin['ok']);
        $this->assertTrue($wrongAdmin['terminal']);
        $this->assertSame('EXPIRED', $wrongAdmin['status']);

        // Admin A polls EXPIRED -> session cleared and no cookie stored.
        $expired = $client->pollQrLogin($sessionId, $adminA->id);
        $this->assertFalse($expired['ok']);
        $this->assertTrue($expired['terminal']);
        $this->assertSame('EXPIRED', $expired['status']);
        $this->assertFalse(AppSetting::current(fresh: true)->hasShopeePortalCookie());
    }

    public function test_v3_conversion_retries_an_redir_long_link_and_falls_back_to_non_sap_gen_by_item(): void
    {
        AppSetting::current(fresh: true)->saveShopeePortalCookie('SPC_EC=valid_ec; SPC_ST=valid_st', [
            'status' => 'ready',
            'affiliate_id' => self::ACCOUNT,
            'cookie_names' => ['SPC_EC', 'SPC_ST'],
        ]);
        Cache::put(ShopeePortalShortlinkClient::CSRF_CACHE_KEY, 'csrf-nonsap', 600);

        $slots = ['u7', 'camp', 'zalo', 'l1', ''];
        $expectedAnRedir = 'https://s.shopee.vn/an_redir?'.http_build_query([
            'origin_link' => self::PRODUCT,
            'affiliate_id' => self::ACCOUNT,
        ], '', '&', PHP_QUERY_RFC3986);

        // Case 1: /api/v3/link/conversion rejects raw product URL, succeeds on an_redir long_link.
        Http::fake([
            'https://affiliate.shopee.vn/api/v3/link/conversion' => Http::sequence()
                ->push(['code' => 10001, 'msg' => 'invalid link'], 200)
                ->push(['code' => 0, 'data' => ['link' => self::SHORT, 'long_link' => $expectedAnRedir]], 200),
            self::SHORT => Http::response('', 302, [
                'Location' => self::PRODUCT.'?'.http_build_query([
                    'utm_source' => 'an_'.self::ACCOUNT,
                    'utm_content' => implode('-', $slots),
                ]),
            ]),
        ]);

        $client = app(ShopeePortalShortlinkClient::class);
        $fromAnRedir = $client->createShortLinks([self::PRODUCT], self::ACCOUNT, $slots);
        $this->assertTrue($fromAnRedir['ok']);
        $this->assertSame(ShopeePortalShortlinkClient::CONVERSION_PATH, $fromAnRedir['endpoint_used']);
        $this->assertSame(self::SHORT, $fromAnRedir['items'][0]['shortLink']);
        Http::assertSent(fn ($r) => $r->url() === 'https://affiliate.shopee.vn/api/v3/link/conversion'
            && $r['link'] === $expectedAnRedir);

        // Case 2: /api/v3/link/conversion fails for both shapes -> non-SAP /api/v1/link/gen_by_item succeeds without touching GQL.
        Http::fake([
            'https://affiliate.shopee.vn/api/v3/link/conversion' => Http::response(['code' => 10001, 'msg' => 'unsupported'], 200),
            'https://affiliate.shopee.vn/api/v1/link/gen_by_item' => Http::response([
                'code' => 0,
                'data' => ['short_link' => self::SHORT, 'long_link' => $expectedAnRedir],
            ], 200),
            self::SHORT => Http::response('', 302, [
                'Location' => self::PRODUCT.'?'.http_build_query([
                    'utm_source' => 'an_'.self::ACCOUNT,
                    'utm_content' => implode('-', $slots),
                ]),
            ]),
        ]);

        $fromItem = $client->createShortLinks([self::PRODUCT], self::ACCOUNT, $slots);
        $this->assertTrue($fromItem['ok']);
        $this->assertSame(ShopeePortalShortlinkClient::LEGACY_ITEM_PATH, $fromItem['endpoint_used']);
        $this->assertSame(self::SHORT, $fromItem['items'][0]['shortLink']);

        Http::assertSent(fn ($r) => $r->url() === 'https://affiliate.shopee.vn/api/v1/link/gen_by_item'
            && $r['shop_id'] === 1608621545
            && $r['item_id'] === 43363310862
            && $r['link_source'] === 4
            && ($r['advanced']['sub_id1'] ?? null) === 'u7'
            && ($r['advanced']['sub_id3'] ?? null) === 'zalo');
        Http::assertNotSent(fn ($r) => str_contains($r->url(), '/api/v3/gql'));
    }

    public function test_portal_client_uses_lg_chromium_bridge_to_recover_from_90309999_on_session_and_shortlink(): void
    {
        $lgToken = str_repeat('a', 64);
        $tokenPath = tempnam(sys_get_temp_dir(), 'lg-portal-tok-');
        $this->assertIsString($tokenPath);
        file_put_contents($tokenPath, $lgToken);
        config(['shopee.browser_shortlink.lg_token_path' => $tokenPath]);

        try {
            $slots = ['u3', 'camp', 'facebook', 'c9', ''];

            AppSetting::current(fresh: true)->saveShopeePortalCookie('SPC_EC=valid_ec; SPC_ST=valid_st', [
                'status' => 'unverified',
                'cookie_names' => ['SPC_EC', 'SPC_ST'],
            ]);

            Http::fake([
                'https://affiliate.shopee.vn/api/v3/config/website' => Http::response(['code' => 0, 'data' => []], 200),
                'https://affiliate.shopee.vn/api/v3/user/profile' => Http::response(
                    ['error' => 90309999, 'action_type' => 2, 'tracking_id' => 'trk-profile', 'redirect_to_error_page' => true],
                    403,
                ),
                'http://127.0.0.1:8767/v1/portal-session' => Http::response([
                    'ok' => true,
                    'status' => 'ready',
                    'affiliate_id' => self::ACCOUNT,
                    'user_name' => 'lg_owner',
                    'csrf_token' => 'csrf-from-lg',
                    'cookie_header' => 'SPC_EC=valid_ec; SPC_ST=valid_st; SPC_F=lg_rotated',
                ], 200),
                'https://affiliate.shopee.vn/api/v3/link/conversion' => Http::response(['code' => 10001, 'msg' => 'not_supported'], 200),
                'https://affiliate.shopee.vn/api/v1/link/gen_by_item' => Http::response(['code' => 10001, 'msg' => 'not_supported'], 200),
                'https://affiliate.shopee.vn/api/v1/link/gen_by_custom' => Http::response(['code' => 10001, 'msg' => 'not_supported'], 200),
                'http://127.0.0.1:8767/v1/portal-short-links' => Http::sequence()
                    ->push(['ok' => false, 'status' => 'busy'], 503)
                    ->push([
                        'ok' => true,
                        'status' => 'ready',
                        'affiliate_id' => self::ACCOUNT,
                        'endpoint_used' => 'lg_chromium:/api/v3/gql?q=batchCustomLink',
                        'csrf_token' => 'csrf-from-lg-2',
                        'cookie_header' => 'SPC_EC=valid_ec; SPC_ST=valid_st; SPC_F=lg_rotated_2',
                        'items' => [[
                            'originalLink' => self::PRODUCT,
                            'shortLink' => self::SHORT,
                            'longLink' => self::PRODUCT,
                            'failCode' => 0,
                            'error' => null,
                        ]],
                    ], 200),
                self::SHORT => Http::response('', 302, [
                    'Location' => self::PRODUCT.'?'.http_build_query([
                        'utm_source' => 'an_'.self::ACCOUNT,
                        'utm_content' => implode('-', $slots),
                    ]),
                ]),
            ]);

            $client = app(ShopeePortalShortlinkClient::class);

            // 1. Session verification recovers seamlessly via LG Chromium when direct PHP hits 90309999.
            $refreshed = $client->refreshSession(runDiagnostic: false, syncLg: true);
            $this->assertTrue($refreshed['ok']);
            $this->assertSame('ready', $refreshed['status']);
            $this->assertSame(self::ACCOUNT, $refreshed['affiliate_id']);
            $this->assertSame('lg_owner', $refreshed['user_name']);
            $this->assertSame('csrf-from-lg', Cache::get(ShopeePortalShortlinkClient::CSRF_CACHE_KEY));
            $this->assertStringContainsString('SPC_F=lg_rotated', AppSetting::current(fresh: true)->decryptedShopeePortalCookie());

            // 2. Shortlink creation delegates batchCustomLink to LG Chromium (retrying 503 busy) and never triggers direct PHP 90309999.
            $batch = $client->createShortLinks([self::PRODUCT], self::ACCOUNT, $slots);
            $this->assertTrue($batch['ok']);
            $this->assertSame('lg_chromium:/api/v3/gql?q=batchCustomLink', $batch['endpoint_used']);
            $this->assertSame(self::SHORT, $batch['items'][0]['shortLink']);
            $this->assertSame('csrf-from-lg-2', Cache::get(ShopeePortalShortlinkClient::CSRF_CACHE_KEY));

            Http::assertSent(fn ($r) => $r->url() === 'http://127.0.0.1:8767/v1/portal-short-links'
                && $r->hasHeader('Authorization', 'Bearer '.$lgToken)
                && $r['affiliate_id'] === self::ACCOUNT
                && $r['product_urls'] === [self::PRODUCT]);
            Http::assertNotSent(fn ($r) => str_contains($r->url(), 'affiliate.shopee.vn/api/v3/gql'));
        } finally {
            @unlink($tokenPath);
        }
    }

    public function test_qr_login_syncs_cookies_to_lg_chromium_and_completes_diagnostic_without_90309999(): void
    {
        $lgToken = str_repeat('b', 64);
        $tokenPath = tempnam(sys_get_temp_dir(), 'lg-qr-tok-');
        $this->assertIsString($tokenPath);
        file_put_contents($tokenPath, $lgToken);
        config([
            'shopee.browser_shortlink.lg_token_path' => $tokenPath,
            'shopee.browser_shortlink.diagnostic_product_url' => self::PRODUCT,
        ]);

        try {
            $capturedSubIds = [];
            Http::fake([
                'https://shopee.vn/api/v2/authentication/gen_qrcode' => Http::response(
                    ['error' => 0, 'data' => ['qrcode_id' => 'QR_LG_1', 'qrcode_base64' => base64_encode('png')]],
                    200,
                    ['Set-Cookie' => ['SPC_F=qr_f; Path=/; Secure']],
                ),
                'https://shopee.vn/api/v2/authentication/qrcode_status*' => Http::response(
                    ['error' => 0, 'data' => ['status' => 'CONFIRMED', 'qrcode_token' => 'QR_TOK_LG']],
                    200,
                ),
                'https://shopee.vn/api/v2/authentication/qrcode_login' => Http::response(
                    ['error' => 0, 'data' => ['userid' => 777]],
                    200,
                    ['Set-Cookie' => ['SPC_EC=qr_ec_lg; Path=/; HttpOnly', 'SPC_ST=qr_st_lg; Path=/; HttpOnly']],
                ),
                'https://affiliate.shopee.vn/api/v3/config/website' => Http::response(['code' => 0, 'data' => []], 200, ['csrf-token' => 'csrf-qr']),
                'https://affiliate.shopee.vn/api/v3/user/profile' => Http::response(['code' => 0, 'data' => ['shopee_user_name' => 'qr_lg_owner']], 200),
                'https://affiliate.shopee.vn/api/v3/user/status' => Http::response(['code' => 0, 'data' => ['affiliate_id' => self::ACCOUNT]], 200),
                'http://127.0.0.1:8767/v1/portal-session' => Http::response([
                    'ok' => true,
                    'status' => 'ready',
                    'affiliate_id' => self::ACCOUNT,
                    'user_name' => 'qr_lg_owner',
                    'csrf_token' => 'csrf-lg-synced',
                    'cookie_header' => 'SPC_EC=qr_ec_lg; SPC_ST=qr_st_lg; SPC_F=qr_f',
                ], 200),
                'https://affiliate.shopee.vn/api/v3/link/conversion' => Http::response(['code' => 10001, 'msg' => 'not_supported'], 200),
                'https://affiliate.shopee.vn/api/v1/link/gen_by_item' => Http::response(['code' => 10001, 'msg' => 'not_supported'], 200),
                'https://affiliate.shopee.vn/api/v1/link/gen_by_custom' => Http::response(['code' => 10001, 'msg' => 'not_supported'], 200),
                'http://127.0.0.1:8767/v1/portal-short-links' => function ($request) use (&$capturedSubIds) {
                    $capturedSubIds = $request['sub_ids'];

                    return Http::response([
                        'ok' => true,
                        'status' => 'ready',
                        'affiliate_id' => self::ACCOUNT,
                        'endpoint_used' => 'lg_chromium:/api/v3/gql?q=batchCustomLink',
                        'items' => [[
                            'originalLink' => self::PRODUCT,
                            'shortLink' => self::SHORT,
                            'longLink' => self::PRODUCT,
                            'failCode' => 0,
                            'error' => null,
                        ]],
                    ], 200);
                },
                self::SHORT => function () use (&$capturedSubIds) {
                    return Http::response('', 302, [
                        'Location' => self::PRODUCT.'?'.http_build_query([
                            'utm_source' => 'an_'.self::ACCOUNT,
                            'utm_content' => implode('-', $capturedSubIds),
                        ]),
                    ]);
                },
            ]);

            $admin = User::factory()->create(['is_admin' => true]);
            $client = app(ShopeePortalShortlinkClient::class);
            $started = $client->startQrLogin($admin->id);
            $this->assertTrue($started['ok']);

            $polled = $client->pollQrLogin((string) $started['qr_session_id'], $admin->id, runDiagnostic: true);
            $this->assertTrue($polled['ok']);
            $this->assertTrue($polled['completed']);
            $this->assertSame(self::ACCOUNT, $polled['affiliate_id']);
            $this->assertSame(self::SHORT, $polled['diagnostic_link']);

            Http::assertSent(fn ($r) => $r->url() === 'http://127.0.0.1:8767/v1/portal-session'
                && str_contains((string) $r['cookie_header'], 'SPC_EC=qr_ec_lg'));
            Http::assertSent(fn ($r) => $r->url() === 'http://127.0.0.1:8767/v1/portal-short-links');
        } finally {
            @unlink($tokenPath);
        }
    }

    public function test_preferred_strategy_cache_skips_failed_probes_and_invalidates_on_error(): void
    {
        AppSetting::current(fresh: true)->saveShopeePortalCookie('SPC_EC=valid_ec; SPC_ST=valid_st', [
            'status' => 'ready',
            'affiliate_id' => self::ACCOUNT,
            'cookie_names' => ['SPC_EC', 'SPC_ST'],
        ]);
        Cache::put(ShopeePortalShortlinkClient::CSRF_CACHE_KEY, 'csrf-speed', 600);

        $slots = ['u2', 'camp', 'zalo', 's1', ''];
        $redirectResponse = Http::response('', 302, [
            'Location' => self::PRODUCT.'?'.http_build_query([
                'utm_source' => 'an_'.self::ACCOUNT,
                'utm_content' => implode('-', $slots),
            ]),
        ]);

        // Cold call -> discovers v1/link/gen_by_item and caches it;
        // Warm call -> jumps straight to v1/link/gen_by_item without hitting config/website or v3/link/conversion;
        // Failure on cached strategy -> invalidates cache and falls back to v1/link/gen_by_custom.
        $conversionCalls = 0;
        $configCalls = 0;
        $itemShouldFail = false;

        Http::fake([
            'https://affiliate.shopee.vn/api/v3/config/website' => function () use (&$configCalls) {
                $configCalls++;

                return Http::response(['code' => 0, 'data' => []], 200, ['csrf-token' => 'csrf-speed-fresh']);
            },
            'https://affiliate.shopee.vn/api/v3/link/conversion' => function () use (&$conversionCalls) {
                $conversionCalls++;

                return Http::response(['code' => 10001, 'msg' => 'unsupported'], 200);
            },
            'https://affiliate.shopee.vn/api/v1/link/gen_by_item' => function () use (&$itemShouldFail) {
                if ($itemShouldFail) {
                    return Http::response(['code' => 10001, 'msg' => 'down'], 200);
                }

                return Http::response([
                    'code' => 0,
                    'data' => ['short_link' => self::SHORT, 'long_link' => self::PRODUCT],
                ], 200);
            },
            'https://affiliate.shopee.vn/api/v1/link/gen_by_custom' => Http::response([
                'code' => 0,
                'data' => ['short_link' => self::SHORT, 'long_link' => self::PRODUCT],
            ], 200),
            self::SHORT => $redirectResponse,
        ]);

        $client = app(ShopeePortalShortlinkClient::class);
        $first = $client->createShortLinks([self::PRODUCT], self::ACCOUNT, $slots);
        $this->assertTrue($first['ok']);
        $this->assertSame('v1_gen_by_item', Cache::get(ShopeePortalShortlinkClient::PREFERRED_STRATEGY_CACHE_KEY));
        $conversionCallsAfterCold = $conversionCalls;
        $this->assertSame(2, $conversionCallsAfterCold);

        // Warm call: clears CSRF cache too, proving v1_gen_by_item runs in 1 hop without touching config/website or v3/link/conversion!
        Cache::forget(ShopeePortalShortlinkClient::CSRF_CACHE_KEY);
        $second = $client->createShortLinks([self::PRODUCT], self::ACCOUNT, $slots);
        $this->assertTrue($second['ok']);
        $this->assertSame(0, $configCalls);
        $this->assertSame($conversionCallsAfterCold, $conversionCalls);

        // Failure on cached strategy clears cache and falls back cleanly to v1/link/gen_by_custom.
        $itemShouldFail = true;
        Cache::put(ShopeePortalShortlinkClient::CSRF_CACHE_KEY, 'csrf-speed-2', 600);
        $third = $client->createShortLinks([self::PRODUCT], self::ACCOUNT, $slots);
        $this->assertTrue($third['ok']);
        $this->assertSame('v1_gen_by_custom', Cache::get(ShopeePortalShortlinkClient::PREFERRED_STRATEGY_CACHE_KEY));
    }

    public function test_converted_links_history_persists_and_displays_shortlink_provider_column(): void
    {
        $lgToken = str_repeat('c', 64);
        $tokenPath = tempnam(sys_get_temp_dir(), 'lg-prov-tok-');
        $this->assertIsString($tokenPath);
        file_put_contents($tokenPath, $lgToken);
        config(['shopee.browser_shortlink.lg_token_path' => $tokenPath]);

        try {
            AppSetting::current(fresh: true)->saveShopeePortalCookie('SPC_EC=valid_ec; SPC_ST=valid_st', [
                'status' => 'ready',
                'affiliate_id' => self::ACCOUNT,
                'cookie_names' => ['SPC_EC', 'SPC_ST'],
            ]);
            Cache::put(ShopeePortalShortlinkClient::PREFERRED_STRATEGY_CACHE_KEY, 'lg_chromium', 600);

            $capturedSubIds = [];
            Http::fake([
                'http://127.0.0.1:8767/v1/portal-short-links' => function ($request) use (&$capturedSubIds) {
                    $capturedSubIds = $request['sub_ids'];

                    return Http::response([
                        'ok' => true,
                        'status' => 'ready',
                        'affiliate_id' => self::ACCOUNT,
                        'endpoint_used' => 'lg_chromium:/api/v3/gql?q=batchCustomLink',
                        'items' => [[
                            'originalLink' => self::PRODUCT,
                            'shortLink' => self::SHORT,
                            'longLink' => self::PRODUCT,
                            'failCode' => 0,
                            'error' => null,
                        ]],
                    ], 200);
                },
                self::SHORT => function () use (&$capturedSubIds) {
                    return Http::response('', 302, [
                        'Location' => self::PRODUCT.'?'.http_build_query([
                            'utm_source' => 'an_'.self::ACCOUNT,
                            'utm_content' => implode('-', $capturedSubIds),
                        ]),
                    ]);
                },
            ]);

            $lgResp = $this->postJson(route('converter.convert'), ['input' => self::PRODUCT])->assertOk();
            $lgRecord = ConvertedLink::findOrFail($lgResp->json('converted_link_id'));
            $this->assertSame(ConvertedLink::SHORTLINK_PROVIDER_PORTAL_COOKIE_LG, $lgRecord->shortlink_provider);

            // Switch to internal_go only -> records internal_go.
            AppSetting::current(fresh: true)->saveShortlinkFallbackChain([
                ['key' => AppSetting::SHORTLINK_PROVIDER_INTERNAL_GO, 'enabled' => true],
                ['key' => AppSetting::SHORTLINK_PROVIDER_PORTAL_COOKIE, 'enabled' => false],
                ['key' => AppSetting::SHORTLINK_PROVIDER_BROWSER_WORKER, 'enabled' => false],
                ['key' => AppSetting::SHORTLINK_PROVIDER_ADDLIVETAG, 'enabled' => false],
                ['key' => AppSetting::SHORTLINK_PROVIDER_DIRECT_AN_REDIR, 'enabled' => false],
            ]);
            $goResp = $this->postJson(route('converter.convert'), ['input' => self::PRODUCT])->assertOk();
            $goRecord = ConvertedLink::findOrFail($goResp->json('converted_link_id'));
            $this->assertSame(AppSetting::SHORTLINK_PROVIDER_INTERNAL_GO, $goRecord->shortlink_provider);

            // Admin table displays Phương thức badges cleanly.
            $admin = User::factory()->create(['is_admin' => true]);
            $this->actingAsVerifiedAdmin($admin)
                ->get('/admin/converted-links')
                ->assertOk()
                ->assertSee('Phương thức')
                ->assertSee('Portal Cookie (LG Chromium)')
                ->assertSee('Nội bộ /go');
        } finally {
            @unlink($tokenPath);
        }
    }

    public function test_cold_cache_seeds_from_persisted_endpoint_and_recovers_csrf_invalid_in_one_hop(): void
    {
        $slots = ['u5', 'camp', 'zalo', 'f1', ''];
        $redirectResponse = Http::response('', 302, [
            'Location' => self::PRODUCT.'?'.http_build_query([
                'utm_source' => 'an_'.self::ACCOUNT,
                'utm_content' => implode('-', $slots),
            ]),
        ]);

        // 1. Persisted endpoint_used = /api/v1/link/gen_by_item seeds cold strategy cache -> 1 hop, zero v3/config calls.
        AppSetting::current(fresh: true)->saveShopeePortalCookie('SPC_EC=valid_ec', [
            'status' => 'ready',
            'affiliate_id' => self::ACCOUNT,
            'endpoint_used' => ShopeePortalShortlinkClient::LEGACY_ITEM_PATH,
            'cookie_names' => ['SPC_EC'],
        ]);
        Cache::forget(ShopeePortalShortlinkClient::PREFERRED_STRATEGY_CACHE_KEY);
        Cache::forget(ShopeePortalShortlinkClient::CSRF_CACHE_KEY);

        $v3Calls = 0;
        $profileCalls = 0;
        Http::fake([
            'https://affiliate.shopee.vn/api/v3/link/conversion' => function () use (&$v3Calls) {
                $v3Calls++;

                return Http::response(['code' => 10001, 'msg' => 'unused'], 200);
            },
            'https://affiliate.shopee.vn/api/v1/link/gen_by_item' => Http::response([
                'code' => 0,
                'data' => ['short_link' => self::SHORT, 'long_link' => self::PRODUCT],
            ], 200),
            'https://affiliate.shopee.vn/api/v3/user/profile' => function () use (&$profileCalls) {
                $profileCalls++;

                return Http::response(['code' => 0, 'data' => []], 200);
            },
            self::SHORT => $redirectResponse,
        ]);

        $client = app(ShopeePortalShortlinkClient::class);
        $seeded = $client->createShortLinks([self::PRODUCT], self::ACCOUNT, $slots);
        $this->assertTrue($seeded['ok']);
        $this->assertSame(0, $v3Calls);
        $this->assertSame(0, $profileCalls);
        $this->assertTrue(Cache::has(ShopeePortalShortlinkClient::META_TOUCH_CACHE_KEY));
    }

    public function test_csrf_invalid_recovers_via_single_config_hop_without_full_session_refresh(): void
    {
        $slots = ['u6', 'camp', 'zalo', 'f2', ''];
        AppSetting::current(fresh: true)->saveShopeePortalCookie('SPC_EC=valid_ec', [
            'status' => 'ready',
            'affiliate_id' => self::ACCOUNT,
            'endpoint_used' => ShopeePortalShortlinkClient::CONVERSION_PATH,
            'cookie_names' => ['SPC_EC'],
        ]);
        Cache::put(ShopeePortalShortlinkClient::CSRF_CACHE_KEY, 'expired-csrf', 600);
        Cache::put(ShopeePortalShortlinkClient::PREFERRED_STRATEGY_CACHE_KEY, 'v3_conversion_raw', 600);

        $profileCalls = 0;
        $configCalls = 0;
        $conversionAttempt = 0;

        Http::fake([
            'https://affiliate.shopee.vn/api/v3/config/website' => function () use (&$configCalls) {
                $configCalls++;

                return Http::response(['code' => 0, 'data' => []], 200, ['csrf-token' => 'fresh-csrf-1hop']);
            },
            'https://affiliate.shopee.vn/api/v3/user/profile' => function () use (&$profileCalls) {
                $profileCalls++;

                return Http::response(['code' => 0, 'data' => []], 200);
            },
            'https://affiliate.shopee.vn/api/v3/link/conversion' => function ($request) use (&$conversionAttempt) {
                $conversionAttempt++;
                if (! $request->hasHeader('CSRF-token', 'fresh-csrf-1hop')) {
                    return Http::response(['code' => 10002, 'msg' => 'invalid csrf token'], 200);
                }

                return Http::response([
                    'code' => 0,
                    'data' => ['link' => self::SHORT, 'long_link' => self::PRODUCT],
                ], 200);
            },
            'https://affiliate.shopee.vn/api/v1/link/gen_by_item' => Http::response(['code' => 10002, 'msg' => 'invalid csrf token'], 200),
            'https://affiliate.shopee.vn/api/v1/link/gen_by_custom' => Http::response(['code' => 10002, 'msg' => 'invalid csrf token'], 200),
            'https://affiliate.shopee.vn/api/v3/gql*' => Http::response(['code' => 10002, 'msg' => 'invalid csrf token'], 200),
            self::SHORT => Http::response('', 302, [
                'Location' => self::PRODUCT.'?'.http_build_query([
                    'utm_source' => 'an_'.self::ACCOUNT,
                    'utm_content' => implode('-', $slots),
                ]),
            ]),
        ]);

        $client = app(ShopeePortalShortlinkClient::class);
        $result = $client->createShortLinks([self::PRODUCT], self::ACCOUNT, $slots);
        $this->assertTrue($result['ok']);
        $this->assertSame(1, $configCalls);
        $this->assertSame(0, $profileCalls);
        $this->assertSame('fresh-csrf-1hop', Cache::get(ShopeePortalShortlinkClient::CSRF_CACHE_KEY));
    }

    public function test_outbound_http_clients_pass_guzzle_curl_factory_validation(): void
    {
        $slots = ['sub1', 'sub2', '', '', ''];
        AppSetting::current(fresh: true)->saveShopeePortalCookie('SPC_EC=enc1; SPC_ST=st1; csrftoken=csrf1', [
            'status' => 'ready',
            'affiliate_id' => self::ACCOUNT,
            'endpoint_used' => ShopeePortalShortlinkClient::LEGACY_ITEM_PATH,
            'cookie_names' => ['SPC_EC', 'SPC_ST', 'csrftoken'],
        ]);

        $factory = new CurlFactory(2);
        $validatedHosts = [];

        Http::globalMiddleware(function () use ($factory, &$validatedHosts, $slots): callable {
            return function (RequestInterface $request, array $options) use ($factory, &$validatedHosts, $slots) {
                $easy = $factory->create($request, $options);
                $factory->release($easy);

                $host = $request->getUri()->getHost();
                $path = $request->getUri()->getPath();
                $validatedHosts[$host] = [
                    'force_ip_resolve' => $options['force_ip_resolve'] ?? null,
                    'protocol' => $request->getProtocolVersion(),
                ];

                if ($host === 'shopee.vn' && str_contains($path, 'gen_qrcode')) {
                    return Create::promiseFor(new PsrResponse(
                        200,
                        ['Content-Type' => 'application/json'],
                        json_encode(['error' => 0, 'data' => ['qrcode_id' => 'qr-curl-ok', 'qrcode_base64' => base64_encode('png')]], JSON_THROW_ON_ERROR),
                    ));
                }

                if ($host === 'affiliate.shopee.vn' && str_contains($path, 'config/website')) {
                    return Create::promiseFor(new PsrResponse(
                        200,
                        ['Content-Type' => 'application/json', 'csrf-token' => 'csrf-curl-ok'],
                        json_encode(['code' => 0, 'data' => []], JSON_THROW_ON_ERROR),
                    ));
                }

                if ($host === 'affiliate.shopee.vn' && str_contains($path, 'gen_by_item')) {
                    return Create::promiseFor(new PsrResponse(
                        200,
                        ['Content-Type' => 'application/json'],
                        json_encode(['code' => 0, 'data' => ['short_link' => self::SHORT]], JSON_THROW_ON_ERROR),
                    ));
                }

                if ($host === 's.shopee.vn') {
                    return Create::promiseFor(new PsrResponse(
                        302,
                        ['Location' => self::PRODUCT.'?'.http_build_query([
                            'utm_source' => 'an_'.self::ACCOUNT,
                            'utm_content' => implode('-', $slots),
                        ])],
                    ));
                }

                return Create::promiseFor(new PsrResponse(
                    200,
                    ['Content-Type' => 'application/json'],
                    json_encode([
                        'success' => true,
                        'data' => [
                            'item_id' => '43363310862',
                            'name' => 'Demo product',
                            'price' => 100000,
                            'image' => 'https://cf.shopee.vn/file/demo',
                        ],
                    ], JSON_THROW_ON_ERROR),
                ));
            };
        });

        $portalClient = app(ShopeePortalShortlinkClient::class);
        $qr = $portalClient->startQrLogin(1);
        $this->assertTrue($qr['ok'], $qr['message']);

        $links = $portalClient->createShortLinks([self::PRODUCT], self::ACCOUNT, $slots);
        $this->assertTrue($links['ok'], $links['error'] ?? '');
        $this->assertSame(self::SHORT, $links['items'][0]['shortLink'] ?? null);

        $addLiveTag = app(AddLiveTagClient::class);
        $product = $addLiveTag->getProductData('43363310862', onlyApiKey: 'test-api-key-123');
        $this->assertTrue($product['ok'], (string) ($product['error'] ?? ''));

        $this->assertSame('v4', $validatedHosts['shopee.vn']['force_ip_resolve'] ?? null);
        $this->assertSame('v4', $validatedHosts['affiliate.shopee.vn']['force_ip_resolve'] ?? null);
        $this->assertSame('v4', $validatedHosts['s.shopee.vn']['force_ip_resolve'] ?? null);
        $this->assertSame('v4', $validatedHosts['data.addlivetag.com']['force_ip_resolve'] ?? null);
        if (defined('CURL_HTTP_VERSION_2_0')) {
            $this->assertSame('2.0', $validatedHosts['affiliate.shopee.vn']['protocol'] ?? null);
            $this->assertSame('2.0', $validatedHosts['shopee.vn']['protocol'] ?? null);
        }
    }
}
