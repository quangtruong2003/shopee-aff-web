<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use LogicException;

#[Fillable([
    'user_id',
    'operation_id',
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

    public const TYPE_REFERRAL_PENDING_ADD = 'referral_pending_add';

    public const TYPE_REFERRAL_PENDING_ADJUST = 'referral_pending_adjust';

    public const TYPE_REFERRAL_UNLOCK_TO_AVAILABLE = 'referral_unlock_to_available';

    public const TYPE_REFERRAL_CLAWBACK_DEDUCT = 'referral_clawback_deduct';

    public const TYPE_PROMO_BONUS_CREDIT = 'promo_bonus_credit';

    public const TYPE_PROMO_BONUS_REVERSE = 'promo_bonus_reverse';

    public const TYPE_WALLET_CREDIT_SPEND = 'wallet_credit_spend';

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
            self::TYPE_PENDING_ADD => 'Ghi nhận tiền hoàn',
            self::TYPE_PENDING_ADJUST => 'Điều chỉnh tiền chờ duyệt',
            self::TYPE_UNLOCK_TO_AVAILABLE => 'Cộng tiền hoàn khả dụng',
            self::TYPE_CLAWBACK_DEDUCT => 'Thu hồi tiền hoàn',
            self::TYPE_WITHDRAWAL_HOLD => 'Tạm giữ lệnh rút',
            self::TYPE_WITHDRAWAL_REFUND => 'Hoàn lại tiền rút',
            self::TYPE_ADMIN_ADJUST => 'Điều chỉnh số dư',
            self::TYPE_REFERRAL_PENDING_ADD => 'Hoa hồng giới thiệu (chờ duyệt)',
            self::TYPE_REFERRAL_PENDING_ADJUST => 'Điều chỉnh hoa hồng giới thiệu',
            self::TYPE_REFERRAL_UNLOCK_TO_AVAILABLE => 'Hoa hồng giới thiệu khả dụng',
            self::TYPE_REFERRAL_CLAWBACK_DEDUCT => 'Thu hồi hoa hồng giới thiệu',
            self::TYPE_PROMO_BONUS_CREDIT => 'Thưởng khuyến mãi / nhiệm vụ',
            self::TYPE_PROMO_BONUS_REVERSE => 'Thu hồi thưởng khuyến mãi',
            self::TYPE_WALLET_CREDIT_SPEND => 'Quy đổi số dư nâng cấp VIP',
            default => (string) $this->type,
        };
    }
}
