<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'slug',
    'title',
    'subtitle',
    'badge_text',
    'boost_percent',
    'max_bonus_per_order_vnd',
    'min_order_amount_vnd',
    'max_claims',
    'claimed_count',
    'budget_cap_vnd',
    'budget_spent_vnd',
    'target_category',
    'cta_url',
    'is_active',
    'starts_at',
    'ends_at',
    'created_by',
])]
class FlashCampaign extends Model
{
    protected function casts(): array
    {
        return [
            'boost_percent' => 'integer',
            'max_bonus_per_order_vnd' => 'integer',
            'min_order_amount_vnd' => 'integer',
            'max_claims' => 'integer',
            'claimed_count' => 'integer',
            'budget_cap_vnd' => 'integer',
            'budget_spent_vnd' => 'integer',
            'is_active' => 'boolean',
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
        ];
    }

    public function scopeLiveNow(Builder $query): Builder
    {
        $now = now();

        return $query
            ->where('is_active', true)
            ->where('starts_at', '<=', $now)
            ->where('ends_at', '>', $now);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function isLiveNow(): bool
    {
        if (! $this->is_active || $this->starts_at === null || $this->ends_at === null) {
            return false;
        }

        $now = now();

        return $this->starts_at->lte($now) && $this->ends_at->gt($now);
    }

    public function remainingSlots(): ?int
    {
        if ($this->max_claims === null) {
            return null;
        }

        return max(0, (int) $this->max_claims - (int) $this->claimed_count);
    }

    public function remainingBudgetVnd(): ?int
    {
        if ($this->budget_cap_vnd === null) {
            return null;
        }

        return max(0, (int) $this->budget_cap_vnd - (int) $this->budget_spent_vnd);
    }

    public function hasCapacity(): bool
    {
        $slots = $this->remainingSlots();
        if ($slots !== null && $slots <= 0) {
            return false;
        }

        $budget = $this->remainingBudgetVnd();
        if ($budget !== null && $budget <= 0) {
            return false;
        }

        return true;
    }
}
