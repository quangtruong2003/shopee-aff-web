<?php

namespace Tests\Feature;

use App\Jobs\SendTelegramMessageJob;
use App\Models\AppSetting;
use App\Models\CashbackOrder;
use App\Models\CashbackOrderEvent;
use App\Models\User;
use App\Services\OrderHistoryService;
use App\Services\ShopeeReportImportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class OrderTrackingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        AppSetting::clearCache();
        AppSetting::current(fresh: true)->update([
            'default_cashback_rate' => 70,
            'auto_unlock_completed' => false,
        ]);
    }

    public function test_multi_item_order_updates_are_batched_into_one_buyer_safe_telegram_message(): void
    {
        $owner = User::factory()->create(['telegram_id' => 555100001]);
        $importService = app(ShopeeReportImportService::class);
        $rows = [
            $this->row($owner, 'ORD-BATCH-1', 'ITEM-A', 'Pending', 100000, 'Áo khoác gió'),
            $this->row($owner, 'ORD-BATCH-1', 'ITEM-B', 'Pending', 50000, 'Mũ lưỡi trai'),
        ];

        Queue::fake();
        $importService->commitParsed($this->parsed($rows));

        Queue::assertPushed(SendTelegramMessageJob::class, 1);
        $newOrderJob = Queue::pushed(SendTelegramMessageJob::class)->sole();
        $this->assertSame(555100001, $newOrderJob->chatId);
        $this->assertStringContainsString('Đơn Shopee mới đã được ghi nhận', $newOrderJob->htmlMessage);
        $this->assertStringContainsString('ORD-BATCH-1', $newOrderJob->htmlMessage);
        $this->assertStringContainsString('Áo khoác gió', $newOrderJob->htmlMessage);
        $this->assertStringContainsString('Mũ lưỡi trai', $newOrderJob->htmlMessage);
        $this->assertStringContainsString('+70.000đ', $newOrderJob->htmlMessage);
        $this->assertStringContainsString('+35.000đ', $newOrderJob->htmlMessage);
        $this->assertStringNotContainsString('70%', $newOrderJob->htmlMessage);
        $this->assertStringNotContainsString('100000', $newOrderJob->htmlMessage);
        $this->assertStringNotContainsString((string) $owner->attribution_code, $newOrderJob->htmlMessage);

        Queue::fake();
        $updatedRows = [
            $this->row($owner, 'ORD-BATCH-1', 'ITEM-A', 'Completed', 150000, 'Áo khoác gió'),
            $this->row($owner, 'ORD-BATCH-1', 'ITEM-B', 'Cancelled', 0, 'Mũ lưỡi trai'),
        ];
        $importService->commitParsed($this->parsed($updatedRows));

        Queue::assertPushed(SendTelegramMessageJob::class, 1);
        $updateJob = Queue::pushed(SendTelegramMessageJob::class)->sole();
        $this->assertSame(555100001, $updateJob->chatId);
        $this->assertStringContainsString('Cập nhật đơn hàng', $updateJob->htmlMessage);
        $this->assertStringContainsString('Sàn: Đang xử lý → Hoàn thành', $updateJob->htmlMessage);
        $this->assertStringContainsString('Hoàn tiền: +35.000đ (hiện tại 105.000đ)', $updateJob->htmlMessage);
        $this->assertStringContainsString('Đơn hàng bị hủy / không hợp lệ', $updateJob->htmlMessage);
        $this->assertStringContainsString('Hoàn tiền: −35.000đ (hiện tại 0đ)', $updateJob->htmlMessage);

        Queue::fake();
        $importService->commitParsed($this->parsed($updatedRows));

        Queue::assertNotPushed(SendTelegramMessageJob::class);
    }

    public function test_auto_unlock_combines_into_single_notification_and_respects_unlock_toggle(): void
    {
        AppSetting::current(fresh: true)->update(['auto_unlock_completed' => true]);
        $owner = User::factory()->create(['telegram_id' => 555100002]);
        $importService = app(ShopeeReportImportService::class);

        Queue::fake();
        $importService->commitParsed($this->parsed([
            $this->row($owner, 'ORD-AUTO-1', 'ITEM-1', 'Completed', 100000, 'Tai nghe Bluetooth'),
        ]));

        Queue::assertPushed(SendTelegramMessageJob::class, 1);
        $job = Queue::pushed(SendTelegramMessageJob::class)->sole();
        $this->assertStringContainsString('Đơn Shopee mới đã được ghi nhận', $job->htmlMessage);
        $this->assertStringContainsString('Đã cộng vào ví Khả dụng: <b>+70.000đ</b>', $job->htmlMessage);

        AppSetting::current(fresh: true)->applySectionPayload('telegram', [
            'telegram_notify_user_unlock' => false,
        ]);

        Queue::fake();
        $importService->commitParsed($this->parsed([
            $this->row($owner, 'ORD-AUTO-2', 'ITEM-2', 'Completed', 100000, 'Chuột không dây'),
        ]));

        Queue::assertPushed(SendTelegramMessageJob::class, 1);
        $jobWithoutUnlock = Queue::pushed(SendTelegramMessageJob::class)->sole();
        $this->assertStringContainsString('ORD-AUTO-2', $jobWithoutUnlock->htmlMessage);
        $this->assertStringNotContainsString('Đã cộng vào ví Khả dụng', $jobWithoutUnlock->htmlMessage);
    }

    public function test_batch_notifications_are_scoped_to_each_order_owner(): void
    {
        $first = User::factory()->create(['telegram_id' => 555100010]);
        $second = User::factory()->create(['telegram_id' => 555100011]);
        Queue::fake();

        app(ShopeeReportImportService::class)->commitParsed($this->parsed([
            $this->row($first, 'ORD-OWNER-1', 'ITEM-1', 'Pending', 100000, 'Sản phẩm của người thứ nhất'),
            $this->row($second, 'ORD-OWNER-2', 'ITEM-2', 'Pending', 50000, 'Sản phẩm của người thứ hai'),
        ]));

        Queue::assertPushed(SendTelegramMessageJob::class, 2);
        $jobs = Queue::pushed(SendTelegramMessageJob::class)->keyBy('chatId');
        $firstMessage = $jobs->get(555100010)?->htmlMessage ?? '';
        $secondMessage = $jobs->get(555100011)?->htmlMessage ?? '';

        $this->assertStringContainsString('ORD-OWNER-1', $firstMessage);
        $this->assertStringNotContainsString('ORD-OWNER-2', $firstMessage);
        $this->assertStringNotContainsString('Sản phẩm của người thứ hai', $firstMessage);
        $this->assertStringContainsString('ORD-OWNER-2', $secondMessage);
        $this->assertStringNotContainsString('ORD-OWNER-1', $secondMessage);
        $this->assertStringNotContainsString('Sản phẩm của người thứ nhất', $secondMessage);
    }

    public function test_partial_top_up_unlock_notifies_only_newly_credited_amount(): void
    {
        AppSetting::current(fresh: true)->update(['auto_unlock_completed' => true]);
        $owner = User::factory()->create(['telegram_id' => 555100003]);
        $importService = app(ShopeeReportImportService::class);

        Queue::fake();
        $importService->commitParsed($this->parsed([
            $this->row($owner, 'ORD-TOPUP-1', 'ITEM-1', 'Completed', 100000, 'Loa Bluetooth'),
        ]));

        Queue::fake();
        $importService->commitParsed($this->parsed([
            $this->row($owner, 'ORD-TOPUP-1', 'ITEM-1', 'Completed', 200000, 'Loa Bluetooth'),
        ]));

        Queue::assertPushed(SendTelegramMessageJob::class, 1);
        $job = Queue::pushed(SendTelegramMessageJob::class)->sole();
        $this->assertStringContainsString('Đã cộng vào ví Khả dụng: <b>+70.000đ</b>', $job->htmlMessage);
        $this->assertStringNotContainsString('Đã cộng vào ví Khả dụng: <b>+140.000đ</b>', $job->htmlMessage);
    }

    public function test_clawback_notification_uses_cashback_delta_and_includes_status_transitions(): void
    {
        $owner = User::factory()->create(['telegram_id' => 555100004]);
        CashbackOrder::create([
            'unique_item_key' => 'ORD-CLAW-1:ITEM-1:nomodel',
            'user_id' => $owner->id,
            'order_id' => 'ORD-CLAW-1',
            'item_id' => 'ITEM-1',
            'item_name' => 'Giày chạy bộ',
            'shopee_status' => 'Completed',
            'payout_status' => CashbackOrder::PAYOUT_UNLOCKED,
            'order_amount_vnd' => 2000000,
            'net_commission_vnd' => 200000,
            'cashback_rate_percent' => 70,
            'cashback_amount_vnd' => 140000,
            'unlocked_amount_vnd' => 70000,
            'ordered_at' => now()->subDay(),
        ]);

        Queue::fake();
        app(ShopeeReportImportService::class)->commitParsed($this->parsed([
            $this->row($owner, 'ORD-CLAW-1', 'ITEM-1', 'Cancelled', 0, 'Giày chạy bộ'),
        ]));

        Queue::assertPushed(SendTelegramMessageJob::class, 1);
        $job = Queue::pushed(SendTelegramMessageJob::class)->sole();
        $this->assertStringContainsString('Thu hồi sau đối soát', $job->htmlMessage);
        $this->assertStringContainsString('Sàn: Hoàn thành → Đã hủy', $job->htmlMessage);
        $this->assertStringContainsString('Trạng thái hoàn tiền: Đã cộng ví → Truy thu', $job->htmlMessage);
        $this->assertStringContainsString('Hoàn tiền: −140.000đ (hiện tại 0đ)', $job->htmlMessage);
    }

    public function test_new_cancelled_order_still_notifies_buyer_as_new_order(): void
    {
        $owner = User::factory()->create(['telegram_id' => 555100005]);
        Queue::fake();

        app(ShopeeReportImportService::class)->commitParsed($this->parsed([
            $this->row($owner, 'ORD-NEW-CANCEL', 'ITEM-1', 'Cancelled', 0, 'Sản phẩm không hợp lệ'),
        ]));

        Queue::assertPushed(SendTelegramMessageJob::class, 1);
        $job = Queue::pushed(SendTelegramMessageJob::class)->sole();
        $this->assertSame(555100005, $job->chatId);
        $this->assertStringContainsString('Đơn Shopee mới đã được ghi nhận', $job->htmlMessage);
        $this->assertStringContainsString('Đơn hàng bị hủy / không hợp lệ', $job->htmlMessage);
    }

    public function test_buyer_event_projection_hides_internal_admin_notes_but_keeps_buyer_safe_notes(): void
    {
        $owner = User::factory()->create();
        $order = CashbackOrder::create([
            'unique_item_key' => 'ORD-PRIVATE-NOTE:ITEM-1:nomodel',
            'user_id' => $owner->id,
            'order_id' => 'ORD-PRIVATE-NOTE',
            'item_id' => 'ITEM-1',
            'item_name' => 'Sản phẩm kiểm tra ghi chú',
            'shopee_status' => 'Pending',
            'payout_status' => CashbackOrder::PAYOUT_PENDING,
            'order_amount_vnd' => 100000,
            'net_commission_vnd' => 10000,
            'cashback_rate_percent' => 70,
            'cashback_amount_vnd' => 7000,
        ]);

        CashbackOrderEvent::record($order, CashbackOrderEvent::TYPE_SYNCED, [
            'note' => 'Đơn hàng được ghi nhận từ hệ thống đối soát Shopee',
        ]);
        CashbackOrderEvent::record($order, CashbackOrderEvent::TYPE_ATTRIBUTION_APPROVED, [
            'note' => 'ADMIN_NOTE_FIXTURE_999',
        ]);

        $items = app(OrderHistoryService::class)->items($owner, [$order->order_id], true)->get($order->order_id);
        $buyerEvents = $items->first()->buyer_events;

        $this->assertSame('Đơn hàng được ghi nhận từ hệ thống đối soát Shopee', $buyerEvents[0]['note']);
        $this->assertNull($buyerEvents[1]['note']);

        $html = (string) $this->actingAs($owner)
            ->get(route('orders.show', ['order_id' => $order->order_id]))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('Đơn hàng được ghi nhận từ hệ thống đối soát Shopee', $html);
        $this->assertStringNotContainsString('ADMIN_NOTE_FIXTURE_999', $html);
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return array{filename: string, detected_columns: array<string, string>, rows: list<array<string, mixed>>}
     */
    private function parsed(array $rows): array
    {
        return [
            'filename' => 'order_tracking_test.csv',
            'detected_columns' => ['order_id' => 'order_id'],
            'rows' => $rows,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function row(User $buyer, string $orderId, string $itemId, string $status, int $netCommission, string $itemName): array
    {
        return [
            'line_number' => 2,
            'order_id' => $orderId,
            'item_id' => $itemId,
            'model_id' => '',
            'unique_item_key' => "{$orderId}:{$itemId}:nomodel",
            'item_name' => $itemName,
            'shopee_status' => $status,
            'item_status' => $status,
            'order_amount_vnd' => 1000000,
            'net_commission_float' => (float) $netCommission,
            'net_commission_vnd' => $netCommission,
            'sub1' => $buyer->attribution_code,
            'sub2' => 'cb',
            'sub3' => 'web',
            'sub4' => '',
            'sub5' => '',
            'ordered_at' => now()->format('Y-m-d H:i:s'),
            'raw_row' => ['order_id' => $orderId, 'item_id' => $itemId],
        ];
    }
}
