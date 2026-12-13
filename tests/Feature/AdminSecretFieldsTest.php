<?php

namespace Tests\Feature;

use App\Filament\Auth\AdminStepUp;
use App\Filament\Pages\ManageSettings;
use App\Models\AppSetting;
use App\Models\User;
use App\Services\TransactionalEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AdminSecretFieldsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.telegram.bot_token' => 'env-token-should-not-resurface',
            'services.telegram.webhook_secret' => 'env-wh-secret',
            'services.google.client_secret' => 'env-google-secret',
        ]);

        AppSetting::current(fresh: true);

        $this->admin = User::factory()->create([
            'name' => 'Admin Boss',
            'email' => 'admin@example.test',
            'is_admin' => true,
        ]);
    }

    public function test_saved_keys_render_masked_not_auto_revealed(): void
    {
        AppSetting::current(fresh: true)->update([
            'brand_name' => 'HoanTien',
            'telegram_bot_token' => '1234567890:AA_SAVED_TOKEN',
        ]);

        $response = $this->actingAsVerifiedAdmin($this->admin)->get('/admin/manage-settings');

        $response->assertOk();
        $response->assertDontSee('isPasswordRevealed = true', false);
        $html = $response->getContent();
        $this->assertStringContainsString('type="password"', $html);
        $this->assertStringNotContainsString('x-init="isPasswordRevealed = true"', $html);
        // Filament revealable binds type to isPasswordRevealed (starts hidden by default).
        $this->assertStringContainsString('isPasswordRevealed ?', $html);
    }

    public function test_telegram_token_can_be_revealed_and_copied_in_rendered_form(): void
    {
        AppSetting::current(fresh: true)->update([
            'brand_name' => 'HoanTien',
            'telegram_bot_token' => '1234567890:AA_SAVED_TOKEN',
        ]);

        $html = $this->actingAsVerifiedAdmin($this->admin)->get('/admin/manage-settings')->getContent();

        $this->assertMatchesRegularExpression('/data\.telegram_bot_token|x-data="\{[^"]*telegram_bot_token/', $html);
        $this->assertStringContainsString('password', $html);
        $this->assertStringContainsString('clipboard', $html);
    }

    public function test_blank_singleton_secret_keeps_stored_value_on_save(): void
    {
        AppSetting::current(fresh: true)->update([
            'brand_name' => 'HoanTien',
            'telegram_bot_token' => 'db-token-keep-me',
            'telegram_webhook_secret' => 'db-wh-keep-me',
            'google_client_secret' => 'db-google-keep-me',
            'shopee_open_api_secret' => 'db-shopee-secret-keep-me',
            'shopee_data_api_key' => 'db-data-key-keep-me',
            'accesstrade_api_token' => 'db-accesstrade-keep-me',
            'brand_slogan' => 'slogan to clear',
        ]);

        Livewire::actingAs($this->admin, 'admin')
            ->test(ManageSettings::class)
            ->fillForm([
                'confirmation_password' => 'password',
                'brand_name' => 'HoanTien',
                'brand_slogan' => null,
                'support_url' => null,
                'telegram_bot_token' => null,
                'telegram_webhook_secret' => null,
                'google_client_secret' => null,
                'shopee_open_api_secret' => null,
                'shopee_data_api_key' => null,
                'accesstrade_api_token' => null,
                'default_cashback_rate' => 75,
                'first_withdrawal_min_vnd' => 60000,
                'subsequent_withdrawal_min_vnd' => 15000,
                'withdrawal_fee_vnd' => 1100,
                'bank_transfer_prefix' => 'HTPRO',
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $fresh = AppSetting::current(fresh: true);

        // Effective values: DB wins over env, never resurrects env, never blanked.
        $this->assertSame('db-token-keep-me', $fresh->effectiveTelegramBotToken());
        $this->assertSame('db-wh-keep-me', $fresh->effectiveTelegramWebhookSecret());
        $this->assertSame('db-google-keep-me', $fresh->effectiveGoogleClientSecret());
        $this->assertSame('db-shopee-secret-keep-me', $fresh->effectiveShopeeOpenApiSecret());
        $this->assertSame('db-data-key-keep-me', $fresh->effectiveShopeeDataApiKey());
        $this->assertSame('db-accesstrade-keep-me', $fresh->accesstrade_api_token);

        // Raw columns also survive (no null wipe).
        $this->assertNotNull($fresh->telegram_bot_token);
        $this->assertNotNull($fresh->google_client_secret);
        $this->assertNotNull($fresh->shopee_data_api_key);

        // Non-secret blank still clears.
        $this->assertNull($fresh->brand_slogan);
    }

    public function test_blank_non_secret_field_still_clears_to_null(): void
    {
        AppSetting::current(fresh: true)->update([
            'brand_name' => 'HoanTien',
            'support_url' => 'https://t.me/to-clear',
            'brand_slogan' => 'slogan to clear',
        ]);

        Livewire::actingAs($this->admin, 'admin')
            ->test(ManageSettings::class)
            ->fillForm([
                'confirmation_password' => 'password',
                'brand_name' => 'HoanTien',
                'support_url' => null,
                'brand_slogan' => null,
                'default_cashback_rate' => 75,
                'first_withdrawal_min_vnd' => 60000,
                'subsequent_withdrawal_min_vnd' => 15000,
                'withdrawal_fee_vnd' => 1100,
                'bank_transfer_prefix' => 'HTPRO',
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $fresh = AppSetting::current(fresh: true);
        $this->assertNull($fresh->support_url);
        $this->assertNull($fresh->brand_slogan);
    }

    public function test_extra_addlivetag_keys_blank_rows_dropped_and_empty_list_clears(): void
    {
        AppSetting::current(fresh: true)->update([
            'brand_name' => 'HoanTien',
            'shopee_data_api_key' => 'main-key',
            'shopee_data_api_extra_keys' => ['extra-old'],
        ]);

        // Blank rows dropped, valid kept, duplicates deduped. Blank row must not validation-error.
        Livewire::actingAs($this->admin, 'admin')
            ->test(ManageSettings::class)
            ->fillForm([
                'confirmation_password' => 'password',
                'brand_name' => 'HoanTien',
                'shopee_data_api_key' => 'main-key',
                'shopee_data_api_extra_keys' => [['key' => null], ['key' => 'extra-one'], ['key' => 'extra-one'], ['key' => '']],
                'default_cashback_rate' => 75,
                'first_withdrawal_min_vnd' => 60000,
                'subsequent_withdrawal_min_vnd' => 15000,
                'withdrawal_fee_vnd' => 1100,
                'bank_transfer_prefix' => 'HTPRO',
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame(['extra-one'], AppSetting::current(fresh: true)->shopee_data_api_extra_keys);

        // Empty list clears to null (current stored shape).
        Livewire::actingAs($this->admin, 'admin')
            ->test(ManageSettings::class)
            ->fillForm([
                'confirmation_password' => 'password',
                'brand_name' => 'HoanTien',
                'shopee_data_api_key' => 'main-key',
                'shopee_data_api_extra_keys' => [],
                'default_cashback_rate' => 75,
                'first_withdrawal_min_vnd' => 60000,
                'subsequent_withdrawal_min_vnd' => 15000,
                'withdrawal_fee_vnd' => 1100,
                'bank_transfer_prefix' => 'HTPRO',
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertNull(AppSetting::current(fresh: true)->shopee_data_api_extra_keys);
    }

    public function test_new_singleton_secret_value_replaces_stored_value(): void
    {
        AppSetting::current(fresh: true)->update([
            'brand_name' => 'HoanTien',
            'telegram_bot_token' => 'old-db-token',
        ]);

        Livewire::actingAs($this->admin, 'admin')
            ->test(ManageSettings::class)
            ->fillForm([
                'confirmation_password' => 'password',
                'brand_name' => 'HoanTien',
                'telegram_bot_token' => 'new-token-value',
                'default_cashback_rate' => 75,
                'first_withdrawal_min_vnd' => 60000,
                'subsequent_withdrawal_min_vnd' => 15000,
                'withdrawal_fee_vnd' => 1100,
                'bank_transfer_prefix' => 'HTPRO',
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('new-token-value', AppSetting::current(fresh: true)->effectiveTelegramBotToken());
    }

    public function test_secret_save_audit_log_lists_only_changed_secret_fields(): void
    {
        AppSetting::current(fresh: true)->update([
            'brand_name' => 'HoanTien',
            'telegram_bot_token' => 'old-telegram-token',
            'google_client_secret' => 'same-google-secret',
            'shopee_data_api_key' => 'keep-data-key',
        ]);

        $savedNotices = [];
        Log::listen(function (MessageLogged $event) use (&$savedNotices): void {
            if ($event->message === 'admin.secret.saved') {
                $savedNotices[] = $event->context;
            }
        });

        Livewire::actingAs($this->admin, 'admin')
            ->test(ManageSettings::class)
            ->fillForm([
                'confirmation_password' => 'password',
                'brand_name' => 'HoanTien',
                // Changed vs stored.
                'telegram_bot_token' => 'new-telegram-token',
                // Submitted but identical to stored → unchanged.
                'google_client_secret' => 'same-google-secret',
                // Blank → blank-keep, unchanged.
                'shopee_data_api_key' => null,
                'default_cashback_rate' => 75,
                'first_withdrawal_min_vnd' => 60000,
                'subsequent_withdrawal_min_vnd' => 15000,
                'withdrawal_fee_vnd' => 1100,
                'bank_transfer_prefix' => 'HTPRO',
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('new-telegram-token', AppSetting::current(fresh: true)->effectiveTelegramBotToken());
        $this->assertCount(1, $savedNotices);
        $this->assertSame($this->admin->id, $savedNotices[0]['admin_id'] ?? null);
        $this->assertSame(['telegram_bot_token'], $savedNotices[0]['fields'] ?? null);

        $encoded = json_encode($savedNotices[0]);
        $this->assertStringNotContainsString('new-telegram-token', (string) $encoded);
        $this->assertStringNotContainsString('old-telegram-token', (string) $encoded);
        $this->assertStringNotContainsString('same-google-secret', (string) $encoded);
        $this->assertStringNotContainsString('keep-data-key', (string) $encoded);
    }

    public function test_secret_save_without_secret_changes_emits_no_audit_log(): void
    {
        AppSetting::current(fresh: true)->update([
            'brand_name' => 'HoanTien',
            'telegram_bot_token' => 'same-telegram-token',
            'brand_slogan' => 'slogan before',
        ]);

        $savedNotices = [];
        Log::listen(function (MessageLogged $event) use (&$savedNotices): void {
            if ($event->message === 'admin.secret.saved') {
                $savedNotices[] = $event->context;
            }
        });

        Livewire::actingAs($this->admin, 'admin')
            ->test(ManageSettings::class)
            ->fillForm([
                'confirmation_password' => 'password',
                'brand_name' => 'HoanTien',
                'brand_slogan' => 'slogan after',
                'telegram_bot_token' => 'same-telegram-token',
                'default_cashback_rate' => 75,
                'first_withdrawal_min_vnd' => 60000,
                'subsequent_withdrawal_min_vnd' => 15000,
                'withdrawal_fee_vnd' => 1100,
                'bank_transfer_prefix' => 'HTPRO',
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('slogan after', AppSetting::current(fresh: true)->brand_slogan);
        $this->assertSame([], $savedNotices);
    }

    public function test_secret_save_audit_log_includes_changed_repeater_lists(): void
    {
        AppSetting::current(fresh: true)->update([
            'brand_name' => 'HoanTien',
            'shopee_data_api_extra_keys' => ['extra-old'],
            'resend_api_keys' => ['primary' => ['re_old_primary'], 'backup' => []],
        ]);

        $savedNotices = [];
        Log::listen(function (MessageLogged $event) use (&$savedNotices): void {
            if ($event->message === 'admin.secret.saved') {
                $savedNotices[] = $event->context;
            }
        });

        Livewire::actingAs($this->admin, 'admin')
            ->test(ManageSettings::class)
            ->fillForm([
                'confirmation_password' => 'password',
                'brand_name' => 'HoanTien',
                'shopee_data_api_extra_keys' => [['key' => 'extra-new']],
                'resend_api_keys' => [
                    'primary' => [['key' => 're_new_primary']],
                    'backup' => [],
                ],
                'default_cashback_rate' => 75,
                'first_withdrawal_min_vnd' => 60000,
                'subsequent_withdrawal_min_vnd' => 15000,
                'withdrawal_fee_vnd' => 1100,
                'bank_transfer_prefix' => 'HTPRO',
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertCount(1, $savedNotices);
        $this->assertSame(['resend_api_keys', 'shopee_data_api_extra_keys'], $savedNotices[0]['fields'] ?? null);
        $encoded = json_encode($savedNotices[0]);
        $this->assertStringNotContainsString('extra-new', (string) $encoded);
        $this->assertStringNotContainsString('re_new_primary', (string) $encoded);
    }

    public function test_clear_secret_requires_password_and_removes_db_value_but_env_fallback_in_consequence(): void
    {
        config(['services.telegram.bot_token' => 'env-token-should-not-resurface']);
        AppSetting::current(fresh: true)->update(['telegram_bot_token' => 'db-token-to-clear']);

        Log::spy();

        $page = Livewire::actingAs($this->admin, 'admin')
            ->test(ManageSettings::class)
            ->mountFormComponentAction('settings.telegram.telegram_bot_token', 'clear_telegram_bot_token')
            ->assertSeeHtml('type="password"');
        $this->assertStringContainsString('Sau khi xoá, hệ thống sẽ dùng key trong .env.', (string) $page->instance()->getMountedAction()->getModalDescription());

        $page->callFormComponentAction('settings.telegram.telegram_bot_token', 'clear_telegram_bot_token', data: ['confirmation_password' => 'wrong-password'])
            ->assertHasFormComponentActionErrors(['confirmation_password' => 'current_password']);
        $this->assertSame('db-token-to-clear', AppSetting::current(fresh: true)->telegram_bot_token);

        $page->callFormComponentAction('settings.telegram.telegram_bot_token', 'clear_telegram_bot_token', data: ['confirmation_password' => 'password'])
            ->assertHasNoFormComponentActionErrors()
            ->assertNotified();

        $fresh = AppSetting::current(fresh: true);
        $this->assertNull($fresh->telegram_bot_token);
        $this->assertSame('env-token-should-not-resurface', $fresh->effectiveTelegramBotToken());
        Log::shouldHaveReceived('notice')->withArgs(fn (string $message, array $context): bool => $message === 'admin.secret.cleared' && ($context['field'] ?? null) === 'telegram_bot_token' && ($context['admin_id'] ?? null) === $this->admin->id);
    }

    public function test_clear_secret_consequence_says_unconfigured_when_no_env_fallback(): void
    {
        config([
            'services.telegram.bot_token' => null,
            'shopee.data_api_key' => 'env-data-key',
        ]);
        AppSetting::current(fresh: true)->update(['telegram_bot_token' => 'db-token-to-clear']);

        $page = Livewire::actingAs($this->admin, 'admin')
            ->test(ManageSettings::class)
            ->mountFormComponentAction('settings.telegram.telegram_bot_token', 'clear_telegram_bot_token');
        $this->assertStringContainsString('Sau khi xoá, tính năng này sẽ chưa được cấu hình.', (string) $page->instance()->getMountedAction()->getModalDescription());

        $page->mountFormComponentAction('settings.shopee.shopee_data_api_key', 'clear_shopee_data_api_key');
        $this->assertStringContainsString('Sau khi xoá, hệ thống sẽ dùng key trong .env.', (string) $page->instance()->getMountedAction()->getModalDescription());
    }

    public function test_secret_status_helper_three_states_for_accessor_fields(): void
    {
        config([
            'services.telegram.bot_token' => null,
            'services.google.client_secret' => 'env-google-secret',
            'shopee.data_api_key' => null,
            'vouchers.accesstrade_token' => 'env-accesstrade-token',
        ]);

        // DB empty + env present -> env state.
        AppSetting::current(fresh: true)->update(['telegram_bot_token' => null, 'google_client_secret' => null, 'accesstrade_api_token' => null]);
        $html = $this->actingAsVerifiedAdmin($this->admin)->get('/admin/manage-settings')->getContent();
        $this->assertStringContainsString('Đang dùng key từ .env', $html);
        $this->assertStringContainsString('Chưa cấu hình', $html);

        // DB present -> stored state.
        AppSetting::current(fresh: true)->update(['telegram_bot_token' => 'db-token-status']);
        clearstatcache(true);
        $html = $this->actingAsVerifiedAdmin($this->admin)->get('/admin/manage-settings')->getContent();
        $this->assertStringContainsString('Đã lưu tại admin', $html);
    }

    public function test_resend_saved_keys_reload_masked_and_rows_editable(): void
    {
        AppSetting::current(fresh: true)->update([
            'resend_api_keys' => ['primary' => ['re_fixture_primary'], 'backup' => ['re_fixture_backup']],
        ]);

        $page = Livewire::actingAs($this->admin, 'admin')
            ->test(ManageSettings::class)
            ->assertDontSee('isPasswordRevealed = true', false);

        $this->assertSame(['re_fixture_primary'], array_values(array_column(array_values($page->get('data.resend_api_keys.primary')), 'key')));
        $this->assertSame(['re_fixture_backup'], array_values(array_column(array_values($page->get('data.resend_api_keys.backup')), 'key')));

        $html = $page->html();
        $this->assertStringContainsString('type="password"', $html);
        $this->assertStringNotContainsString('x-init="isPasswordRevealed = true"', $html);

        $settings = AppSetting::current(fresh: true);
        $this->assertArrayNotHasKey('resend_api_keys', $settings->toArray());
    }

    public function test_resend_removing_row_deletes_key_and_persist_replaces_per_group(): void
    {
        AppSetting::current(fresh: true)->update([
            'brand_name' => 'HoanTien',
            'resend_api_keys' => ['primary' => ['re_fixture_primary', 're_fixture_primary2'], 'backup' => ['re_fixture_backup']],
        ]);

        Livewire::actingAs($this->admin, 'admin')
            ->test(ManageSettings::class)
            ->fillForm([
                'confirmation_password' => 'password',
                'brand_name' => 'HoanTien',
                'resend_api_keys.primary' => [['key' => 're_fixture_primary']],
                'resend_api_keys.backup' => [['key' => 're_fixture_backup']],
                'default_cashback_rate' => 75,
                'first_withdrawal_min_vnd' => 60000,
                'subsequent_withdrawal_min_vnd' => 15000,
                'withdrawal_fee_vnd' => 1100,
                'bank_transfer_prefix' => 'HTPRO',
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame(
            ['primary' => ['re_fixture_primary'], 'backup' => ['re_fixture_backup']],
            AppSetting::current(fresh: true)->resend_api_keys,
        );
    }

    public function test_resend_groups_keep_separate_sender_binding(): void
    {
        config([
            'services.resend.from_address' => 'noreply@primary.example.test',
            'services.resend.backup_from_address' => 'noreply@backup.example.test',
        ]);
        AppSetting::current(fresh: true)->update(['resend_api_keys' => [
            'primary' => ['re_fixture_primary'],
            'backup' => ['re_fixture_backup'],
        ]]);

        Http::preventStrayRequests();
        Http::fake([TransactionalEmail::RESEND_ENDPOINT => Http::sequence()
            ->push(['name' => 'validation_error', 'message' => 'API key is invalid'], 400)
            ->push(['id' => 'test-message-id'])]);

        app(TransactionalEmail::class)->text('admin@example.test', 'Test', 'Message');

        [[$first], [$next]] = Http::recorded()->all();
        $this->assertTrue($first->hasHeader('Authorization', 'Bearer re_fixture_primary'));
        $this->assertTrue($next->hasHeader('Authorization', 'Bearer re_fixture_backup'));
        $this->assertStringContainsString('noreply@primary.example.test', $first['from']);
        $this->assertStringContainsString('noreply@backup.example.test', $next['from']);
    }

    public function test_resend_cap_five_total_enforced_on_replace(): void
    {
        AppSetting::current(fresh: true)->update(['brand_name' => 'HoanTien']);

        Livewire::actingAs($this->admin, 'admin')
            ->test(ManageSettings::class)
            ->fillForm([
                'confirmation_password' => 'password',
                'brand_name' => 'HoanTien',
                'resend_api_keys.primary' => [['key' => 're_fixture_1'], ['key' => 're_fixture_2'], ['key' => 're_fixture_3']],
                'resend_api_keys.backup' => [['key' => 're_fixture_4'], ['key' => 're_fixture_5'], ['key' => 're_fixture_6']],
                'default_cashback_rate' => 75,
                'first_withdrawal_min_vnd' => 60000,
                'subsequent_withdrawal_min_vnd' => 15000,
                'withdrawal_fee_vnd' => 1100,
                'bank_transfer_prefix' => 'HTPRO',
            ])
            ->call('save')
            ->assertHasFormErrors(['resend_api_keys.primary' => 'Tối đa 5 key Resend cho cả primary và backup.']);

        $this->assertNull(AppSetting::current(fresh: true)->resend_api_keys);
    }

    public function test_resend_replace_dedupes_per_group(): void
    {
        AppSetting::current(fresh: true)->update(['brand_name' => 'HoanTien']);

        Livewire::actingAs($this->admin, 'admin')
            ->test(ManageSettings::class)
            ->fillForm([
                'confirmation_password' => 'password',
                'brand_name' => 'HoanTien',
                'resend_api_keys.primary' => [['key' => 're_fixture_primary'], ['key' => 're_fixture_primary']],
                'default_cashback_rate' => 75,
                'first_withdrawal_min_vnd' => 60000,
                'subsequent_withdrawal_min_vnd' => 15000,
                'withdrawal_fee_vnd' => 1100,
                'bank_transfer_prefix' => 'HTPRO',
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame(['primary' => ['re_fixture_primary'], 'backup' => []], AppSetting::current(fresh: true)->resend_api_keys);
    }

    public function test_resend_keys_survive_save_that_does_not_touch_repeaters(): void
    {
        AppSetting::current(fresh: true)->update([
            'resend_api_keys' => ['primary' => ['re_fixture_primary'], 'backup' => ['re_fixture_backup']],
        ]);

        $page = Livewire::actingAs($this->admin, 'admin')
            ->test(ManageSettings::class)
            ->fillForm([
                'confirmation_password' => 'password',
                'brand_name' => 'HoanTien',
                'brand_slogan' => 'Unrelated change',
                'default_cashback_rate' => 75,
                'first_withdrawal_min_vnd' => 60000,
                'subsequent_withdrawal_min_vnd' => 15000,
                'withdrawal_fee_vnd' => 1100,
                'bank_transfer_prefix' => 'HTPRO',
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame(
            ['primary' => ['re_fixture_primary'], 'backup' => ['re_fixture_backup']],
            AppSetting::current(fresh: true)->resend_api_keys,
        );
        $this->assertSame(['re_fixture_primary'], array_values(array_column(array_values($page->get('data.resend_api_keys.primary')), 'key')));
    }

    #[DataProvider('singletonSecretFields')]
    public function test_clear_secret_consequence_and_status_are_field_scoped(string $field, string $configKey, string $tab, string $componentKey): void
    {
        config([$configKey => 'env-value-'.$field]);
        AppSetting::current(fresh: true)->update([$field => 'db-value-'.$field]);

        $page = Livewire::actingAs($this->admin, 'admin')
            ->test(ManageSettings::class)
            ->mountFormComponentAction($componentKey, 'clear_'.$field);

        $this->assertStringContainsString(
            'Sau khi xoá, hệ thống sẽ dùng key trong .env.',
            (string) $page->instance()->getMountedAction()->getModalDescription(),
            "Expected env consequence for {$field}",
        );

        $html = $page->html();
        $marker = 'id="form.'.$componentKey.'-helper-text"';
        $markerPos = strpos($html, $marker);
        $this->assertNotFalse($markerPos, "Missing helper for {$field}");
        $helperRegion = substr($html, $markerPos, 1600);
        $this->assertStringContainsString('Đã lưu tại admin', $helperRegion, "Expected stored status for {$field}");
    }

    #[DataProvider('singletonSecretFields')]
    public function test_clear_secret_consequence_says_unconfigured_for_each_field_without_env(string $field, string $configKey, string $tab, string $componentKey): void
    {
        config([$configKey => null]);
        AppSetting::current(fresh: true)->update([$field => 'db-value-'.$field]);

        $page = Livewire::actingAs($this->admin, 'admin')
            ->test(ManageSettings::class)
            ->mountFormComponentAction($componentKey, 'clear_'.$field);

        $this->assertStringContainsString(
            'Sau khi xoá, tính năng này sẽ chưa được cấu hình.',
            (string) $page->instance()->getMountedAction()->getModalDescription(),
            "Expected unconfigured consequence for {$field}",
        );
    }

    public static function singletonSecretFields(): array
    {
        return [
            'telegram_bot_token' => ['telegram_bot_token', 'services.telegram.bot_token', 'telegram', 'settings.telegram.telegram_bot_token'],
            'telegram_webhook_secret' => ['telegram_webhook_secret', 'services.telegram.webhook_secret', 'telegram', 'settings.telegram.telegram_webhook_secret'],
            'google_client_secret' => ['google_client_secret', 'services.google.client_secret', 'google', 'settings.google.google_client_secret'],
            'shopee_open_api_secret' => ['shopee_open_api_secret', 'shopee.open_api_secret', 'shopee', 'settings.shopee.shopee_open_api_secret'],
            'shopee_data_api_key' => ['shopee_data_api_key', 'shopee.data_api_key', 'shopee', 'settings.shopee.shopee_data_api_key'],
            'accesstrade_api_token' => ['accesstrade_api_token', 'vouchers.accesstrade_token', 'vouchers', 'settings.vouchers.accesstrade_api_token'],
        ];
    }

    #[DataProvider('singletonSecretFields')]
    public function test_secret_status_helper_env_state_is_field_scoped(string $field, string $configKey, string $tab, string $componentKey): void
    {
        config([$configKey => 'env-value-'.$field]);
        AppSetting::current(fresh: true)->update([$field => null]);

        $page = Livewire::actingAs($this->admin, 'admin')->test(ManageSettings::class);
        $html = $page->html();
        $marker = 'id="form.'.$componentKey.'-helper-text"';
        $markerPos = strpos($html, $marker);
        $this->assertNotFalse($markerPos, "Missing helper for {$field}");
        $helperRegion = substr($html, $markerPos, 1600);
        $this->assertStringContainsString('Đang dùng key từ .env', $helperRegion, "Expected env status for {$field}");
    }

    #[DataProvider('singletonSecretFields')]
    public function test_secret_status_helper_unconfigured_is_field_scoped(string $field, string $configKey, string $tab, string $componentKey): void
    {
        config([$configKey => null]);
        AppSetting::current(fresh: true)->update([$field => null]);

        $page = Livewire::actingAs($this->admin, 'admin')->test(ManageSettings::class);
        $html = $page->html();
        $marker = 'id="form.'.$componentKey.'-helper-text"';
        $markerPos = strpos($html, $marker);
        $this->assertNotFalse($markerPos, "Missing helper for {$field}");
        $helperRegion = substr($html, $markerPos, 1600);
        $this->assertStringContainsString('Chưa cấu hình', $helperRegion, "Expected unconfigured status for {$field}");
        $this->assertStringNotContainsString('Đang dùng key từ .env', $helperRegion, "Env status leaked for {$field}");
    }

    public function test_clear_secret_still_requires_password_under_fresh_grace_proof(): void
    {
        $this->actingAsVerifiedAdmin($this->admin);
        AdminStepUp::recordProof($this->admin);
        $this->assertTrue(AdminStepUp::hasFreshProof($this->admin));

        AppSetting::current(fresh: true)->update(['telegram_bot_token' => 'db-token-grace']);

        Livewire::actingAs($this->admin, 'admin')
            ->test(ManageSettings::class)
            ->callFormComponentAction('settings.telegram.telegram_bot_token', 'clear_telegram_bot_token', data: [])
            ->assertHasFormComponentActionErrors(['confirmation_password' => 'required']);

        $this->assertSame('db-token-grace', AppSetting::current(fresh: true)->telegram_bot_token);
    }
}
