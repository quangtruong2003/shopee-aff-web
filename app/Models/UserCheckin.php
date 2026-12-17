<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'user_id',
    'checkin_date',
    'streak_day',
    'reward_vnd',
    'boost_ticket_awarded',
    'source',
    'ip_hash',
    'created_at',
])]
class UserCheckin extends Model
{
    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return [
            'checkin_date' => 'date',
            'streak_day' => 'integer',
            'reward_vnd' => 'integer',
            'boost_ticket_awarded' => 'boolean',
            'created_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
