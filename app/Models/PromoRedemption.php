<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

#[Fillable([
    'promo_code_id',
    'user_id',
    'idempotency_key',
    'reward_type',
    'reward_amount_vnd',
    'reference_type',
    'reference_id',
    'status',
    'created_at',
])]
class PromoRedemption extends Model
{
    public const UPDATED_AT = null;

    public const STATUS_APPLIED = 'applied';

    public const STATUS_REVERSED = 'reversed';

    protected function casts(): array
    {
        return [
            'reward_amount_vnd' => 'integer',
            'created_at' => 'datetime',
        ];
    }

    public function promoCode(): BelongsTo
    {
        return $this->belongsTo(PromoCode::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function reference(): MorphTo
    {
        return $this->morphTo();
    }

    public function statusLabel(): string
    {
        return match ($this->status) {
            self::STATUS_APPLIED => 'Đã áp dụng',
            self::STATUS_REVERSED => 'Đã thu hồi',
            default => (string) $this->status,
        };
    }
}
