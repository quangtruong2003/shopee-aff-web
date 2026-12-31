<?php

namespace App\Models;

use App\Services\AdminNavigationBadgeService;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'idempotency_key',
    'referral_id',
    'referrer_id',
    'referred_user_id',
    'source_type',
    'source_id',
    'tier_key',
    'rate_percent',
    'base_amount_vnd',
    'raw_commission_vnd',
    'commission_vnd',
    'margin_guardrail_applied',
    'status',
    'hold_until',
    'available_at',
    'reversed_at',
    'reversed_by',
    'reversal_reason',
    'operation_id',
])]
class ReferralCommission extends Model
{
    public const SOURCE_ORDER = 'order';

    public const SOURCE_ACTIVATION_BONUS = 'activation_bonus';

    public const SOURCE_VIP_CASH = 'vip_cash';

    public const STATUS_PENDING = 'pending';

    public const STATUS_HOLDING = 'holding';

    public const STATUS_AVAILABLE = 'available';

    public const STATUS_REVERSED = 'reversed';

    public const TIER_BRONZE = 'bronze';

    public const TIER_SILVER = 'silver';

    public const TIER_GOLD = 'gold';

    public const TIER_DIAMOND = 'diamond';

    protected function casts(): array
    {
        return [
            'rate_percent' => 'integer',
            'base_amount_vnd' => 'integer',
            'raw_commission_vnd' => 'integer',
            'commission_vnd' => 'integer',
            'margin_guardrail_applied' => 'boolean',
            'hold_until' => 'datetime',
            'available_at' => 'datetime',
            'reversed_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::saved(static fn () => AdminNavigationBadgeService::flush());
        static::deleted(static fn () => AdminNavigationBadgeService::flush());
    }

    public function referral(): BelongsTo
    {
        return $this->belongsTo(Referral::class);
    }

    public function referrer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'referrer_id');
    }

    public function referredUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'referred_user_id');
    }

    public function reverser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reversed_by');
    }

    public static function tierLabelFor(string $tierKey): string
    {
        return match ($tierKey) {
            self::TIER_BRONZE => 'Đồng',
            self::TIER_SILVER => 'Bạc',
            self::TIER_GOLD => 'Vàng',
            self::TIER_DIAMOND => 'Kim Cương',
            default => ucfirst($tierKey),
        };
    }

    public function tierLabel(): string
    {
        return self::tierLabelFor((string) $this->tier_key);
    }

    public function statusLabel(): string
    {
        return match ($this->status) {
            self::STATUS_PENDING => 'Chờ duyệt',
            self::STATUS_HOLDING => 'Đang tạm giữ',
            self::STATUS_AVAILABLE => 'Đã cộng ví',
            self::STATUS_REVERSED => 'Đã thu hồi',
            default => (string) $this->status,
        };
    }

    public function sourceTypeLabel(): string
    {
        return match ($this->source_type) {
            self::SOURCE_ORDER => 'Đơn hàng mua sắm',
            'cashback_order' => 'Đơn hoàn tiền',
            self::SOURCE_ACTIVATION_BONUS => 'Thưởng kích hoạt bạn mới',
            self::SOURCE_VIP_CASH => 'Nâng cấp gói VIP',
            default => (string) $this->source_type,
        };
    }
}
