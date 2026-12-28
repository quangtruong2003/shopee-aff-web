<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'user_id',
    'source',
    'source_id',
    'boost_percent',
    'max_bonus_vnd',
    'status',
    'expires_at',
    'used_on_order_id',
    'used_at',
    'budget_reserved_vnd',
    'budget_refunded_vnd',
    'applied_bonus_vnd',
    'budget_day_key',
    'budget_month_key',
])]
class UserBoostTicket extends Model
{
    public const STATUS_ACTIVE = 'active';

    public const STATUS_USED = 'used';

    public const STATUS_EXPIRED = 'expired';

    public const STATUS_REVOKED = 'revoked';

    public const SOURCE_PROMO_CODE = 'promo_code';

    public const SOURCE_MISSION = 'mission';

    public const SOURCE_CHECKIN = 'checkin';

    public const SOURCE_FLASH_CAMPAIGN = 'flash_campaign';

    public const SOURCE_ADMIN_GRANT = 'admin_grant';

    protected function casts(): array
    {
        return [
            'boost_percent' => 'integer',
            'max_bonus_vnd' => 'integer',
            'expires_at' => 'datetime',
            'used_at' => 'datetime',
            'budget_reserved_vnd' => 'integer',
            'budget_refunded_vnd' => 'integer',
            'applied_bonus_vnd' => 'integer',
        ];
    }

    public function scopeUsable(Builder $query): Builder
    {
        return $query
            ->where('status', self::STATUS_ACTIVE)
            ->where('expires_at', '>', now());
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function usedOnOrder(): BelongsTo
    {
        return $this->belongsTo(CashbackOrder::class, 'used_on_order_id');
    }

    public function isUsable(): bool
    {
        return $this->status === self::STATUS_ACTIVE
            && $this->expires_at !== null
            && $this->expires_at->gt(now());
    }

    public function statusLabel(): string
    {
        return match ($this->status) {
            self::STATUS_ACTIVE => 'Khả dụng',
            self::STATUS_USED => 'Đã sử dụng',
            self::STATUS_EXPIRED => 'Hết hạn',
            self::STATUS_REVOKED => 'Đã thu hồi',
            default => (string) $this->status,
        };
    }

    public function sourceLabel(): string
    {
        return match ($this->source) {
            self::SOURCE_PROMO_CODE => 'Mã khuyến mãi',
            self::SOURCE_MISSION => 'Nhiệm vụ thành viên',
            self::SOURCE_CHECKIN => 'Chuỗi điểm danh',
            self::SOURCE_FLASH_CAMPAIGN => 'Chiến dịch Flash Boost',
            self::SOURCE_ADMIN_GRANT => 'Quản trị viên tặng',
            default => (string) $this->source,
        };
    }
}
