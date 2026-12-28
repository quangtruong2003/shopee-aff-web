<?php

namespace Tests\Feature;

use App\Filament\Pages\ManageSettings;
use App\Filament\Resources\Users\Pages\EditUser;
use App\Models\AppSetting;
use App\Models\User;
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
