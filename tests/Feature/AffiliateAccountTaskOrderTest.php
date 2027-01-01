<?php

namespace Tests\Feature;

use App\Filament\Resources\AffiliateAccounts\Pages\CreateAffiliateAccount;
use App\Filament\Resources\AffiliateAccounts\Pages\EditAffiliateAccount;
use App\Models\AffiliateAccount;
use App\Models\AppSetting;
use App\Models\User;
use Filament\Forms\Components\Field;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class AffiliateAccountTaskOrderTest extends TestCase
{
    use RefreshDatabase;

    public function test_account_credentials_and_confirmation_precede_optional_tracking_without_weakening_validation(): void
    {
        AppSetting::clearCache();
        AppSetting::create(AppSetting::defaults());
        $admin = User::factory()->create(['is_admin' => true]);
        $expected = ['name', 'affiliate_id', 'is_active', 'confirmation_password', 'default_sub1', 'default_sub2', 'default_sub3'];
        $create = Livewire::actingAs($admin, 'admin')->test(CreateAffiliateAccount::class);
        $fieldNames = static fn ($page): array => collect($page->instance()->form->getFlatFields(withHidden: true))
            ->map(fn (Field $field): string => $field->getName())->values()->all();
        $this->assertSame($expected, $fieldNames($create));
        $create->fillForm(['name' => 'Fixture', 'affiliate_id' => 'invalid', 'default_sub1' => 'bad-tag', 'confirmation_password' => null])
            ->call('create')->assertHasFormErrors(['affiliate_id', 'default_sub1', 'confirmation_password']);
        $this->assertDatabaseCount('affiliate_accounts', 0);

        $account = AffiliateAccount::create(['name' => 'Fixture account', 'affiliate_id' => '17312345678', 'is_active' => true, 'default_sub2' => 'cb']);
        $before = $account->fresh()->getRawOriginal();
        $edit = Livewire::actingAs($admin, 'admin')->test(EditAffiliateAccount::class, ['record' => $account->getRouteKey()]);
        $this->assertSame($expected, $fieldNames($edit));
        $edit->assertFormSet(['default_sub2' => 'cb'])
            ->fillForm(['name' => 'Unsaved change', 'default_sub3' => 'telegram', 'confirmation_password' => 'incorrect'])
            ->call('save')->assertHasFormErrors(['confirmation_password']);
        $this->assertSame($before, $account->fresh()->getRawOriginal());
    }
}
