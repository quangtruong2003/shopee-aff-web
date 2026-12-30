<?php

namespace Tests\Feature;

use App\Filament\Auth\AdminLogin;
use App\Filament\Pages\ImportShopeeReport;
use App\Filament\Pages\ManageSettings;
use App\Models\AppSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class AdminRedesignBehaviorTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create([
            'name' => 'Admin Redesign',
            'email' => 'admin-redesign@example.test',
            'is_admin' => true,
        ]);
    }

    public function test_import_preview_is_invalidated_when_file_input_changes(): void
    {
        Livewire::actingAs($this->admin, 'admin')
            ->test(ImportShopeeReport::class)
            ->set('preview', ['total_rows' => 3, 'errors' => []])
            ->set('previewSource', 'file')
            ->set('stagedRelativePath', 'shopee-imports/stale.csv')
            ->set('stagedOriginalName', 'stale.csv')
            ->set('data.report_file', ['stale.csv'])
            ->assertSet('preview', null)
            ->assertSet('previewSource', null)
            ->assertSet('stagedRelativePath', null)
            ->assertSet('stagedOriginalName', null);
    }

    public function test_import_preview_is_invalidated_when_api_filters_or_mode_change(): void
    {
        Livewire::actingAs($this->admin, 'admin')
            ->test(ImportShopeeReport::class)
            ->set('preview', ['total_rows' => 2, 'errors' => []])
            ->set('previewSource', 'api')
            ->set('stagedApiFilters', ['from' => '2026-01-01', 'to' => '2026-01-07'])
            ->set('syncFrom', '2026-02-01')
            ->assertSet('preview', null)
            ->assertSet('stagedApiFilters', null);

        Livewire::actingAs($this->admin, 'admin')
            ->test(ImportShopeeReport::class)
            ->set('preview', ['total_rows' => 2, 'errors' => []])
            ->set('previewSource', 'file')
            ->call('setImportMode', 'api')
            ->assertSet('activeMode', 'api')
            ->assertSet('preview', null);
    }

    public function test_clear_secret_action_only_renders_when_admin_stored_value_exists(): void
    {
        config(['services.telegram.bot_token' => null]);
        AppSetting::current(fresh: true)->update(['telegram_bot_token' => null]);

        Livewire::actingAs($this->admin, 'admin')
            ->test(ManageSettings::class, ['section' => 'telegram'])
            ->assertDontSee('Xoá key đã lưu');

        AppSetting::current(fresh: true)->update(['telegram_bot_token' => 'stored-token']);
        AppSetting::current(fresh: true)->secretSource('telegram_bot_token');

        Livewire::actingAs($this->admin, 'admin')
            ->test(ManageSettings::class, ['section' => 'telegram'])
            ->assertSee('Xoá key đã lưu');
    }

    public function test_admin_login_validation_messages_are_vietnamese(): void
    {
        $component = Livewire::test(AdminLogin::class)
            ->set('data.email', '')
            ->call('authenticate');

        $component->assertHasErrors(['data.email']);
        $this->assertSame('Vui lòng nhập email quản trị.', $component->errors()->first('data.email'));

        $component = Livewire::test(AdminLogin::class)
            ->set('data.email', 'khong-phai-email')
            ->call('authenticate');

        $this->assertSame('Email quản trị không đúng định dạng.', $component->errors()->first('data.email'));
    }
}
