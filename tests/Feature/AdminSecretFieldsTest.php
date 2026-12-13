<?php

namespace Tests\Feature;

use App\Filament\Pages\ManageSettings;
use App\Models\AppSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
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
}
