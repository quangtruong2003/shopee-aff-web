<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use LogicException;

#[Fillable([
    'admin_id',
    'action',
    'subject_type',
    'subject_id',
    'old_values_json',
    'new_values_json',
    'reason',
    'ip_address',
    'user_agent',
    'created_at',
])]
class AdminAuditLog extends Model
{
    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return [
            'old_values_json' => 'array',
            'new_values_json' => 'array',
            'created_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(static function (): never {
            throw new LogicException('Nhật ký kiểm toán quản trị là bất biến và không thể chỉnh sửa.');
        });

        static::deleting(static function (): never {
            throw new LogicException('Nhật ký kiểm toán quản trị là bất biến và không thể xóa.');
        });
    }

    public function admin(): BelongsTo
    {
        return $this->belongsTo(User::class, 'admin_id');
    }

    public function subject(): MorphTo
    {
        return $this->morphTo();
    }
}
