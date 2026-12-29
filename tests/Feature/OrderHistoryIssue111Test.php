<?php

namespace Tests\Feature;

use App\Models\CashbackOrder;
use App\Models\ConvertedLink;
use App\Models\ProductSeoSnapshot;
use App\Models\User;
use App\Services\OrderImageResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OrderHistoryIssue111Test extends TestCase
{
    use RefreshDatabase;

    public function test_order_card_groups_items_shows_thumbnail_quantity_mixed_amounts_and_fallback(): void
    {
        $member = User::factory()->create();
        $other = User::factory()->create();

        $first = CashbackOrder::create([
            'unique_item_key' => 'ORD-GRP:ITEM-1:nomodel',
            'user_id' => $member->id,
            'order_id' => 'ORD-GRP',
            'shop_id' => '300001',
            'item_id' => 'ITEM-1',
            'item_name' => 'Máy lọc không khí mini để bàn dùng cho phòng ngủ và văn phòng nhỏ',
            'item_image_url' => 'https://cf.shopee.vn/file/abc123456789',
            'quantity' => 2,
            'shopee_status' => 'Pending',
            'payout_status' => CashbackOrder::PAYOUT_PENDING,
            'order_amount_vnd' => 129000,
            'cashback_amount_vnd' => 14000,
            'unlocked_amount_vnd' => 0,
            'ordered_at' => now()->subDay(),
        ]);
        CashbackOrder::create([
            'unique_item_key' => 'ORD-GRP:ITEM-2:nomodel',
            'user_id' => $member->id,
            'order_id' => 'ORD-GRP',
            'shop_id' => '300001',
            'item_id' => 'ITEM-2',
            'item_name' => 'Cáp sạc thử nghiệm',
            'quantity' => 1,
            'shopee_status' => 'Completed',
            'payout_status' => CashbackOrder::PAYOUT_UNLOCKED,
            'order_amount_vnd' => 90000,
            'cashback_amount_vnd' => 9000,
            'unlocked_amount_vnd' => 9000,
            'ordered_at' => now()->subDay(),
        ]);
        CashbackOrder::create([
            'unique_item_key' => 'ORD-GRP:ITEM-OTHER:nomodel',
            'user_id' => $other->id,
            'order_id' => 'ORD-GRP',
            'item_id' => 'ITEM-OTHER',
            'item_name' => 'ĐƠN NGƯỜI KHÁC',
            'shopee_status' => 'Completed',
            'payout_status' => CashbackOrder::PAYOUT_PENDING,
            'order_amount_vnd' => 500000,
            'cashback_amount_vnd' => 50000,
            'ordered_at' => now()->subDay(),
        ]);

        $response = $this->actingAs($member)->get(route('orders.index'))->assertOk();
        $html = $response->getContent();

        $this->assertSame(1, substr_count($html, 'data-order-id="ORD-GRP"'));
        $this->assertStringNotContainsString('ĐƠN NGƯỜI KHÁC', $html);
        $this->assertStringContainsString('https://cf.shopee.vn/file/abc123456789', $html);
        $this->assertStringContainsString('+1 sản phẩm', $html);
        $this->assertStringContainsString('Số lượng: 3', $html);
        $this->assertStringContainsString('Nhiều trạng thái', $html);
        $this->assertStringContainsString('23.000đ', $html); // 14,000 + 9,000 total cashback
        $this->assertStringContainsString('Đã cộng: 9.000đ', $html);
        $this->assertStringContainsString('Còn chờ: 14.000đ', $html);
        $this->assertStringContainsString($first->item_name, $html);
        $this->assertStringContainsString('loading="lazy"', $html);
        $this->assertStringContainsString('data-image-fallback', $html);
        $this->assertStringContainsString('data-image-placeholder', $html);

        // Link thumbnail fallback is privacy-scoped to the owner and exact item.
        $this->actingAs($member)->get(route('orders.index', ['q' => 'cap sac']))->assertOk()
            ->assertSee('ORD-GRP')
            ->assertSee('Máy lọc không khí mini', false)
            ->assertSee('+1 sản phẩm')
            ->assertSee('23.000đ');

        $detail = $this->actingAs($member)->get(route('orders.show', ['order_id' => 'ORD-GRP']))
            ->assertOk()
            ->assertSee('Máy lọc không khí mini', false)
            ->assertSee('Cáp sạc thử nghiệm')
            ->assertSee('Dự kiến')
            ->assertSee('Chờ xác nhận hoa hồng')
            ->assertSee('https://cf.shopee.vn/file/abc123456789')
            ->assertDontSee('ĐƠN NGƯỜI KHÁC');
        $this->assertStringContainsString('data-image-placeholder', $detail->getContent());
    }

    public function test_order_card_uses_owner_link_or_catalog_image_and_rejects_unsafe_urls(): void
    {
        $member = User::factory()->create();
        $other = User::factory()->create();

        ConvertedLink::create([
            'user_id' => $other->id,
            'affiliate_id' => '17392840123',
            'country' => 'vn',
            'shop_id' => '300001',
            'item_id' => 'ITEM-LINK',
            'raw_input' => 'https://shopee.vn/product/300001/ITEM-LINK',
            'clean_landing_url' => 'https://shopee.vn/product/300001/ITEM-LINK',
            'affiliate_link' => 'https://s.shopee.vn/other',
            'sub_id' => 'other',
            'source' => 'web',
            'cashback_rate_snapshot' => 70,
            'product_image' => 'https://cf.shopee.vn/file/otherlink123',
            'was_short_link' => false,
        ]);
        ConvertedLink::create([
            'user_id' => $member->id,
            'affiliate_id' => '17392840123',
            'country' => 'vn',
            'shop_id' => '300001',
            'item_id' => 'ITEM-LINK',
            'raw_input' => 'https://shopee.vn/product/300001/ITEM-LINK',
            'clean_landing_url' => 'https://shopee.vn/product/300001/ITEM-LINK',
            'affiliate_link' => 'https://s.shopee.vn/mine',
            'sub_id' => 'mine',
            'source' => 'web',
            'cashback_rate_snapshot' => 70,
            'product_image' => 'https://cf.shopee.vn/file/ownerlink123',
            'was_short_link' => false,
        ]);
        ProductSeoSnapshot::create([
            'shop_id' => '300001',
            'item_id' => 'ITEM-LINK',
            'slug' => 'catalog-link',
            'name' => 'Catalog product',
            'image_url' => 'https://cf.shopee.vn/file/catalogl123',
            'price_points' => [now()->toDateString() => 100000],
            'observed_at' => now(),
        ]);

        $item = CashbackOrder::create([
            'unique_item_key' => 'ORD-LINK:ITEM-LINK:nomodel',
            'user_id' => $member->id,
            'order_id' => 'ORD-LINK',
            'shop_id' => '300001',
            'item_id' => 'ITEM-LINK',
            'item_name' => 'Link Image Product',
            'item_image_url' => 'http://evil.example.com/unsafe.jpg',
            'shopee_status' => 'Pending',
            'payout_status' => CashbackOrder::PAYOUT_PENDING,
            'order_amount_vnd' => 100000,
            'cashback_amount_vnd' => 7000,
            'ordered_at' => now()->subDay(),
        ]);
        $catalogItem = CashbackOrder::create([
            'unique_item_key' => 'ORD-CAT:CAT-1:nomodel',
            'user_id' => $member->id,
            'order_id' => 'ORD-CAT',
            'shop_id' => '300001',
            'item_id' => 'CAT-1',
            'item_name' => 'Catalog Image Product',
            'shopee_status' => 'Pending',
            'payout_status' => CashbackOrder::PAYOUT_PENDING,
            'order_amount_vnd' => 100000,
            'cashback_amount_vnd' => 5000,
            'ordered_at' => now()->subDay(),
        ]);
        ProductSeoSnapshot::create([
            'shop_id' => '300001',
            'item_id' => 'CAT-1',
            'slug' => 'catalog-cat',
            'name' => 'Catalog product 2',
            'image_url' => 'https://cf.shopee.vn/file/catalogcat123',
            'price_points' => [now()->toDateString() => 100000],
            'observed_at' => now(),
        ]);

        $resolver = app(OrderImageResolver::class);
        $resolved = $resolver->resolveForOrders(collect([$item, $catalogItem]), $member->id);

        $this->assertSame('https://cf.shopee.vn/file/ownerlink123', $resolved[$item->id]);
        $this->assertSame('https://cf.shopee.vn/file/catalogcat123', $resolved[$catalogItem->id]);

        $this->assertNull(OrderImageResolver::sanitizeUrl('http://cf.shopee.vn/file/abc123'));
        $this->assertNull(OrderImageResolver::sanitizeUrl('https://evil.example.com/x.jpg'));
        $this->assertNull(OrderImageResolver::sanitizeUrl('https://cf.shopee.vn/file/../secret'));
        $this->assertNull(OrderImageResolver::sanitizeUrl('https://user:pass@cf.shopee.vn/file/abc123'));
        $this->assertSame('https://cf.shopee.vn/file/abc123456', OrderImageResolver::sanitizeUrl('abc123456'));
    }

    public function test_awaiting_links_sit_after_orders_and_removed_filter_note(): void
    {
        $member = User::factory()->create();
        CashbackOrder::create([
            'unique_item_key' => 'ORD-ORDER:ITEM-1:nomodel',
            'user_id' => $member->id,
            'order_id' => 'ORD-ORDER',
            'item_id' => 'ITEM-1',
            'item_name' => 'Sản phẩm đã mua',
            'shopee_status' => 'Pending',
            'payout_status' => CashbackOrder::PAYOUT_PENDING,
            'order_amount_vnd' => 100000,
            'cashback_amount_vnd' => 7000,
            'ordered_at' => now()->subDay(),
        ]);
        $link = ConvertedLink::create([
            'user_id' => $member->id,
            'affiliate_id' => '17392840123',
            'country' => 'vn',
            'shop_id' => '300001',
            'item_id' => 'ITEM-WAIT',
            'raw_input' => 'https://shopee.vn/product/300001/ITEM-WAIT',
            'clean_landing_url' => 'https://shopee.vn/product/300001/ITEM-WAIT',
            'affiliate_link' => 'https://s.shopee.vn/wait',
            'sub_id' => 'wait',
            'source' => 'web',
            'cashback_rate_snapshot' => 70,
            'product_name' => 'Link đang chờ sàn',
            'product_image' => 'https://cf.shopee.vn/file/waitlink123',
            'was_short_link' => false,
        ]);
        $link->forceFill(['created_at' => now()->subDay()])->save();

        $html = (string) $this->actingAs($member)->get(route('orders.index'))->assertOk()->getContent();

        $this->assertStringNotContainsString('Bộ lọc chọn đơn có sản phẩm phù hợp', $html);
        $orderPos = strpos($html, 'data-order-id="ORD-ORDER"');
        $awaitingPos = strpos($html, 'data-order-awaiting');
        $this->assertNotFalse($orderPos);
        $this->assertNotFalse($awaitingPos);
        $this->assertGreaterThan($orderPos, $awaitingPos);
        $this->assertStringContainsString('Link đã tạo gần đây · Đang chờ sàn ghi nhận', $html);
        $this->assertStringContainsString('https://cf.shopee.vn/file/waitlink123', $html);
    }
}
