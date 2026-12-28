<?php

namespace Tests\Feature;

use App\Models\AppSetting;
use App\Models\CashbackOrder;
use App\Models\CashbackOrderEvent;
use App\Models\ConvertedLink;
use App\Models\Referral;
use App\Models\ReferralCommission;
use App\Models\User;
use App\Services\OrderHistoryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class OrderVisibilityAndPrivacyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        AppSetting::clearCache();
        AppSetting::create(AppSetting::defaults());
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function createOrder(User $user, string $orderId, array $overrides = []): CashbackOrder
    {
        return CashbackOrder::create(array_replace([
            'unique_item_key' => $user->id.':'.$orderId.':'.($overrides['item_id'] ?? '100'),
            'user_id' => $user->id,
            'order_id' => $orderId,
            'item_id' => '100',
            'item_name' => 'Sản phẩm '.$orderId,
            'quantity' => 1,
            'shopee_status' => 'Pending',
            'payout_status' => CashbackOrder::PAYOUT_PENDING,
            'order_amount_vnd' => 250000,
            'gross_commission_vnd' => 25000,
            'mcn_fee_vnd' => 5000,
            'net_commission_vnd' => 20000,
            'cashback_rate_percent' => 70,
            'cashback_amount_vnd' => 14000,
            'unlocked_amount_vnd' => 0,
            'ordered_at' => now()->subDay(),
        ], $overrides));
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function createLink(User $user, array $overrides = []): ConvertedLink
    {
        return ConvertedLink::create(array_replace([
            'user_id' => $user->id,
            'affiliate_id' => '17300001111',
            'country' => 'vn',
            'shop_id' => '12345',
            'item_id' => '987654',
            'product_name' => 'Sản phẩm chờ ghi nhận',
            'product_image' => 'https://cf.shopee.vn/file/sample-thumb',
            'product_price_vnd' => 450000,
            'raw_input' => 'https://shopee.vn/product/12345/987654',
            'clean_landing_url' => 'https://shopee.vn/product/12345/987654',
            'affiliate_link' => 'https://s.shopee.vn/an_redir?origin_link=https%3A%2F%2Fshopee.vn%2Fproduct%2F12345%2F987654',
            'source' => ConvertedLink::SOURCE_WEB,
            'cashback_rate_snapshot' => 75,
            'estimated_commission_rate' => 9.5,
        ], $overrides));
    }

    public function test_orders_page_displays_granular_shopee_statuses_boost_note_and_sync_cadence_pill(): void
    {
        $this->travelTo('2026-12-27 10:00:00');
        $settings = AppSetting::current(fresh: true);
        $settings->update([
            'shopee_data_api_key' => 'ALT_SYNC_CONFIGURED',
            'last_reconciled_at' => now()->subHour(),
        ]);
        $settings->applySectionPayload('shopee', [
            'shopee_order_sync_enabled' => true,
            'shopee_order_sync_interval_minutes' => 360,
        ]);

        $member = User::factory()->create();
        $this->createOrder($member, 'ORD-UNPAID', ['shopee_status' => 'Unpaid', 'payout_status' => CashbackOrder::PAYOUT_PENDING]);
        $this->createOrder($member, 'ORD-PAID', ['shopee_status' => 'Paid', 'payout_status' => CashbackOrder::PAYOUT_PENDING]);
        $this->createOrder($member, 'ORD-PENDING', ['shopee_status' => 'Pending', 'payout_status' => CashbackOrder::PAYOUT_PENDING]);
        $this->createOrder($member, 'ORD-DONE', [
            'shopee_status' => 'Completed',
            'payout_status' => CashbackOrder::PAYOUT_UNLOCKED,
            'unlocked_amount_vnd' => 14000,
            'boost_amount_vnd' => 4500,
            'boost_source' => 'vip+ticket',
        ]);
        $this->createOrder($member, 'ORD-CANCEL', ['shopee_status' => 'Cancelled', 'payout_status' => CashbackOrder::PAYOUT_CANCELLED, 'cashback_amount_vnd' => 0]);
        $this->createOrder($member, 'ORD-INVALID', ['shopee_status' => 'Invalid', 'payout_status' => CashbackOrder::PAYOUT_CANCELLED, 'cashback_amount_vnd' => 0]);

        $response = $this->actingAs($member)->get(route('orders.index'));

        $response->assertOk()
            ->assertSee('Cập nhật đối soát lúc')
            ->assertSee('Tự động đồng bộ mỗi 6 giờ')
            ->assertSee('Sàn: Chưa thanh toán')
            ->assertSee('Sàn: Đã thanh toán (chờ hoàn tất)')
            ->assertSee('Sàn: Đang xử lý')
            ->assertSee('Sàn: Hoàn thành')
            ->assertSee('Sàn: Đã hủy')
            ->assertSee('Sàn: Không hợp lệ')
            ->assertSee('+4.500đ thưởng thêm');

        $this->assertSame(
            ['all', 'pending', 'ready', 'unlocked', 'cancelled', 'clawback'],
            array_keys(OrderHistoryService::TABS),
        );
        $this->assertSame(
            [
                'appSetting',
                'orders',
                'items',
                'filters',
                'activeStatus',
                'tabs',
                'counts',
                'summary',
                'lastReconciledAt',
                'supportUrl',
                'orderSyncMeta',
                'awaitingLinks',
            ],
            array_keys($response->original->getData()),
        );

        AppSetting::current(fresh: true)->applySectionPayload('shopee', [
            'shopee_order_sync_enabled' => false,
        ]);

        $this->actingAs($member)
            ->get(route('orders.index'))
            ->assertOk()
            ->assertDontSee('Tự động đồng bộ mỗi');
    }

    public function test_order_detail_displays_item_status_invalid_reason_timestamps_boost_and_chronological_events(): void
    {
        $this->travelTo('2026-12-27 12:00:00');
        $member = User::factory()->create();

        $dbTz = (string) config('app.timezone', 'Asia/Ho_Chi_Minh');
        $vnTime = static fn (string $vn): Carbon => Carbon::parse($vn, 'Asia/Ho_Chi_Minh')->timezone($dbTz);

        $order = $this->createOrder($member, 'ORD-TIMELINE', [
            'item_name' => 'Tai nghe chống ồn Pro',
            'quantity' => 3,
            'shopee_status' => 'Completed',
            'shopee_item_status' => 'Return',
            'payout_status' => CashbackOrder::PAYOUT_UNLOCKED,
            'cashback_amount_vnd' => 24000,
            'unlocked_amount_vnd' => 24000,
            'boost_amount_vnd' => 7500,
            'boost_source' => 'vip+flash',
            'clicked_at' => $vnTime('2026-12-20 09:15:00'),
            'ordered_at' => $vnTime('2026-12-20 10:30:00'),
            'completed_at' => $vnTime('2026-12-24 15:45:00'),
            'unlocked_at' => $vnTime('2026-12-25 11:00:00'),
            'last_synced_at' => $vnTime('2026-12-27 08:20:00'),
        ]);

        CashbackOrderEvent::record($order, CashbackOrderEvent::TYPE_SYNCED, [
            'to_shopee_status' => 'Paid',
            'to_payout_status' => CashbackOrder::PAYOUT_PENDING,
            'gross_commission_vnd' => 98765,
            'mcn_fee_vnd' => 12345,
            'net_commission_vnd' => 86420,
            'cashback_amount_vnd' => 24000,
            'occurred_at' => $vnTime('2026-12-20 11:00:00'),
            'note' => 'Ghi nhận đơn lần đầu từ sàn đối tác',
        ]);
        CashbackOrderEvent::record($order, CashbackOrderEvent::TYPE_STATUS_CHANGED, [
            'from_shopee_status' => 'Paid',
            'to_shopee_status' => 'Completed',
            'from_payout_status' => CashbackOrder::PAYOUT_PENDING,
            'to_payout_status' => CashbackOrder::PAYOUT_READY,
            'gross_commission_vnd' => 98765,
            'mcn_fee_vnd' => 12345,
            'net_commission_vnd' => 86420,
            'cashback_amount_vnd' => 24000,
            'occurred_at' => $vnTime('2026-12-24 16:00:00'),
        ]);
        CashbackOrderEvent::record($order, CashbackOrderEvent::TYPE_UNLOCKED, [
            'from_payout_status' => CashbackOrder::PAYOUT_READY,
            'to_payout_status' => CashbackOrder::PAYOUT_UNLOCKED,
            'unlocked_amount_vnd' => 24000,
            'occurred_at' => $vnTime('2026-12-25 11:00:00'),
        ]);

        $cancelled = $this->createOrder($member, 'ORD-REASON', [
            'shopee_status' => 'Invalid',
            'payout_status' => CashbackOrder::PAYOUT_CANCELLED,
            'cashback_amount_vnd' => 0,
            'invalid_reason' => 'Đơn hàng vi phạm điều kiện chương trình',
        ]);

        $detailResponse = $this->actingAs($member)->get(route('orders.show', ['order_id' => $order->order_id]));
        $detailResponse->assertOk()
            ->assertSee('Tai nghe chống ồn Pro')
            ->assertSee('Sàn: Hoàn thành')
            ->assertSee('Sản phẩm: Hoàn / trả hàng')
            ->assertSee('Số lượng')
            ->assertSee('+7.500đ')
            ->assertSee('Đặc quyền VIP + Flash Deal')
            ->assertSee('09:15 · 20/12/2026')
            ->assertSee('10:30 · 20/12/2026')
            ->assertSee('15:45 · 24/12/2026')
            ->assertSee('11:00 · 25/12/2026')
            ->assertSee('08:20 · 27/12/2026')
            ->assertSee('Lịch sử cập nhật đơn &amp; tiền hoàn', false)
            ->assertSeeInOrder([
                'Ghi nhận đơn hàng',
                'Cập nhật trạng thái',
                'Đã cộng vào ví khả dụng',
            ])
            ->assertSee('Ghi nhận đơn lần đầu từ sàn đối tác')
            ->assertDontSee('98765')
            ->assertDontSee('98.765')
            ->assertDontSee('12345')
            ->assertDontSee('12.345')
            ->assertDontSee('86420')
            ->assertDontSee('86.420');

        $this->actingAs($member)
            ->get(route('orders.show', ['order_id' => $cancelled->order_id]), ['X-Requested-With' => 'XMLHttpRequest'])
            ->assertOk()
            ->assertSee('Lý do từ sàn đối tác')
            ->assertSee('Đơn hàng vi phạm điều kiện chương trình');
    }

    public function test_awaiting_links_shows_recent_unlinked_links_only_scoped_to_owner(): void
    {
        $this->travelTo('2026-12-27 12:00:00');
        $settings = AppSetting::current(fresh: true);
        $settings->update(['shopee_data_api_key' => 'ALT_AWAITING_KEY']);
        $settings->applySectionPayload('shopee', [
            'shopee_order_sync_enabled' => true,
            'shopee_order_sync_interval_minutes' => 180,
        ]);

        $member = User::factory()->create();
        $other = User::factory()->create();

        $recentAwaiting = $this->createLink($member, [
            'product_name' => 'Chuột không dây chờ ghi nhận',
            'product_price_vnd' => 450000,
            'source' => ConvertedLink::SOURCE_WEB,
            'sub_id' => 'SECRET_SUB_LINK_VAL',
            'cashback_rate_snapshot' => 82,
            'estimated_commission_rate' => 11.5,
            'ip_address' => '203.0.113.55',
        ]);
        $recentAwaiting->forceFill(['created_at' => now()->subDays(2)])->save();

        $linked = $this->createLink($member, [
            'product_name' => 'Link đã có đơn không hiện',
            'item_id' => '111222',
        ]);
        $this->createOrder($member, 'ORD-LINKED', ['converted_link_id' => $linked->id, 'item_id' => '111222']);

        $expired = $this->createLink($member, [
            'product_name' => 'Link cũ quá 7 ngày',
            'item_id' => '333444',
        ]);
        $expired->forceFill(['created_at' => now()->subDays(10)])->save();

        $foreign = $this->createLink($other, [
            'product_name' => 'Link riêng tư người khác',
            'item_id' => '555666',
        ]);
        $foreign->forceFill(['created_at' => now()->subDay()])->save();

        $response = $this->actingAs($member)->get(route('orders.index'));

        $response->assertOk()
            ->assertSee('Link đã tạo gần đây · Đang chờ sàn ghi nhận')
            ->assertSee('Chuột không dây chờ ghi nhận')
            ->assertSee('450.000đ')
            ->assertSee('mỗi 3 giờ')
            ->assertSee('Mở trang mua hàng')
            ->assertDontSee('Link đã có đơn không hiện')
            ->assertDontSee('Link cũ quá 7 ngày')
            ->assertDontSee('Link riêng tư người khác')
            ->assertDontSee('SECRET_SUB_LINK_VAL')
            ->assertDontSee($recentAwaiting->attribution_code)
            ->assertDontSee('82%')
            ->assertDontSee('11.5%')
            ->assertDontSee('203.0.113.55');

        $awaitingLinks = $response->viewData('awaitingLinks');
        $this->assertCount(1, $awaitingLinks);
        $attributes = array_keys($awaitingLinks->first()->getAttributes());
        foreach (['attribution_code', 'sub_id', 'cashback_rate_snapshot', 'estimated_commission_rate', 'ip_address', 'raw_input'] as $forbidden) {
            $this->assertNotContains($forbidden, $attributes);
        }
    }

    public function test_non_admin_orders_detail_and_export_strictly_exclude_commissions_rates_subs_raw_and_referral_data(): void
    {
        $referrer = User::factory()->create();
        $member = User::factory()->create(['is_admin' => false]);

        $referral = Referral::create([
            'referrer_id' => $referrer->id,
            'referred_user_id' => $member->id,
            'referral_code_used' => $referrer->referral_code ?? 'REF001',
            'status' => Referral::STATUS_QUALIFIED,
        ]);

        $order = $this->createOrder($member, 'ORD-PRIVACY', [
            'item_name' => 'Máy lọc không khí Privacy',
            'shopee_status' => 'Completed',
            'payout_status' => CashbackOrder::PAYOUT_UNLOCKED,
            'order_amount_vnd' => 1200000,
            'gross_commission_vnd' => 91827,
            'mcn_fee_vnd' => 11223,
            'net_commission_vnd' => 80604,
            'cashback_rate_percent' => 77,
            'cashback_amount_vnd' => 62065,
            'unlocked_amount_vnd' => 62065,
            'sub1' => 'SECRET_SUB1_VAL',
            'sub2' => 'SECRET_SUB2_VAL',
            'sub3' => 'SECRET_SUB3_VAL',
            'sub4' => 'SECRET_SUB4_VAL',
            'sub5' => 'SECRET_SUB5_VAL',
            'raw_row_json' => ['secret_raw_key' => 'SECRET_RAW_PAYLOAD_999'],
            'attribution_review_note' => 'INTERNAL_ADMIN_REVIEW_SECRET',
        ]);

        CashbackOrderEvent::record($order, CashbackOrderEvent::TYPE_SYNCED, [
            'gross_commission_vnd' => 91827,
            'mcn_fee_vnd' => 11223,
            'net_commission_vnd' => 80604,
            'cashback_amount_vnd' => 62065,
            'note' => 'Đồng bộ đơn hàng',
        ]);

        ReferralCommission::create([
            'idempotency_key' => 'ref-comm-privacy-'.$order->id,
            'referral_id' => $referral->id,
            'referrer_id' => $referrer->id,
            'referred_user_id' => $member->id,
            'source_type' => ReferralCommission::SOURCE_ORDER,
            'source_id' => $order->id,
            'tier_key' => 'gold',
            'rate_percent' => 10,
            'base_amount_vnd' => 80604,
            'raw_commission_vnd' => 43219,
            'commission_vnd' => 43219,
            'status' => ReferralCommission::STATUS_AVAILABLE,
        ]);

        $forbiddenStrings = [
            '91827',
            '91.827',
            '11223',
            '11.223',
            '80604',
            '80.604',
            '77%',
            'SECRET_SUB1_VAL',
            'SECRET_SUB2_VAL',
            'SECRET_SUB3_VAL',
            'SECRET_SUB4_VAL',
            'SECRET_SUB5_VAL',
            'SECRET_RAW_PAYLOAD_999',
            'INTERNAL_ADMIN_REVIEW_SECRET',
            '43219',
            '43.219',
            'net_commission_vnd',
            'gross_commission_vnd',
            'mcn_fee_vnd',
            'cashback_rate_percent',
            'raw_row_json',
        ];

        $this->actingAs($member);

        $indexHtml = $this->get(route('orders.index'))->assertOk()->getContent();
        $partialHtml = $this->get(route('orders.index', ['partial' => 1]), ['X-Requested-With' => 'XMLHttpRequest'])->assertOk()->getContent();
        $detailHtml = $this->get(route('orders.show', ['order_id' => $order->order_id]))->assertOk()->getContent();
        $ajaxDetailHtml = $this->get(route('orders.show', ['order_id' => $order->order_id]), ['X-Requested-With' => 'XMLHttpRequest'])->assertOk()->getContent();
        $csvContent = $this->get(route('orders.export'))->assertOk()->streamedContent();

        foreach ([$indexHtml, $partialHtml, $detailHtml, $ajaxDetailHtml, $csvContent] as $payload) {
            foreach ($forbiddenStrings as $secret) {
                $this->assertStringNotContainsString($secret, (string) $payload);
            }
        }

        /** @var OrderHistoryService $service */
        $service = app(OrderHistoryService::class);
        $loadedItem = $service->items($member, [$order->order_id], true)->get($order->order_id)->first();
        $orderAttrKeys = array_keys($loadedItem->getAttributes());
        foreach (['net_commission_vnd', 'gross_commission_vnd', 'mcn_fee_vnd', 'cashback_rate_percent', 'sub1', 'sub2', 'sub3', 'sub4', 'sub5', 'raw_row_json', 'attribution_review_note'] as $col) {
            $this->assertNotContains($col, $orderAttrKeys);
        }

        $eventAttrKeys = array_keys($loadedItem->events->first()->getAttributes());
        foreach (['gross_commission_vnd', 'mcn_fee_vnd', 'net_commission_vnd'] as $col) {
            $this->assertNotContains($col, $eventAttrKeys);
        }
    }

    public function test_orders_views_escape_untrusted_text_and_sanitize_csv_and_links(): void
    {
        $member = User::factory()->create();

        $order = $this->createOrder($member, 'ORD-XSS', [
            'item_name' => '<script>alert("item")</script>Bình nước',
            'shopee_status' => 'Invalid',
            'payout_status' => CashbackOrder::PAYOUT_CANCELLED,
            'cashback_amount_vnd' => 0,
            'invalid_reason' => '=HYPERLINK("https://evil.test") <img src=x onerror=alert(1)>',
        ]);

        CashbackOrderEvent::record($order, CashbackOrderEvent::TYPE_CANCELLED, [
            'to_shopee_status' => 'Invalid',
            'to_payout_status' => CashbackOrder::PAYOUT_CANCELLED,
            'note' => '<script>alert("event")</script>Hủy đơn',
        ]);

        $this->createLink($member, [
            'product_name' => '<script>alert("link")</script>Tai nghe',
            'product_image' => 'javascript:alert(1)',
            'affiliate_link' => 'javascript:alert(2)',
        ]);

        $this->actingAs($member);

        $indexHtml = (string) $this->get(route('orders.index'))->assertOk()->getContent();
        $this->assertStringContainsString('&lt;script&gt;', $indexHtml);
        $this->assertStringNotContainsString('<script>alert("item")</script>', $indexHtml);
        $this->assertStringNotContainsString('<script>alert("link")</script>', $indexHtml);
        $this->assertStringNotContainsString('javascript:alert(1)', $indexHtml);
        $this->assertStringNotContainsString('javascript:alert(2)', $indexHtml);

        $detailHtml = (string) $this->get(route('orders.show', ['order_id' => $order->order_id]))->assertOk()->getContent();
        $this->assertStringContainsString('&lt;script&gt;', $detailHtml);
        $this->assertStringContainsString('&lt;img src=x onerror=alert(1)&gt;', $detailHtml);
        $this->assertStringNotContainsString('<script>alert("event")</script>', $detailHtml);
        $this->assertStringNotContainsString('<img src=x onerror=alert(1)>', $detailHtml);

        $csv = $this->get(route('orders.export'))->assertOk()->streamedContent();
        $this->assertStringContainsString("'=HYPERLINK", $csv);
        $this->assertStringContainsString('Trạng thái đơn trên sàn', $csv);
    }
}
