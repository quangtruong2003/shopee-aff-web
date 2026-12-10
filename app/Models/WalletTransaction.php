<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use LogicException;

#[Fillable([
    'user_id',
    'type',
    'balance_bucket',
    'amount_vnd',
    'balance_before',
    'balance_after',
    'reference_type',
    'reference_id',
    'note',
    'created_by',
])]
class WalletTransaction extends Model
{
    public const TYPE_PENDING_ADD = 'pending_add';

    public const TYPE_PENDING_ADJUST = 'pending_adjust';

    public const TYPE_UNLOCK_TO_AVAILABLE = 'unlock_to_available';

    public const TYPE_CLAWBACK_DEDUCT = 'clawback_deduct';

    public const TYPE_WITHDRAWAL_HOLD = 'withdrawal_hold';

    public const TYPE_WITHDRAWAL_REFUND = 'withdrawal_refund';

    public const TYPE_ADMIN_ADJUST = 'admin_adjust';

    public const BUCKET_PENDING = 'pending';

    public const BUCKET_AVAILABLE = 'available';

    protected function casts(): array
    {
        return [
            'amount_vnd' => 'integer',
            'balance_before' => 'integer',
            'balance_after' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::updating(static function (): never {
            throw new LogicException('Sổ cái ví là bất biến và không thể chỉnh sửa.');
        });

        static::deleting(static function (): never {
            throw new LogicException('Sổ cái ví là bất biến và không thể xóa.');
        });
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function reference(): MorphTo
    {
        return $this->morphTo();
    }

    public function typeLabel(): string
    {
        return match ($this->type) {
            self::TYPE_PENDING_ADD => 'Ghi nhận hoàn tiền',
            self::TYPE_PENDING_ADJUST => 'Điều chỉnh chờ duyệt',
            self::TYPE_UNLOCK_TO_AVAILABLE => 'Mở khóa khả dụng',
            self::TYPE_CLAWBACK_DEDUCT => 'Truy thu (Clawback)',
            self::TYPE_WITHDRAWAL_HOLD => 'Tạm giữ rút tiền',
            self::TYPE_WITHDRAWAL_REFUND => 'Hoàn tiền lệnh rút',
            self::TYPE_ADMIN_ADJUST => 'Admin điều chỉnh',
            default => (string) $this->type,
        };
    }
}
