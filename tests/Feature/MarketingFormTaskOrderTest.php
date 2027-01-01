<?php

namespace Tests\Feature;

use App\Filament\Resources\FlashCampaigns\Pages\CreateFlashCampaign;
use App\Filament\Resources\Missions\Pages\CreateMission;
use App\Filament\Resources\PromoCodes\Pages\CreatePromoCode;
use App\Models\AppSetting;
use App\Models\FlashCampaign;
use App\Models\Mission;
use App\Models\PromoCode;
use App\Models\User;
use Filament\Forms\Components\Field;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class MarketingFormTaskOrderTest extends TestCase
{
    use RefreshDatabase;

    public function test_operational_fields_precede_presentation_fields_using_native_form_order(): void
    {
        AppSetting::clearCache();
        AppSetting::create(AppSetting::defaults());
        $admin = User::factory()->create(['is_admin' => true]);

        $cases = [
            CreatePromoCode::class => [
                'code', 'name', 'reward_type', 'reward_value', 'max_discount_vnd', 'budget_cap_vnd', 'min_commission_vnd',
                'ticket_ttl_hours', 'max_total_uses', 'max_uses_per_user', 'first_order_only', 'vip_only',
                'starts_at', 'ends_at', 'is_active', 'description', 'confirmation_password',
            ],
            CreateFlashCampaign::class => [
                'title', 'boost_percent', 'max_bonus_per_order_vnd', 'min_order_amount_vnd', 'max_claims', 'budget_cap_vnd',
                'starts_at', 'ends_at', 'is_active', 'slug', 'subtitle', 'badge_text', 'target_category', 'cta_url', 'confirmation_password',
            ],
            CreateMission::class => [
                'title', 'mission_type', 'target_count', 'reward_type', 'reward_value', 'boost_ticket_ttl_hours',
                'period', 'min_net_commission_vnd', 'is_active', 'key', 'sort_order', 'description', 'confirmation_password',
            ],
        ];

        foreach ($cases as $pageClass => $expected) {
            $page = Livewire::actingAs($admin, 'admin')->test($pageClass);
            $names = collect($page->instance()->form->getFlatFields(withHidden: true))
                ->map(fn (Field $field): string => $field->getName())->values()->all();
            $this->assertSame($expected, $names, $pageClass);
        }

        $this->assertDatabaseCount((new PromoCode)->getTable(), 0);
        $this->assertDatabaseCount((new FlashCampaign)->getTable(), 0);
        $this->assertDatabaseCount((new Mission)->getTable(), 0);
    }
}
