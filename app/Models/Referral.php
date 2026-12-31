<?php

namespace App\Models;

use App\Services\AdminNavigationBadgeService;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'referrer_id',
    'referred_user_id',
    'referral_click_id',
    'referral_code_used',
    'source',
    'status',
    'fraud_status',
    'fraud_score',
    'risk_flags_json',
    'signup_ip_hash',
    'signup_device_hash',
    'qualified_at',
    'activation_bonus_paid_at',
    'expires_at',
    'reviewed_by',
    'reviewed_at',
    'review_note',
])]
class Referral extends Model
{
    public const STATUS_REGISTERED = 'registered';

    public const STATUS_QUALIFIED = 'qualified';

    public const STATUS_FLAGGED = 'flagged';

    public const STATUS_REJECTED_FRAUD = 'rejected_fraud';

    public const FRAUD_CLEAN = 'clean';

    public const FRAUD_FLAGGED = 'flagged';

    public const FRAUD_BLOCKED = 'blocked';

    protected function casts(): array
    {
        return [
            'fraud_score' => 'integer',
            'risk_flags_json' => 'array',
            'qualified_at' => 'datetime',
            'activation_bonus_paid_at' => 'datetime',
            'expires_at' => 'datetime',
            'reviewed_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::saved(static fn () => AdminNavigationBadgeService::flush());
        static::deleted(static fn () => AdminNavigationBadgeService::flush());
    }

    public function referrer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'referrer_id');
    }

    public function referredUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'referred_user_id');
    }

    public function click(): BelongsTo
    {
        return $this->belongsTo(ReferralClick::class, 'referral_click_id');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function commissions(): HasMany
    {
        return $this->hasMany(ReferralCommission::class);
    }

    public function statusLabel(): string
    {
        return match ($this->status) {
            self::STATUS_REGISTERED => 'Đã đăng ký',
            self::STATUS_QUALIFIED => 'Đủ điều kiện',
            self::STATUS_FLAGGED => 'Chờ kiểm duyệt',
            self::STATUS_REJECTED_FRAUD => 'Từ chối (gian lận)',
            default => (string) $this->status,
        };
    }

    public function fraudStatusLabel(): string
    {
        return match ($this->fraud_status) {
            self::FRAUD_CLEAN => 'Hợp lệ',
            self::FRAUD_FLAGGED => 'Nghi ngờ',
            self::FRAUD_BLOCKED => 'Đã chặn',
            default => (string) $this->fraud_status,
        };
    }

    public function sourceLabel(): string
    {
        return match (strtolower(trim((string) ($this->source ?? '')))) {
            'web' => 'Website',
            'google' => 'Google',
            'telegram' => 'Telegram',
            'manual' => 'Nhập mã',
            default => (string) $this->source,
        };
    }
}
