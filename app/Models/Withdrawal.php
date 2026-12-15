<?php

namespace App\Models;

use App\Services\AdminNavigationBadgeService;
use App\Support\VietnamBanks;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'user_id',
    'idempotency_key',
    'amount_vnd',
    'fee_vnd',
    'net_amount_vnd',
    'bank_code',
    'bank_account_number',
    'bank_account_name',
    'transfer_code',
    'status',
    'admin_note',
    'processed_by',
    'processed_at',
])]
#[Hidden(['bank_account_number', 'bank_account_name'])]
class Withdrawal extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_PAID = 'paid';

    public const STATUS_REJECTED = 'rejected';

    protected function casts(): array
    {
        return [
            'amount_vnd' => 'integer',
            'fee_vnd' => 'integer',
            'net_amount_vnd' => 'integer',
            'processed_at' => 'datetime',
            'bank_account_number' => 'encrypted',
            'bank_account_name' => 'encrypted',
        ];
    }

    protected static function booted(): void
    {
        static::saved(static fn () => AdminNavigationBadgeService::flush());
        static::deleted(static fn () => AdminNavigationBadgeService::flush());
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function processor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'processed_by');
    }

    public function vietQrUrl(string $template = 'compact2'): ?string
    {
        return VietnamBanks::buildVietQrUrl(
            $this->bank_code,
            $this->bank_account_number,
            (int) $this->net_amount_vnd,
            $this->transfer_code,
            $this->bank_account_name,
            $template,
        );
    }

    public function bankName(): string
    {
        return VietnamBanks::labelFor($this->bank_code);
    }

    public function statusLabel(): string
    {
        return match ($this->status) {
            self::STATUS_PENDING => 'Chờ duyệt',
            self::STATUS_PAID => 'Đã chuyển khoản',
            self::STATUS_REJECTED => 'Đã từ chối',
            default => (string) $this->status,
        };
    }
}
