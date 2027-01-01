<?php

namespace Tests\Feature;

use App\Filament\Resources\ConvertedLinks\Pages\ListConvertedLinks;
use App\Models\AppSetting;
use App\Models\ConvertedLink;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class AdminNativeCopyStateTest extends TestCase
{
    use RefreshDatabase;

    public function test_long_affiliate_link_keeps_abbreviated_table_display_but_copies_the_complete_authorized_value(): void
    {
        AppSetting::clearCache();
        AppSetting::create(AppSetting::defaults());
        $admin = User::factory()->create(['is_admin' => true]);
        $member = User::factory()->create();
        $url = 'https://s.shopee.vn/an_redir?origin_link=https%3A%2F%2Fshopee.vn%2Fproduct%2F100%2F200&affiliate_id=17312345678';
        $record = ConvertedLink::create([
            'user_id' => $member->id,
            'affiliate_id' => '17312345678',
            'country' => 'vn',
            'shop_id' => '100',
            'item_id' => '200',
            'raw_input' => 'https://shopee.vn/product/100/200',
            'clean_landing_url' => 'https://shopee.vn/product/100/200',
            'affiliate_link' => $url,
            'source' => ConvertedLink::SOURCE_WEB,
            'cashback_rate_snapshot' => 50,
        ]);

        $list = Livewire::actingAs($admin, 'admin')->test(ListConvertedLinks::class);
        $column = $list->instance()->getTable()->getColumn('affiliate_link')->record($record);
        $display = (string) $column->formatState($url);
        $this->assertLessThan(strlen($url), strlen($display));
        $this->assertStringEndsWith('...', $display);
        $this->assertSame($url, $column->getCopyableState($url) ?? $display);
    }
}
