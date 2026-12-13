<?php

namespace Tests\Feature;

use App\Filament\Pages\ManageSettings;
use App\Models\AppSetting;
use App\Models\User;
use App\Services\TransactionalEmail;
use Filament\Notifications\Notification;
use Filament\Notifications\NotificationMailbox;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

class AdminIntegrationSettingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_secrets_are_stored_encrypted_in_db_and_override_empty_env(): void
    {
        config([
            'services.telegram.bot_token' => null,
            'services.telegram.bot_username' => null,
            'services.telegram.webhook_secret' => null,
            'services.google.client_id' => null,
            'services.google.client_secret' => null,
        ]);

        $setting = AppSetting::current(fresh: true);
        $setting->update([
            'telegram_bot_token' => '999888:AA_SECRET_TOKEN',
            'telegram_bot_username' => 'MyShopeeBot',
            'telegram_webhook_secret' => 'wh_secret_123456',
            'google_client_id' => 'google-db-client',
            'google_client_secret' => 'google-db-secret',
        ]);

        // Raw DB values must be encrypted ciphertext, never plaintext.
        $raw = DB::table('app_settings')->where('id', $setting->id)->first();
        $this->assertNotSame('999888:AA_SECRET_TOKEN', $raw->telegram_bot_token);
        $this->assertNotSame('wh_secret_123456', $raw->telegram_webhook_secret);
        $this->assertNotSame('google-db-secret', $raw->google_client_secret);

        // Cached AppSetting::current() decrypts cleanly across consecutive calls.
        $first = AppSetting::current();
        $cached = AppSetting::current();
        $this->assertSame('999888:AA_SECRET_TOKEN', $first->effectiveTelegramBotToken());
        $this->assertSame('999888:AA_SECRET_TOKEN', $cached->effectiveTelegramBotToken());
        $this->assertSame('wh_secret_123456', $cached->effectiveTelegramWebhookSecret());
        $this->assertSame('google-db-secret', $cached->effectiveGoogleClientSecret());
        $this->assertTrue($cached->isTelegramWidgetEnabled());
        $this->assertTrue($cached->isGoogleConfigured());

        // Login page automatically enables both Google & Telegram buttons from DB settings.
        $this->get(route('login'))
            ->assertOk()
            ->assertSee('Tiếp tục với Google')
            ->assertSee('data-telegram-login="MyShopeeBot"', false);
    }

    public function test_telegram_webhook_myid_custom_welcome_and_localhost_fallback_work_from_db(): void
    {
        config([
            'app.url' => 'http://localhost:8000',
            'services.telegram.bot_token' => null,
            'services.telegram.webhook_secret' => null,
        ]);

        AppSetting::current(fresh: true)->update([
            'brand_name' => 'CamHoanTien',
            'telegram_bot_token' => '777111:DB_TOKEN',
            'telegram_webhook_secret' => 'db_webhook_secret_99',
            'telegram_welcome_message' => 'Xin chào {name} đến với {brand}! Hoàn {rate} - Mã {code}',
        ]);

        $sentPayloads = [];
        $attempt = 0;

        Http::fake(function ($request) use (&$sentPayloads, &$attempt) {
            if (str_contains($request->url(), '/bot777111:DB_TOKEN/sendMessage')) {
                $attempt++;
                $data = $request->data();
                $sentPayloads[] = $data;

                // Simulate Telegram rejecting localhost inline_keyboard on first attempt.
                if ($attempt === 1 && ! empty($data['reply_markup']['inline_keyboard'])) {
                    return Http::response([
                        'ok' => false,
                        'error_code' => 400,
                        'description' => 'Bad Request: BUTTON_URL_INVALID',
                    ], 400);
                }

                return Http::response(['ok' => true, 'result' => ['message_id' => $attempt]], 200);
            }

            return Http::response(['ok' => true], 200);
        });

        // Wrong secret rejected even though .env secret is null.
        $this->postJson('/api/telegram/webhook', ['update_id' => 1], [
            'X-Telegram-Bot-Api-Secret-Token' => 'wrong',
        ])->assertForbidden();

        // /start uses DB custom welcome + falls back cleanly on localhost BUTTON_URL_INVALID.
        $this->postJson('/api/telegram/webhook', [
            'update_id' => 2,
            'message' => [
                'message_id' => 10,
                'chat' => ['id' => 555001, 'type' => 'private'],
                'from' => ['id' => 555001, 'is_bot' => false, 'first_name' => 'Linh', 'username' => 'linhdev'],
                'text' => '/start',
            ],
        ], [
            'X-Telegram-Bot-Api-Secret-Token' => 'db_webhook_secret_99',
        ])->assertOk();

        $this->assertGreaterThanOrEqual(2, count($sentPayloads));
        $retried = $sentPayloads[1];
        $this->assertStringContainsString('Xin chào Linh đến với <b>CamHoanTien</b>! Hoàn theo điều kiện đơn hàng', $retried['text']);
        $this->assertStringContainsString('http://localhost:8000/wallet', $retried['text']);
        // Localhost URL buttons downgraded to text; only valid callback_data buttons remain in inline_keyboard.
        $remainingButtons = collect($retried['reply_markup']['inline_keyboard'] ?? [])->flatten(1);
        $this->assertTrue($remainingButtons->every(fn (array $btn): bool => ! isset($btn['url'])));

        // /myid replies with user's Telegram ID & tracking code.
        $this->postJson('/api/telegram/webhook', [
            'update_id' => 3,
            'message' => [
                'message_id' => 11,
                'chat' => ['id' => 555001, 'type' => 'private'],
                'from' => ['id' => 555001, 'is_bot' => false, 'first_name' => 'Linh', 'username' => 'linhdev'],
                'text' => '/myid',
            ],
        ], [
            'X-Telegram-Bot-Api-Secret-Token' => 'db_webhook_secret_99',
        ])->assertOk();

        $lastMsg = end($sentPayloads);
        $this->assertStringContainsString('555001', $lastMsg['text']);
        $this->assertStringContainsString('@linhdev', $lastMsg['text']);
    }

    public function test_filament_manage_settings_can_test_bot_sync_commands_and_manage_webhook(): void
    {
        $admin = User::factory()->create(['is_admin' => true, 'telegram_id' => 888999]);
        $this->actingAsVerifiedAdmin($admin);

        AppSetting::current(fresh: true)->update([
            'admin_operational_reauth_required' => true,
            'telegram_bot_token' => '555:LIVE_TOKEN',
            'telegram_webhook_secret' => 'saved_live_secret',
            'telegram_webhook_url' => 'https://hoantien.vn/api/telegram/webhook',
            'brand_name' => 'Stored Brand',
        ]);

        Http::fake([
            'https://api.telegram.org/bot555:LIVE_TOKEN/getMe' => Http::response([
                'ok' => true,
                'result' => ['id' => 555, 'is_bot' => true, 'first_name' => 'CamCash Bot', 'username' => 'CamCashLiveBot'],
            ]),
            'https://api.telegram.org/bot555:LIVE_TOKEN/setMyCommands' => Http::response(['ok' => true, 'result' => true]),
            'https://api.telegram.org/bot555:LIVE_TOKEN/setWebhook' => Http::response(['ok' => true, 'result' => true]),
            'https://api.telegram.org/bot555:LIVE_TOKEN/getWebhookInfo' => Http::response([
                'ok' => true,
                'result' => ['url' => 'https://hoantien.vn/api/telegram/webhook', 'pending_update_count' => 0],
            ]),
            'https://api.telegram.org/bot555:LIVE_TOKEN/deleteWebhook' => Http::response(['ok' => true, 'result' => true]),
        ]);

        $page = Livewire::actingAs($admin, 'admin')
            ->test(ManageSettings::class, ['section' => 'telegram'])
            ->set('data.brand_name', 'Unsaved Brand')
            ->callAction('confirmSettings', arguments: ['operation' => 'testTelegramBot'], data: ['confirmation_password' => 'password'])
            ->assertHasNoActionErrors()
            ->assertSet('data.telegram_bot_username', 'CamCashLiveBot')
            ->callAction('confirmSettings', arguments: ['operation' => 'syncTelegramCommands'], data: ['confirmation_password' => 'password'])
            ->assertHasNoActionErrors()
            ->callAction('confirmSettings', arguments: ['operation' => 'registerTelegramWebhook'], data: ['confirmation_password' => 'password'])
            ->assertHasNoActionErrors()
            ->callAction('confirmSettings', arguments: ['operation' => 'checkTelegramWebhook'], data: ['confirmation_password' => 'password'])
            ->assertHasNoActionErrors()
            ->callAction('confirmSettings', arguments: ['operation' => 'deleteTelegramWebhook'], data: ['confirmation_password' => 'password'])
            ->assertHasNoActionErrors();

        $saved = AppSetting::current(fresh: true);
        // Ops never persist: form writes above must not reach DB until explicit save.
        $this->assertSame('555:LIVE_TOKEN', $saved->effectiveTelegramBotToken());
        $this->assertSame('saved_live_secret', $saved->effectiveTelegramWebhookSecret());
        $this->assertSame('https://hoantien.vn/api/telegram/webhook', $saved->effectiveTelegramWebhookUrl());
        $this->assertSame('Stored Brand', $saved->brand_name);
        $this->assertNull($saved->effectiveTelegramBotUsername());

        // Explicit save persists the form username filled by testTelegramBot.
        $page->callAction('confirmSettings', arguments: ['operation' => 'save'], data: ['confirmation_password' => 'password'])
            ->assertHasNoActionErrors();

        $savedAfterSave = AppSetting::current(fresh: true);
        $this->assertSame('CamCashLiveBot', $savedAfterSave->effectiveTelegramBotUsername());
        $this->assertSame('Stored Brand', $savedAfterSave->brand_name);
    }

    public function test_email_probe_reports_only_the_selected_saved_key_and_sender_result(): void
    {
        config([
            'mail.default' => 'smtp',
            'services.resend.from_address' => 'noreply@example.test',
            'services.resend.backup_from_address' => 'noreply-backup@example.test',
        ]);
        $admin = User::factory()->create(['is_admin' => true]);
        $this->actingAsVerifiedAdmin($admin);
        AppSetting::current(fresh: true)->update([
            'admin_operational_reauth_required' => false,
            'resend_api_keys' => [
                'primary' => ['re_saved_primary_first', 're_saved_primary_second'],
                'backup' => ['re_saved_backup'],
            ],
        ]);
        Cache::forget('email.resend.last_probe');
        Cache::forget('email.resend.last_delivery');
        Http::preventStrayRequests();
        Http::fake([TransactionalEmail::RESEND_ENDPOINT => Http::response([
            'name' => 'validation_error',
            'message' => 'The example.test domain is not verified.',
        ], 403)]);

        $page = Livewire::actingAs($admin, 'admin')
            ->test(ManageSettings::class, ['section' => 'email'])
            ->assertSee('Mailer mặc định: smtp')
            ->assertSee('Key chính #1')
            ->assertSee('Key chính #2')
            ->assertSee('Key dự phòng #1')
            ->set('data.resend_probe_credential', 'primary:1')
            ->callAction('confirmSettings', arguments: ['operation' => 'testResendEmail'])
            ->assertHasNoActionErrors()
            ->assertSee('Key chính #2: Tên miền hoặc địa chỉ gửi chưa được xác minh cho key Resend này.')
            ->assertDontSee('The example.test domain is not verified.');

        Http::assertSent(fn ($request): bool => $request->hasHeader('Authorization', 'Bearer re_saved_primary_second')
            && $request['to'] === [TransactionalEmail::RESEND_TEST_RECIPIENT]);
        Http::assertSentCount(1);

        $notification = $this->lastNotification();
        $this->assertNotNull($notification);
        $this->assertSame('danger', $notification->getStatus());
        $this->assertSame('Key chính #2: Tên miền hoặc địa chỉ gửi chưa được xác minh cho key Resend này.', $notification->getTitle());
        $this->assertStringNotContainsString('re_saved_primary_second', (string) $notification->getTitle());
    }

    public function test_email_probe_requires_saved_keys_and_does_not_test_an_unsaved_appended_key(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $this->actingAsVerifiedAdmin($admin);
        AppSetting::current(fresh: true)->update([
            'admin_operational_reauth_required' => false,
            'resend_api_keys' => ['primary' => ['re_saved_primary'], 'backup' => []],
        ]);
        Http::preventStrayRequests();
        Http::fake();

        Livewire::actingAs($admin, 'admin')
            ->test(ManageSettings::class, ['section' => 'email'])
            ->fillForm([
                'resend_api_keys.primary' => [['key' => 're_saved_primary'], ['key' => 're_unsaved_appended']],
                'resend_api_keys.backup' => [],
            ])
            ->callAction('confirmSettings', arguments: ['operation' => 'testResendEmail'])
            ->assertHasNoActionErrors();

        Http::assertNothingSent();
        $this->assertSame(['re_saved_primary'], AppSetting::current(fresh: true)->resend_api_keys['primary']);
        $this->assertSame('Lưu khóa Resend trước khi kiểm tra.', $this->lastNotification()?->getTitle());
    }

    public function test_email_probe_uses_the_operational_reauthentication_toggle(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $this->actingAsVerifiedAdmin($admin);
        AppSetting::current(fresh: true)->update([
            'admin_operational_reauth_required' => true,
            'resend_api_keys' => ['primary' => ['re_saved_primary'], 'backup' => []],
        ]);
        Http::preventStrayRequests();
        Http::fake([TransactionalEmail::RESEND_ENDPOINT => Http::response(['id' => 'probe-id'])]);

        Livewire::actingAs($admin, 'admin')
            ->test(ManageSettings::class, ['section' => 'email'])
            ->callAction('confirmSettings', arguments: ['operation' => 'testResendEmail'])
            ->assertHasActionErrors(['confirmation_password' => 'required']);

        Http::assertNothingSent();
    }

    public function test_resend_key_save_stays_protected_and_changed_keys_clear_old_delivery_and_probe_statuses(): void
    {
        config(['services.resend.from_address' => 'noreply@example.test']);
        $admin = User::factory()->create(['is_admin' => true]);
        $this->actingAsVerifiedAdmin($admin);
        AppSetting::current(fresh: true)->update([
            'admin_operational_reauth_required' => true,
            'resend_api_keys' => ['primary' => ['re_old_saved_key'], 'backup' => []],
        ]);
        Cache::put('email.resend.last_delivery', ['status' => 'Khóa gửi bị từ chối', 'at' => '13/12/2026 12:00', 'http' => 401], now()->addHour());
        Http::preventStrayRequests();
        Http::fake([TransactionalEmail::RESEND_ENDPOINT => Http::response(['id' => 'probe-id'])]);
        app(TransactionalEmail::class)->probeResend('primary:0');
        $this->assertNotNull(app(TransactionalEmail::class)->lastResendProbe('primary:0'));

        Livewire::actingAs($admin, 'admin')
            ->test(ManageSettings::class, ['section' => 'email'])
            ->fillForm(['resend_api_keys.primary' => [['key' => 're_new_saved_key']], 'resend_api_keys.backup' => []])
            ->callAction('confirmSettings', arguments: ['operation' => 'save'])
            ->assertHasActionErrors(['confirmation_password' => 'required']);

        $this->assertSame(['re_old_saved_key'], AppSetting::current(fresh: true)->resend_api_keys['primary']);

        Livewire::actingAs($admin, 'admin')
            ->test(ManageSettings::class, ['section' => 'email'])
            ->fillForm(['resend_api_keys.primary' => [['key' => 're_new_saved_key']], 'resend_api_keys.backup' => []])
            ->callAction('confirmSettings', arguments: ['operation' => 'save'], data: ['confirmation_password' => 'password'])
            ->assertHasNoActionErrors();

        $this->assertSame(['re_new_saved_key'], AppSetting::current(fresh: true)->resend_api_keys['primary']);
        $this->assertNull(Cache::get('email.resend.last_delivery'));
        $this->assertNull(app(TransactionalEmail::class)->lastResendProbe('primary:0'));
    }

    public function test_resend_probe_is_rate_limited_per_admin(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $this->actingAsVerifiedAdmin($admin);
        AppSetting::current(fresh: true)->update([
            'admin_operational_reauth_required' => false,
            'resend_api_keys' => ['primary' => ['re_saved_primary'], 'backup' => []],
        ]);
        Http::preventStrayRequests();
        Http::fake([TransactionalEmail::RESEND_ENDPOINT => Http::response(['id' => 'probe-id'])]);
        $page = Livewire::actingAs($admin, 'admin')->test(ManageSettings::class, ['section' => 'email']);

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $page->callAction('confirmSettings', arguments: ['operation' => 'testResendEmail'])
                ->assertHasNoActionErrors();
        }

        $page->callAction('confirmSettings', arguments: ['operation' => 'testResendEmail'])
            ->assertHasNoActionErrors();

        Http::assertSentCount(5);
        $this->assertSame('Đã kiểm tra email quá nhiều lần. Vui lòng thử lại sau.', $this->lastNotification()?->getTitle());
    }

    public function test_telegram_probes_and_writes_follow_operational_toggle(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $this->actingAsVerifiedAdmin($admin);
        AppSetting::current(fresh: true)->update([
            'admin_operational_reauth_required' => false,
            'telegram_bot_token' => '555:OPS_TOKEN',
            'telegram_webhook_secret' => 'saved_webhook_secret',
            'telegram_webhook_url' => 'https://example.test/api/telegram/webhook',
        ]);
        Http::preventStrayRequests();
        Http::fake([
            'https://api.telegram.org/bot555:OPS_TOKEN/getMe' => Http::response([
                'ok' => true,
                'result' => ['id' => 555, 'is_bot' => true, 'first_name' => 'Ops Bot', 'username' => 'OpsBot'],
            ]),
            'https://api.telegram.org/bot555:OPS_TOKEN/getWebhookInfo' => Http::response([
                'ok' => true,
                'result' => ['url' => 'https://example.test/api/telegram/webhook', 'pending_update_count' => 0],
            ]),
        ]);

        Livewire::actingAs($admin, 'admin')->test(ManageSettings::class, ['section' => 'telegram'])
            ->callAction('confirmSettings', arguments: ['operation' => 'testTelegramBot'])
            ->assertHasNoActionErrors();
        Livewire::actingAs($admin, 'admin')->test(ManageSettings::class, ['section' => 'telegram'])
            ->callAction('confirmSettings', arguments: ['operation' => 'checkTelegramWebhook'])
            ->assertHasNoActionErrors();

        AppSetting::current()->update(['admin_operational_reauth_required' => true]);
        foreach (['syncTelegramCommands', 'registerTelegramWebhook', 'deleteTelegramWebhook'] as $operation) {
            Livewire::actingAs($admin, 'admin')->test(ManageSettings::class, ['section' => 'telegram'])
                ->callAction('confirmSettings', arguments: ['operation' => $operation], data: [])
                ->assertHasActionErrors(['confirmation_password' => 'required']);
        }
        Livewire::actingAs($admin, 'admin')->test(ManageSettings::class, ['section' => 'telegram'])
            ->callAction('sendTestTelegram', data: ['chat_id' => '888999'])
            ->assertHasActionErrors(['confirmation_password' => 'required']);

        Http::assertSentCount(2);
        Http::assertNotSent(fn ($request): bool => str_contains($request->url(), '/setMyCommands')
            || str_contains($request->url(), '/setWebhook')
            || str_contains($request->url(), '/deleteWebhook')
            || str_contains($request->url(), '/sendMessage'));
    }

    public function test_default_settings_save_requires_no_repeated_password(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $this->actingAsVerifiedAdmin($admin);
        $this->assertFalse(AppSetting::current()->operationalReauthRequired());

        Livewire::actingAs($admin, 'admin')
            ->test(ManageSettings::class, ['section' => 'general'])
            ->fillForm(['brand_name' => 'Dialog-only'])
            ->callAction('confirmSettings', arguments: ['operation' => 'save'])
            ->assertHasNoActionErrors();

        $this->assertSame('Dialog-only', AppSetting::current(fresh: true)->brand_name);
    }

    private function lastNotification(): ?Notification
    {
        $mailbox = app(NotificationMailbox::class);
        $mailbox->flush();

        $entries = $mailbox->pull();
        if ($entries === []) {
            return null;
        }

        return Notification::fromArray($entries[array_key_last($entries)]);
    }
}
