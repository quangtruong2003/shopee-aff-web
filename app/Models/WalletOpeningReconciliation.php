<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

#[Fillable([
    'user_id',
    'balance_bucket',
    'opening_balance_vnd',
    'anchor_transaction_id',
    'classification',
    'disposition',
    'reversing_transaction_id',
    'operation_id',
    'reason',
    'approved_by',
    'actor_label',
    'approved_at',
    'evidence_json',
    'created_at',
])]
class WalletOpeningReconciliation extends Model
{
    public const CLASSIFICATION_SYNTHETIC_TEST = 'synthetic_test_balance';

    public const CLASSIFICATION_VALID_LIABILITY = 'valid_opening_liability';

    public const DISPOSITION_REVERSED = 'reversed_via_adjustment';

    public const DISPOSITION_RETAINED = 'retained_as_liability';

    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'opening_balance_vnd' => 'integer',
            'approved_at' => 'datetime',
            'evidence_json' => 'array',
            'created_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(static function (): never {
            throw new LogicException('Bản ghi đối soát số dư đầu kỳ là bất biến và không thể chỉnh sửa.');
        });

        static::deleting(static function (): never {
            throw new LogicException('Bản ghi đối soát số dư đầu kỳ là bất biến và không thể xóa.');
        });
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function anchorTransaction(): BelongsTo
    {
        return $this->belongsTo(WalletTransaction::class, 'anchor_transaction_id');
    }

    public function reversingTransaction(): BelongsTo
    {
        return $this->belongsTo(WalletTransaction::class, 'reversing_transaction_id');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }
}
