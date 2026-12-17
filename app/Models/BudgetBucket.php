<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable([
    'bucket_key',
    'period_key',
    'spent_vnd',
    'cap_vnd',
])]
class BudgetBucket extends Model
{
    public const BUCKET_PROMO_DAILY = 'promo_daily';

    public const BUCKET_PROMO_MONTHLY = 'promo_monthly';

    public const BUCKET_MISSIONS_DAILY = 'missions_daily';

    protected function casts(): array
    {
        return [
            'spent_vnd' => 'integer',
            'cap_vnd' => 'integer',
        ];
    }

    public function remainingVnd(): int
    {
        return max(0, (int) $this->cap_vnd - (int) $this->spent_vnd);
    }

    public function bucketLabel(): string
    {
        return match ($this->bucket_key) {
            self::BUCKET_PROMO_DAILY => 'Ngân sách khuyến mãi ngày',
            self::BUCKET_PROMO_MONTHLY => 'Ngân sách khuyến mãi tháng',
            self::BUCKET_MISSIONS_DAILY => 'Ngân sách nhiệm vụ & điểm danh ngày',
            default => (string) $this->bucket_key,
        };
    }
}
