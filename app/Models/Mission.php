<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'key',
    'title',
    'description',
    'mission_type',
    'target_count',
    'min_net_commission_vnd',
    'reward_type',
    'reward_value',
    'boost_ticket_ttl_hours',
    'period',
    'is_active',
    'sort_order',
])]
class Mission extends Model
{
    public const TYPE_LINK_TELEGRAM = 'link_telegram';

    public const TYPE_FIRST_UNLOCKED_ORDER = 'first_unlocked_order';

    public const TYPE_FIRST_QUALIFIED_REFERRAL = 'first_qualified_referral';

    public const TYPE_MONTHLY_ORDERS = 'monthly_orders';

    public const TYPE_PROFILE_BANK_SETUP = 'profile_bank_setup';

    public const REWARD_WALLET_BONUS = 'wallet_bonus';

    public const REWARD_BOOST_TICKET = 'boost_ticket';

    public const REWARD_VIP_TRIAL_DAYS = 'vip_trial_days';

    public const PERIOD_ONCE = 'once';

    public const PERIOD_MONTHLY = 'monthly';

    protected function casts(): array
    {
        return [
            'target_count' => 'integer',
            'min_net_commission_vnd' => 'integer',
            'reward_value' => 'integer',
            'boost_ticket_ttl_hours' => 'integer',
            'is_active' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true)->orderBy('sort_order')->orderBy('id');
    }

    public function claims(): HasMany
    {
        return $this->hasMany(MissionClaim::class);
    }

    public function missionTypeLabel(): string
    {
        return match ($this->mission_type) {
            self::TYPE_LINK_TELEGRAM => 'Liên kết Telegram',
            self::TYPE_FIRST_UNLOCKED_ORDER => 'Đơn hoàn tiền đầu tiên',
            self::TYPE_FIRST_QUALIFIED_REFERRAL => 'Giới thiệu bạn bè đầu tiên',
            self::TYPE_MONTHLY_ORDERS => 'Đơn hàng tích lũy theo tháng',
            self::TYPE_PROFILE_BANK_SETUP => 'Thiết lập tài khoản ngân hàng',
            default => (string) $this->mission_type,
        };
    }

    public function rewardTypeLabel(): string
    {
        return match ($this->reward_type) {
            self::REWARD_WALLET_BONUS => 'Thưởng tiền vào ví',
            self::REWARD_BOOST_TICKET => 'Vé tăng hoàn tiền',
            self::REWARD_VIP_TRIAL_DAYS => 'Trải nghiệm VIP miễn phí',
            default => (string) $this->reward_type,
        };
    }

    public function periodLabel(): string
    {
        return match ($this->period) {
            self::PERIOD_ONCE => 'Một lần duy nhất',
            self::PERIOD_MONTHLY => 'Hàng tháng',
            default => (string) $this->period,
        };
    }
}
