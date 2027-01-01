<?php

namespace Tests\Feature;

use App\Filament\Resources\ConvertedLinks\Pages\ListConvertedLinks;
use App\Filament\Resources\PrivacyRequests\Pages\ManagePrivacyRequests;
use App\Models\AppSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class AdminOperationalListTaskOrderTest extends TestCase
{
    use RefreshDatabase;

    public function test_native_link_and_privacy_tables_prioritize_actionable_outcomes_without_losing_columns(): void
    {
        AppSetting::clearCache();
        AppSetting::create(AppSetting::defaults());
        $admin = User::factory()->create(['is_admin' => true]);
        $cases = [
            ListConvertedLinks::class => [
                ['affiliate_link', 'short_link_type', 'shortlink_provider', 'product_name', 'item_id', 'user.name', 'created_at', 'source', 'cashback_rate_snapshot', 'country', 'shop_id', 'category_name', 'is_xtra', 'sub_id', 'affiliate_id', 'was_short_link', 'ip_address'],
                ['cashback_rate_snapshot', 'country', 'shop_id', 'category_name', 'is_xtra', 'sub_id', 'affiliate_id', 'was_short_link', 'ip_address'],
                ['affiliate_link', 'shortlink_provider', 'product_name', 'item_id', 'source'],
            ],
            ManagePrivacyRequests::class => [
                ['reference', 'status', 'response_due_at', 'completion_due_at', 'kind', 'user.name', 'first_response_at', 'created_at'],
                ['first_response_at'],
                ['completion_due_at'],
            ],
        ];

        foreach ($cases as $pageClass => [$expected, $hidden, $visibleOptional]) {
            $columns = Livewire::actingAs($admin, 'admin')->test($pageClass)->instance()->getTable()->getColumns();
            $this->assertSame($expected, array_keys($columns));
            foreach ($columns as $key => $column) {
                $this->assertSame(in_array($key, $hidden, true), $column->isToggledHiddenByDefault(), $key);
                $this->assertSame(in_array($key, [...$hidden, ...$visibleOptional], true), $column->isToggleable(), $key);
            }
        }
    }
}
