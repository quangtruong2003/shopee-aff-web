<?php

namespace Tests\Feature;

use App\Filament\Resources\Users\Pages\EditUser;
use App\Models\AppSetting;
use App\Models\User;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Component;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class AdminUserReadOnlyBankDetailsTest extends TestCase
{
    use RefreshDatabase;

    public function test_bank_details_render_as_readonly_entries_and_cannot_enter_the_edit_payload(): void
    {
        AppSetting::current(fresh: true)->update(['admin_operational_reauth_required' => true]);

        $admin = User::factory()->create(['is_admin' => true]);
        $member = User::factory()->create([
            'name' => 'Synthetic fixture member',
            'bank_code' => 'VCB',
            'bank_account_number' => '0123456789',
            'bank_account_name' => 'SYNTHETIC FIXTURE MEMBER',
        ]);

        $test = Livewire::actingAs($admin, 'admin')
            ->test(EditUser::class, ['record' => $member->getKey()]);

        $page = $test->instance();
        $fields = collect($page->form->getFlatComponents())
            ->filter(fn ($component): bool => $component instanceof Component)
            ->keyBy(fn (Component $component): string => $component->getStatePath());
        $expected = [
            'bank_code' => 'Vietcombank (VCB)',
            'bank_account_number' => '0123456789',
            'bank_account_name' => 'SYNTHETIC FIXTURE MEMBER',
        ];

        foreach ($expected as $key => $value) {
            $entry = $fields->get('data.'.$key);
            $this->assertInstanceOf(TextEntry::class, $entry);
            $this->assertSame($value, $entry->getState());
            $this->assertFalse($entry->isDehydrated());
            $this->assertFalse($entry->isCopyable($value));
        }

        $test->assertSee('Vietcombank (VCB)')
            ->assertSee('0123456789')
            ->assertSee('SYNTHETIC FIXTURE MEMBER');

        // No save or action is called. Even forged client state must be omitted from the form payload.
        $page->data = array_replace($page->data, [
            'bank_code' => 'MB',
            'bank_account_number' => '9999999999',
            'bank_account_name' => 'FORGED VALUE',
            'confirmation_password' => 'password',
        ]);

        $payload = $page->form->getState(shouldCallHooksBefore: false);
        $this->assertSame($member->name, $payload['name']);
        foreach ($expected as $key => $value) {
            $this->assertArrayNotHasKey($key, $payload);
            $this->assertSame($value, $fields->get('data.'.$key)->getState());
        }
    }
}
