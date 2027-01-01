<?php

namespace Tests\Feature;

use App\Filament\Pages\ManageSettings;
use App\Filament\Resources\AdminAuditLogs\Pages\ListAdminAuditLogs;
use App\Filament\Resources\FlashCampaigns\Pages\CreateFlashCampaign;
use App\Filament\Resources\FlashCampaigns\Pages\ListFlashCampaigns;
use App\Filament\Resources\SeoMetadata\Pages\ManageSeoMetadata;
use App\Filament\Resources\Users\Pages\EditUser;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Filament\Support\SeoPageOptions;
use App\Models\AdminAuditLog;
use App\Models\AppSetting;
use App\Models\FlashCampaign;
use App\Models\SeoMetadata;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Filament\Infolists\Components\TextEntry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class AdminFormUxTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        AppSetting::clearCache();
        AppSetting::create(AppSetting::defaults());
    }

    public function test_manage_settings_validates_form_before_opening_confirmation_dialog(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);

        $invalid = Livewire::actingAs($admin, 'admin')
            ->test(ManageSettings::class, ['section' => 'cashback'])
            ->fillForm(['default_cashback_rate' => null])
            ->call('requestSave')
            ->assertHasFormErrors(['default_cashback_rate' => 'required']);

        $this->assertSame([], $invalid->instance()->mountedActions);

        $valid = Livewire::actingAs($admin, 'admin')
            ->test(ManageSettings::class, ['section' => 'cashback'])
            ->fillForm(['default_cashback_rate' => 45])
            ->call('requestSave')
            ->assertHasNoFormErrors();

        $this->assertSame('confirmSettings', $valid->instance()->mountedActions[0]['name'] ?? null);
    }

    public function test_settings_preflight_reuses_domain_validation_without_writes_or_password(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $before = AppSetting::current(fresh: true)->getRawOriginal();
        $auditCount = AdminAuditLog::query()->count();
        $security = Livewire::actingAs($admin, 'admin')
            ->test(ManageSettings::class, ['section' => 'security'])
            ->fillForm(['google_step_up_enabled' => false, 'telegram_step_up_enabled' => false])
            ->call('requestSave')
            ->assertHasErrors(['data.google_step_up_enabled'])
            ->assertDispatched('form-validation-error')
            ->assertDispatched('settings-domain-validation-error');
        $this->assertSame([], $security->instance()->mountedActions);
        $cashback = Livewire::actingAs($admin, 'admin')
            ->test(ManageSettings::class, ['section' => 'cashback'])
            ->fillForm(['default_cashback_rate' => 100])
            ->call('requestSave')
            ->assertHasErrors(['data.default_cashback_rate']);
        $this->assertSame([], $cashback->instance()->mountedActions);
        $this->assertSame($before, AppSetting::current(fresh: true)->getRawOriginal());
        $this->assertSame($auditCount, AdminAuditLog::query()->count());
    }

    public function test_preflight_read_does_not_initialize_missing_settings_row(): void
    {
        AppSetting::query()->delete();
        AppSetting::currentForValidation()->assertSectionPayloadValid('cashback', ['default_cashback_rate' => 45]);
        $this->assertSame(0, AppSetting::query()->count());
    }

    public function test_locked_settings_save_revalidates_after_successful_preflight(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        AppSetting::current(fresh: true)->applySectionPayload('cashback', ['default_cashback_rate' => 45]);
        AppSetting::current(fresh: true)->applySectionPayload('margin_guardrails', ['min_platform_margin_percent' => 10]);
        $page = Livewire::actingAs($admin, 'admin')
            ->test(ManageSettings::class, ['section' => 'cashback'])
            ->fillForm(['default_cashback_rate' => 85])
            ->call('requestSave')
            ->assertHasNoErrors();
        $this->assertSame('confirmSettings', $page->instance()->mountedActions[0]['name'] ?? null);
        AppSetting::current(fresh: true)->applySectionPayload('margin_guardrails', ['min_platform_margin_percent' => 25]);
        $page->setActionData(['confirmation_password' => 'password'])
            ->callMountedAction()
            ->assertHasErrors(['data.default_cashback_rate'])
            ->assertDispatched('settings-domain-validation-error');
        $this->assertSame([], $page->instance()->mountedActions);
        $this->assertSame(85, $page->get('data.default_cashback_rate'));
        $this->assertSame(45, AppSetting::current(fresh: true)->default_cashback_rate);
    }

    public function test_cashback_legacy_always_applied_policy_is_read_only_and_not_rewritten(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        AppSetting::current(fresh: true)->update(['auto_unlock_completed' => false]);
        Livewire::actingAs($admin, 'admin')
            ->test(ManageSettings::class, ['section' => 'cashback'])
            ->assertSee('Luôn áp dụng')
            ->assertFormFieldDoesNotExist('auto_unlock_completed')
            ->fillForm(['default_cashback_rate' => 45])
            ->call('requestSave')
            ->setActionData(['confirmation_password' => 'password'])
            ->callMountedAction()
            ->assertHasNoActionErrors();
        $this->assertFalse(AppSetting::current(fresh: true)->auto_unlock_completed);
    }

    public function test_flash_boost_discloses_current_configured_ceiling_not_requested_payout(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        AppSetting::current(fresh: true)->applySectionPayload('margin_guardrails', [
            'min_platform_margin_percent' => 15,
            'max_buyer_boost_percent' => 10,
        ]);
        AppSetting::current(fresh: true)->applySectionPayload('cashback', ['default_cashback_rate' => 80]);
        $page = Livewire::actingAs($admin, 'admin')
            ->test(CreateFlashCampaign::class)
            ->fillForm(['boost_percent' => 8])
            ->assertSee('Mức cộng thêm yêu cầu')
            ->assertSee('Mức yêu cầu +8% vượt trần hiện tại +5%');
        $page->fillForm(['boost_percent' => 4])
            ->assertDontSee('vượt trần hiện tại')
            ->assertSee('Trần hiện tại +5%');
        $this->assertSame(0, FlashCampaign::query()->count());
    }

    public function test_admin_list_labels_explain_actual_lock_and_audit_field_state_without_raw_values(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $locked = User::factory()->create(['withdrawal_locked' => true]);
        $unlocked = User::factory()->create(['withdrawal_locked' => false]);
        Livewire::actingAs($admin, 'admin')
            ->test(ListUsers::class)
            ->assertCanSeeTableRecords([$locked, $unlocked])
            ->assertSee('Đang khóa rút tiền')
            ->assertSee('Không khóa rút tiền');

        $log = AdminAuditLog::create(['admin_id' => $admin->id, 'action' => 'settings.updated',
            'old_values_json' => ['default_cashback_rate' => 'fixture-before'], 'new_values_json' => ['default_cashback_rate' => 'fixture-after']]);
        Livewire::actingAs($admin, 'admin')
            ->test(ListAdminAuditLogs::class)
            ->assertCanSeeTableRecords([$log])
            ->assertSee('Thay đổi')
            ->assertSee('Cập nhật cài đặt')
            ->assertSee('settings.updated')
            ->assertSee('default_cashback_rate')
            ->assertDontSee('fixture-before')
            ->assertDontSee('fixture-after');
    }

    public function test_flash_list_keeps_requested_value_distinct_from_current_configured_ceiling(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        AppSetting::current(fresh: true)->applySectionPayload('margin_guardrails', ['min_platform_margin_percent' => 15, 'max_buyer_boost_percent' => 10]);
        AppSetting::current(fresh: true)->applySectionPayload('cashback', ['default_cashback_rate' => 80]);
        $campaign = FlashCampaign::create(['title' => 'Fixture Flash', 'slug' => 'fixture-flash',
            'boost_percent' => 20, 'max_bonus_per_order_vnd' => 50000, 'min_order_amount_vnd' => 0,
            'starts_at' => now()->subHour(), 'ends_at' => now()->addHour(), 'is_active' => true]);
        Livewire::actingAs($admin, 'admin')
            ->test(ListFlashCampaigns::class)
            ->assertCanSeeTableRecords([$campaign])
            ->assertSee('Mức cộng yêu cầu')
            ->assertSee('+20%')
            ->assertSee('Trần theo hoàn gốc mặc định +5%')
            ->assertSee('thực tế có thể thấp hơn');
        $this->assertSame(20, $campaign->fresh()->boost_percent);
    }

    public function test_seo_literal_route_names_show_human_labels_paths_and_native_full_read_only_detail(): void
    {
        $this->assertSame('Săn Deal Hôm Nay', SeoPageOptions::pageKeyLabel('deals.index'));
        $this->assertSame('/san-deal', SeoPageOptions::pagePath('deals.index'));
        $this->assertSame('Chưa ánh xạ (home)', SeoPageOptions::pageKeyLabel('home'));
        $this->assertNull(SeoPageOptions::pagePath('home'));
        $admin = User::factory()->create(['is_admin' => true]);
        $seo = SeoMetadata::factory()->create(['route_name' => 'deals.index',
            'title' => 'Tiêu đề SEO đầy đủ '.str_repeat('a', 65), 'description' => 'Mô tả dài '.str_repeat('b', 80).' Cuối mô tả kiểm thử']);
        $other = SeoMetadata::factory()->create(['route_name' => 'converter.index']);
        $page = Livewire::actingAs($admin, 'admin')
            ->test(ManageSeoMetadata::class)
            ->searchTable('Săn Deal Hôm Nay')
            ->assertCanSeeTableRecords([$seo])
            ->assertCanNotSeeTableRecords([$other])
            ->assertSee('Săn Deal Hôm Nay')
            ->assertSee('/san-deal');
        $action = TestAction::make('view')->table($seo);
        $page->mountAction($action)->assertActionMounted($action);
        $schema = $page->instance()->getSchema($page->instance()->getMountedActionSchemaName());
        $description = collect($schema->getComponents())->first(fn ($entry) => $entry instanceof TextEntry && $entry->getName() === 'description');
        $this->assertNotNull($description);
        $this->assertSame($seo->description, $description->getState());
    }

    public function test_edit_user_validates_form_before_opening_confirmation_dialog(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $member = User::factory()->create();

        $invalid = Livewire::actingAs($admin, 'admin')
            ->test(EditUser::class, ['record' => $member->getKey()])
            ->fillForm(['name' => '', 'confirmation_password' => 'password'])
            ->call('requestSave')
            ->assertHasFormErrors(['name' => 'required']);

        $this->assertSame([], $invalid->instance()->mountedActions);

        $valid = Livewire::actingAs($admin, 'admin')
            ->test(EditUser::class, ['record' => $member->getKey()])
            ->fillForm(['name' => 'Tên hợp lệ', 'confirmation_password' => 'password'])
            ->call('requestSave')
            ->assertHasNoErrors();

        $this->assertSame('confirmSaveUser', $valid->instance()->mountedActions[0]['name'] ?? null);
    }

    public function test_money_inputs_display_thousands_separators_and_save_integers(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        AppSetting::current()->update(['shopee_data_api_cap_vnd' => 40000]);
        AppSetting::clearCache();

        $page = Livewire::actingAs($admin, 'admin')
            ->test(ManageSettings::class, ['section' => 'shopee']);

        $this->assertSame('40.000', $page->get('data.shopee_data_api_cap_vnd'));

        $page->fillForm(['shopee_data_api_cap_vnd' => '45.000'])
            ->call('requestSave')
            ->assertHasNoFormErrors()
            ->setActionData(['confirmation_password' => 'password'])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $this->assertSame(45000, AppSetting::current(fresh: true)->shopee_data_api_cap_vnd);
    }
}
