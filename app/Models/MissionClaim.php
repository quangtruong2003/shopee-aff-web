<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'mission_id',
    'user_id',
    'period_key',
    'idempotency_key',
    'reward_type',
    'reward_value',
    'status',
    'claimed_at',
])]
class MissionClaim extends Model
{
    public $timestamps = false;

    public const STATUS_CLAIMED = 'claimed';

    public const STATUS_REVERSED = 'reversed';

    protected function casts(): array
    {
        return [
            'reward_value' => 'integer',
            'claimed_at' => 'datetime',
        ];
    }

    public function mission(): BelongsTo
    {
        return $this->belongsTo(Mission::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function statusLabel(): string
    {
        return match ($this->status) {
            self::STATUS_CLAIMED => 'Đã nhận thưởng',
            self::STATUS_REVERSED => 'Đã thu hồi',
            default => (string) $this->status,
        };
    }
}
