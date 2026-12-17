<?php

namespace Tests\Feature;

use App\Models\AdminAuditLog;
use App\Models\AppSetting;
use App\Models\CashbackOrder;
use App\Models\LegalDocument;
use App\Models\Referral;
use App\Models\ReferralClick;
use App\Models\ReferralCommission;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Services\ReferralService;
use App\Services\ShopeeReportImportService;
use App\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as SocialiteUser;
use Mockery;
use Symfony\Component\HttpFoundation\Cookie as SymfonyCookie;
use Tests\TestCase;

class MonetizationReferralLedgerTest extends TestCase
{
    use RefreshDatabase;

    private const BOT_TOKEN = '555:REF_BOT';

    private const WEBHOOK_SECRET = 'ref_webhook_secret';

    protected function setUp(): void
    {
        parent::setUp();

        AppSetting::clearCache();
        AppSetting::current(fresh: true)->applySectionPayload('referral', [
            'referral_enabled' => true,
            'referral_attribution_mode' => 'first_touch',
            'referral_cookie_ttl_days' => 30,
            'referral_post_signup_bind_hours' => 72,
            'referral_reward_duration_days' => 365,
            'referral_hold_days' => 7,
            'referral_activation_bonus_enabled' => true,
            'referral_qualifying_comm_min_vnd' => 20_000,
            'referral_referrer_fixed_bonus_vnd' => 5_000,
            'referral_referee_welcome_bonus_vnd' => 3_000,
            'referral_max_commission_per_order_vnd' => 100_000,
            'referral_auto_flag_ip_daily_limit' => 5,
            'referral_block_same_bank_account' => true,
        ]);
    }

    public function test_short_link_tracks_click_sets_encrypted_httponly_cookie_and_blocks_open_redirects(): void
    {
        $this->travelTo('2026-12-10 09:00:00');
        $referrer = User::factory()->create();

        $evilResponse = $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.10'])
            ->get('/r/'.$referrer->referral_code.'?to=https://evil.com/phish&utm_source=zalo');

        $evilResponse->assertRedirect('/');

        $cookie = $this->findResponseCookie($evilResponse->headers->getCookies(), ReferralService::ATTR_COOKIE);
        $this->assertNotNull($cookie);
        $this->assertTrue($cookie->isHttpOnly());
        $this->assertSame('lax', strtolower((string) $cookie->getSameSite()));
        $this->assertStringNotContainsString($referrer->referral_code, (string) $cookie->getValue());

        $this->assertDatabaseHas('referral_clicks', [
            'referrer_id' => $referrer->id,
            'referral_code' => $referrer->referral_code,
            'landing_path' => '/',
            'utm_source' => 'zalo',
        ]);

        // Protocol-relative and backslash open-redirect bypasses must also fall back to '/'.
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.11'])
            ->get('/r/'.$referrer->referral_code.'?to=//evil.com/steal')
            ->assertRedirect('/');

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.12'])
            ->get('/r/'.$referrer->referral_code.'?to=/\evil.com')
            ->assertRedirect('/');

        // Safe internal relative paths are preserved.
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.13'])
            ->get('/r/'.$referrer->referral_code.'?to=/vip')
            ->assertRedirect('/vip');

        $this->assertDatabaseHas('referral_clicks', [
            'referrer_id' => $referrer->id,
            'landing_path' => '/vip',
        ]);
    }

    public function test_first_touch_preserves_original_cookie_while_last_touch_overwrites_and_ref_query_middleware_captures(): void
    {
        $this->travelTo('2026-12-10 10:00:00');
        $firstReferrer = User::factory()->create();
        $secondReferrer = User::factory()->create();

        // 1) ?ref= middleware captures click and sets attribution cookie + session payload
        $firstVisit = $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.10'])
            ->get('/?ref='.$firstReferrer->referral_code);

        $firstVisit->assertOk();
        $firstVisit->assertSessionHas(ReferralService::SESSION_KEY);
        $firstPayload = session(ReferralService::SESSION_KEY);
        $this->assertSame($firstReferrer->id, $firstPayload['referrer_id']);
        $this->assertSame($firstReferrer->referral_code, $firstPayload['code']);
        $this->assertNotNull($this->findResponseCookie($firstVisit->headers->getCookies(), ReferralService::ATTR_COOKIE));

        Cookie::flushQueuedCookies();

        // 2) Under first_touch mode, visiting second referrer keeps original first_touch attribution
        $secondVisitFirstTouch = $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.10'])
            ->withCookie(ReferralService::ATTR_COOKIE, json_encode($firstPayload, JSON_THROW_ON_ERROR))
            ->get('/r/'.$secondReferrer->referral_code);

        $secondVisitFirstTouch->assertRedirect('/');
        $this->assertSame($firstReferrer->id, session(ReferralService::SESSION_KEY)['referrer_id']);
        $this->assertNull($this->findResponseCookie($secondVisitFirstTouch->headers->getCookies(), ReferralService::ATTR_COOKIE));

        Cookie::flushQueuedCookies();

        // 3) Under last_touch mode, visiting second referrer overwrites attribution cookie & session
        AppSetting::current(fresh: true)->applySectionPayload('referral', [
            'referral_attribution_mode' => 'last_touch',
        ]);

        $secondVisitLastTouch = $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.10'])
            ->withCookie(ReferralService::ATTR_COOKIE, json_encode($firstPayload, JSON_THROW_ON_ERROR))
            ->get('/r/'.$secondReferrer->referral_code);

        $secondVisitLastTouch->assertRedirect('/');
        $this->assertSame($secondReferrer->id, session(ReferralService::SESSION_KEY)['referrer_id']);
        $this->assertSame($secondReferrer->referral_code, session(ReferralService::SESSION_KEY)['code']);
        $this->assertNotNull($this->findResponseCookie($secondVisitLastTouch->headers->getCookies(), ReferralService::ATTR_COOKIE));

        // Both clicks were persisted for analytics
        $this->assertSame(1, ReferralClick::query()->where('referrer_id', $firstReferrer->id)->count());
        $this->assertSame(2, ReferralClick::query()->where('referrer_id', $secondReferrer->id)->count());
    }

    public function test_all_four_signup_attribution_hooks_bind_new_users_to_referrer(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 101]], 200),
        ]);

        config([
            'services.google.client_id' => 'google-test-client',
            'services.google.client_secret' => 'google_secret',
            'services.google.redirect' => 'http://localhost/auth/google/callback',
            'services.telegram.bot_token' => self::BOT_TOKEN,
            'services.telegram.bot_username' => 'ShopeeRefBot',
            'services.telegram.webhook_secret' => self::WEBHOOK_SECRET,
        ]);
        AppSetting::clearCache();

        $referrer = User::factory()->create(['email' => 'referrer-owner@example.test']);
        $terms = LegalDocument::current('terms');

        // Hook 1: POST /register with explicit referral_code
        $fixturePass = str_repeat('a', 6).'12';
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.21', 'HTTP_USER_AGENT' => 'Mozilla/5.0 Device-Web-1'])
            ->post('/register', [
                'name' => 'Web Referee',
                'email' => 'web-referee@example.test',
                'password' => $fixturePass,
                'password_confirmation' => $fixturePass,
                'accept_terms' => '1',
                'document_id' => $terms->id,
                'referral_code' => $referrer->referral_code,
            ])
            ->assertRedirect();

        $webReferee = User::query()->where('email', 'web-referee@example.test')->firstOrFail();
        $this->assertSame($referrer->id, $webReferee->referred_by_user_id);
        $this->assertDatabaseHas('referrals', [
            'referrer_id' => $referrer->id,
            'referred_user_id' => $webReferee->id,
            'source' => 'web',
            'status' => Referral::STATUS_REGISTERED,
            'fraud_status' => Referral::FRAUD_CLEAN,
        ]);

        auth('web')->logout();

        // Hook 2: Google OAuth callback creates user & binds from attribution session/cookie
        $googleSocialiteUser = Mockery::mock(SocialiteUser::class);
        $googleSocialiteUser->shouldReceive('getId')->andReturn('google-uid-ref-9901');
        $googleSocialiteUser->shouldReceive('getEmail')->andReturn('google-referee@example.test');
        $googleSocialiteUser->shouldReceive('getName')->andReturn('Google Referee');
        $googleSocialiteUser->shouldReceive('getNickname')->andReturn(null);
        $googleSocialiteUser->shouldReceive('getRaw')->andReturn(['email_verified' => true, 'picture' => null]);

        $providerMock = Mockery::mock();
        $providerMock->shouldReceive('user')->once()->andReturn($googleSocialiteUser);
        Socialite::shouldReceive('driver')->with('google')->once()->andReturn($providerMock);

        $click = ReferralClick::query()->create([
            'referrer_id' => $referrer->id,
            'referral_code' => $referrer->referral_code,
            'landing_path' => '/',
            'created_at' => now(),
        ]);

        $attribution = [
            'referrer_id' => $referrer->id,
            'code' => $referrer->referral_code,
            'click_id' => $click->id,
            'landed_at' => now()->timestamp,
            'expires_at' => now()->addDays(10)->timestamp,
        ];

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.22', 'HTTP_USER_AGENT' => 'Mozilla/5.0 Device-Google-2'])
            ->withSession([ReferralService::SESSION_KEY => $attribution])
            ->get('/auth/google/callback')
            ->assertRedirect(route('converter.index'));

        $googleReferee = User::query()->where('google_id', 'google-uid-ref-9901')->firstOrFail();
        $this->assertSame($referrer->id, $googleReferee->referred_by_user_id);
        $this->assertDatabaseHas('referrals', [
            'referrer_id' => $referrer->id,
            'referred_user_id' => $googleReferee->id,
            'referral_click_id' => $click->id,
            'source' => 'google',
            'fraud_status' => Referral::FRAUD_CLEAN,
        ]);

        auth('web')->logout();

        // Hook 3: Telegram Login Widget confirm creates user & binds from attribution session
        $tgPayload = $this->signedTelegramWidgetPayload([
            'id' => '777888001',
            'first_name' => 'Widget',
            'last_name' => 'Referee',
            'username' => 'widget_referee',
            'auth_date' => (string) now()->timestamp,
        ]);
        $intent = str_repeat('a', 40);

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.23', 'HTTP_USER_AGENT' => 'Mozilla/5.0 Device-Telegram-3'])
            ->withSession([
                ReferralService::SESSION_KEY => $attribution,
                'auth.telegram_payload' => ['intent' => $intent, 'payload' => $tgPayload],
            ])
            ->post('/auth/telegram/confirm', ['intent' => $intent])
            ->assertRedirect();

        $widgetReferee = User::query()->where('telegram_id', 777888001)->firstOrFail();
        $this->assertSame($referrer->id, $widgetReferee->referred_by_user_id);
        $this->assertDatabaseHas('referrals', [
            'referrer_id' => $referrer->id,
            'referred_user_id' => $widgetReferee->id,
            'source' => 'telegram',
            'fraud_status' => Referral::FRAUD_CLEAN,
        ]);

        // Hook 4: Telegram Bot /start ref_{code} creates user & binds referral
        $this->withHeaders(['X-Telegram-Bot-Api-Secret-Token' => self::WEBHOOK_SECRET])
            ->postJson('/api/telegram/webhook', [
                'update_id' => 991001,
                'message' => [
                    'message_id' => 1,
                    'date' => now()->timestamp,
                    'chat' => ['id' => 777888002, 'type' => 'private'],
                    'from' => [
                        'id' => 777888002,
                        'is_bot' => false,
                        'first_name' => 'Bot',
                        'last_name' => 'Referee',
                        'username' => 'bot_referee',
                    ],
                    'text' => '/start ref_'.$referrer->referral_code,
                ],
            ])
            ->assertOk()
            ->assertJson(['ok' => true]);

        $botReferee = User::query()->where('telegram_id', 777888002)->firstOrFail();
        $this->assertSame($referrer->id, $botReferee->referred_by_user_id);
        $this->assertDatabaseHas('referrals', [
            'referrer_id' => $referrer->id,
            'referred_user_id' => $botReferee->id,
            'source' => 'telegram',
            'fraud_status' => Referral::FRAUD_CLEAN,
        ]);
    }

    public function test_post_signup_manual_bind_succeeds_within_window_and_rejects_after_order_or_past_window(): void
    {
        $this->travelTo('2026-12-10 12:00:00');

        $referrer = User::factory()->create();

        // 1) Eligible fresh user within 72h window binds successfully via POST /moi-ban/nhap-ma
        $eligible = User::factory()->create(['created_at' => now()->subHours(10)]);

        $this->actingAs($eligible)
            ->withServerVariables(['REMOTE_ADDR' => '198.51.100.31'])
            ->post('/moi-ban/nhap-ma', ['referral_code' => $referrer->referral_code])
            ->assertRedirect(route('referrals.index'))
            ->assertSessionHas('success');

        $this->assertSame($referrer->id, $eligible->fresh()->referred_by_user_id);
        $this->assertDatabaseHas('referrals', [
            'referrer_id' => $referrer->id,
            'referred_user_id' => $eligible->id,
            'source' => 'manual',
        ]);

        // 2) User with an existing order is rejected
        $withOrder = User::factory()->create(['created_at' => now()->subHours(2)]);
        CashbackOrder::query()->create([
            'unique_item_key' => 'ORD-BLOCK-BIND:100:nomodel',
            'user_id' => $withOrder->id,
            'order_id' => 'ORD-BLOCK-BIND',
            'item_id' => '100',
            'item_name' => 'Existing Order',
            'shopee_status' => 'Đang chờ',
            'payout_status' => CashbackOrder::PAYOUT_PENDING,
            'order_amount_vnd' => 100_000,
            'net_commission_vnd' => 10_000,
            'cashback_rate_percent' => 70,
            'cashback_amount_vnd' => 7_000,
            'unlocked_amount_vnd' => 0,
        ]);

        $this->actingAs($withOrder)
            ->withServerVariables(['REMOTE_ADDR' => '198.51.100.32'])
            ->post('/moi-ban/nhap-ma', ['referral_code' => $referrer->referral_code])
            ->assertRedirect(route('referrals.index'))
            ->assertSessionHasErrors('referral_code');

        $this->assertNull($withOrder->fresh()->referred_by_user_id);
        $this->assertDatabaseMissing('referrals', ['referred_user_id' => $withOrder->id]);

        // 3) User created past the 72h bind window is rejected
        $tooOld = User::factory()->create(['created_at' => now()->subHours(73)]);

        $this->actingAs($tooOld)
            ->withServerVariables(['REMOTE_ADDR' => '198.51.100.33'])
            ->post('/moi-ban/nhap-ma', ['referral_code' => $referrer->referral_code])
            ->assertRedirect(route('referrals.index'))
            ->assertSessionHasErrors('referral_code');

        $this->assertNull($tooOld->fresh()->referred_by_user_id);
        $this->assertDatabaseMissing('referrals', ['referred_user_id' => $tooOld->id]);
    }

    public function test_order_commission_full_lifecycle_sync_delta_cancel_unlock_release_and_negative_offset_clawback(): void
    {
        Queue::fake();
        $this->travelTo('2026-12-01 10:00:00');

        AppSetting::current(fresh: true)->update([
            'default_cashback_rate' => 70,
            'auto_unlock_completed' => true,
        ]);
        // Disable activation bonus in this test so ledger numbers isolate pure order referral commission math
        AppSetting::current(fresh: true)->applySectionPayload('referral', [
            'referral_activation_bonus_enabled' => false,
            'referral_hold_days' => 7,
        ]);

        $admin = User::factory()->create(['is_admin' => true]);
        $referrer = User::factory()->create([
            'bank_code' => 'VCB',
            'bank_account_number' => '100020003001',
            'bank_account_name' => 'NGUYEN REFERRER',
        ]);
        $referee = User::factory()->create([
            'bank_code' => 'MB',
            'bank_account_number' => '900080007001',
            'bank_account_name' => 'TRAN REFEREE',
        ]);
        $this->bindCleanReferral($referrer, $referee);

        $importService = app(ShopeeReportImportService::class);

        // Bronze tier default order_rate = 5%.
        // Step 1: Sync pending order A (net_commission = 100,000 => 5% = 5,000 VND pending)
        $importService->commitParsed($this->makeParsedReport([
            $this->makeParsedRow('ORD-REF-A', '1001', 'Đang chờ', 1_000_000, 100_000, $referee),
        ]), $admin);

        $orderA = CashbackOrder::query()->where('order_id', 'ORD-REF-A')->firstOrFail();
        $commA = ReferralCommission::query()->where('idempotency_key', "ref_order:{$orderA->id}")->firstOrFail();

        $this->assertSame(ReferralCommission::STATUS_PENDING, $commA->status);
        $this->assertSame(5, $commA->rate_percent);
        $this->assertSame(5_000, $commA->commission_vnd);
        $this->assertSame(5_000, $referrer->fresh()->pending_balance);
        $this->assertDatabaseHas('wallet_transactions', [
            'user_id' => $referrer->id,
            'type' => WalletTransaction::TYPE_REFERRAL_PENDING_ADD,
            'balance_bucket' => WalletTransaction::BUCKET_PENDING,
            'amount_vnd' => 5_000,
            'reference_id' => $commA->id,
        ]);

        // Step 2: Re-import order A with updated net_commission = 140,000 => 5% = 7,000 (+2,000 delta)
        $importService->commitParsed($this->makeParsedReport([
            $this->makeParsedRow('ORD-REF-A', '1001', 'Đang chờ', 1_400_000, 140_000, $referee),
        ]), $admin);

        $commA->refresh();
        $this->assertSame(7_000, $commA->commission_vnd);
        $this->assertSame(7_000, $referrer->fresh()->pending_balance);
        $this->assertDatabaseHas('wallet_transactions', [
            'user_id' => $referrer->id,
            'type' => WalletTransaction::TYPE_REFERRAL_PENDING_ADJUST,
            'balance_bucket' => WalletTransaction::BUCKET_PENDING,
            'amount_vnd' => 2_000,
            'reference_id' => $commA->id,
        ]);

        // Step 3: Order B synced pending then cancelled -> reversed cleanly
        $importService->commitParsed($this->makeParsedReport([
            $this->makeParsedRow('ORD-REF-B', '1002', 'Đang chờ', 500_000, 60_000, $referee),
        ]), $admin);

        $orderB = CashbackOrder::query()->where('order_id', 'ORD-REF-B')->firstOrFail();
        $commB = ReferralCommission::query()->where('idempotency_key', "ref_order:{$orderB->id}")->firstOrFail();
        $this->assertSame(3_000, $commB->commission_vnd);
        $this->assertSame(10_000, $referrer->fresh()->pending_balance);

        $importService->commitParsed($this->makeParsedReport([
            $this->makeParsedRow('ORD-REF-B', '1002', 'Đã hủy', 500_000, 0, $referee),
        ]), $admin);

        $commB->refresh();
        $this->assertSame(ReferralCommission::STATUS_REVERSED, $commB->status);
        $this->assertSame(7_000, $referrer->fresh()->pending_balance);

        // Step 4: Order A completes & auto-unlocks -> ReferralCommission moves pending -> holding with 7-day hold_until
        $importService->commitParsed($this->makeParsedReport([
            $this->makeParsedRow('ORD-REF-A', '1001', 'Hoàn thành', 1_400_000, 140_000, $referee),
        ]), $admin);

        $commA->refresh();
        $this->assertSame(ReferralCommission::STATUS_HOLDING, $commA->status);
        $this->assertNotNull($commA->hold_until);
        $this->assertSame('2026-12-08 10:00:00', $commA->hold_until->format('Y-m-d H:i:s'));

        // Running release-matured before maturity releases 0 rows
        $this->artisan('referrals:release-matured')->assertSuccessful();
        $this->assertSame(ReferralCommission::STATUS_HOLDING, $commA->fresh()->status);
        $this->assertSame(0, $referrer->fresh()->available_balance);

        // Step 5: Advance past hold_days (7 days + 1 minute) -> referrals:release-matured unlocks with UUID pair
        $this->travelTo('2026-12-08 10:01:00');
        $this->artisan('referrals:release-matured')->assertSuccessful();

        $commA->refresh();
        $referrer->refresh();
        $this->assertSame(ReferralCommission::STATUS_AVAILABLE, $commA->status);
        $this->assertNotNull($commA->operation_id);
        $this->assertSame(0, $referrer->pending_balance);
        $this->assertSame(7_000, $referrer->available_balance);

        $pairedTxs = WalletTransaction::query()
            ->where('user_id', $referrer->id)
            ->where('type', WalletTransaction::TYPE_REFERRAL_UNLOCK_TO_AVAILABLE)
            ->where('operation_id', $commA->operation_id)
            ->orderBy('id')
            ->get();

        $this->assertCount(2, $pairedTxs);
        $this->assertSame(WalletTransaction::BUCKET_PENDING, $pairedTxs[0]->balance_bucket);
        $this->assertSame(-7_000, $pairedTxs[0]->amount_vnd);
        $this->assertSame(WalletTransaction::BUCKET_AVAILABLE, $pairedTxs[1]->balance_bucket);
        $this->assertSame(7_000, $pairedTxs[1]->amount_vnd);

        // Step 6: Referrer spends 5,000 VND leaving 2,000 VND available; post-unlock clawback deducts 7,000 -> -5,000 negative offset!
        app(WalletService::class)->spendAvailableCredit($referrer, 5_000, null, 'Spend before clawback', $referrer);
        $this->assertSame(2_000, $referrer->fresh()->available_balance);

        $importService->commitParsed($this->makeParsedReport([
            $this->makeParsedRow('ORD-REF-A', '1001', 'Đã hủy', 1_400_000, 0, $referee),
        ]), $admin);

        $commA->refresh();
        $referrer->refresh();
        $this->assertSame(ReferralCommission::STATUS_REVERSED, $commA->status);
        $this->assertSame(-5_000, $referrer->available_balance);
        $this->assertDatabaseHas('wallet_transactions', [
            'user_id' => $referrer->id,
            'type' => WalletTransaction::TYPE_REFERRAL_CLAWBACK_DEDUCT,
            'balance_bucket' => WalletTransaction::BUCKET_AVAILABLE,
            'amount_vnd' => -7_000,
            'reference_id' => $commA->id,
        ]);
    }

    public function test_manual_admin_wallet_service_unlock_transitions_referral_commission_to_holding(): void
    {
        Queue::fake();
        $this->travelTo('2026-12-05 10:00:00');

        AppSetting::current(fresh: true)->update([
            'default_cashback_rate' => 70,
            'auto_unlock_completed' => false,
        ]);

        $admin = User::factory()->create(['is_admin' => true]);
        $referrer = User::factory()->create();
        $referee = User::factory()->create();
        $this->bindCleanReferral($referrer, $referee);

        app(ShopeeReportImportService::class)->commitParsed($this->makeParsedReport([
            $this->makeParsedRow('ORD-MANUAL-UNLOCK', '2001', 'Hoàn thành', 800_000, 80_000, $referee),
        ]), $admin);

        $order = CashbackOrder::query()->where('order_id', 'ORD-MANUAL-UNLOCK')->firstOrFail();
        $this->assertSame(CashbackOrder::PAYOUT_READY, $order->payout_status);

        $commission = ReferralCommission::query()->where('idempotency_key', "ref_order:{$order->id}")->firstOrFail();
        $this->assertSame(ReferralCommission::STATUS_PENDING, $commission->status);

        // Manual admin unlock via WalletService::unlockOrder() must trigger referral holding + qualification
        $unlocked = app(WalletService::class)->unlockOrder($order, $admin, notifyTelegram: false);
        $this->assertTrue($unlocked);

        $commission->refresh();
        $this->assertSame(ReferralCommission::STATUS_HOLDING, $commission->status);
        $this->assertNotNull($commission->hold_until);
    }

    public function test_double_sided_activation_bonus_triggers_only_after_qualifying_threshold_and_four_tier_auto_upgrade_updates_rates(): void
    {
        Queue::fake();
        $this->travelTo('2026-12-02 09:00:00');

        AppSetting::current(fresh: true)->update([
            'default_cashback_rate' => 70,
            'auto_unlock_completed' => true,
        ]);
        AppSetting::current(fresh: true)->applySectionPayload('referral', [
            'referral_activation_bonus_enabled' => true,
            'referral_qualifying_comm_min_vnd' => 20_000,
            'referral_referrer_fixed_bonus_vnd' => 5_000,
            'referral_referee_welcome_bonus_vnd' => 3_000,
            'referral_tier_config' => [
                'bronze' => ['min_referees' => 0, 'min_comm_vnd' => 0, 'order_rate' => 5, 'vip_rate' => 10],
                'silver' => ['min_referees' => 1, 'min_comm_vnd' => 20_000, 'order_rate' => 7, 'vip_rate' => 12],
                'gold' => ['min_referees' => 2, 'min_comm_vnd' => 60_000, 'order_rate' => 10, 'vip_rate' => 15],
                'diamond' => ['min_referees' => 3, 'min_comm_vnd' => 120_000, 'order_rate' => 12, 'vip_rate' => 18],
            ],
        ]);

        $admin = User::factory()->create(['is_admin' => true]);
        $referrer = User::factory()->create();
        $referee1 = User::factory()->create();
        $referral1 = $this->bindCleanReferral($referrer, $referee1);

        $importService = app(ShopeeReportImportService::class);
        $referralService = app(ReferralService::class);

        // Order 1 below qualifying threshold (15,000 < 20,000): NO activation bonus yet, still bronze
        $importService->commitParsed($this->makeParsedReport([
            $this->makeParsedRow('ORD-ACT-1A', '3001', 'Hoàn thành', 200_000, 15_000, $referee1),
        ]), $admin);

        $this->assertSame(Referral::STATUS_REGISTERED, $referral1->fresh()->status);
        $this->assertNull($referral1->fresh()->activation_bonus_paid_at);
        $this->assertSame(0, ReferralCommission::query()->where('source_type', ReferralCommission::SOURCE_ACTIVATION_BONUS)->count());
        $this->assertSame(10_500, $referee1->fresh()->available_balance); // 70% of 15,000 only, no welcome bonus
        $this->assertSame(ReferralCommission::TIER_BRONZE, $referrer->fresh()->referral_tier);

        // Order 2 pushes cumulative unlocked net_comm to 25,000 >= 20,000 -> qualifies & pays double-sided bonus + upgrades to SILVER!
        $importService->commitParsed($this->makeParsedReport([
            $this->makeParsedRow('ORD-ACT-1B', '3002', 'Hoàn thành', 150_000, 10_000, $referee1),
        ]), $admin);

        $referral1->refresh();
        $this->assertSame(Referral::STATUS_QUALIFIED, $referral1->status);
        $this->assertNotNull($referral1->activation_bonus_paid_at);

        // Referrer gets holding activation bonus = 5,000 VND
        $this->assertDatabaseHas('referral_commissions', [
            'idempotency_key' => "ref_activation:{$referral1->id}",
            'referrer_id' => $referrer->id,
            'source_type' => ReferralCommission::SOURCE_ACTIVATION_BONUS,
            'commission_vnd' => 5_000,
            'status' => ReferralCommission::STATUS_HOLDING,
        ]);

        // Referee gets welcome bonus = 3,000 VND immediately in available_balance (10,500 + 7,000 + 3,000 = 20,500)
        $this->assertSame(20_500, $referee1->fresh()->available_balance);
        $this->assertDatabaseHas('wallet_transactions', [
            'user_id' => $referee1->id,
            'type' => WalletTransaction::TYPE_PROMO_BONUS_CREDIT,
            'amount_vnd' => 3_000,
            'reference_id' => $referral1->id,
        ]);

        // Tier upgraded bronze -> silver (order_rate = 7%)
        $this->assertSame(ReferralCommission::TIER_SILVER, $referrer->fresh()->referral_tier);
        $this->assertSame(7, $referralService->resolveReferrerOrderRate($referee1)['rate_percent']);

        // Referee 2 brings qualifiedCount=2, cumulative net_comm=65,000 >= 60,000 -> GOLD (10%)
        $referee2 = User::factory()->create();
        $this->bindCleanReferral($referrer, $referee2);

        $importService->commitParsed($this->makeParsedReport([
            $this->makeParsedRow('ORD-ACT-2', '3003', 'Hoàn thành', 500_000, 40_000, $referee2),
        ]), $admin);

        $order2 = CashbackOrder::query()->where('order_id', 'ORD-ACT-2')->firstOrFail();
        $comm2 = ReferralCommission::query()->where('idempotency_key', "ref_order:{$order2->id}")->firstOrFail();
        $this->assertSame(7, $comm2->rate_percent);
        $this->assertSame(2_800, $comm2->commission_vnd); // 7% of 40,000 under silver rate before upgrade
        $this->assertSame(ReferralCommission::TIER_GOLD, $referrer->fresh()->referral_tier);
        $this->assertSame(10, $referralService->resolveReferrerOrderRate($referee2)['rate_percent']);

        // Referee 3 brings qualifiedCount=3, cumulative net_comm=125,000 >= 120,000 -> DIAMOND (12%)
        $referee3 = User::factory()->create();
        $this->bindCleanReferral($referrer, $referee3);

        $importService->commitParsed($this->makeParsedReport([
            $this->makeParsedRow('ORD-ACT-3', '3004', 'Hoàn thành', 700_000, 60_000, $referee3),
        ]), $admin);

        $order3 = CashbackOrder::query()->where('order_id', 'ORD-ACT-3')->firstOrFail();
        $comm3 = ReferralCommission::query()->where('idempotency_key', "ref_order:{$order3->id}")->firstOrFail();
        $this->assertSame(10, $comm3->rate_percent);
        $this->assertSame(6_000, $comm3->commission_vnd); // 10% of 60,000 under gold rate
        $this->assertSame(ReferralCommission::TIER_DIAMOND, $referrer->fresh()->referral_tier);
        $this->assertSame(12, $referralService->resolveReferrerOrderRate($referee3)['rate_percent']);
    }

    public function test_admin_manual_commission_reversal_and_freeze_unfreeze_write_immutable_audit_logs(): void
    {
        Queue::fake();
        $this->travelTo('2026-12-03 10:00:00');

        AppSetting::current(fresh: true)->update([
            'default_cashback_rate' => 70,
            'auto_unlock_completed' => true,
        ]);
        AppSetting::current(fresh: true)->applySectionPayload('referral', [
            'referral_activation_bonus_enabled' => false,
            'referral_hold_days' => 1,
        ]);

        $admin = User::factory()->create(['is_admin' => true]);
        $referrer = User::factory()->create();
        $referee = User::factory()->create();
        $this->bindCleanReferral($referrer, $referee);

        app(ShopeeReportImportService::class)->commitParsed($this->makeParsedReport([
            $this->makeParsedRow('ORD-ADMIN-REV', '4001', 'Hoàn thành', 500_000, 100_000, $referee),
        ]), $admin);

        $order = CashbackOrder::query()->where('order_id', 'ORD-ADMIN-REV')->firstOrFail();
        $commission = ReferralCommission::query()->where('idempotency_key', "ref_order:{$order->id}")->firstOrFail();

        $referralService = app(ReferralService::class);

        // 1) Admin manually reverses holding commission
        $reversed = $referralService->reverseCommissionByAdmin($commission, $admin, 'Phát hiện đơn ảo tự đặt');

        $this->assertSame(ReferralCommission::STATUS_REVERSED, $reversed->status);
        $this->assertSame($admin->id, $reversed->reversed_by);
        $this->assertSame(0, $referrer->fresh()->pending_balance);
        $this->assertDatabaseHas('admin_audit_logs', [
            'admin_id' => $admin->id,
            'action' => 'referral.commission_reversed',
            'subject_id' => $commission->id,
            'reason' => 'Phát hiện đơn ảo tự đặt',
        ]);

        // 2) Admin freezes then unfreezes referrer, writing 2 immutable audit logs
        $referralService->setReferrerFrozen($referrer, true, $admin, 'Tạm đóng băng kiểm tra đối soát');
        $this->assertTrue($referrer->fresh()->isReferralFrozen());
        $this->assertSame('Tạm đóng băng kiểm tra đối soát', $referrer->fresh()->referral_frozen_reason);

        $referralService->setReferrerFrozen($referrer, false, $admin, 'Đã xác minh nguồn giới thiệu hợp lệ');
        $this->assertFalse($referrer->fresh()->isReferralFrozen());
        $this->assertNull($referrer->fresh()->referral_frozen_reason);

        $this->assertSame(1, AdminAuditLog::query()->where('action', 'referral.referrer_frozen')->where('subject_id', $referrer->id)->count());
        $this->assertSame(1, AdminAuditLog::query()->where('action', 'referral.referrer_unfrozen')->where('subject_id', $referrer->id)->count());
    }

    public function test_activation_bonus_preserves_eligibility_when_daily_budget_full_and_reverts_fully_on_qualifying_order_clawback(): void
    {
        Queue::fake();
        $this->travelTo('2026-12-04 10:00:00');

        $settings = AppSetting::current(fresh: true);
        $settings->update([
            'default_cashback_rate' => 70,
            'auto_unlock_completed' => true,
        ]);
        $settings->applySectionPayload('referral', [
            'referral_activation_bonus_enabled' => true,
            'referral_qualifying_comm_min_vnd' => 20_000,
            'referral_referrer_fixed_bonus_vnd' => 5_000,
            'referral_referee_welcome_bonus_vnd' => 3_000,
            'referral_tier_config' => [
                'bronze' => ['min_referees' => 0, 'min_comm_vnd' => 0, 'order_rate' => 5, 'vip_rate' => 10],
                'silver' => ['min_referees' => 1, 'min_comm_vnd' => 20_000, 'order_rate' => 7, 'vip_rate' => 12],
                'gold' => ['min_referees' => 2, 'min_comm_vnd' => 60_000, 'order_rate' => 10, 'vip_rate' => 15],
                'diamond' => ['min_referees' => 3, 'min_comm_vnd' => 120_000, 'order_rate' => 12, 'vip_rate' => 18],
            ],
        ]);
        // Exhaust daily promo budget below both 5,000 and 3,000 bonuses (respecting missions_daily <= promo_daily)!
        $settings->applySectionPayload('promotions_missions', [
            'missions_daily_budget_vnd' => 1_000,
        ]);
        $settings->applySectionPayload('margin_guardrails', [
            'promo_daily_budget_vnd' => 1_000,
            'promo_monthly_budget_vnd' => 1_000_000,
        ]);

        $admin = User::factory()->create(['is_admin' => true]);
        $referrer = User::factory()->create();
        $referee = User::factory()->create();
        $referral = $this->bindCleanReferral($referrer, $referee);

        $importService = app(ShopeeReportImportService::class);

        // 1) Qualifying order unlocks while daily budget is temporarily exhausted:
        //    referral becomes qualified, but activation_bonus_paid_at MUST remain NULL (not forfeited!).
        $importService->commitParsed($this->makeParsedReport([
            $this->makeParsedRow('ORD-BUDGET-QUAL', '5001', 'Hoàn thành', 300_000, 25_000, $referee),
        ]), $admin);

        $referral->refresh();
        $this->assertSame(Referral::STATUS_QUALIFIED, $referral->status);
        $this->assertNull($referral->activation_bonus_paid_at);
        $this->assertSame(0, ReferralCommission::query()->where('idempotency_key', "ref_activation:{$referral->id}")->count());
        $this->assertSame(ReferralCommission::TIER_SILVER, $referrer->fresh()->referral_tier);

        // 2) Next day budget replenishes -> unlock a tiny order triggers previously deferred activation bonuses!
        $this->travelTo('2026-12-05 10:00:00');
        AppSetting::current(fresh: true)->applySectionPayload('margin_guardrails', [
            'promo_daily_budget_vnd' => 500_000,
        ]);

        $importService->commitParsed($this->makeParsedReport([
            $this->makeParsedRow('ORD-BUDGET-NEXT', '5002', 'Hoàn thành', 100_000, 5_000, $referee),
        ]), $admin);

        $referral->refresh();
        $this->assertNotNull($referral->activation_bonus_paid_at);
        $activationComm = ReferralCommission::query()->where('idempotency_key', "ref_activation:{$referral->id}")->firstOrFail();
        $this->assertSame(5_000, $activationComm->commission_vnd);
        $this->assertSame(ReferralCommission::STATUS_HOLDING, $activationComm->status);

        // Referee received base cashbacks (17,500 + 3,500) + 3,000 welcome bonus = 24,000 VND
        $this->assertSame(24_000, $referee->fresh()->available_balance);

        // 3) Clawback the 25,000 qualifying order -> remaining unlocked net comm is 5,000 (< 20,000 threshold)!
        //    MUST revert qualified -> registered, clear qualified_at & activation_bonus_paid_at,
        //    reverse ref_activation + referee welcome bonus, AND recalculate referrer tier back to bronze!
        $importService->commitParsed($this->makeParsedReport([
            $this->makeParsedRow('ORD-BUDGET-QUAL', '5001', 'Đã hủy', 300_000, 0, $referee),
        ]), $admin);

        $referral->refresh();
        $this->assertSame(Referral::STATUS_REGISTERED, $referral->status);
        $this->assertNull($referral->qualified_at);
        $this->assertNull($referral->activation_bonus_paid_at);
        $this->assertSame(ReferralCommission::STATUS_REVERSED, $activationComm->fresh()->status);

        // Referee welcome bonus reversed (-3,000) & qualifying base cashback clawed back (-17,500) -> 3,500 remaining
        $this->assertDatabaseHas('wallet_transactions', [
            'user_id' => $referee->id,
            'type' => WalletTransaction::TYPE_PROMO_BONUS_REVERSE,
            'amount_vnd' => -3_000,
            'reference_id' => $referral->id,
        ]);
        $this->assertSame(3_500, $referee->fresh()->available_balance);

        // Referrer tier downgraded silver -> bronze!
        $this->assertSame(ReferralCommission::TIER_BRONZE, $referrer->fresh()->referral_tier);
    }

    private function bindCleanReferral(User $referrer, User $referee): Referral
    {
        $referee->forceFill(['referred_by_user_id' => $referrer->id])->save();

        return Referral::query()->create([
            'referrer_id' => $referrer->id,
            'referred_user_id' => $referee->id,
            'referral_code_used' => $referrer->referral_code,
            'source' => 'web',
            'status' => Referral::STATUS_REGISTERED,
            'fraud_status' => Referral::FRAUD_CLEAN,
            'fraud_score' => 0,
        ]);
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @return array{filename: string, detected_columns: array<string, string>, rows: array<int, array<string, mixed>>}
     */
    private function makeParsedReport(array $rows): array
    {
        return [
            'filename' => 'referral_test_report.csv',
            'detected_columns' => ['order_id' => 'order_id'],
            'rows' => $rows,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function makeParsedRow(
        string $orderId,
        string $itemId,
        string $shopeeStatus,
        int $orderAmountVnd,
        int $netCommissionVnd,
        User $buyer,
    ): array {
        return [
            'line_number' => 2,
            'order_id' => $orderId,
            'item_id' => $itemId,
            'model_id' => '',
            'unique_item_key' => "{$orderId}:{$itemId}:nomodel",
            'item_name' => "Sản phẩm {$itemId}",
            'shopee_status' => $shopeeStatus,
            'item_status' => $shopeeStatus,
            'order_amount_vnd' => $orderAmountVnd,
            'net_commission_float' => (float) $netCommissionVnd,
            'net_commission_vnd' => $netCommissionVnd,
            'sub1' => $buyer->attribution_code,
            'sub2' => 'cb',
            'sub3' => 'web',
            'sub4' => '',
            'sub5' => '',
            'ordered_at' => now()->format('Y-m-d H:i:s'),
            'raw_row' => ['order_id' => $orderId, 'item_id' => $itemId],
        ];
    }

    /**
     * @param  array<string, string>  $fields
     * @return array<string, string>
     */
    private function signedTelegramWidgetPayload(array $fields): array
    {
        ksort($fields);
        $lines = [];
        foreach ($fields as $key => $value) {
            $lines[] = "{$key}={$value}";
        }
        $secretKey = hash('sha256', self::BOT_TOKEN, true);
        $fields['hash'] = hash_hmac('sha256', implode("\n", $lines), $secretKey);

        return $fields;
    }

    /**
     * @param  array<int, SymfonyCookie>  $cookies
     */
    private function findResponseCookie(array $cookies, string $name): ?SymfonyCookie
    {
        foreach ($cookies as $cookie) {
            if ($cookie->getName() === $name) {
                return $cookie;
            }
        }

        return null;
    }

    public function test_lone_same_signup_ip_does_not_block_clean_family_referral_and_referral_frozen_allows_own_cashback_withdrawal(): void
    {
        Queue::fake();
        $this->travelTo('2026-12-06 09:00:00');

        AppSetting::current(fresh: true)->update([
            'default_cashback_rate' => 70,
            'auto_unlock_completed' => true,
            'first_withdrawal_min_vnd' => 50_000,
            'withdrawal_fee_vnd' => 0,
        ]);
        AppSetting::current(fresh: true)->applySectionPayload('referral', [
            'referral_enabled' => true,
            'referral_hold_days' => 7,
            'referral_activation_bonus_enabled' => false,
        ]);

        $admin = User::factory()->create(['is_admin' => true]);
        $referralService = app(ReferralService::class);
        $walletService = app(WalletService::class);

        // Two family members on home Wi-Fi (same IP), different browsers (no shared sp_dev_id), distinct bank accounts
        $referrer = User::factory()->create([
            'telegram_id' => 7112233,
            'bank_code' => 'VCB',
            'bank_account_number' => '111122223333',
            'bank_account_name' => 'NGUYEN ANH',
        ]);
        $familyMember = User::factory()->create([
            'bank_code' => 'MB',
            'bank_account_number' => '444455556666',
            'bank_account_name' => 'NGUYEN EM',
        ]);

        $homeWifiReqA = Request::create('/register', 'POST', [], [], [], [
            'REMOTE_ADDR' => '198.51.100.42',
            'HTTP_USER_AGENT' => 'Mozilla/5.0 Chrome/131.0',
        ]);
        $homeWifiReqB = Request::create('/register', 'POST', [], [], [], [
            'REMOTE_ADDR' => '198.51.100.42',
            'HTTP_USER_AGENT' => 'Mozilla/5.0 Chrome/131.0',
        ]);

        $referralService->bindOnSignup($referrer, null, $homeWifiReqA, 'web');
        $referral = $referralService->bindOnSignup($familyMember, $referrer->referral_code, $homeWifiReqB, 'web');

        // Lone same_signup_ip MUST stay FRAUD_CLEAN (informational signal only, never blocks clean family referral)
        $this->assertNotNull($referral);
        $this->assertSame(Referral::FRAUD_CLEAN, $referral->fraud_status);

        // Family member completes order -> after 7-day hold, commission releases cleanly to referrer
        app(ShopeeReportImportService::class)->commitParsed($this->makeParsedReport([
            $this->makeParsedRow('ORD-FAMILY-1', '9001', 'Hoàn thành', 1_000_000, 100_000, $familyMember),
        ]), $admin);

        $this->travelTo('2026-12-14 10:00:00');
        $this->artisan('referrals:release-matured')->assertSuccessful();
        $this->assertSame(5_000, $referrer->fresh()->available_balance);

        // Seed user's own legitimate Shopee cashback (100k) and freeze referral_frozen -> user can STILL withdraw own cashback!
        $walletService->adjustBalance($referrer, WalletTransaction::BUCKET_AVAILABLE, 100_000, 'Own Shopee cashback', $admin);
        $referralService->setReferrerFrozen($referrer->fresh(), true, $admin, 'Kiểm tra nguồn giới thiệu');
        $frozenReferrer = $referrer->fresh();

        $eligibility = $walletService->getWithdrawalEligibility($frozenReferrer);
        $this->assertTrue($eligibility['can_withdraw']);

        $withdrawal = $walletService->createWithdrawal($frozenReferrer, 50_000);
        $this->assertSame(50_000, $withdrawal->amount_vnd);
        $this->assertSame(55_000, $frozenReferrer->fresh()->available_balance);
    }
}
