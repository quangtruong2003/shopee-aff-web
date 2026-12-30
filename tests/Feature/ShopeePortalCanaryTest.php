<?php

namespace Tests\Feature;

use App\Jobs\SendTelegramMessageJob;
use App\Models\AffiliateAccount;
use App\Models\AppSetting;
use App\Models\User;
use App\Services\ShopeePortalShortlinkClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ShopeePortalCanaryTest extends TestCase
{
    use RefreshDatabase;

    private const ACCOUNT = '17300001111';

    private const PRODUCT = 'https://shopee.vn/product/1608621545/43363310862';

    private const SHORT = 'https://s.shopee.vn/CanaryOk12';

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

    public function test_canary_skips_when_no_cookie_is_configured(): void
    {
        AppSetting::current(fresh: true)->update(['telegram_bot_token' => 'test-bot-token']);
        $admin = User::factory()->create(['is_admin' => true, 'telegram_id' => 123456]);
        Bus::fake([SendTelegramMessageJob::class]);

        $this->artisan('shopee:portal-canary')->assertSuccessful();

        $this->assertSame(0, $admin->notifications()->count());
        Bus::assertNotDispatched(SendTelegramMessageJob::class);
        $this->assertSame('unconfigured', AppSetting::current(fresh: true)->shopeePortalCookieMeta()['status']);
    }

    public function test_canary_success_keeps_ready_status_and_sends_no_alerts(): void
    {
        AppSetting::current(fresh: true)->saveShopeePortalCookie('SPC_EC=valid_ec; SPC_ST=valid_st', [
            'status' => 'ready',
            'affiliate_id' => self::ACCOUNT,
            'cookie_names' => ['SPC_EC', 'SPC_ST'],
        ]);
        AppSetting::current(fresh: true)->update(['telegram_bot_token' => 'test-bot-token']);
        $admin = User::factory()->create(['is_admin' => true, 'telegram_id' => 123456]);
        Cache::put(ShopeePortalShortlinkClient::PREFERRED_STRATEGY_CACHE_KEY, 'v1_gen_by_item', 3600);
        Bus::fake([SendTelegramMessageJob::class]);

        $lastSubIds = [];
        Http::fake([
            'https://affiliate.shopee.vn/api/v3/config/website' => Http::response(
                ['code' => 0, 'msg' => 'success', 'data' => []],
                200,
                ['csrf-token' => 'csrf-canary-1'],
            ),
            'https://affiliate.shopee.vn/api/v3/user/profile' => Http::response(
                ['code' => 0, 'msg' => 'success', 'data' => ['shopee_user_name' => 'aff_owner']],
                200,
                ['csrf-token' => 'csrf-canary-2'],
            ),
            'https://affiliate.shopee.vn/api/v3/user/status' => Http::response(
                ['code' => 0, 'msg' => 'success', 'data' => ['affiliate_id' => self::ACCOUNT, 'status' => 1]],
                200,
            ),
            'https://affiliate.shopee.vn/api/v1/link/gen_by_item' => function ($request) use (&$lastSubIds) {
                $adv = is_array($request['advanced'] ?? null) ? $request['advanced'] : [];
                $lastSubIds = [
                    (string) ($adv['sub_id1'] ?? ''),
                    (string) ($adv['sub_id2'] ?? ''),
                    (string) ($adv['sub_id3'] ?? ''),
                    (string) ($adv['sub_id4'] ?? ''),
                    (string) ($adv['sub_id5'] ?? ''),
                ];

                return Http::response([
                    'code' => 0,
                    'data' => ['short_link' => self::SHORT, 'long_link' => self::PRODUCT],
                ], 200);
            },
            self::SHORT => function () use (&$lastSubIds) {
                return Http::response('', 302, [
                    'Location' => self::PRODUCT.'?'.http_build_query([
                        'utm_source' => 'an_'.self::ACCOUNT,
                        'utm_content' => implode('-', $lastSubIds),
                    ]),
                ]);
            },
        ]);

        $this->artisan('shopee:portal-canary')->assertSuccessful();

        $this->assertSame('ready', AppSetting::current(fresh: true)->shopeePortalCookieMeta()['status']);
        $this->assertSame(0, $admin->notifications()->count());
        Bus::assertNotDispatched(SendTelegramMessageJob::class);
        $this->assertFalse(Cache::has('shopee.portal_canary.alert_sent.v1'));
    }

    public function test_canary_failure_marks_needs_login_alerts_once_and_recovers(): void
    {
        AppSetting::current(fresh: true)->saveShopeePortalCookie('SPC_EC=valid_ec; SPC_ST=valid_st', [
            'status' => 'ready',
            'affiliate_id' => self::ACCOUNT,
            'cookie_names' => ['SPC_EC', 'SPC_ST'],
        ]);
        AppSetting::current(fresh: true)->update(['telegram_bot_token' => 'test-bot-token']);

        $linkedAdmin = User::factory()->create(['is_admin' => true, 'telegram_id' => 123456]);
        $unlinkedAdmin = User::factory()->create(['is_admin' => true, 'telegram_id' => null]);
        $regularUser = User::factory()->create(['is_admin' => false, 'telegram_id' => 999999]);
        DB::table('notifications')->delete();
        Bus::fake([SendTelegramMessageJob::class]);

        $failing = true;
        $lastSubIds = [];
        Http::fake([
            'https://affiliate.shopee.vn/api/v3/config/website' => Http::response(
                ['code' => 0, 'msg' => 'success', 'data' => []],
                200,
                ['csrf-token' => 'csrf-canary-1'],
            ),
            'https://affiliate.shopee.vn/api/v3/user/profile' => function () use (&$failing) {
                if ($failing) {
                    return Http::response(['code' => 30001, 'msg' => 'no login', 'data' => null], 200);
                }

                return Http::response(
                    ['code' => 0, 'msg' => 'success', 'data' => ['shopee_user_name' => 'aff_owner']],
                    200,
                    ['csrf-token' => 'csrf-canary-2'],
                );
            },
            'https://affiliate.shopee.vn/api/v3/user/status' => Http::response(
                ['code' => 0, 'msg' => 'success', 'data' => ['affiliate_id' => self::ACCOUNT, 'status' => 1]],
                200,
            ),
            'https://affiliate.shopee.vn/api/v1/link/gen_by_item' => function ($request) use (&$lastSubIds) {
                $adv = is_array($request['advanced'] ?? null) ? $request['advanced'] : [];
                $lastSubIds = [
                    (string) ($adv['sub_id1'] ?? ''),
                    (string) ($adv['sub_id2'] ?? ''),
                    (string) ($adv['sub_id3'] ?? ''),
                    (string) ($adv['sub_id4'] ?? ''),
                    (string) ($adv['sub_id5'] ?? ''),
                ];

                return Http::response([
                    'code' => 0,
                    'data' => ['short_link' => self::SHORT, 'long_link' => self::PRODUCT],
                ], 200);
            },
            self::SHORT => function () use (&$lastSubIds) {
                return Http::response('', 302, [
                    'Location' => self::PRODUCT.'?'.http_build_query([
                        'utm_source' => 'an_'.self::ACCOUNT,
                        'utm_content' => implode('-', $lastSubIds),
                    ]),
                ]);
            },
        ]);

        // 1) First failure sets needs_login, disables portal client, notifies linked admin + Telegram once.
        $this->artisan('shopee:portal-canary')->assertSuccessful();

        $meta = AppSetting::current(fresh: true)->shopeePortalCookieMeta();
        $this->assertSame('needs_login', $meta['status']);
        $this->assertNotEmpty($meta['last_error_code']);
        $this->assertNotEmpty($meta['last_error_message']);
        $this->assertFalse(app(ShopeePortalShortlinkClient::class)->enabled(AppSetting::current(fresh: true)));
        $this->assertSame(1, $linkedAdmin->notifications()->count());
        $this->assertSame(1, $unlinkedAdmin->notifications()->count());
        $this->assertSame(0, $regularUser->notifications()->count());
        Bus::assertDispatchedTimes(SendTelegramMessageJob::class, 1);
        Bus::assertDispatched(SendTelegramMessageJob::class, fn (SendTelegramMessageJob $job): bool => (string) $job->chatId === (string) $linkedAdmin->telegram_id
            && str_contains($job->htmlMessage, 'Portal Cookie Shopee cần đăng nhập lại'));

        // 2) Repeated failure while still broken does not spam Telegram or admin notifications.
        $this->artisan('shopee:portal-canary')->assertSuccessful();
        $this->assertSame('needs_login', AppSetting::current(fresh: true)->shopeePortalCookieMeta()['status']);
        Bus::assertDispatchedTimes(SendTelegramMessageJob::class, 1);
        $this->assertSame(1, $linkedAdmin->notifications()->count());

        // 3) Recovery clears needs_login and resets alert state.
        $failing = false;
        Cache::put(ShopeePortalShortlinkClient::PREFERRED_STRATEGY_CACHE_KEY, 'v1_gen_by_item', 3600);
        $this->artisan('shopee:portal-canary')->assertSuccessful();

        $this->assertSame('ready', AppSetting::current(fresh: true)->shopeePortalCookieMeta()['status']);
        $this->assertTrue(app(ShopeePortalShortlinkClient::class)->enabled(AppSetting::current(fresh: true)));
        $this->assertFalse(Cache::has('shopee.portal_canary.alert_sent.v1'));

        // 4) Next failure after recovery alerts again as a new incident.
        $failing = true;
        $this->artisan('shopee:portal-canary')->assertSuccessful();
        $this->assertSame('needs_login', AppSetting::current(fresh: true)->shopeePortalCookieMeta()['status']);
        Bus::assertDispatchedTimes(SendTelegramMessageJob::class, 2);
    }
}
