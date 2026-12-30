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
    'short_code',
    'shortlink_provider',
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

    public const SHORTLINK_PROVIDER_PORTAL_COOKIE_LG = 'portal_cookie_lg';

    public const SHORTLINK_PROVIDER_MANUAL = 'manual';

    public const SHORT_CODE_LENGTH = 10;

    private const SHORT_CODE_ALPHABET = '0123456789abcdefghijklmnopqrstuvwxyz';

    private const EXTERNAL_SHORT_LINK_PATTERN = '~^https://(?:s\.shopee\.[a-z.]+|shope\.ee|shopee\.ee|(?:[a-z]{2}\.)?shp\.ee)/[A-Za-z0-9]+$~i';

    protected static function booted(): void
    {
        static::creating(function (ConvertedLink $link): void {
            if ($link->user_id !== null) {
                $link->attribution_code ??= 'l'.bin2hex(random_bytes(16));
            }

            if (! is_string($link->short_code) || trim($link->short_code) === '') {
                $link->short_code = self::generateUniqueShortCode();
            } else {
                $link->short_code = strtolower(trim($link->short_code));
            }
        });
    }

    public static function generateShortCode(int $length = self::SHORT_CODE_LENGTH): string
    {
        $alphabet = self::SHORT_CODE_ALPHABET;
        $maxIndex = strlen($alphabet) - 1;
        $code = '';

        for ($i = 0; $i < $length; $i++) {
            $code .= $alphabet[random_int(0, $maxIndex)];
        }

        return $code;
    }

    private static function generateUniqueShortCode(): string
    {
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $candidate = self::generateShortCode();
            if (! self::query()->where('short_code', $candidate)->exists()) {
                return $candidate;
            }
        }

        return self::generateShortCode(14);
    }

    public function shortUrl(): ?string
    {
        if (! is_string($this->short_code) || $this->short_code === '') {
            return null;
        }

        return route('shortlink.redirect', ['code' => $this->short_code]);
    }

    public function hasExternalShortLink(): bool
    {
        $link = trim((string) $this->affiliate_link);

        return $link !== '' && preg_match(self::EXTERNAL_SHORT_LINK_PATTERN, $link) === 1;
    }

    public function shareUrl(): string
    {
        if ($this->hasExternalShortLink()) {
            return (string) $this->affiliate_link;
        }

        return $this->shortUrl() ?? (string) $this->affiliate_link;
    }

    /**
     * @return array<string, string>
     */
    public static function shortlinkProviderOptions(): array
    {
        return [
            AppSetting::SHORTLINK_PROVIDER_PORTAL_COOKIE => 'Portal Cookie (REST)',
            self::SHORTLINK_PROVIDER_PORTAL_COOKIE_LG => 'Portal Cookie (LG Chromium)',
            AppSetting::SHORTLINK_PROVIDER_BROWSER_WORKER => 'Browser Worker',
            AppSetting::SHORTLINK_PROVIDER_ADDLIVETAG => 'AddLiveTag API',
            AppSetting::SHORTLINK_PROVIDER_INTERNAL_GO => 'Nội bộ /go',
            AppSetting::SHORTLINK_PROVIDER_DIRECT_AN_REDIR => 'Trực tiếp an_redir',
            self::SHORTLINK_PROVIDER_MANUAL => 'Gán thủ công',
        ];
    }

    public function shortlinkProviderLabel(): string
    {
        $options = self::shortlinkProviderOptions();
        if (is_string($this->shortlink_provider) && isset($options[$this->shortlink_provider])) {
            return $options[$this->shortlink_provider];
        }

        if ($this->hasExternalShortLink()) {
            return 's.shopee.vn (cũ)';
        }

        if ($this->shortUrl() !== null) {
            return 'Nội bộ /go (cũ)';
        }

        return 'an_redir (cũ)';
    }

    public function shortlinkProviderColor(): string
    {
        return match ($this->shortlink_provider) {
            AppSetting::SHORTLINK_PROVIDER_PORTAL_COOKIE, self::SHORTLINK_PROVIDER_PORTAL_COOKIE_LG => 'success',
            AppSetting::SHORTLINK_PROVIDER_BROWSER_WORKER => 'primary',
            AppSetting::SHORTLINK_PROVIDER_ADDLIVETAG => 'warning',
            AppSetting::SHORTLINK_PROVIDER_INTERNAL_GO => 'info',
            self::SHORTLINK_PROVIDER_MANUAL => 'gray',
            default => $this->hasExternalShortLink() ? 'success' : ($this->shortUrl() !== null ? 'info' : 'gray'),
        };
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
