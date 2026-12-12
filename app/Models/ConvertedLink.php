<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'user_id',
    'affiliate_account_id',
    'affiliate_id',
    'country',
    'shop_id',
    'item_id',
    'product_name',
    'product_image',
    'product_price_vnd',
    'product_rating',
    'product_sales',
    'shop_name',
    'category_name',
    'estimated_commission_rate',
    'is_xtra',
    'raw_input',
    'clean_landing_url',
    'affiliate_link',
    'sub_id',
    'source',
    'cashback_rate_snapshot',
    'was_short_link',
    'ip_address',
])]
#[Hidden(['attribution_code', 'sub_id', 'ip_address', 'raw_input'])]
class ConvertedLink extends Model
{
    public const SOURCE_WEB = 'web';

    public const SOURCE_TELEGRAM = 'tg';

    protected static function booted(): void
    {
        static::creating(function (ConvertedLink $link): void {
            if ($link->user_id !== null) {
                $link->attribution_code ??= 'l'.bin2hex(random_bytes(16));
            }
        });
    }

    protected function casts(): array
    {
        return [
            'was_short_link' => 'boolean',
            'cashback_rate_snapshot' => 'integer',
            'product_price_vnd' => 'integer',
            'product_rating' => 'float',
            'product_sales' => 'integer',
            'estimated_commission_rate' => 'float',
            'is_xtra' => 'boolean',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function affiliateAccount(): BelongsTo
    {
        return $this->belongsTo(AffiliateAccount::class);
    }

    public function cashbackOrders(): HasMany
    {
        return $this->hasMany(CashbackOrder::class);
    }
}
