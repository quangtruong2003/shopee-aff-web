<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['actor_id', 'status', 'message', 'created_at'])]
class PrivacyRequestEvent extends Model
{
    public $timestamps = false;

    protected static function booted(): void
    {
        static::updating(fn () => throw new \LogicException('Request events are immutable.'));
        static::deleting(fn () => throw new \LogicException('Request events cannot be deleted.'));
    }

    protected function casts(): array
    {
        return ['message' => 'encrypted', 'created_at' => 'datetime'];
    }
}
