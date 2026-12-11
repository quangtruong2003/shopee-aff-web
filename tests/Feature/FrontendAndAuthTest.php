<?php

namespace Tests\Feature;

use App\Models\AffiliateAccount;
use App\Models\AppSetting;
use App\Models\CashbackOrder;
use App\Models\ConvertedLink;
use App\Models\TelegramLinkToken;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Models\Withdrawal;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Socialite\Contracts\Provider as SocialiteProvider;
use Laravel\Socialite\Contracts\User as SocialiteUserContract;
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
            ->assertSee('3 bước nhận hoàn tiền Shopee')
            ->assertSee('Câu hỏi thường gặp')
            ->assertSee('Mở Bot @ShopeeHoanTienBot')
            ->assertDontSee('Tùy chỉnh Sub ID tracking');
    }

    public function test_member_home_shows_wallet_summary_recent_links_and_hides_sub_ids(): void
    {
        AffiliateAccount::create([
            'name' => 'Main Affiliate',
            'affiliate_id' => '17300001111',
            'default_sub2' => 'cb',
            'default_sub3' => 'web',
            'is_active' => true,
        ]);

        $member = User::factory()->create([
            'is_admin' => false,
            'pending_balance' => 35000,
            'available_balance' => 62000,
        ]);

        $home = $this->actingAs($member)->get(route('converter.index'));
        $home->assertOk()
            ->assertSee('Tóm tắt ví hoàn tiền')
            ->assertSee('5 link đổi gần nhất')
            ->assertSee('62.000đ')
            ->assertSee('35.000đ')
            ->assertDontSee('70%')
            ->assertDontSee('Tùy chỉnh Sub ID tracking');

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
        $this->assertSame("u{$member->id}-cb-web-c{$link->id}", $link->sub_id);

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
            ->assertSee('Tùy chỉnh Sub ID tracking');

        $this->actingAs($admin)
            ->postJson(route('converter.convert'), [
                'input' => 'https://shopee.vn/product/100/200',
                'sub_ids' => ['kol1', 'flash', 'web'],
            ])
            ->assertOk()
            ->assertJson([
                'ok' => true,
                'sub_id' => 'kol1-flash-web',
            ]);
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
            ->assertDontSee('Đăng ký nhanh với Google')
            ->assertDontSee('telegram-widget.js');

        // Enable both providers -> buttons/widget appear
        config([
            'services.google.client_id' => 'google-client-id',
            'services.google.client_secret' => 'google-secret',
            'services.telegram.bot_token' => '123456:TEST_BOT_TOKEN',
            'services.telegram.bot_username' => 'HoanTienTestBot',
        ]);
        AppSetting::current()->update(['telegram_bot_username' => 'HoanTienTestBot']);

        $this->get(route('login'))
            ->assertOk()
            ->assertSee('Tiếp tục với Google')
            ->assertSee('data-telegram-login="HoanTienTestBot"', false);
    }

    public function test_email_password_register_login_and_logout_flow(): void
    {
        $register = $this->post(route('register.store'), [
            'name' => 'Nguyễn Minh Khôi',
            'email' => 'khoi@example.com',
            'password' => 'SecretPass123',
            'password_confirmation' => 'SecretPass123',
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
            'password' => 'SecretPass123',
        ])->assertRedirect(route('converter.index'));
        $this->assertAuthenticated();
    }

    public function test_google_oauth_mocked_socialite_creates_and_links_accounts(): void
    {
        config([
            'services.google.client_id' => 'test-google-id',
            'services.google.client_secret' => 'test-google-secret',
        ]);

        $socialiteUser = Mockery::mock(SocialiteUserContract::class);
        $socialiteUser->shouldReceive('getId')->andReturn('google-uid-999');
        $socialiteUser->shouldReceive('getEmail')->andReturn('google.buyer@example.com');
        $socialiteUser->shouldReceive('getName')->andReturn('Google Buyer');
        $socialiteUser->shouldReceive('getNickname')->andReturn('gbuyer');

        $provider = Mockery::mock(SocialiteProvider::class);
        $provider->shouldReceive('user')->once()->andReturn($socialiteUser);

        Socialite::shouldReceive('driver')->with('google')->once()->andReturn($provider);

        $response = $this->get(route('auth.google.callback'));
        $response->assertRedirect(route('converter.index'));
        $this->assertAuthenticated();

        $this->assertDatabaseHas('users', [
            'email' => 'google.buyer@example.com',
            'google_id' => 'google-uid-999',
        ]);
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
        $this->get(route('auth.telegram.callback', $validPayload))
            ->assertRedirect(route('converter.index'));

        $this->assertAuthenticated();
        $user = User::query()->where('telegram_id', 555000111)->firstOrFail();
        $this->assertSame('Lan Pham', $user->name);
        $this->assertSame('lanpham_vn', $user->telegram_username);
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
        $this->get(route('auth.telegram.magic', $linkToken->token))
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
        $this->get(route('auth.telegram.magic', $valid->token))
            ->assertRedirect(route('converter.index'));
        $this->assertAuthenticatedAs($user);
        $this->assertNotNull($valid->fresh()->used_at);

        // Logout & replay same token -> rejected
        $this->post(route('logout'));
        $this->get(route('auth.telegram.magic', $valid->token))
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
            ->assertSee("u{$alice->id}")
            ->assertSee('Tai nghe Bluetooth Alice')
            ->assertSee('Bàn phím cơ Alice')
            ->assertDontSee('Đơn bí mật của Bob');

        // AJAX partial filter for unlocked orders only
        $this->actingAs($alice)
            ->get(route('orders.index', ['status' => 'unlocked', 'partial' => 1]))
            ->assertOk()
            ->assertSee('Bàn phím cơ Alice')
            ->assertDontSee('Tai nghe Bluetooth Alice');
    }

    public function test_partial_frontend_filters_fall_back_for_array_inputs(): void
    {
        $this->actingAs(User::factory()->create());

        $this->get(route('orders.index', ['status' => ['unlocked'], 'partial' => 1]))
            ->assertOk()
            ->assertSee('Chưa có đơn hàng')
            ->assertDontSee('<html', false);

        $this->get(route('wallet.index', ['tab' => ['withdrawals'], 'partial' => 1]))
            ->assertOk()
            ->assertSee('giao dịch')
            ->assertDontSee('<html', false);
    }

    public function test_wallet_page_progress_bar_withdrawal_submission_and_ajax_tabs(): void
    {
        $this->get(route('wallet.index'))->assertRedirect(route('login'));

        $member = User::factory()->create([
            'pending_balance' => 25000,
            'available_balance' => 75000,
        ]);

        $this->actingAs($member)
            ->get(route('wallet.index'))
            ->assertOk()
            ->assertSee('75.000đ')
            ->assertSee('25.000đ')
            ->assertSee('Mốc rút tiền lần đầu: 50.000đ');

        // Attempt withdrawal below 50k first-withdrawal minimum -> rejected
        $this->actingAs($member)
            ->post(route('wallet.withdraw'), [
                'amount_vnd' => 20000,
                'bank_code' => 'VCB',
                'bank_account_number' => '0123456789',
                'bank_account_name' => 'Nguyễn Văn An',
            ])
            ->assertSessionHasErrors('amount_vnd');

        // Valid 50k withdrawal -> creates pending withdrawal, holds balance, normalizes name & saves bank info
        $this->actingAs($member)
            ->post(route('wallet.withdraw'), [
                'amount_vnd' => 50000,
                'bank_code' => 'VCB',
                'bank_account_number' => '0123 456 789',
                'bank_account_name' => 'Nguyễn Văn Đạt',
                'save_bank_info' => '1',
            ])
            ->assertRedirect(route('wallet.index', ['tab' => 'withdrawals']))
            ->assertSessionHas('success');

        $member->refresh();
        $this->assertSame(25000, (int) $member->available_balance);
        $this->assertSame('VCB', $member->bank_code);
        $this->assertSame('0123456789', $member->bank_account_number);
        $this->assertSame('NGUYEN VAN DAT', $member->bank_account_name);

        $this->assertDatabaseHas('withdrawals', [
            'user_id' => $member->id,
            'amount_vnd' => 50000,
            'bank_code' => 'VCB',
            'bank_account_name' => 'NGUYEN VAN DAT',
            'status' => Withdrawal::STATUS_PENDING,
        ]);

        $this->assertDatabaseHas('wallet_transactions', [
            'user_id' => $member->id,
            'type' => WalletTransaction::TYPE_WITHDRAWAL_HOLD,
            'amount_vnd' => -50000,
        ]);

        // AJAX partials for ledger and withdrawals tabs
        $this->actingAs($member)
            ->get(route('wallet.index', ['tab' => 'ledger', 'partial' => 1]))
            ->assertOk()
            ->assertSee('-50.000đ');

        $this->actingAs($member)
            ->get(route('wallet.index', ['tab' => 'withdrawals', 'partial' => 1]))
            ->assertOk()
            ->assertSee('NGUYEN VAN DAT');
    }

    public function test_withdrawal_with_save_bank_info_unchecked_does_not_overwrite_saved_bank_profile(): void
    {
        $member = User::factory()->create([
            'available_balance' => 100000,
            'bank_code' => 'TCB',
            'bank_account_number' => '1900112233',
            'bank_account_name' => 'TRAN VAN A',
        ]);

        $this->actingAs($member)
            ->post(route('wallet.withdraw'), [
                'amount_vnd' => 50000,
                'bank_code' => 'MB',
                'bank_account_number' => '9988776655',
                'bank_account_name' => 'Lê Thị B',
                'save_bank_info' => '0',
            ])
            ->assertRedirect(route('wallet.index', ['tab' => 'withdrawals']))
            ->assertSessionHas('success');

        // Withdrawal uses the submitted bank details
        $this->assertDatabaseHas('withdrawals', [
            'user_id' => $member->id,
            'bank_code' => 'MB',
            'bank_account_number' => '9988776655',
            'bank_account_name' => 'LE THI B',
        ]);

        // Existing saved user bank profile remains completely untouched
        $member->refresh();
        $this->assertSame('TCB', $member->bank_code);
        $this->assertSame('1900112233', $member->bank_account_number);
        $this->assertSame('TRAN VAN A', $member->bank_account_name);
    }

    public function test_profile_updates_vietqr_bank_generates_telegram_deep_link_and_sets_credentials_for_telegram_first_user(): void
    {
        $this->get(route('profile.edit'))->assertRedirect(route('login'));

        AppSetting::current()->update(['telegram_bot_username' => 'HoanTienBot']);

        // Telegram-first user with no email and no password
        $tgUser = User::factory()->create([
            'name' => 'Telegram User',
            'email' => null,
            'password' => null,
            'telegram_id' => null,
        ]);

        $this->actingAs($tgUser)
            ->get(route('profile.edit'))
            ->assertOk()
            ->assertSee('Thiết lập đăng nhập bằng Email');

        // Update VietQR bank info
        $this->actingAs($tgUser)
            ->put(route('profile.bank.update'), [
                'bank_code' => 'MB',
                'bank_account_number' => '8888 9999 00',
                'bank_account_name' => 'Trần Thị Hồng',
            ])
            ->assertRedirect(route('profile.edit'))
            ->assertSessionHas('success');

        $tgUser->refresh();
        $this->assertSame('MB', $tgUser->bank_code);
        $this->assertSame('8888999900', $tgUser->bank_account_number);
        $this->assertSame('TRAN THI HONG', $tgUser->bank_account_name);

        // Profile page renders saved VietQR bank preview card cleanly
        $this->actingAs($tgUser)
            ->get(route('profile.edit'))
            ->assertOk()
            ->assertSee('MBBank (MB)')
            ->assertSee('TRAN THI HONG');

        // Generate Telegram deep-link token
        $linkRes = $this->actingAs($tgUser)
            ->post(route('profile.telegram.link'));
        $linkRes->assertRedirect(route('profile.edit'))
            ->assertSessionHas('telegram_link_url');

        $tokenRecord = TelegramLinkToken::query()
            ->where('user_id', $tgUser->id)
            ->where('purpose', TelegramLinkToken::PURPOSE_LINK_TELEGRAM)
            ->firstOrFail();
        $this->assertSame(
            "https://t.me/HoanTienBot?start=link_{$tokenRecord->token}",
            session('telegram_link_url')
        );

        // Set email & password without requiring current_password
        $this->actingAs($tgUser)
            ->put(route('profile.account.update'), [
                'name' => 'Trần Thị Hồng',
                'email' => 'hong@example.com',
                'password' => 'MyNewPass123',
                'password_confirmation' => 'MyNewPass123',
            ])
            ->assertRedirect(route('profile.edit'))
            ->assertSessionHas('success');

        $tgUser->refresh();
        $this->assertSame('hong@example.com', $tgUser->email);
        $this->assertTrue(Hash::check('MyNewPass123', (string) $tgUser->getAuthPassword()));

        // Now user HAS a password -> changing password with wrong current_password must fail
        $this->actingAs($tgUser)
            ->put(route('profile.account.update'), [
                'name' => 'Trần Thị Hồng',
                'email' => 'hong@example.com',
                'current_password' => 'WrongOldPass',
                'password' => 'AnotherPass456',
                'password_confirmation' => 'AnotherPass456',
            ])
            ->assertSessionHasErrors('current_password');

        // Correct current_password succeeds
        $this->actingAs($tgUser)
            ->put(route('profile.account.update'), [
                'name' => 'Trần Thị Hồng',
                'email' => 'hong@example.com',
                'current_password' => 'MyNewPass123',
                'password' => 'AnotherPass456',
                'password_confirmation' => 'AnotherPass456',
            ])
            ->assertRedirect(route('profile.edit'))
            ->assertSessionHas('success');

        $this->assertTrue(Hash::check('AnotherPass456', (string) $tgUser->fresh()->getAuthPassword()));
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
