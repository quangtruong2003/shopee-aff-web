<?php

namespace Tests\Feature;

use App\Filament\Pages\ManageSettings;
use App\Models\AppSetting;
use App\Models\User;
use Filament\Notifications\Notification;
use Filament\Notifications\NotificationMailbox;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
            ->assertSee('Tiếp tục với Telegram')
            ->assertSee('data-telegram-bot-id="999888"', false)
            ->assertSee('data-telegram-callback="'.route('auth.telegram.callback').'"', false)
            ->assertSee('https://t.me/MyShopeeBot?start=web', false)
            ->assertDontSee('data-telegram-widget-template', false)
            ->assertDontSee('999888:AA_SECRET_TOKEN')
            ->assertDontSee('wh_secret_123456')
            ->assertDontSee('google-db-secret');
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

    public function test_default_settings_save_requires_step_up_password(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $this->actingAsVerifiedAdmin($admin);
        $this->assertTrue(AppSetting::current()->operationalReauthRequired());

        Livewire::actingAs($admin, 'admin')
            ->test(ManageSettings::class, ['section' => 'general'])
            ->fillForm(['brand_name' => 'Blocked-by-default'])
            ->callAction('confirmSettings', arguments: ['operation' => 'save'], data: [])
            ->assertHasActionErrors(['confirmation_password' => 'required']);

        $this->assertNotSame('Blocked-by-default', AppSetting::current(fresh: true)->brand_name);

        Livewire::actingAs($admin, 'admin')
            ->test(ManageSettings::class, ['section' => 'general'])
            ->fillForm(['brand_name' => 'Dialog-with-password'])
            ->callAction('confirmSettings', arguments: ['operation' => 'save'], data: ['confirmation_password' => 'password'])
            ->assertHasNoActionErrors();

        $this->assertSame('Dialog-with-password', AppSetting::current(fresh: true)->brand_name);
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
