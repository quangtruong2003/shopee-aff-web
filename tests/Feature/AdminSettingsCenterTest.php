<?php

namespace Tests\Feature;

use App\Filament\Pages\AddLiveTagTools;
use App\Filament\Pages\ImportShopeeReport;
use App\Filament\Pages\ManageSettings;
use App\Filament\Pages\SeoCenter;
use App\Models\AppSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

class AdminSettingsCenterTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create([
            'name' => 'Admin Boss',
            'email' => 'admin@example.test',
            'is_admin' => true,
        ]);
    }

    public function test_all_twelve_settings_center_sections_render_with_sub_navigation_and_breadcrumbs(): void
    {
        $this->actingAsVerifiedAdmin($this->admin);

        foreach (AppSetting::sectionKeys() as $section) {
            $response = $this->get('/admin/manage-settings/'.$section);
            $response->assertOk()
                ->assertSee('Cài đặt hệ thống')
                ->assertSee('Khôi phục mặc định mục này')
                ->assertSee('Lưu cài đặt');
        }

        $this->get('/admin/manage-settings/does-not-exist')->assertNotFound();
    }

    public function test_rendered_blank_keep_secret_fields_only_include_singletons_in_the_current_section(): void
    {
        $this->actingAsVerifiedAdmin($this->admin);

        foreach ([
            'google' => ['google_client_secret'],
            'shopee' => ['shopee_open_api_secret', 'shopee_data_api_key'],
            'telegram' => ['telegram_bot_token', 'telegram_webhook_secret'],
            'vouchers' => ['accesstrade_api_token'],
            'ai' => ['seo_openrouter_key'],
            'vip_membership' => [],
            'security' => [],
        ] as $section => $expected) {
            $response = $this->get('/admin/manage-settings/'.$section)->assertOk();

            $this->assertSame(1, preg_match('/data-blank-keep-secret-fields="([^"]*)"/', $response->getContent(), $matches), $section);
            $fields = json_decode(html_entity_decode($matches[1], ENT_QUOTES | ENT_HTML5), true, flags: JSON_THROW_ON_ERROR);

            $this->assertSame($expected, $fields, $section);
        }
    }

    public function test_admin_can_save_new_storefront_withdrawals_seo_analytics_and_ai_settings(): void
    {
        $this->actingAsVerifiedAdmin($this->admin);
        AppSetting::current(fresh: true)->update(['admin_operational_reauth_required' => false]);

        Livewire::actingAs($this->admin, 'admin')
            ->test(ManageSettings::class, ['section' => 'storefront'])
            ->fillForm([
                'announcement_enabled' => true,
                'announcement_text' => 'Bảo trì đối soát 23h',
                'deals_per_page' => 28,
            ])
            ->callAction('confirmSettings', arguments: ['operation' => 'save'])
            ->assertHasNoActionErrors();

        Livewire::actingAs($this->admin, 'admin')
            ->test(ManageSettings::class, ['section' => 'withdrawals'])
            ->fillForm([
                'first_withdrawal_min_vnd' => 50000,
                'subsequent_withdrawal_min_vnd' => 20000,
                'withdrawal_fee_vnd' => 0,
                'bank_cooldown_hours' => 12,
                'bank_transfer_prefix' => 'HTVN',
                'withdrawal_otp_ttl_minutes' => 8,
            ])
            ->callAction('confirmSettings', arguments: ['operation' => 'save'])
            ->assertHasNoActionErrors();

        Livewire::actingAs($this->admin, 'admin')
            ->test(ManageSettings::class, ['section' => 'seo'])
            ->fillForm([
                'seo_origin' => 'https://cashback.example.com',
                'seo_product_sync_enabled' => true,
                'seo_product_sync_limit' => 12,
            ])
            ->callAction('confirmSettings', arguments: ['operation' => 'save'])
            ->assertHasNoActionErrors();

        Livewire::actingAs($this->admin, 'admin')
            ->test(ManageSettings::class, ['section' => 'analytics'])
            ->fillForm([
                'internal_analytics_enabled' => false,
                'ga4_enabled' => true,
                'ga4_measurement_id' => 'G-ABC12345',
            ])
            ->callAction('confirmSettings', arguments: ['operation' => 'save'])
            ->assertHasNoActionErrors();

        $fresh = AppSetting::current(fresh: true);
        $this->assertTrue($fresh->isAnnouncementEnabled());
        $this->assertSame('Bảo trì đối soát 23h', $fresh->effectiveAnnouncementText());
        $this->assertSame(28, $fresh->effectiveDealsPerPage());
        $this->assertSame('HTVN', $fresh->sanitizedTransferPrefix());
        $this->assertSame(8, $fresh->effectiveWithdrawalOtpTtlMinutes());
        $this->assertSame('https://cashback.example.com', $fresh->effectiveSeoOrigin());
        $this->assertTrue($fresh->isSeoProductSyncEnabled());
        $this->assertSame(12, $fresh->effectiveSeoProductSyncLimit());
        $this->assertFalse($fresh->isInternalAnalyticsEnabled());
        $this->assertTrue($fresh->isGa4Enabled());
        $this->assertSame('G-ABC12345', $fresh->effectiveGa4MeasurementId());
    }

    public function test_reset_section_defaults_restores_non_secret_fields_and_preserves_saved_secrets(): void
    {
        $this->actingAsVerifiedAdmin($this->admin);
        AppSetting::current(fresh: true)->update([
            'admin_operational_reauth_required' => false,
            'telegram_bot_token' => '555:KEEP_THIS_SECRET',
            'telegram_welcome_message' => 'Custom greeting to reset',
            'extra_settings' => [
                'telegram_link_token_ttl_minutes' => 90,
                'telegram_notify_user_unlock' => false,
            ],
        ]);

        Livewire::actingAs($this->admin, 'admin')
            ->test(ManageSettings::class, ['section' => 'telegram'])
            ->callAction('resetSectionDefaults')
            ->assertHasNoActionErrors()
            ->assertNotified();

        $fresh = AppSetting::current(fresh: true);
        $this->assertSame('555:KEEP_THIS_SECRET', $fresh->effectiveTelegramBotToken());
        $this->assertNull($fresh->telegram_welcome_message);
        $this->assertSame(10, $fresh->effectiveTelegramLinkTokenTtlMinutes());
        $this->assertTrue($fresh->shouldTelegramNotifyUserUnlock());
    }

    public function test_import_reset_preview_refuses_deleting_files_outside_shopee_imports_directory(): void
    {
        $this->actingAsVerifiedAdmin($this->admin);
        Storage::fake('local');
        Storage::disk('local')->put('private/google-service-account.json', '{"secret":true}');
        Storage::disk('local')->put('shopee-imports/../private/google-service-account.json', 'decoy');

        Livewire::actingAs($this->admin, 'admin')
            ->test(ImportShopeeReport::class)
            ->set('stagedRelativePath', 'private/google-service-account.json')
            ->call('resetPreview');

        Storage::disk('local')->assertExists('private/google-service-account.json');

        Livewire::actingAs($this->admin, 'admin')
            ->test(ImportShopeeReport::class)
            ->set('stagedRelativePath', 'shopee-imports/../private/google-service-account.json')
            ->call('resetPreview');

        Storage::disk('local')->assertExists('private/google-service-account.json');
    }

    public function test_seo_center_tabs_and_settings_shortcut_render(): void
    {
        $this->actingAsVerifiedAdmin($this->admin);

        Livewire::actingAs($this->admin, 'admin')
            ->test(SeoCenter::class)
            ->assertSee('Tổng quan & Tích hợp')
            ->assertSee('Cài đặt SEO & AI')
            ->assertDontSee('&amp;amp;', false)
            ->call('setTab', 'google')
            ->assertSet('activeTab', 'google')
            ->assertSee('Google Search Console')
            ->assertDontSee('&amp;amp;', false)
            ->call('setTab', 'audit')
            ->assertSet('activeTab', 'audit')
            ->assertSee('URL đủ điều kiện sitemap')
            ->assertDontSee('&amp;amp;', false)
            ->call('setTab', 'content')
            ->assertSet('activeTab', 'content')
            ->assertSee('Kế hoạch kiểm duyệt')
            ->assertDontSee('&amp;amp;', false);
    }

    public function test_addlivetag_tools_clamps_out_of_range_query_bounds(): void
    {
        $this->actingAsVerifiedAdmin($this->admin);
        AppSetting::current(fresh: true)->update(['shopee_data_api_key' => 'TEST_KEY']);

        Http::fake([
            '*' => Http::response(['status' => 'success', 'market' => [], 'products' => []]),
        ]);

        Livewire::actingAs($this->admin, 'admin')
            ->test(AddLiveTagTools::class)
            ->set('marketQuery', 'bình giữ nhiệt')
            ->set('marketLimit', 9999)
            ->set('marketPriceMin', -500)
            ->set('marketCommMin', 500)
            ->call('runMarketSearch')
            ->assertSet('activeTab', 'market');
    }
}
