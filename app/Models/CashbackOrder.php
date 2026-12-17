<?php

namespace App\Models;

use App\Services\AdminNavigationBadgeService;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

#[Fillable([
    'unique_item_key',
    'user_id',
    'converted_link_id',
    'import_batch_id',
    'order_id',
    'item_id',
    'model_id',
    'item_name',
    'shopee_status',
    'payout_status',
    'order_amount_vnd',
    'net_commission_vnd',
    'cashback_rate_percent',
    'cashback_amount_vnd',
    'unlocked_amount_vnd',
    'boost_amount_vnd',
    'boost_source',
    'margin_guardrail_applied',
    'has_clawback',
    'sub1',
    'sub2',
    'sub3',
    'sub4',
    'sub5',
    'ordered_at',
    'unlocked_at',
    'raw_row_json',
    'attribution_review',
    'attribution_reviewed_by',
    'attribution_reviewed_at',
    'attribution_review_note',
])]
#[Hidden(['sub1', 'sub2', 'sub3', 'sub4', 'sub5', 'raw_row_json'])]
class CashbackOrder extends Model
{
    public const PAYOUT_PENDING = 'pending';

    public const PAYOUT_READY = 'ready';

    public const PAYOUT_UNLOCKED = 'unlocked';

    public const PAYOUT_CANCELLED = 'cancelled';

    public const PAYOUT_CLAWBACK = 'clawback';

    protected function casts(): array
    {
        return [
            'order_amount_vnd' => 'integer',
            'net_commission_vnd' => 'integer',
            'cashback_rate_percent' => 'integer',
            'cashback_amount_vnd' => 'integer',
            'unlocked_amount_vnd' => 'integer',
            'boost_amount_vnd' => 'integer',
            'margin_guardrail_applied' => 'boolean',
            'has_clawback' => 'boolean',
            'ordered_at' => 'datetime',
            'unlocked_at' => 'datetime',
            'raw_row_json' => 'array',
            'attribution_review' => 'boolean',
            'attribution_reviewed_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::saved(static fn () => AdminNavigationBadgeService::flush());
        static::deleted(static fn () => AdminNavigationBadgeService::flush());
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function convertedLink(): BelongsTo
    {
        return $this->belongsTo(ConvertedLink::class);
    }

    public function importBatch(): BelongsTo
    {
        return $this->belongsTo(ImportBatch::class);
    }

    public function referralCommission(): HasOne
    {
        return $this->hasOne(ReferralCommission::class, 'source_id')
            ->where('source_type', ReferralCommission::SOURCE_ORDER);
    }

    public function payoutStatusLabel(): string
    {
        return match ($this->payout_status) {
            self::PAYOUT_PENDING => 'Chờ duyệt',
            self::PAYOUT_READY => 'Chờ chốt kỳ',
            self::PAYOUT_UNLOCKED => 'Đã cộng ví',
            self::PAYOUT_CANCELLED => 'Đã hủy',
            self::PAYOUT_CLAWBACK => 'Truy thu',
            default => (string) $this->payout_status,
        };
    }
}
