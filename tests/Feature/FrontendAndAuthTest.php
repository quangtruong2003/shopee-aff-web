<?php

namespace Tests\Feature;

use App\Jobs\SendTelegramMessageJob;
use App\Models\AffiliateAccount;
use App\Models\AppSetting;
use App\Models\CashbackOrder;
use App\Models\ConvertedLink;
use App\Models\FlashCampaign;
use App\Models\LegalDocument;
use App\Models\TelegramLinkToken;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Models\Withdrawal;
use App\Services\ProfileSecurity;
use App\Services\ReferralService;
use App\Services\ShopeeAffiliateService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Laravel\Socialite\Contracts\Provider as SocialiteProvider;
use Laravel\Socialite\Facades\Socialite;
use Mockery;
use Tests\TestCase;

class FrontendAndAuthTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        AppSetting::clearCache();
        AppSetting::create(AppSetting::defaults());
    }

    public function test_guest_home_renders_3_step_guide_faqs_and_hides_sub_ids(): void
    {
        $setting = AppSetting::current();
        $setting->update(['telegram_bot_username' => 'ShopeeHoanTienBot']);

        $response = $this->get(route('converter.index'));

        $response->assertOk()
            ->assertSee('3 bước nhận hoàn tiền mua sắm')
            ->assertSee('Câu hỏi thường gặp')
            ->assertSee('Mở Bot @ShopeeHoanTienBot')
            ->assertDontSee('Công cụ mua sắm Shopee')
            ->assertDontSee('name="sub_ids[0]"', false);
    }

    public function test_member_home_shows_recent_links_without_wallet_summary_and_hides_sub_ids(): void
    {
        AffiliateAccount::create([
            'name' => 'Main Affiliate',
            'affiliate_id' => '17300001111',
            'default_sub2' => 'cb',
            'default_sub3' => 'web',
            'is_active' => true,
        ]);

        $member = User::factory()->acceptedTerms()->create([
            'is_admin' => false,
            'pending_balance' => 35000,
            'available_balance' => 62000,
        ]);

        $home = $this->actingAs($member)->get(route('converter.index'));
        $home->assertOk()
            ->assertDontSee('Tóm tắt ví hoàn tiền')
            ->assertDontSee('3 bước nhận hoàn tiền mua sắm')
            ->assertDontSee('Câu hỏi thường gặp')
            ->assertDontSee('Công cụ mua sắm Shopee')
            ->assertSee('Link gần đây')
            ->assertSee('62.000đ')
            ->assertSee('Tiền hoàn đang chờ')
            ->assertSee('35.000đ')
            ->assertDontSee('70%')
            ->assertDontSee('name="sub_ids[0]"', false);

        // Member tries to spoof sub_ids; controller must ignore them, lock u<id>, and omit internal rate/sub_id from JSON.
        $convertResponse = $this->actingAs($member)->postJson(route('converter.convert'), [
            'input' => 'https://shopee.vn/Ao-Thun-i.1608621545.43363310862?utm_source=fb',
            'sub_ids' => ['hacker99', 'evil'],
        ]);

        $convertResponse->assertOk()
            ->assertJson([
                'ok' => true,
                'affiliate_id' => '17300001111',
            ])
            ->assertJsonMissingPath('sub_id')
            ->assertJsonMissingPath('cashback_rate_percent')
            ->assertJsonMissingPath('estimated_commission_rate');

        $link = ConvertedLink::query()->latest('id')->firstOrFail();
        $this->assertSame($member->id, $link->user_id);
        $this->assertSame(70, (int) $link->cashback_rate_snapshot);
        $channel = ShopeeAffiliateService::parseSubIds($link->sub_id)['sub3'];
        $this->assertNotSame('web', $channel);
        $this->assertContains($channel, ShopeeAffiliateService::TRACKING_CHANNELS);
        $this->assertSame("{$member->attribution_code}-cb-{$channel}-{$link->attribution_code}", $link->sub_id);

        // AJAX recent links partial works for member
        $this->actingAs($member)
            ->get(route('converter.recent'))
            ->assertOk()
            ->assertSee('SP #43363310862');
    }

    public function test_admin_sees_sub_id_controls_and_receives_sub_id_in_convert_response(): void
    {
        AffiliateAccount::create([
            'name' => 'Main Affiliate',
            'affiliate_id' => '17300001111',
            'is_active' => true,
        ]);

        $admin = User::factory()->create(['is_admin' => true]);

        $this->actingAs($admin)
            ->get(route('converter.index'))
            ->assertOk()
            ->assertSee('Tùy chọn nâng cao')
            ->assertSee('name="sub_ids[0]"', false);

        $this->actingAs($admin)
            ->postJson(route('converter.convert'), [
                'input' => 'https://shopee.vn/product/100/200',
                'sub_ids' => ['kol1', 'flash', 'messenger'],
            ])
            ->assertOk()
            ->assertJson([
                'ok' => true,
                'sub_id' => 'kol1-flash-messenger',
            ]);
    }

    public function test_admin_web_source_is_replaced_with_random_non_web_channel(): void
    {
        AffiliateAccount::create([
            'name' => 'Main Affiliate',
            'affiliate_id' => '17300001111',
            'default_sub3' => 'web',
            'is_active' => true,
        ]);
        $admin = User::factory()->create(['is_admin' => true]);

        $response = $this->actingAs($admin)
            ->postJson(route('converter.convert'), [
                'input' => 'https://shopee.vn/product/100/200',
                'sub_ids' => ['kol1', 'flash', 'web'],
            ])
            ->assertOk();

        $subId = (string) $response->json('sub_id');
        $channel = ShopeeAffiliateService::parseSubIds($subId)['sub3'];
        $this->assertNotSame('web', $channel);
        $this->assertContains($channel, ShopeeAffiliateService::TRACKING_CHANNELS);
        $this->assertSame("kol1-flash-{$channel}", $subId);
    }

    public function test_footer_exposes_public_navigation_and_keeps_auth_pages_compact(): void
    {
        $this->get(route('converter.index'))->assertOk()
            ->assertSee('data-footer-variant="full"', false)
            ->assertSee('aria-label="Khám phá"', false)
            ->assertSee('aria-label="Kênh kết nối"', false)
            ->assertSee(route('seo.price.index'))
            ->assertSee('mailto:'.config('seo.identity.email'), false)
            ->assertSee('https://zalo.me/'.config('seo.identity.zalo_number'), false)
            ->assertSee('Nền tảng độc lập')
            ->assertSee('Website có sử dụng liên kết tiếp thị');
        foreach (['login', 'register', 'password.request'] as $route) {
            $this->get(route($route))->assertOk()
                ->assertSee('data-footer-variant="compact"', false)
                ->assertDontSee('class="site-footer-grid"', false)
                ->assertSee('aria-label="Pháp lý và quyền riêng tư"', false)
                ->assertSee(route('seo.privacy'))
                ->assertSee(route('seo.terms'));
        }
    }

    public function test_login_and_register_auto_hide_unconfigured_social_providers(): void
    {
        config([
            'services.google.client_id' => null,
            'services.google.client_secret' => null,
            'services.telegram.bot_token' => null,
            'services.telegram.bot_username' => null,
        ]);
        AppSetting::current()->update(['telegram_bot_username' => null]);

        $this->get(route('login'))
            ->assertOk()
            ->assertDontSee('Tiếp tục với Google')
            ->assertDontSee('telegram-widget.js');

        $this->get(route('register'))
            ->assertOk()
            ->assertDontSee('Tiếp tục với Google')
            ->assertDontSee('telegram-widget.js');

        // Enable both providers -> buttons/widget appear
        config([
            'services.google.client_id' => 'google-client-id',
            'services.google.client_secret' => 'google-secret',
            'services.telegram.bot_token' => '123456:TEST_BOT_TOKEN',
            'services.telegram.bot_username' => 'HoanTienTestBot',
        ]);
        AppSetting::current()->update(['telegram_bot_username' => 'HoanTienTestBot']);

        foreach (['login', 'register'] as $route) {
            $this->get(route($route))
                ->assertOk()
                ->assertSee('Tiếp tục với Google')
                ->assertSee('Tiếp tục với Telegram')
                ->assertSee('brand/google-g.png?v='.filemtime(public_path('brand/google-g.png')))
                ->assertSee('brand/telegram.svg?v='.filemtime(public_path('brand/telegram.svg')))
                ->assertSee('favicon.svg?v='.filemtime(public_path('favicon.svg')))
                ->assertSee('brand/apple-touch-icon.png?v='.filemtime(public_path('brand/apple-touch-icon.png')))
                ->assertSee('<div class="auth-telegram-options" data-telegram-options>', false)
                ->assertSee('data-telegram-bot-id="123456"', false)
                ->assertSee('data-telegram-callback="'.route('auth.telegram.callback').'"', false)
                ->assertSee('https://t.me/HoanTienTestBot?start=web', false)
                ->assertDontSee('data-telegram-widget-template', false)
                ->assertDontSee('123456:TEST_BOT_TOKEN');
        }
    }

    public function test_email_password_register_login_and_logout_flow(): void
    {
        $register = $this->post(route('register.store'), [
            'accept_terms' => true,
            'document_id' => LegalDocument::current('terms')->id,
            'name' => 'Nguyễn Minh Khôi',
            'email' => 'khoi@example.com',
            'password' => 'SecretPass123-Long',
            'password_confirmation' => 'SecretPass123-Long',
        ]);

        $register->assertRedirect(route('converter.index'));
        $this->assertAuthenticated();
        $this->assertDatabaseHas('users', ['email' => 'khoi@example.com']);

        $this->post(route('logout'))->assertRedirect(route('converter.index'));
        $this->assertGuest();

        // Wrong password fails
        $this->post(route('login.store'), [
            'email' => 'khoi@example.com',
            'password' => 'WrongPassword',
        ])->assertSessionHasErrors('email');
        $this->assertGuest();

        // Correct password logs in
        $this->post(route('login.store'), [
            'email' => 'khoi@example.com',
            'password' => 'SecretPass123-Long',
        ])->assertRedirect(route('converter.index'));
        $this->assertAuthenticated();
    }

    public function test_google_oauth_mocked_socialite_creates_and_links_accounts(): void
    {
        config([
            'services.google.client_id' => 'test-google-id',
            'services.google.client_secret' => 'test-google-secret',
        ]);

        $socialiteUser = Mockery::mock(\Laravel\Socialite\Two\User::class);
        $socialiteUser->shouldReceive('getRaw')->andReturn(['email_verified' => true, 'picture' => 'https://lh3.googleusercontent.com/a/test-avatar']);
        $socialiteUser->shouldReceive('getId')->andReturn('google-uid-999');
        $socialiteUser->shouldReceive('getEmail')->andReturn('google.buyer@example.com');
        $socialiteUser->shouldReceive('getName')->andReturn('Google Buyer');
        $socialiteUser->shouldReceive('getNickname')->andReturn('gbuyer');

        $provider = Mockery::mock(SocialiteProvider::class);
        $provider->shouldReceive('user')->twice()->andReturn($socialiteUser);

        Socialite::shouldReceive('driver')->with('google')->twice()->andReturn($provider);

        $response = $this->withSession(['url.intended' => route('seo.privacy-center')])->get(route('auth.google.callback'));
        $response->assertRedirect(route('converter.index'));
        $response->assertSessionMissing('url.intended');
        $this->assertDatabaseCount('legal_acceptances', 1);
        $this->assertAuthenticated();

        $this->assertDatabaseHas('users', [
            'email' => 'google.buyer@example.com',
            'google_id' => 'google-uid-999',
        ]);
        $user = User::query()->where('google_id', 'google-uid-999')->firstOrFail();
        $this->assertFalse($user->legal_registration_pending);
        $this->assertSame('https://lh3.googleusercontent.com/a/test-avatar', $user->google_avatar_url);
        $this->get(route('converter.index'))->assertOk()->assertSee('https://lh3.googleusercontent.com/a/test-avatar')->assertSee('referrerpolicy="no-referrer"', false);
        $user->forceFill(['legal_registration_pending' => true])->save();
        $this->post(route('logout'));
        $this->withSession(['url.intended' => route('wallet.index')])->get(route('auth.google.callback'))->assertRedirect(route('converter.index'));
        $this->assertAuthenticatedAs($user);
        $this->assertDatabaseCount('legal_acceptances', 1);
        $this->assertSame(1, User::query()->where('google_id', 'google-uid-999')->count());
    }

    public function test_telegram_login_widget_hmac_sha256_valid_and_invalid_signatures(): void
    {
        $botToken = '987654321:AAFakeTelegramBotTokenForHmacTesting';
        config(['services.telegram.bot_token' => $botToken]);

        $authData = [
            'id' => '555000111',
            'first_name' => 'Lan',
            'last_name' => 'Pham',
            'username' => 'lanpham_vn',
            'photo_url' => 'https://t.me/i/userpic/320/test.jpg',
            'auth_date' => (string) time(),
        ];

        // 1. Invalid signature must fail
        $this->get(route('auth.telegram.callback', [...$authData, 'hash' => str_repeat('a', 64)]))
            ->assertRedirect(route('login'))
            ->assertSessionHas('error');
        $this->assertGuest();

        // 2. Expired auth_date (>24h) even with valid hash must fail
        $staleData = [...$authData, 'auth_date' => (string) (time() - 90000)];
        $staleData['hash'] = $this->signTelegramWidget($staleData, $botToken);
        $this->get(route('auth.telegram.callback', $staleData))
            ->assertRedirect(route('login'));
        $this->assertGuest();

        // 3. Valid HMAC-SHA256 creates Telegram-first user and authenticates
        $validPayload = [...$authData, 'hash' => $this->signTelegramWidget($authData, $botToken)];
        $this->get(route('auth.telegram.callback', $validPayload))->assertOk()->assertSee('Xác nhận Telegram');
        $this->assertGuest();
        $intent = session('auth.telegram_payload.intent');
        $this->post(route('auth.telegram.confirm'), ['intent' => $intent])->assertRedirect(route('converter.index'));
        $this->assertDatabaseCount('legal_acceptances', 1);

        $this->assertAuthenticated();
        $user = User::query()->where('telegram_id', 555000111)->firstOrFail();
        $this->assertSame('Lan Pham', $user->name);
        $this->assertSame('lanpham_vn', $user->telegram_username);
        $this->assertSame('https://t.me/i/userpic/320/test.jpg', $user->telegram_avatar_url);
        $this->get(route('converter.index'))->assertOk()->assertSee('https://t.me/i/userpic/320/test.jpg');
        $this->assertNull($user->email);
        $this->assertNull($user->getAuthPassword());
    }

    public function test_telegram_magic_link_is_single_use_and_rejects_expired_or_wrong_purpose(): void
    {
        $user = User::factory()->create([
            'email' => null,
            'password' => null,
            'telegram_id' => 777123456,
        ]);

        // Wrong purpose token (link_telegram instead of magic_login) rejected
        $linkToken = TelegramLinkToken::issue($user, TelegramLinkToken::PURPOSE_LINK_TELEGRAM, 10);
        $this->get(route('auth.telegram.magic', $linkToken->plainToken))
            ->assertRedirect(route('login'))
            ->assertSessionHas('error');
        $this->assertGuest();

        // Expired magic_login token rejected
        $expired = TelegramLinkToken::create([
            'token' => bin2hex(random_bytes(16)),
            'user_id' => $user->id,
            'purpose' => TelegramLinkToken::PURPOSE_MAGIC_LOGIN,
            'expires_at' => now()->subMinute(),
        ]);
        $this->get(route('auth.telegram.magic', $expired->token))
            ->assertRedirect(route('login'));
        $this->assertGuest();

        // Valid magic_login token logs in once and cannot be reused
        $valid = TelegramLinkToken::issue($user, TelegramLinkToken::PURPOSE_MAGIC_LOGIN, 10);
        $this->get(route('auth.telegram.magic', $valid->plainToken))->assertOk()->assertSee('Xác nhận Telegram');
        $this->assertGuest();
        $this->assertNull($valid->fresh()->used_at);
        $this->post(route('auth.telegram.magic.confirm', $valid->plainToken))->assertRedirect(route('converter.index'));
        $this->assertAuthenticatedAs($user);
        $this->assertNotNull($valid->fresh()->used_at);

        // Logout & replay same token -> rejected
        $this->post(route('logout'));
        $this->get(route('auth.telegram.magic', $valid->plainToken))
            ->assertRedirect(route('login'))
            ->assertSessionHas('error');
        $this->assertGuest();
    }

    public function test_orders_page_and_ajax_status_filter_isolate_user_orders(): void
    {
        $this->get(route('orders.index'))->assertRedirect(route('login'));

        AppSetting::current()->update([
            'last_reconciled_at' => now()->subHours(2),
            'support_url' => 'https://t.me/support_demo',
        ]);

        $alice = User::factory()->create();
        $bob = User::factory()->create();

        CashbackOrder::create([
            'unique_item_key' => 'ORD1-ITEM1',
            'user_id' => $alice->id,
            'order_id' => 'ORD1',
            'item_id' => 'ITEM1',
            'item_name' => 'Tai nghe Bluetooth Alice',
            'shopee_status' => 'Pending',
            'payout_status' => CashbackOrder::PAYOUT_PENDING,
            'order_amount_vnd' => 300000,
            'net_commission_vnd' => 20000,
            'cashback_rate_percent' => 70,
            'cashback_amount_vnd' => 14000,
            'ordered_at' => now()->subDay(),
        ]);

        CashbackOrder::create([
            'unique_item_key' => 'ORD2-ITEM2',
            'user_id' => $alice->id,
            'order_id' => 'ORD2',
            'item_id' => 'ITEM2',
            'item_name' => 'Bàn phím cơ Alice',
            'shopee_status' => 'Completed',
            'payout_status' => CashbackOrder::PAYOUT_UNLOCKED,
            'order_amount_vnd' => 900000,
            'net_commission_vnd' => 60000,
            'cashback_rate_percent' => 70,
            'cashback_amount_vnd' => 42000,
            'unlocked_amount_vnd' => 42000,
            'ordered_at' => now()->subHours(5),
        ]);

        CashbackOrder::create([
            'unique_item_key' => 'ORD3-ITEM3',
            'user_id' => $bob->id,
            'order_id' => 'ORD3',
            'item_id' => 'ITEM3',
            'item_name' => 'Đơn bí mật của Bob',
            'shopee_status' => 'Completed',
            'payout_status' => CashbackOrder::PAYOUT_UNLOCKED,
            'order_amount_vnd' => 500000,
            'net_commission_vnd' => 30000,
            'cashback_rate_percent' => 70,
            'cashback_amount_vnd' => 21000,
        ]);

        $this->actingAs($alice)
            ->get(route('orders.index'))
            ->assertOk()
            ->assertSee('Cập nhật đối soát lúc')
            ->assertSee('Tai nghe Bluetooth Alice')
            ->assertSee('Bàn phím cơ Alice')
            ->assertDontSee('Đơn bí mật của Bob');

        $this->get(route('profile.edit', ['section' => 'personal']))->assertOk()->assertSee("u{$alice->id}");

        // AJAX partial filter for unlocked orders only
        $this->actingAs($alice)
            ->withHeader('X-Requested-With', 'XMLHttpRequest')
            ->get(route('orders.index', ['status' => 'unlocked', 'partial' => 1]))
            ->assertOk()
            ->assertSee('Bàn phím cơ Alice')
            ->assertDontSee('Tai nghe Bluetooth Alice');
    }

    public function test_partial_frontend_filters_fall_back_for_array_inputs(): void
    {
        $this->actingAs(User::factory()->create());

        $this->withHeader('X-Requested-With', 'XMLHttpRequest')
            ->get(route('orders.index', ['status' => ['unlocked'], 'partial' => 1]))
            ->assertOk()
            ->assertSee('Chưa có đơn hàng')
            ->assertDontSee('<html', false);

        $this->withHeader('X-Requested-With', 'XMLHttpRequest')
            ->get(route('wallet.index', ['tab' => ['withdrawals'], 'partial' => 1]))
            ->assertOk()
            ->assertSee('giao dịch')
            ->assertDontSee('<html', false);
    }

    public function test_wallet_page_progress_bar_withdrawal_submission_and_ajax_tabs(): void
    {
        $this->get(route('wallet.index'))->assertRedirect(route('login'));

        AppSetting::current()->update(['telegram_bot_token' => 'fixture-token', 'telegram_bot_username' => 'FixtureBot']);
        $member = User::factory()->create([
            'telegram_id' => 123456789,
            'pending_balance' => 25000,
            'available_balance' => 75000,
            'bank_code' => 'VCB',
            'bank_account_number' => '0123456789',
            'bank_account_name' => 'NGUYEN VAN DAT',
        ]);

        $this->actingAs($member)
            ->get(route('wallet.index'))
            ->assertOk()
            ->assertSee('75.000đ')
            ->assertSee('25.000đ')
            ->assertSee('Mốc rút tiền lần đầu: 50.000đ');

        // Attempt withdrawal below 50k first-withdrawal minimum -> rejected
        $this->actingAs($member)
            ->postJson(route('wallet.preview'), [
                'amount_vnd' => 20000,
                'bank_code' => 'VCB',
                'bank_account_number' => '0123456789',
                'bank_account_name' => 'Nguyễn Văn An',
            ])
            ->assertUnprocessable()->assertJsonValidationErrors('amount_vnd');

        // Valid 50k withdrawal -> creates pending withdrawal, holds balance, normalizes name & saves bank info
        $preview = $this->actingAs($member)
            ->postJson(route('wallet.preview'), [
                'amount_vnd' => 50000,
                'bank_code' => 'VCB',
                'bank_account_number' => '0123 456 789',
                'bank_account_name' => 'Nguyễn Văn Đạt',
                'save_bank_info' => '1',
            ])
            ->assertOk()->json();
        Queue::fake([SendTelegramMessageJob::class]);
        $this->withCredentials()->withCookie(config('session.cookie'), session()->getId());
        $this->postJson(route('wallet.withdraw.otp'), ['method' => 'telegram', 'confirmation' => $preview['token']])->assertOk();
        $job = Queue::pushed(SendTelegramMessageJob::class)->sole();
        $this->assertSame(1, preg_match('/<b>(\d{6})<\/b>/', $job->htmlMessage, $matches));
        $otp = $matches[1];
        $this->assertNotNull($otp);
        $this->postJson(route('wallet.withdraw'), ['method' => 'telegram', 'confirmation' => $preview['token'], 'otp' => $otp])->assertOk()->assertJsonPath('status', 'pending');

        $member->refresh();
        $this->assertSame(25000, (int) $member->available_balance);
        $this->assertSame('VCB', $member->bank_code);
        $this->assertSame('0123456789', $member->bank_account_number);
        $this->assertSame('NGUYEN VAN DAT', $member->bank_account_name);

        $this->assertDatabaseHas('withdrawals', [
            'user_id' => $member->id,
            'amount_vnd' => 50000,
            'bank_code' => 'VCB',
            'status' => Withdrawal::STATUS_PENDING,
        ]);

        $this->assertDatabaseHas('wallet_transactions', [
            'user_id' => $member->id,
            'type' => WalletTransaction::TYPE_WITHDRAWAL_HOLD,
            'amount_vnd' => -50000,
        ]);

        $this->assertSame('NGUYEN VAN DAT', $member->withdrawals()->firstOrFail()->bank_account_name);

        // AJAX partials for ledger and withdrawals tabs
        $this->actingAs($member)
            ->withHeader('X-Requested-With', 'XMLHttpRequest')
            ->get(route('wallet.index', ['tab' => 'ledger', 'partial' => 1]))
            ->assertOk()
            ->assertSee('-50.000đ');

        $this->actingAs($member)
            ->withHeader('X-Requested-With', 'XMLHttpRequest')
            ->get(route('wallet.index', ['tab' => 'withdrawals', 'partial' => 1]))
            ->assertOk()
            ->assertSee('•••• 6789')->assertDontSee('0123456789');
    }

    public function test_withdrawal_cannot_bypass_saved_bank_and_cooldown(): void
    {
        $member = User::factory()->create([
            'available_balance' => 100000,
            'bank_code' => 'TCB',
            'bank_account_number' => '1900112233',
            'bank_account_name' => 'TRAN VAN A',
        ]);

        $this->actingAs($member);
        $this->postJson(route('wallet.preview'), [
            'amount_vnd' => 50000,
            'bank_code' => 'MB',
            'bank_account_number' => '9988776655',
            'bank_account_name' => 'Lê Thị B',
            'save_bank_info' => '0',
        ])
            ->assertUnprocessable()->assertJsonValidationErrors('bank_code');
        $this->assertDatabaseCount('withdrawals', 0);

        // Existing saved user bank profile remains completely untouched
        $member->refresh();
        $this->assertSame('TCB', $member->bank_code);
        $this->assertSame('1900112233', $member->bank_account_number);
        $this->assertSame('TRAN VAN A', $member->bank_account_name);
    }

    public function test_profile_bank_and_connections_require_scoped_reauthentication(): void
    {
        $this->get(route('profile.edit'))->assertRedirect(route('login'));
        AppSetting::current()->update(['telegram_bot_username' => 'HoanTienBot', 'profile_reauth_required' => true]);
        $user = User::factory()->create(['available_balance' => 100000]);
        $this->actingAs($user)->get(route('profile.edit'))->assertOk()->assertSee('Hồ sơ cá nhân');
        $bank = ['bank_code' => 'MB', 'bank_account_number' => '8888 9999 00', 'bank_account_name' => 'Trần Thị Hồng', 'confirmed' => true];
        $this->putJson(route('profile.bank.update'), $bank)->assertUnprocessable()->assertJsonValidationErrors('reauth');
        app(ProfileSecurity::class)->grant(request(), 'bank');
        $this->putJson(route('profile.bank.update'), $bank)->assertOk();
        $this->assertSame('8888999900', $user->fresh()->bank_account_number);
        $this->get(route('profile.edit', ['section' => 'bank']))->assertOk()->assertSee('MBBank (MB)')->assertSee('TRAN THI HONG')->assertDontSee('8888999900');
        $this->postJson(route('profile.telegram.link'))->assertUnprocessable();
        $this->postJson(route('profile.reauth'), ['scope' => 'connections', 'current_password' => 'password'])->assertOk();
        $link = $this->postJson(route('profile.telegram.link'))->assertOk()->json('telegram_url');
        $token = TelegramLinkToken::query()->where('user_id', $user->id)->where('purpose', TelegramLinkToken::PURPOSE_LINK_TELEGRAM)->firstOrFail();
        $this->assertStringStartsWith('https://t.me/HoanTienBot?start=link_', $link);
        $this->assertSame($token->id, TelegramLinkToken::findValid(substr($link, strlen('https://t.me/HoanTienBot?start=link_')), TelegramLinkToken::PURPOSE_LINK_TELEGRAM)?->id);
        $this->putJson(route('profile.account.update'), ['name' => 'Tên mới', 'email' => 'other@example.com'])->assertUnprocessable();
        $this->putJson(route('profile.account.update'), ['name' => 'Tên mới'])->assertOk();
        $this->assertSame('Tên mới', $user->fresh()->name);
    }

    public function test_auth_and_account_vietnamese_validation_and_edge_cases(): void
    {
        AppSetting::current()->update([
            'support_url' => '',
            'telegram_bot_username' => 'HoanTienBot',
            'profile_reauth_required' => true,
        ]);

        // Forgot password falls back to contact route when support_url is empty string
        $this->get(route('password.request'))
            ->assertOk()
            ->assertSee('href="'.route('seo.contact').'"', false);

        // Register returns Vietnamese message when accept_terms is missing and exposes data-auth-field contract
        $this->get(route('register'))
            ->assertOk()
            ->assertSee('data-auth-field="accept_terms"', false)
            ->assertSee('id="accept-terms-error"', false);

        $fixturePass = str_repeat('a', 6).'12';

        $this->postJson(route('register.store'), [
            'document_id' => LegalDocument::current('terms')->id,
            'name' => 'Nguyễn An',
            'email' => 'an@example.test',
            'password' => $fixturePass,
            'password_confirmation' => $fixturePass,
        ])->assertUnprocessable()
            ->assertJsonPath('errors.accept_terms.0', 'Vui lòng đồng ý với Điều khoản sử dụng để tiếp tục.');

        // Profile bank validation uses Vietnamese messages and splits account name vs account number errors
        $user = User::factory()->create(['available_balance' => 100000]);
        $this->actingAs($user);
        app(ProfileSecurity::class)->grant(request(), 'bank');

        $this->putJson(route('profile.bank.update'), [
            'bank_code' => 'VCB',
            'bank_account_number' => '12345678',
            'bank_account_name' => '123456',
            'confirmed' => true,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('bank_account_name')
            ->assertJsonMissingValidationErrors('bank_account_number');

        // Pending Telegram link stays visible across repeated check refreshes until consumed
        app(ProfileSecurity::class)->grant(request(), 'connections');
        $linkUrl = $this->postJson(route('profile.telegram.link'))->assertOk()->json('telegram_url');
        $this->get(route('profile.edit', ['section' => 'connections']))->assertOk()->assertSee($linkUrl, false);
        $this->withHeader('X-Requested-With', 'XMLHttpRequest')
            ->get(route('profile.edit', ['section' => 'connections', 'partial' => 1]))
            ->assertOk()
            ->assertSee($linkUrl, false)
            ->assertDontSee('data-profile-root', false);
    }

    public function test_telegram_only_user_linking_google_populates_verified_email_for_password_setup(): void
    {
        config([
            'services.google.client_id' => 'test-google-id',
            'services.google.client_secret' => 'test-google-secret',
        ]);

        $user = User::factory()->create([
            'email' => null,
            'email_verified_at' => null,
            'password' => null,
            'telegram_id' => 998877665,
        ]);

        $socialiteUser = Mockery::mock(\Laravel\Socialite\Two\User::class);
        $socialiteUser->shouldReceive('getRaw')->andReturn(['email_verified' => true, 'picture' => 'https://lh3.googleusercontent.com/a/tg-linked']);
        $socialiteUser->shouldReceive('getId')->andReturn('google-uid-tg-link');
        $socialiteUser->shouldReceive('getEmail')->andReturn('tg.linked@example.com');
        $socialiteUser->shouldReceive('getName')->andReturn('TG Linked');
        $socialiteUser->shouldReceive('getNickname')->andReturn('tglinked');

        $provider = Mockery::mock(SocialiteProvider::class);
        $provider->shouldReceive('user')->once()->andReturn($socialiteUser);
        Socialite::shouldReceive('driver')->with('google')->once()->andReturn($provider);

        $this->actingAs($user);
        $this->get(route('profile.edit', ['section' => 'connections']))->assertOk();
        app(ProfileSecurity::class)->grant(request(), 'connections');
        $this->withSession([
            'profile.google_flow' => [
                'user' => $user->id,
                'mode' => 'link',
                'expires' => now()->addMinutes(5)->timestamp,
            ],
        ])->get(route('auth.google.callback'))
            ->assertRedirect(route('profile.edit', ['section' => 'connections']));

        $fresh = $user->fresh();
        $this->assertSame('google-uid-tg-link', $fresh->google_id);
        $this->assertSame('tg.linked@example.com', $fresh->email);
        $this->assertNotNull($fresh->email_verified_at);
    }

    public function test_withdrawal_detail_stages_and_withdraw_checklist_contracts(): void
    {
        $user = User::factory()->create(['available_balance' => 10000]);
        $withdrawal = Withdrawal::create([
            'user_id' => $user->id,
            'amount_vnd' => 50000,
            'fee_vnd' => 0,
            'net_amount_vnd' => 50000,
            'bank_code' => 'VCB',
            'bank_account_number' => '0123456789',
            'bank_account_name' => 'NGUYEN VAN AN',
            'transfer_code' => 'RT9999999999',
            'status' => Withdrawal::STATUS_REJECTED,
            'admin_note' => 'Sai tên chủ tài khoản',
            'processed_at' => now(),
        ]);

        $this->actingAs($user)
            ->get(route('wallet.withdrawal', $withdrawal->id))
            ->assertOk()
            ->assertSee('data-detail-heading="Chi tiết yêu cầu rút tiền"', false)
            ->assertSee('data-stage="failed"', false)
            ->assertSee('aria-label="Hiện số tài khoản"', false);

        $this->actingAs($user)
            ->get(route('wallet.form'))
            ->assertOk()
            ->assertSee('Điều kiện rút tiền')
            ->assertSee('withdrawal-checklist', false)
            ->assertSee('Tạo link hoàn tiền');
    }

    public function test_safe_monetization_defaults_return_404_when_off_and_keep_clean_nav_home_wallet_register_and_headers(): void
    {
        $settings = AppSetting::current(fresh: true);

        // Fresh default flags are strictly false
        $this->assertFalse($settings->isReferralEnabled());
        $this->assertFalse($settings->isReferralActivationBonusEnabled());
        $this->assertFalse($settings->isVipEnabled());
        $this->assertFalse($settings->isVipWalletConversionEnabled());
        $this->assertFalse($settings->isVipVietQrEnabled());
        $this->assertFalse($settings->isPromoCodesEnabled());
        $this->assertFalse($settings->isFlashDealsEnabled());
        $this->assertFalse($settings->isMissionsEnabled());
        $this->assertFalse($settings->isShareCardsEnabled());

        // Turn flags ON then verify resetSectionToDefaults() restores every flag safely back to false
        $settings->applySectionPayload('referral', [
            'referral_enabled' => true,
            'referral_activation_bonus_enabled' => true,
        ]);
        $settings->applySectionPayload('vip_membership', [
            'vip_enabled' => true,
            'vip_wallet_conversion_enabled' => true,
            'vip_vietqr_enabled' => true,
            'vip_receiving_bank_code' => 'VCB',
            'vip_receiving_bank_account' => '102030405060',
            'vip_receiving_bank_name' => 'CONG TY HOAN TIEN',
        ]);
        $settings->applySectionPayload('promotions_missions', [
            'promo_codes_enabled' => true,
            'flash_deals_enabled' => true,
            'missions_enabled' => true,
            'share_cards_enabled' => true,
        ]);

        foreach (['referral', 'vip_membership', 'promotions_missions'] as $section) {
            AppSetting::current(fresh: true)->resetSectionToDefaults($section);
        }

        $reset = AppSetting::current(fresh: true);
        $this->assertFalse($reset->isReferralEnabled());
        $this->assertFalse($reset->isReferralActivationBonusEnabled());
        $this->assertFalse($reset->isVipEnabled());
        $this->assertFalse($reset->isVipWalletConversionEnabled());
        $this->assertFalse($reset->isVipVietQrEnabled());
        $this->assertFalse($reset->isPromoCodesEnabled());
        $this->assertFalse($reset->isFlashDealsEnabled());
        $this->assertFalse($reset->isMissionsEnabled());
        $this->assertFalse($reset->isShareCardsEnabled());

        // Seed an active FlashCampaign to prove `/` NEVER shows a flash banner
        FlashCampaign::query()->create([
            'title' => 'Flash Should Not Show On Home',
            'slug' => 'flash-not-on-home',
            'boost_percent' => 5,
            'starts_at' => now()->subHour(),
            'ends_at' => now()->addHours(2),
            'is_active' => true,
        ]);

        // Guest: 404 on /vip, /moi-ban, /nhiem-vu when OFF
        $this->get('/vip')->assertNotFound();
        $this->get('/moi-ban')->assertNotFound();
        $this->get('/nhiem-vu')->assertNotFound();

        // Guest /: exact 7 links in desktop-nav (no VIP, no Giới thiệu), 3-pillar trust strip, no flash banner, no empty img src, no X-Powered-By
        $guestHome = $this->get(route('converter.index'))->assertOk();
        $guestHome->assertHeaderMissing('X-Powered-By');
        $guestHtml = (string) $guestHome->getContent();
        $this->assertSame(1, preg_match('~<nav aria-label="Điều hướng chính" class="desktop-nav">(.*?)</nav>~s', $guestHtml, $guestNav));
        $this->assertSame(7, preg_match_all('~<a\b~', $guestNav[1]));
        $this->assertStringNotContainsString('VIP', $guestNav[1]);
        $this->assertStringNotContainsString('Giới thiệu', $guestNav[1]);
        $this->assertStringContainsString('Miễn phí 100%, không thu phí ẩn', $guestHtml);
        $this->assertStringContainsString('Rút về ngân hàng 0đ phí', $guestHtml);
        $this->assertStringContainsString('Giữ nguyên giá &amp; voucher mua sắm', $guestHtml);
        $this->assertStringNotContainsString('growth-flash-banner', $guestHtml);
        $this->assertStringNotContainsString('<img src=""', $guestHtml);
        $this->assertDoesNotMatchRegularExpression('/<img\b[^>]*\bsrc=""/i', $guestHtml);

        // Guest /register: no unsolicited referral input when referral is OFF
        $this->get(route('register'))
            ->assertOk()
            ->assertHeaderMissing('X-Powered-By')
            ->assertDontSee('register_referral_code', false)
            ->assertDontSee('auth-ref-disclosure', false)
            ->assertDontSee('name="referral_code"', false);

        // Member: 404 on /vip, /moi-ban, /nhiem-vu when OFF; exact 5 links in desktop-nav; clean /wallet
        $member = User::factory()->acceptedTerms()->create(['is_admin' => false, 'available_balance' => 80_000]);
        $this->actingAs($member)->get('/vip')->assertNotFound();
        $this->actingAs($member)->get('/moi-ban')->assertNotFound();
        $this->actingAs($member)->get('/nhiem-vu')->assertNotFound();

        $memberHtml = (string) $this->actingAs($member)->get(route('converter.index'))->assertOk()->getContent();
        $this->assertSame(1, preg_match('~<nav aria-label="Điều hướng chính" class="desktop-nav">(.*?)</nav>~s', $memberHtml, $memberNav));
        $this->assertSame(5, preg_match_all('~<a\b~', $memberNav[1]));
        $this->assertStringNotContainsString('VIP', $memberNav[1]);
        $this->assertStringNotContainsString('Giới thiệu', $memberNav[1]);

        $walletHtml = (string) $this->actingAs($member)->get(route('wallet.index'))->assertOk()->getContent();
        $this->assertStringNotContainsString('growth-wallet-strip', $walletHtml);
        $this->assertStringNotContainsString('Đổi số dư nâng cấp VIP', $walletHtml);
        $this->assertStringNotContainsString('value="referral_credit"', $walletHtml);
        $this->assertStringNotContainsString('value="promo_bonus_credit"', $walletHtml);
        $this->assertStringNotContainsString('value="wallet_credit_spend"', $walletHtml);
    }

    public function test_register_referral_disclosure_validates_invalid_code_and_preserves_first_touch_cookie_over_ref_query(): void
    {
        AppSetting::current(fresh: true)->applySectionPayload('referral', [
            'referral_enabled' => true,
            'referral_attribution_mode' => 'first_touch',
        ]);

        // 1) Direct /register renders collapsed <details class="auth-ref-disclosure"> (NOT open)
        $directHtml = (string) $this->get(route('register'))->assertOk()->getContent();
        $this->assertStringContainsString('<details class="auth-ref-disclosure" >', $directHtml);
        $this->assertStringNotContainsString('<details class="auth-ref-disclosure" open', $directHtml);

        // 2) Submitting an invalid referral code returns inline validation error & does not register
        $terms = LegalDocument::current('terms');
        $this->post(route('register.store'), [
            'accept_terms' => '1',
            'document_id' => $terms->id,
            'name' => 'Invalid Ref User',
            'email' => 'invalid-ref@example.test',
            'password' => 'StrongPassphrase42!',
            'password_confirmation' => 'StrongPassphrase42!',
            'referral_code' => 'NOEXIST99',
        ])->assertSessionHasErrors('referral_code');

        $this->assertDatabaseMissing('users', ['email' => 'invalid-ref@example.test']);

        // 3) first_touch cookie A must NEVER be overridden by ?ref=B on /register
        $this->flushSession();
        $referrerA = User::factory()->create();
        $referrerB = User::factory()->create();

        $payloadA = [
            'referrer_id' => $referrerA->id,
            'code' => $referrerA->referral_code,
            'click_id' => null,
            'landed_at' => now()->timestamp,
            'expires_at' => now()->addDays(10)->timestamp,
        ];

        $this->withCookie(ReferralService::ATTR_COOKIE, json_encode($payloadA, JSON_THROW_ON_ERROR))
            ->get(route('register', ['ref' => $referrerB->referral_code]))
            ->assertOk()
            ->assertSee($referrerA->referral_code)
            ->assertSee('value="'.$referrerA->referral_code.'"', false)
            ->assertDontSee('value="'.$referrerB->referral_code.'"', false);
    }

    /**
     * @param  array<string, string>  $data
     */
    private function signTelegramWidget(array $data, string $botToken): string
    {
        $filtered = array_filter($data, static fn ($v, $k) => $k !== 'hash' && $v !== '', ARRAY_FILTER_USE_BOTH);
        ksort($filtered);
        $lines = [];
        foreach ($filtered as $k => $v) {
            $lines[] = "{$k}={$v}";
        }

        return hash_hmac('sha256', implode("\n", $lines), hash('sha256', $botToken, true));
    }
}
