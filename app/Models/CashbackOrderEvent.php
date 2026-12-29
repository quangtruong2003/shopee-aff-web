<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'cashback_order_id',
    'import_batch_id',
    'actor_id',
    'event_type',
    'source',
    'from_shopee_status',
    'to_shopee_status',
    'from_item_status',
    'to_item_status',
    'from_payout_status',
    'to_payout_status',
    'gross_commission_vnd',
    'shopee_commission_vnd',
    'xtra_commission_vnd',
    'mcn_fee_vnd',
    'net_commission_vnd',
    'commission_certainty',
    'reason_code',
    'cashback_amount_vnd',
    'cashback_delta_vnd',
    'unlocked_amount_vnd',
    'boost_amount_vnd',
    'note',
    'occurred_at',
    'created_at',
])]
#[Hidden([
    'gross_commission_vnd',
    'shopee_commission_vnd',
    'xtra_commission_vnd',
    'mcn_fee_vnd',
    'net_commission_vnd',
    'reason_code',
])]
class CashbackOrderEvent extends Model
{
    public const TYPE_SYNCED = 'synced';

    public const TYPE_STATUS_CHANGED = 'status_changed';

    public const TYPE_COMMISSION_CHANGED = 'commission_changed';

    public const TYPE_UNLOCKED = 'unlocked';

    public const TYPE_CLAWBACK = 'clawback';

    public const TYPE_CANCELLED = 'cancelled';

    public const TYPE_ATTRIBUTION_APPROVED = 'attribution_approved';

    public const TYPE_BOOST_UPDATED = 'boost_updated';

    public const SOURCE_LG_WORKER = 'lg_worker';

    public const SOURCE_ADDLIVETAG_API = 'addlivetag_api';

    public const SOURCE_SHOPEE_OPEN_API = 'shopee_open_api';

    public const SOURCE_CSV = 'csv';

    public const SOURCE_XLSX = 'xlsx';

    public const SOURCE_ADMIN_UNLOCK = 'admin_unlock';

    public const SOURCE_AUTO_UNLOCK = 'auto_unlock';

    public const SOURCE_ATTRIBUTION_REVIEW = 'attribution_review';

    public const SOURCE_BOOST = 'boost';

    public const SOURCE_HISTORICAL_RECONCILE = 'historical_reconcile';

    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'gross_commission_vnd' => 'integer',
            'shopee_commission_vnd' => 'integer',
            'xtra_commission_vnd' => 'integer',
            'mcn_fee_vnd' => 'integer',
            'net_commission_vnd' => 'integer',
            'cashback_amount_vnd' => 'integer',
            'cashback_delta_vnd' => 'integer',
            'unlocked_amount_vnd' => 'integer',
            'boost_amount_vnd' => 'integer',
            'occurred_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(static function (self $event): void {
            if ($event->occurred_at === null) {
                $event->occurred_at = now();
            }
            if ($event->created_at === null) {
                $event->created_at = now();
            }
        });
    }

    public function cashbackOrder(): BelongsTo
    {
        return $this->belongsTo(CashbackOrder::class);
    }

    public function importBatch(): BelongsTo
    {
        return $this->belongsTo(ImportBatch::class);
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }

    public function eventLabel(): string
    {
        return match ($this->event_type) {
            self::TYPE_SYNCED => 'Ghi nhận đơn hàng',
            self::TYPE_STATUS_CHANGED => 'Cập nhật trạng thái',
            self::TYPE_COMMISSION_CHANGED => 'Điều chỉnh hoàn tiền',
            self::TYPE_UNLOCKED => 'Đã cộng vào ví khả dụng',
            self::TYPE_CLAWBACK => 'Thu hồi sau đối soát',
            self::TYPE_CANCELLED => 'Đơn hàng bị hủy / không hợp lệ',
            self::TYPE_ATTRIBUTION_APPROVED => 'Xác nhận đối soát đơn',
            self::TYPE_BOOST_UPDATED => 'Cập nhật thưởng tăng hoàn tiền',
            default => (string) $this->event_type,
        };
    }

    public function sourceLabel(): string
    {
        return match ($this->source) {
            self::SOURCE_LG_WORKER => 'LG Worker',
            self::SOURCE_ADDLIVETAG_API => 'AddLiveTag API',
            self::SOURCE_SHOPEE_OPEN_API => 'Open API',
            self::SOURCE_CSV => 'Báo cáo CSV',
            self::SOURCE_XLSX => 'Báo cáo XLSX',
            self::SOURCE_ADMIN_UNLOCK => 'Mở khóa thủ công',
            self::SOURCE_AUTO_UNLOCK => 'Tự động cộng ví',
            self::SOURCE_ATTRIBUTION_REVIEW => 'Duyệt đối soát',
            self::SOURCE_BOOST => 'Thưởng tăng hoàn tiền',
            self::SOURCE_HISTORICAL_RECONCILE => 'Đối soát lịch sử',
            default => filled($this->source) ? (string) $this->source : 'Hệ thống',
        };
    }

    /**
     * Buyer-safe event projection strictly excluding internal commission & MCN fee figures.
     *
     * @return array{
     *   id: int,
     *   event_type: string,
     *   label: string,
     *   from_shopee_status: ?string,
     *   to_shopee_status: ?string,
     *   from_shopee_status_label: ?string,
     *   to_shopee_status_label: ?string,
     *   from_item_status: ?string,
     *   to_item_status: ?string,
     *   from_item_status_label: ?string,
     *   to_item_status_label: ?string,
     *   from_payout_status: ?string,
     *   to_payout_status: ?string,
     *   from_payout_status_label: ?string,
     *   to_payout_status_label: ?string,
     *   cashback_amount_vnd: int,
     *   cashback_delta_vnd: int,
     *   unlocked_amount_vnd: int,
     *   boost_amount_vnd: int,
     *   note: ?string,
     *   occurred_at: ?string
     * }
     */
    public function toBuyerSummary(): array
    {
        return [
            'id' => (int) $this->id,
            'event_type' => (string) $this->event_type,
            'label' => $this->eventLabel(),
            'from_shopee_status' => $this->from_shopee_status,
            'to_shopee_status' => $this->to_shopee_status,
            'from_shopee_status_label' => $this->from_shopee_status !== null
                ? CashbackOrder::labelForShopeeStatus($this->from_shopee_status)
                : null,
            'to_shopee_status_label' => $this->to_shopee_status !== null
                ? CashbackOrder::labelForShopeeStatus($this->to_shopee_status)
                : null,
            'from_item_status' => $this->from_item_status,
            'to_item_status' => $this->to_item_status,
            'from_item_status_label' => CashbackOrder::labelForItemStatus($this->from_item_status),
            'to_item_status_label' => CashbackOrder::labelForItemStatus($this->to_item_status),
            'from_payout_status' => $this->from_payout_status,
            'to_payout_status' => $this->to_payout_status,
            'from_payout_status_label' => $this->from_payout_status !== null
                ? CashbackOrder::labelForPayoutStatus($this->from_payout_status)
                : null,
            'to_payout_status_label' => $this->to_payout_status !== null
                ? CashbackOrder::labelForPayoutStatus($this->to_payout_status)
                : null,
            'cashback_amount_vnd' => (int) $this->cashback_amount_vnd,
            'cashback_delta_vnd' => (int) $this->cashback_delta_vnd,
            'unlocked_amount_vnd' => (int) $this->unlocked_amount_vnd,
            'boost_amount_vnd' => (int) $this->boost_amount_vnd,
            'note' => $this->buyerSafeNote(),
            'occurred_at' => $this->occurred_at?->toIso8601String(),
        ];
    }

    /**
     * Only exposes notes on events that are generated for buyers; internal admin notes stay hidden.
     */
    private function buyerSafeNote(): ?string
    {
        if (! filled($this->note)) {
            return null;
        }

        return match ($this->event_type) {
            self::TYPE_SYNCED,
            self::TYPE_STATUS_CHANGED,
            self::TYPE_COMMISSION_CHANGED,
            self::TYPE_UNLOCKED,
            self::TYPE_CLAWBACK,
            self::TYPE_CANCELLED,
            self::TYPE_BOOST_UPDATED => (string) $this->note,
            default => null,
        };
    }

    /**
     * Records an append-only transition event for a CashbackOrder.
     *
     * @param  array<string, mixed>  $attributes
     */
    public static function record(CashbackOrder $order, string $eventType, array $attributes = []): self
    {
        $now = now();
        $note = isset($attributes['note']) && is_string($attributes['note']) && trim($attributes['note']) !== ''
            ? mb_substr(trim($attributes['note']), 0, 500)
            : null;

        return static::create([
            'cashback_order_id' => $order->id,
            'import_batch_id' => $attributes['import_batch_id'] ?? $order->import_batch_id,
            'actor_id' => $attributes['actor_id'] ?? null,
            'event_type' => mb_substr($eventType, 0, 32),
            'source' => isset($attributes['source']) && is_string($attributes['source'])
                ? mb_substr(trim($attributes['source']), 0, 32)
                : $order->sync_source,
            'from_shopee_status' => $attributes['from_shopee_status'] ?? null,
            'to_shopee_status' => $attributes['to_shopee_status'] ?? $order->shopee_status,
            'from_item_status' => $attributes['from_item_status'] ?? null,
            'to_item_status' => $attributes['to_item_status'] ?? $order->shopee_item_status,
            'from_payout_status' => $attributes['from_payout_status'] ?? null,
            'to_payout_status' => $attributes['to_payout_status'] ?? $order->payout_status,
            'gross_commission_vnd' => array_key_exists('gross_commission_vnd', $attributes)
                ? $attributes['gross_commission_vnd']
                : $order->gross_commission_vnd,
            'shopee_commission_vnd' => array_key_exists('shopee_commission_vnd', $attributes)
                ? $attributes['shopee_commission_vnd']
                : $order->shopee_commission_vnd,
            'xtra_commission_vnd' => array_key_exists('xtra_commission_vnd', $attributes)
                ? $attributes['xtra_commission_vnd']
                : $order->xtra_commission_vnd,
            'mcn_fee_vnd' => array_key_exists('mcn_fee_vnd', $attributes)
                ? $attributes['mcn_fee_vnd']
                : $order->mcn_fee_vnd,
            'net_commission_vnd' => array_key_exists('net_commission_vnd', $attributes)
                ? $attributes['net_commission_vnd']
                : $order->net_commission_vnd,
            'commission_certainty' => array_key_exists('commission_certainty', $attributes)
                ? $attributes['commission_certainty']
                : $order->commission_certainty,
            'reason_code' => array_key_exists('reason_code', $attributes)
                ? (is_string($attributes['reason_code']) && trim($attributes['reason_code']) !== '' ? mb_substr(trim($attributes['reason_code']), 0, 64) : null)
                : $order->commission_certainty_reason,
            'cashback_amount_vnd' => (int) ($attributes['cashback_amount_vnd'] ?? $order->cashback_amount_vnd),
            'cashback_delta_vnd' => (int) ($attributes['cashback_delta_vnd'] ?? 0),
            'unlocked_amount_vnd' => (int) ($attributes['unlocked_amount_vnd'] ?? $order->unlocked_amount_vnd),
            'boost_amount_vnd' => (int) ($attributes['boost_amount_vnd'] ?? $order->boost_amount_vnd),
            'note' => $note,
            'occurred_at' => $attributes['occurred_at'] ?? $now,
            'created_at' => $now,
        ]);
    }
}
