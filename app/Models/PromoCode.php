<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'code',
    'name',
    'description',
    'reward_type',
    'reward_value',
    'max_discount_vnd',
    'min_commission_vnd',
    'ticket_ttl_hours',
    'max_total_uses',
    'max_uses_per_user',
    'used_count',
    'budget_cap_vnd',
    'budget_spent_vnd',
    'first_order_only',
    'vip_only',
    'is_active',
    'starts_at',
    'ends_at',
    'created_by',
])]
class PromoCode extends Model
{
    public const REWARD_CASHBACK_BOOST_TICKET = 'cashback_boost_ticket';

    public const REWARD_FIXED_WALLET_BONUS = 'fixed_wallet_bonus';

    public const REWARD_VIP_DISCOUNT_PERCENT = 'vip_discount_percent';

    protected function casts(): array
    {
        return [
            'reward_value' => 'integer',
            'max_discount_vnd' => 'integer',
            'min_commission_vnd' => 'integer',
            'ticket_ttl_hours' => 'integer',
            'max_total_uses' => 'integer',
            'max_uses_per_user' => 'integer',
            'used_count' => 'integer',
            'budget_cap_vnd' => 'integer',
            'budget_spent_vnd' => 'integer',
            'first_order_only' => 'boolean',
            'vip_only' => 'boolean',
            'is_active' => 'boolean',
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
        ];
    }

    public function scopeActive(Builder $query): Builder
    {
        $now = now();

        return $query
            ->where('is_active', true)
            ->where(function (Builder $q) use ($now): void {
                $q->whereNull('starts_at')->orWhere('starts_at', '<=', $now);
            })
            ->where(function (Builder $q) use ($now): void {
                $q->whereNull('ends_at')->orWhere('ends_at', '>=', $now);
            });
    }

    public function redemptions(): HasMany
    {
        return $this->hasMany(PromoRedemption::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function isLiveNow(): bool
    {
        if (! $this->is_active) {
            return false;
        }

        $now = now();
        if ($this->starts_at !== null && $this->starts_at->gt($now)) {
            return false;
        }

        if ($this->ends_at !== null && $this->ends_at->lt($now)) {
            return false;
        }

        return true;
    }

    public function remainingUses(): ?int
    {
        if ($this->max_total_uses === null) {
            return null;
        }

        return max(0, (int) $this->max_total_uses - (int) $this->used_count);
    }

    public function remainingBudgetVnd(): ?int
    {
        if ($this->budget_cap_vnd === null) {
            return null;
        }

        return max(0, (int) $this->budget_cap_vnd - (int) $this->budget_spent_vnd);
    }

    public function rewardTypeLabel(): string
    {
        return match ($this->reward_type) {
            self::REWARD_CASHBACK_BOOST_TICKET => 'Vé tăng hoàn tiền',
            self::REWARD_FIXED_WALLET_BONUS => 'Thưởng tiền mặt vào ví',
            self::REWARD_VIP_DISCOUNT_PERCENT => 'Giảm giá gói VIP (%)',
            default => (string) $this->reward_type,
        };
    }
}
