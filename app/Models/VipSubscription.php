<?php

namespace App\Models;

use App\Services\AdminNavigationBadgeService;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'user_id',
    'vip_plan_id',
    'idempotency_key',
    'payment_method',
    'status',
    'price_vnd',
    'discount_vnd',
    'paid_amount_vnd',
    'promo_code_id',
    'transfer_code',
    'cashback_boost_percent_snapshot',
    'monthly_boost_cap_vnd_snapshot',
    'duration_days_snapshot',
    'boost_used_this_month_vnd',
    'boost_month_key',
    'starts_at',
    'ends_at',
    'approved_by',
    'approved_at',
    'admin_note',
])]
class VipSubscription extends Model
{
    public const METHOD_WALLET = 'wallet';

    public const METHOD_VIETQR = 'vietqr';

    public const METHOD_ADMIN_GRANT = 'admin_grant';

    public const METHOD_MISSION_REWARD = 'mission_reward';

    public const STATUS_PENDING_PAYMENT = 'pending_payment';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_EXPIRED = 'expired';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUS_REJECTED = 'rejected';

    protected function casts(): array
    {
        return [
            'price_vnd' => 'integer',
            'discount_vnd' => 'integer',
            'paid_amount_vnd' => 'integer',
            'cashback_boost_percent_snapshot' => 'integer',
            'monthly_boost_cap_vnd_snapshot' => 'integer',
            'duration_days_snapshot' => 'integer',
            'boost_used_this_month_vnd' => 'integer',
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'approved_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::saved(static fn () => AdminNavigationBadgeService::flush());
        static::deleted(static fn () => AdminNavigationBadgeService::flush());
    }

    public function scopeActive(Builder $query): Builder
    {
        $now = now();

        return $query
            ->where('status', self::STATUS_ACTIVE)
            ->where(function (Builder $q) use ($now): void {
                $q->whereNull('starts_at')->orWhere('starts_at', '<=', $now);
            })
            ->where(function (Builder $q) use ($now): void {
                $q->whereNull('ends_at')->orWhere('ends_at', '>', $now);
            });
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(VipPlan::class, 'vip_plan_id');
    }

    public function vipPlan(): BelongsTo
    {
        return $this->belongsTo(VipPlan::class, 'vip_plan_id');
    }

    public function promoCode(): BelongsTo
    {
        return $this->belongsTo(PromoCode::class, 'promo_code_id');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function isCurrentlyActive(): bool
    {
        if ($this->status !== self::STATUS_ACTIVE) {
            return false;
        }

        $now = now();
        if ($this->starts_at !== null && $this->starts_at->gt($now)) {
            return false;
        }

        return $this->ends_at === null || $this->ends_at->gt($now);
    }

    public function remainingMonthlyBoostVnd(?string $monthKey = null): int
    {
        $cap = max(0, (int) $this->monthly_boost_cap_vnd_snapshot);
        $currentMonth = $monthKey ?? now('Asia/Ho_Chi_Minh')->format('Y-m');
        $used = $this->boost_month_key === $currentMonth ? max(0, (int) $this->boost_used_this_month_vnd) : 0;

        return max(0, $cap - $used);
    }

    public function statusLabel(): string
    {
        return match ($this->status) {
            self::STATUS_PENDING_PAYMENT => 'Chờ xác nhận thanh toán',
            self::STATUS_ACTIVE => 'Đang hoạt động',
            self::STATUS_EXPIRED => 'Đã hết hạn',
            self::STATUS_CANCELLED => 'Đã hủy',
            self::STATUS_REJECTED => 'Từ chối',
            default => (string) $this->status,
        };
    }

    public function paymentMethodLabel(): string
    {
        return match ($this->payment_method) {
            self::METHOD_WALLET => 'Số dư ví khả dụng',
            self::METHOD_VIETQR => 'Chuyển khoản VietQR',
            self::METHOD_ADMIN_GRANT => 'Quản trị viên cấp',
            self::METHOD_MISSION_REWARD => 'Thưởng nhiệm vụ',
            default => (string) $this->payment_method,
        };
    }
}
