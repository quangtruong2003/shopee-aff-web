<?php

namespace Tests\Feature;

use App\Filament\Auth\AdminStepUp;
use App\Filament\Pages\ManageSettings;
use App\Models\AppSetting;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Filament\Forms\Components\Field;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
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

        AppSetting::current(fresh: true)->update(['admin_operational_reauth_required' => true]);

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

        $response = $this->actingAsVerifiedAdmin($this->admin)->get('/admin/manage-settings/telegram');

        $response->assertOk();
        $html = $response->getContent();
        $this->assertStringContainsString('type="password"', $html);
        $this->assertStringNotContainsString('1234567890:AA_SAVED_TOKEN', $html);
        $this->assertStringNotContainsString('isPasswordRevealed', $html);
        $this->assertStringNotContainsString('x-init="isPasswordRevealed = true"', $html);
    }

    public function test_saved_secrets_never_enter_livewire_form_state_or_after_save(): void
    {
        AppSetting::current(fresh: true)->update([
            'brand_name' => 'HoanTien',
            'telegram_bot_token' => '1234567890:AA_SAVED_TOKEN',
            'telegram_webhook_secret' => 'saved-webhook-secret',
        ]);

        $page = Livewire::actingAs($this->admin, 'admin')
            ->test(ManageSettings::class, ['section' => 'telegram'])
            ->assertSet('data.telegram_bot_token', null)
            ->assertSet('data.telegram_webhook_secret', null);

        $page->assertSee('Đã lưu tại admin')
            ->assertDontSee('1234567890:AA_SAVED_TOKEN')
            ->assertDontSee('saved-webhook-secret')
            ->assertDontSee('clipboard')
            ->assertDontSee('isPasswordRevealed');

        $state = json_encode($page->get('data'), JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('1234567890:AA_SAVED_TOKEN', $state);
        $this->assertStringNotContainsString('saved-webhook-secret', $state);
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

        foreach ([
            'telegram' => ['telegram_bot_token' => null, 'telegram_webhook_secret' => null],
            'google' => ['google_client_secret' => null],
            'shopee' => ['shopee_open_api_secret' => null, 'shopee_data_api_key' => null],
            'vouchers' => ['accesstrade_api_token' => null],
            'general' => ['brand_slogan' => null],
        ] as $section => $fields) {
            Livewire::actingAs($this->admin, 'admin')->test(ManageSettings::class, ['section' => $section])
                ->fillForm($fields)->set('data.confirmation_password', 'password')->call('save')
                ->assertHasNoFormErrors();
        }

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
                'brand_name' => 'HoanTien',
                'support_url' => null,
                'brand_slogan' => null,
            ])
            ->set('data.confirmation_password', 'password')
            ->call('save')
            ->assertHasNoFormErrors();

        $fresh = AppSetting::current(fresh: true);
        $this->assertNull($fresh->support_url);
        $this->assertNull($fresh->brand_slogan);
    }

    public function test_extra_addlivetag_keys_blank_rows_dropped_and_empty_list_keeps_stored_keys(): void
    {
        AppSetting::current(fresh: true)->update([
            'brand_name' => 'HoanTien',
            'shopee_data_api_key' => 'main-key',
            'shopee_data_api_extra_keys' => ['extra-old'],
        ]);

        // Form state never contains stored extra key plaintext.
        $page = Livewire::actingAs($this->admin, 'admin')
            ->test(ManageSettings::class, ['section' => 'shopee'])
            ->assertSet('data.shopee_data_api_extra_keys', [])
            ->assertDontSee('extra-old');

        // Blank rows dropped, valid kept, duplicates deduped. Blank row must not validation-error.
        Livewire::actingAs($this->admin, 'admin')
            ->test(ManageSettings::class, ['section' => 'shopee'])
            ->fillForm([
                'brand_name' => 'HoanTien',
                'shopee_data_api_key' => 'main-key',
                'shopee_data_api_extra_keys' => [['key' => null], ['key' => 'extra-one'], ['key' => 'extra-one'], ['key' => '']],
            ])
            ->set('data.confirmation_password', 'password')
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame(['extra-one'], AppSetting::current(fresh: true)->shopee_data_api_extra_keys);

        // Empty replace list is blank-keep, not a silent wipe.
        Livewire::actingAs($this->admin, 'admin')
            ->test(ManageSettings::class, ['section' => 'shopee'])
            ->fillForm([
                'brand_name' => 'HoanTien',
                'shopee_data_api_key' => 'main-key',
                'shopee_data_api_extra_keys' => [],
            ])
            ->set('data.confirmation_password', 'password')
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame(['extra-one'], AppSetting::current(fresh: true)->shopee_data_api_extra_keys);

        // Explicit clear action wipes the stored list (with step-up password).
        Livewire::actingAs($this->admin, 'admin')
            ->test(ManageSettings::class, ['section' => 'shopee'])
            ->callFormComponentAction('shopee_data_api_extra_keys', 'clear_shopee_data_api_extra_keys', data: ['confirmation_password' => 'password'])
            ->assertHasNoFormComponentActionErrors();

        $this->assertNull(AppSetting::current(fresh: true)->shopee_data_api_extra_keys);
    }

    public function test_new_singleton_secret_value_replaces_stored_value(): void
    {
        AppSetting::current(fresh: true)->update([
            'brand_name' => 'HoanTien',
            'telegram_bot_token' => 'old-db-token',
        ]);

        Livewire::actingAs($this->admin, 'admin')
            ->test(ManageSettings::class, ['section' => 'telegram'])
            ->fillForm([
                'brand_name' => 'HoanTien',
                'telegram_bot_token' => 'new-token-value',
            ])
            ->set('data.confirmation_password', 'password')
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
            ->test(ManageSettings::class, ['section' => 'telegram'])
            ->fillForm([
                'brand_name' => 'HoanTien',
                // Changed vs stored.
                'telegram_bot_token' => 'new-telegram-token',
                // Submitted but identical to stored → unchanged.
                'google_client_secret' => 'same-google-secret',
                // Blank → blank-keep, unchanged.
                'shopee_data_api_key' => null,
            ])
            ->set('data.confirmation_password', 'password')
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
                'brand_name' => 'HoanTien',
                'brand_slogan' => 'slogan after',
                'telegram_bot_token' => 'same-telegram-token',
            ])
            ->set('data.confirmation_password', 'password')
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
        ]);

        $savedNotices = [];
        Log::listen(function (MessageLogged $event) use (&$savedNotices): void {
            if ($event->message === 'admin.secret.saved') {
                $savedNotices[] = $event->context;
            }
        });

        Livewire::actingAs($this->admin, 'admin')->test(ManageSettings::class, ['section' => 'shopee'])
            ->fillForm(['shopee_data_api_extra_keys' => [['key' => 'extra-new']]])
            ->set('data.confirmation_password', 'password')->call('save')->assertHasNoFormErrors();

        $this->assertCount(1, $savedNotices);
        $this->assertSame(['shopee_data_api_extra_keys'], $savedNotices[0]['fields'] ?? null);
        $encoded = json_encode($savedNotices);
        $this->assertStringNotContainsString('extra-new', (string) $encoded);
    }

    public function test_clear_secret_requires_password_and_removes_db_value_but_env_fallback_in_consequence(): void
    {
        config(['services.telegram.bot_token' => 'env-token-should-not-resurface']);
        AppSetting::current(fresh: true)->update(['telegram_bot_token' => 'db-token-to-clear']);

        Log::spy();

        $page = Livewire::actingAs($this->admin, 'admin')
            ->test(ManageSettings::class, ['section' => 'telegram'])
            ->mountFormComponentAction('telegram_bot_token', 'clear_telegram_bot_token')
            ->assertSeeHtml('type="password"');
        $this->assertStringContainsString('Sau khi xoá, hệ thống sẽ dùng key trong .env.', (string) $page->instance()->getMountedAction()->getModalDescription());

        $page->callFormComponentAction('telegram_bot_token', 'clear_telegram_bot_token', data: ['confirmation_password' => 'wrong-password'])
            ->assertHasFormComponentActionErrors(['confirmation_password' => 'current_password']);
        $this->assertSame('db-token-to-clear', AppSetting::current(fresh: true)->telegram_bot_token);

        $page->callFormComponentAction('telegram_bot_token', 'clear_telegram_bot_token', data: ['confirmation_password' => 'password'])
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
            ->test(ManageSettings::class, ['section' => 'telegram'])
            ->mountFormComponentAction('telegram_bot_token', 'clear_telegram_bot_token');
        $this->assertStringContainsString('Sau khi xoá, tính năng này sẽ chưa được cấu hình.', (string) $page->instance()->getMountedAction()->getModalDescription());

        AppSetting::current(fresh: true)->update(['shopee_data_api_key' => 'stored-data-key-to-clear']);
        $page = Livewire::actingAs($this->admin, 'admin')->test(ManageSettings::class, ['section' => 'shopee'])
            ->mountFormComponentAction('shopee_data_api_key', 'clear_shopee_data_api_key');
        $this->assertStringContainsString('Sau khi xoá, hệ thống sẽ dùng key trong .env.', (string) $page->instance()->getMountedAction()->getModalDescription());
    }

    public function test_only_persisted_credentials_offer_clear_and_corrupt_storage_is_recoverable(): void
    {
        config(['services.telegram.bot_token' => 'env-only-fixture']);
        AppSetting::current(fresh: true)->update(['telegram_bot_token' => null]);
        $envOnly = Livewire::actingAs($this->admin, 'admin')
            ->test(ManageSettings::class, ['section' => 'telegram'])
            ->assertSee('Đang dùng key từ .env')
            ->assertDontSee('Xoá key đã lưu');
        $envOnly->mountAction(TestAction::make('clear_telegram_bot_token')->schemaComponent('telegram_bot_token'));
        $this->assertSame([], $envOnly->instance()->mountedActions);
        $this->assertNull(AppSetting::current(fresh: true)->getRawOriginal('telegram_bot_token'));
        config(['services.telegram.bot_token' => null]);
        Livewire::actingAs($this->admin, 'admin')
            ->test(ManageSettings::class, ['section' => 'telegram'])
            ->assertSee('Chưa cấu hình')
            ->assertDontSee('Xoá key đã lưu');

        // A persisted but unreadable encrypted value is not the same as absence.
        DB::table('app_settings')->update(['telegram_bot_token' => 'invalid-encrypted-test-value']);
        AppSetting::clearCache();
        $page = Livewire::actingAs($this->admin, 'admin')
            ->test(ManageSettings::class, ['section' => 'telegram'])
            ->assertSee('Không đọc được key đã lưu')
            ->assertDontSee('invalid-encrypted-test-value')
            ->assertActionVisible(TestAction::make('clear_telegram_bot_token')->schemaComponent('telegram_bot_token'));
        $page->callFormComponentAction('telegram_bot_token', 'clear_telegram_bot_token', data: ['confirmation_password' => 'password'])
            ->assertHasNoFormComponentActionErrors();
        $this->assertNull(AppSetting::current(fresh: true)->getRawOriginal('telegram_bot_token'));
    }

    public function test_corrupt_vip_bank_account_clear_is_native_after_content_and_password_protected(): void
    {
        $setting = AppSetting::current(fresh: true);
        $setting->forceFill(['extra_settings' => array_merge((array) $setting->extra_settings, [AppSetting::VIP_BANK_ACCOUNT_ENCRYPTED_KEY => 'invalid-vip-cipher-fixture'])])->save();
        $page = Livewire::actingAs($this->admin, 'admin')
            ->test(ManageSettings::class, ['section' => 'vip_membership'])
            ->assertSee('Không đọc được số tài khoản đã lưu')
            ->assertDontSee('invalid-vip-cipher-fixture');
        $action = TestAction::make('clear_vip_receiving_bank_account')->schemaComponent('vip_receiving_bank_account');
        $page->assertActionVisible($action);
        $field = $page->instance()->getSchema('form')->getComponentByStatePath('vip_receiving_bank_account');
        $slot = $field->getChildSchema(Field::AFTER_CONTENT_SCHEMA_KEY);
        $this->assertNotNull($slot);
        $this->assertSame($field, $slot->getComponents()[0]->getSchemaComponent());
        $page->callFormComponentAction('vip_receiving_bank_account', 'clear_vip_receiving_bank_account', data: ['confirmation_password' => 'wrong'])
            ->assertHasFormComponentActionErrors(['confirmation_password' => 'current_password']);
        $this->assertTrue(AppSetting::current(fresh: true)->hasPersistedVipReceivingBankAccount());
        $page->callFormComponentAction('vip_receiving_bank_account', 'clear_vip_receiving_bank_account', data: ['confirmation_password' => 'password'])
            ->assertHasNoFormComponentActionErrors();
        $this->assertFalse(AppSetting::current(fresh: true)->hasPersistedVipReceivingBankAccount());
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
        $html = $this->actingAsVerifiedAdmin($this->admin)->get('/admin/manage-settings/google')->getContent();
        $this->assertStringContainsString('Đang dùng key từ .env', $html);
        $this->actingAsVerifiedAdmin($this->admin)->get('/admin/manage-settings/telegram')->assertSee('Chưa cấu hình');

        // DB present -> stored state.
        AppSetting::current(fresh: true)->update(['telegram_bot_token' => 'db-token-status']);
        clearstatcache(true);
        $html = $this->actingAsVerifiedAdmin($this->admin)->get('/admin/manage-settings/telegram')->getContent();
        $this->assertStringContainsString('Đã lưu tại admin', $html);
    }

    #[DataProvider('singletonSecretFields')]
    public function test_clear_secret_consequence_and_status_are_field_scoped(string $field, string $configKey, string $tab, string $componentKey): void
    {
        config([$configKey => 'env-value-'.$field]);
        AppSetting::current(fresh: true)->update([$field => 'db-value-'.$field]);

        $page = Livewire::actingAs($this->admin, 'admin')
            ->test(ManageSettings::class, ['section' => $tab])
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
            ->test(ManageSettings::class, ['section' => $tab])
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
            'telegram_bot_token' => ['telegram_bot_token', 'services.telegram.bot_token', 'telegram', 'telegram_bot_token'],
            'telegram_webhook_secret' => ['telegram_webhook_secret', 'services.telegram.webhook_secret', 'telegram', 'telegram_webhook_secret'],
            'google_client_secret' => ['google_client_secret', 'services.google.client_secret', 'google', 'google_client_secret'],
            'shopee_open_api_secret' => ['shopee_open_api_secret', 'shopee.open_api_secret', 'shopee', 'shopee_open_api_secret'],
            'shopee_data_api_key' => ['shopee_data_api_key', 'shopee.data_api_key', 'shopee', 'shopee_data_api_key'],
            'accesstrade_api_token' => ['accesstrade_api_token', 'vouchers.accesstrade_token', 'vouchers', 'accesstrade_api_token'],
        ];
    }

    #[DataProvider('singletonSecretFields')]
    public function test_secret_status_helper_env_state_is_field_scoped(string $field, string $configKey, string $tab, string $componentKey): void
    {
        config([$configKey => 'env-value-'.$field]);
        AppSetting::current(fresh: true)->update([$field => null]);

        $page = Livewire::actingAs($this->admin, 'admin')->test(ManageSettings::class, ['section' => $tab]);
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

        $page = Livewire::actingAs($this->admin, 'admin')->test(ManageSettings::class, ['section' => $tab]);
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
            ->test(ManageSettings::class, ['section' => 'telegram'])
            ->callFormComponentAction('telegram_bot_token', 'clear_telegram_bot_token', data: [])
            ->assertHasFormComponentActionErrors(['confirmation_password' => 'required']);

        $this->assertSame('db-token-grace', AppSetting::current(fresh: true)->telegram_bot_token);
    }
}
