<?php

namespace Tests\Feature;

use App\Filament\Auth\AdminStepUp;
use App\Filament\Pages\ManageSettings;
use App\Models\AppSetting;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Filament\Notifications\Notification;
use Filament\Notifications\NotificationMailbox;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Testing\Fakes\ExceptionHandlerFake;
use Livewire\Livewire;
use Tests\TestCase;

class AdminProbeMatrixTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.telegram.bot_token' => null,
            'services.telegram.webhook_secret' => null,
            'services.telegram.bot_username' => null,
            'shopee.data_api_url' => 'https://data.example.test/product-data.php',
            'shopee.data_api_key' => null,
        ]);

        AppSetting::current(fresh: true)->update(['admin_operational_reauth_required' => true]);

        $this->admin = User::factory()->create(['is_admin' => true, 'telegram_id' => 888999]);
        $this->actingAsVerifiedAdmin($this->admin);
    }

    public function test_telegram_test_bot_uses_unsaved_token_and_persists_nothing(): void
    {
        AppSetting::current(fresh: true)->update([
            'telegram_bot_token' => '111:STORED_TOKEN',
            'telegram_bot_username' => 'StoredBot',
            'brand_name' => 'Stored Brand',
        ]);

        Http::preventStrayRequests();
        Http::fake([
            'api.telegram.org/bot222:UNSAVED_TOKEN/getMe' => Http::response([
                'ok' => true,
                'result' => ['id' => 222, 'is_bot' => true, 'first_name' => 'Unsaved Bot', 'username' => 'UnsavedBot'],
            ]),
        ]);

        Livewire::actingAs($this->admin, 'admin')
            ->test(ManageSettings::class, ['section' => 'telegram'])
            ->set('data.telegram_bot_token', '222:UNSAVED_TOKEN')
            ->set('data.brand_name', 'Unsaved Brand')
            ->callAction('confirmSettings', arguments: ['operation' => 'testTelegramBot'], data: ['confirmation_password' => 'password'])
            ->assertHasNoActionErrors()
            ->assertSet('data.telegram_bot_username', 'UnsavedBot');

        Http::assertSent(fn ($request): bool => str_contains($request->url(), '/bot222:UNSAVED_TOKEN/getMe'));
        Http::assertSentCount(1);

        $saved = AppSetting::current(fresh: true);
        $this->assertSame('111:STORED_TOKEN', $saved->effectiveTelegramBotToken());
        $this->assertSame('StoredBot', $saved->effectiveTelegramBotUsername());
        $this->assertSame('Stored Brand', $saved->brand_name);
    }

    public function test_telegram_sync_and_check_use_effective_token_without_persisting(): void
    {
        AppSetting::current(fresh: true)->update([
            'telegram_bot_token' => '333:EFFECTIVE_TOKEN',
            'brand_name' => 'Stored Brand',
        ]);

        Http::preventStrayRequests();
        Http::fake([
            'api.telegram.org/bot333:EFFECTIVE_TOKEN/setMyCommands' => Http::response(['ok' => true, 'result' => true]),
            'api.telegram.org/bot333:EFFECTIVE_TOKEN/getWebhookInfo' => Http::response([
                'ok' => true,
                'result' => ['url' => 'https://example.test/api/telegram/webhook', 'pending_update_count' => 3],
            ]),
        ]);

        $page = Livewire::actingAs($this->admin, 'admin')
            ->test(ManageSettings::class, ['section' => 'telegram'])
            ->set('data.telegram_bot_token', '444:UNSAVED_TOKEN')
            ->set('data.brand_name', 'Unsaved Brand');

        $page->callAction('confirmSettings', arguments: ['operation' => 'syncTelegramCommands'], data: ['confirmation_password' => 'password'])
            ->assertHasNoActionErrors();
        $page->set('data.confirmation_password', 'password')
            ->callAction('confirmSettings', arguments: ['operation' => 'checkTelegramWebhook'], data: ['confirmation_password' => 'password'])
            ->assertHasNoActionErrors();

        Http::assertSent(fn ($request): bool => str_contains($request->url(), '/bot333:EFFECTIVE_TOKEN/setMyCommands'));
        Http::assertSent(fn ($request): bool => str_contains($request->url(), '/bot333:EFFECTIVE_TOKEN/getWebhookInfo'));
        Http::assertSentCount(2);

        $saved = AppSetting::current(fresh: true);
        $this->assertSame('333:EFFECTIVE_TOKEN', $saved->effectiveTelegramBotToken());
        $this->assertSame('Stored Brand', $saved->brand_name);
    }

    public function test_send_test_telegram_does_not_persist_settings(): void
    {
        AppSetting::current(fresh: true)->update([
            'telegram_bot_token' => '555:STORED_TOKEN',
            'brand_name' => 'Stored Brand',
        ]);

        Http::preventStrayRequests();
        Http::fake([
            'api.telegram.org/bot666:FORM_TOKEN/sendMessage' => Http::response([
                'ok' => true,
                'result' => ['message_id' => 42],
            ]),
        ]);

        Livewire::actingAs($this->admin, 'admin')
            ->test(ManageSettings::class, ['section' => 'telegram'])
            ->set('data.telegram_bot_token', '666:FORM_TOKEN')
            ->set('data.brand_name', 'Unsaved Brand')
            ->callAction('sendTestTelegram', data: ['confirmation_password' => 'password', 'chat_id' => '888999'])
            ->assertHasNoActionErrors();

        Http::assertSent(fn ($request): bool => str_contains($request->url(), '/bot666:FORM_TOKEN/sendMessage'));
        Http::assertSentCount(1);

        $saved = AppSetting::current(fresh: true);
        $this->assertSame('555:STORED_TOKEN', $saved->effectiveTelegramBotToken());
        $this->assertSame('Stored Brand', $saved->brand_name);
    }

    public function test_header_send_test_does_not_retain_confirmation_password(): void
    {
        AppSetting::current(fresh: true)->update([
            'telegram_bot_token' => '555:STORED_TOKEN',
        ]);

        Http::preventStrayRequests();
        Http::fake([
            'api.telegram.org/bot555:STORED_TOKEN/sendMessage' => Http::response([
                'ok' => true,
                'result' => ['message_id' => 7],
            ]),
        ]);

        $page = Livewire::actingAs($this->admin, 'admin')
            ->test(ManageSettings::class, ['section' => 'telegram'])
            ->callAction('sendTestTelegram', data: ['confirmation_password' => 'password', 'chat_id' => '888999'])
            ->assertHasNoActionErrors();

        $data = $page->get('data');
        $this->assertIsArray($data);
        $this->assertEmpty($data['confirmation_password'] ?? null);
        $this->assertStringNotContainsString('"password"', (string) json_encode($page->get('data')));
    }

    public function test_telegram_failure_report_does_not_chain_token_bearing_exception(): void
    {
        AppSetting::current(fresh: true)->update([
            'telegram_bot_token' => '777:LEAK_TOKEN',
        ]);

        $fake = new ExceptionHandlerFake(app(ExceptionHandler::class), [\RuntimeException::class]);
        $this->app->instance(ExceptionHandler::class, $fake);

        Http::preventStrayRequests();
        Http::fake(function ($request) {
            throw new \RuntimeException('cURL error for https://api.telegram.org/bot777:LEAK_TOKEN/getMe failed');
        });

        Livewire::actingAs($this->admin, 'admin')
            ->test(ManageSettings::class, ['section' => 'telegram'])
            ->set('data.telegram_bot_token', '777:LEAK_TOKEN')
            ->callAction('confirmSettings', arguments: ['operation' => 'testTelegramBot'], data: ['confirmation_password' => 'password'])
            ->assertHasNoActionErrors();

        $reported = $fake->reported();
        $this->assertCount(1, $reported);
        $this->assertNull($reported[0]->getPrevious());
        $this->assertStringNotContainsString('777:LEAK_TOKEN', $reported[0]->getMessage());
        $this->assertStringNotContainsString('777:LEAK_TOKEN', (string) $reported[0]);
        $fake->assertReportedCount(1);

        $notification = $this->lastNotification();
        $this->assertNotNull($notification);
        $this->assertSame('danger', $notification->getStatus());
        $this->assertStringNotContainsString('777:LEAK_TOKEN', (string) ($notification->getTitle().' '.($notification->getBody() ?? '')));
    }

    public function test_send_test_telegram_blocks_empty_effective_token(): void
    {
        AppSetting::current(fresh: true)->update([
            'telegram_bot_token' => null,
            'brand_name' => 'Stored Brand',
        ]);

        Http::preventStrayRequests();
        Http::fake();

        Livewire::actingAs($this->admin, 'admin')
            ->test(ManageSettings::class, ['section' => 'telegram'])
            ->set('data.brand_name', 'Unsaved Brand')
            ->callAction('sendTestTelegram', data: ['confirmation_password' => 'password', 'chat_id' => '888999'])
            ->assertHasNoActionErrors();

        Http::assertNothingSent();
        $this->assertSame('Stored Brand', AppSetting::current(fresh: true)->brand_name);
        $this->assertStringContainsString('Chưa có Telegram Bot Token', (string) $this->lastNotification()?->getTitle());
    }

    public function test_register_webhook_requires_saved_token_and_secret(): void
    {
        AppSetting::current(fresh: true)->update([
            'telegram_bot_token' => '777:SAVED_TOKEN',
            'telegram_webhook_secret' => 'saved_secret_token',
            'telegram_webhook_url' => 'https://example.test/api/telegram/webhook',
        ]);

        Http::preventStrayRequests();
        Http::fake();

        Livewire::actingAs($this->admin, 'admin')
            ->test(ManageSettings::class, ['section' => 'telegram'])
            ->set('data.telegram_bot_token', '888:UNSAVED_TOKEN')
            ->callAction('confirmSettings', arguments: ['operation' => 'registerTelegramWebhook'], data: ['confirmation_password' => 'password'])
            ->assertHasNoActionErrors();

        Http::assertNothingSent();
        $notification = $this->lastNotification();
        $this->assertNotNull($notification);
        $this->assertSame('danger', $notification->getStatus());
        $this->assertStringContainsString('Lưu cấu hình trước khi đăng ký webhook.', (string) ($notification->getTitle().' '.($notification->getBody() ?? '')));
        $this->assertSame('777:SAVED_TOKEN', AppSetting::current(fresh: true)->effectiveTelegramBotToken());
        $this->assertSame('saved_secret_token', AppSetting::current(fresh: true)->effectiveTelegramWebhookSecret());
    }

    public function test_register_webhook_validates_url_before_touching_secret(): void
    {
        AppSetting::current(fresh: true)->update([
            'telegram_bot_token' => '777:SAVED_TOKEN',
            'telegram_webhook_secret' => 'saved_secret_keep',
            'telegram_webhook_url' => 'https://localhost/api/telegram/webhook',
        ]);

        Http::preventStrayRequests();
        Http::fake();

        Livewire::actingAs($this->admin, 'admin')
            ->test(ManageSettings::class, ['section' => 'telegram'])
            ->callAction('confirmSettings', arguments: ['operation' => 'registerTelegramWebhook'], data: ['confirmation_password' => 'password'])
            ->assertHasNoActionErrors();

        Http::assertNothingSent();
        $this->assertSame('saved_secret_keep', AppSetting::current(fresh: true)->effectiveTelegramWebhookSecret());
    }

    public function test_register_webhook_with_saved_state_registers_with_saved_secret(): void
    {
        AppSetting::current(fresh: true)->update([
            'telegram_bot_token' => '777:SAVED_TOKEN',
            'telegram_webhook_secret' => 'saved_secret_keep',
            'telegram_webhook_url' => 'https://example.com/api/telegram/webhook',
        ]);

        Http::preventStrayRequests();
        Http::fake([
            'api.telegram.org/bot777:SAVED_TOKEN/setWebhook' => Http::response(['ok' => true, 'result' => true]),
        ]);

        Livewire::actingAs($this->admin, 'admin')
            ->test(ManageSettings::class, ['section' => 'telegram'])
            ->callAction('confirmSettings', arguments: ['operation' => 'registerTelegramWebhook'], data: ['confirmation_password' => 'password'])
            ->assertHasNoActionErrors();

        Http::assertSent(function ($request): bool {
            return str_contains($request->url(), '/bot777:SAVED_TOKEN/setWebhook')
                && ($request->data()['secret_token'] ?? null) === 'saved_secret_keep';
        });
        Http::assertSentCount(1);
        $this->assertSame('saved_secret_keep', AppSetting::current(fresh: true)->effectiveTelegramWebhookSecret());
    }

    public function test_register_webhook_blocks_empty_saved_secret_localhost_url(): void
    {
        AppSetting::current(fresh: true)->update([
            'telegram_bot_token' => '777:SAVED_TOKEN',
            'telegram_webhook_secret' => null,
            'telegram_webhook_url' => 'https://localhost/api/telegram/webhook',
        ]);

        Http::preventStrayRequests();
        Http::fake();

        Livewire::actingAs($this->admin, 'admin')
            ->test(ManageSettings::class, ['section' => 'telegram'])
            ->callAction('confirmSettings', arguments: ['operation' => 'registerTelegramWebhook'], data: ['confirmation_password' => 'password'])
            ->assertHasNoActionErrors();

        Http::assertNothingSent();
        $this->assertSame('', AppSetting::current(fresh: true)->effectiveTelegramWebhookSecret());
        $notification = $this->lastNotification();
        $this->assertNotNull($notification);
        $this->assertSame('danger', $notification->getStatus());
        $this->assertStringContainsString('Lưu cấu hình trước khi đăng ký webhook.', (string) ($notification->getTitle().' '.($notification->getBody() ?? '')));
    }

    public function test_register_webhook_blocks_empty_saved_secret_public_url(): void
    {
        AppSetting::current(fresh: true)->update([
            'telegram_bot_token' => '777:SAVED_TOKEN',
            'telegram_webhook_secret' => null,
            'telegram_webhook_url' => 'https://example.com/api/telegram/webhook',
        ]);

        Http::preventStrayRequests();
        Http::fake();

        Livewire::actingAs($this->admin, 'admin')
            ->test(ManageSettings::class, ['section' => 'telegram'])
            ->callAction('confirmSettings', arguments: ['operation' => 'registerTelegramWebhook'], data: ['confirmation_password' => 'password'])
            ->assertHasNoActionErrors();

        Http::assertNothingSent();
        $this->assertSame('', AppSetting::current(fresh: true)->effectiveTelegramWebhookSecret());
        $notification = $this->lastNotification();
        $this->assertNotNull($notification);
        $this->assertSame('danger', $notification->getStatus());
        $this->assertStringContainsString('Lưu cấu hình trước khi đăng ký webhook.', (string) ($notification->getTitle().' '.($notification->getBody() ?? '')));
    }

    public function test_delete_webhook_uses_saved_token_without_persisting(): void
    {
        AppSetting::current(fresh: true)->update([
            'telegram_bot_token' => '999:SAVED_TOKEN',
            'brand_name' => 'Stored Brand',
        ]);

        Http::preventStrayRequests();
        Http::fake([
            'api.telegram.org/bot999:SAVED_TOKEN/deleteWebhook' => Http::response(['ok' => true, 'result' => true]),
        ]);

        Livewire::actingAs($this->admin, 'admin')
            ->test(ManageSettings::class, ['section' => 'telegram'])
            ->set('data.telegram_bot_token', '111:UNSAVED_TOKEN')
            ->set('data.brand_name', 'Unsaved Brand')
            ->callAction('confirmSettings', arguments: ['operation' => 'deleteTelegramWebhook'], data: ['confirmation_password' => 'password'])
            ->assertHasNoActionErrors();

        Http::assertSent(fn ($request): bool => str_contains($request->url(), '/bot999:SAVED_TOKEN/deleteWebhook'));
        Http::assertSentCount(1);

        $saved = AppSetting::current(fresh: true);
        $this->assertSame('999:SAVED_TOKEN', $saved->effectiveTelegramBotToken());
        $this->assertSame('Stored Brand', $saved->brand_name);
    }

    public function test_addlivetag_probe_ignores_form_url_and_requires_https(): void
    {
        AppSetting::current(fresh: true)->update([
            'shopee_data_api_url' => 'https://data.example.test/product-data.php',
            'shopee_data_api_key' => 'SAVED_MAIN',
        ]);

        Http::preventStrayRequests();
        Http::fake([
            'data.example.test/*' => Http::response(['status' => 'success', 'productInfo' => ['itemId' => 1589295236, 'productName' => 'Probe product']]),
            'attacker.example.test/*' => Http::response(['status' => 'success', 'productInfo' => ['itemId' => 1589295236, 'productName' => 'Attacker']]),
        ]);

        $page = Livewire::actingAs($this->admin, 'admin')
            ->test(ManageSettings::class, ['section' => 'shopee'])
            ->set('data.shopee_data_api_key', 'UNSAVED_KEY')
            ->set('data.shopee_data_api_url', 'http://attacker.example.test/probe.php')
            ->callAction(TestAction::make('testDataKey')->schemaComponent('shopee_data_api_key'))
            ->assertSee('Kết nối thành công');

        Http::assertSent(fn ($request): bool => str_contains($request->url(), 'https://data.example.test/'));
        Http::assertNotSent(fn ($request): bool => str_contains($request->url(), 'attacker.example.test'));
        Http::assertSentCount(1);
        $this->assertSame('SAVED_MAIN', AppSetting::current(fresh: true)->fresh()->shopee_data_api_key);

        AppSetting::current(fresh: true)->update(['shopee_data_api_url' => 'http://data.example.test/product-data.php']);

        $page->set('data.shopee_data_api_url', 'https://data.example.test/product-data.php')
            ->callAction(TestAction::make('testDataKey')->schemaComponent('shopee_data_api_key'));

        Http::assertSentCount(1);
        $notification = $this->lastNotification();
        $this->assertNotNull($notification);
        $this->assertSame('warning', $notification->getStatus());
        $this->assertStringContainsString('URL API phải dùng https để kiểm tra key.', (string) ($notification->getTitle().' '.($notification->getBody() ?? '')));
    }

    public function test_addlivetag_probe_throttled(): void
    {
        AppSetting::current(fresh: true)->update([
            'shopee_data_api_url' => 'https://data.example.test/product-data.php',
        ]);

        Http::preventStrayRequests();
        Http::fake([
            'data.example.test/*' => Http::response(['status' => 'success', 'productInfo' => ['itemId' => 1589295236, 'productName' => 'Probe product']]),
        ]);

        $page = Livewire::actingAs($this->admin, 'admin')
            ->test(ManageSettings::class, ['section' => 'shopee'])
            ->set('data.shopee_data_api_key', 'PROBE_KEY');

        for ($attempt = 1; $attempt <= 10; $attempt++) {
            $page->callAction(TestAction::make('testDataKey')->schemaComponent('shopee_data_api_key'));
        }

        Http::assertSentCount(10);

        $page->callAction(TestAction::make('testDataKey')->schemaComponent('shopee_data_api_key'));

        Http::assertSentCount(10);
        $notification = $this->lastNotification();
        $this->assertNotNull($notification);
        $this->assertSame('warning', $notification->getStatus());
        $this->assertStringContainsString('quá nhiều', mb_strtolower((string) ($notification->getTitle().' '.($notification->getBody() ?? ''))));
    }

    public function test_test_shopee_data_api_entrypoint_removed(): void
    {
        $this->assertFalse(method_exists(ManageSettings::class, 'testShopeeDataApi'));

        $source = file_get_contents(base_path('app/Filament/Pages/ManageSettings.php'));
        $this->assertStringNotContainsString('testShopeeDataApi', $source);
    }

    public function test_generate_webhook_secret_still_requires_password_under_fresh_grace(): void
    {
        $this->actingAsVerifiedAdmin($this->admin);
        AdminStepUp::recordProof($this->admin);
        $this->assertTrue(AdminStepUp::hasFreshProof($this->admin));

        $page = Livewire::actingAs($this->admin, 'admin')
            ->test(ManageSettings::class, ['section' => 'telegram'])
            ->callFormComponentAction('telegram_webhook_secret', 'generateWebhookSecret', data: [])
            ->assertHasFormComponentActionErrors(['confirmation_password' => 'required']);

        $this->assertSame('', trim((string) $page->get('data.telegram_webhook_secret')));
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
