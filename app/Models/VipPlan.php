<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'slug',
    'name',
    'tagline',
    'badge_text',
    'duration_days',
    'price_vnd',
    'original_price_vnd',
    'cashback_boost_percent',
    'monthly_boost_cap_vnd',
    'first_withdrawal_min_vnd',
    'zero_withdrawal_fee',
    'priority_withdrawal',
    'is_popular',
    'is_active',
    'sort_order',
    'perks_json',
])]
class VipPlan extends Model
{
    protected function casts(): array
    {
        return [
            'duration_days' => 'integer',
            'price_vnd' => 'integer',
            'original_price_vnd' => 'integer',
            'cashback_boost_percent' => 'integer',
            'monthly_boost_cap_vnd' => 'integer',
            'first_withdrawal_min_vnd' => 'integer',
            'zero_withdrawal_fee' => 'boolean',
            'priority_withdrawal' => 'boolean',
            'is_popular' => 'boolean',
            'is_active' => 'boolean',
            'sort_order' => 'integer',
            'perks_json' => 'array',
        ];
    }

    public function subscriptions(): HasMany
    {
        return $this->hasMany(VipSubscription::class);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true)->orderBy('sort_order')->orderBy('id');
    }

    public function effectiveMonthlyPriceVnd(): int
    {
        $price = max(0, (int) $this->price_vnd);
        $days = max(1, (int) $this->duration_days);

        if ($days <= 30) {
            return $price;
        }

        return (int) (round((($price * 30) / $days) / 1000) * 1000);
    }
}
