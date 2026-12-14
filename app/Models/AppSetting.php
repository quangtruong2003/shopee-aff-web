<?php

namespace App\Models;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Throwable;

#[Fillable([
    'seo_openrouter_key',
    'seo_openrouter_model',
    'brand_name',
    'brand_slogan',
    'support_url',
    'telegram_bot_username',
    'telegram_bot_token',
    'telegram_webhook_secret',
    'telegram_webhook_url',
    'telegram_welcome_message',
    'google_client_id',
    'google_client_secret',
    'google_redirect_uri',
    'shopee_open_api_app_id',
    'shopee_open_api_secret',
    'shopee_data_api_url',
    'shopee_data_api_key',
    'shopee_data_api_extra_keys',
    'accesstrade_api_token',
    'accesstrade_shopee_merchant',
    'addlivetag_vouchers_enabled',
    'shopee_data_api_base_rate',
    'shopee_data_api_cap_vnd',
    'shopee_shortlink_enabled',
    'shopee_shortlink_aff_id',
    'shopee_browser_worker_token',
    'shopee_browser_worker_location',
    'default_cashback_rate',
    'auto_unlock_completed',
    'first_withdrawal_min_vnd',
    'subsequent_withdrawal_min_vnd',
    'withdrawal_fee_vnd',
    'bank_transfer_prefix',
    'profile_reauth_required',
    'google_step_up_enabled',
    'telegram_step_up_enabled',
    'admin_operational_reauth_required',
    'bank_cooldown_hours',
    'withdrawal_otp_required',
    'session_lifetime_minutes',
    'last_reconciled_at',
    'addlivetag_last_conversion_sync_at',
])]
class AppSetting extends Model
{
    public const CACHE_KEY = 'app_settings.current.v4';

    public const DEFAULT_SHOPEE_DATA_API_URL = 'https://data.addlivetag.com/product-data/product-data.php';

    protected $hidden = ['shopee_browser_worker_token', 'seo_openrouter_key', 'telegram_bot_token', 'telegram_webhook_secret', 'google_client_secret', 'shopee_open_api_secret', 'shopee_data_api_key', 'shopee_data_api_extra_keys', 'accesstrade_api_token'];

    protected function casts(): array
    {
        return [
            'seo_openrouter_key' => 'encrypted',
            'telegram_bot_token' => 'encrypted',
            'telegram_webhook_secret' => 'encrypted',
            'google_client_secret' => 'encrypted',
            'shopee_open_api_secret' => 'encrypted',
            'shopee_data_api_key' => 'encrypted',
            'shopee_data_api_extra_keys' => 'encrypted:array',
            'accesstrade_api_token' => 'encrypted',
            'addlivetag_vouchers_enabled' => 'boolean',
            'shopee_data_api_base_rate' => 'float',
            'shopee_data_api_cap_vnd' => 'integer',
            'shopee_shortlink_enabled' => 'boolean',
            'shopee_browser_worker_token' => 'encrypted',
            'default_cashback_rate' => 'integer',
            'auto_unlock_completed' => 'boolean',
            'first_withdrawal_min_vnd' => 'integer',
            'subsequent_withdrawal_min_vnd' => 'integer',
            'withdrawal_fee_vnd' => 'integer',
            'profile_reauth_required' => 'boolean',
            'google_step_up_enabled' => 'boolean',
            'telegram_step_up_enabled' => 'boolean',
            'admin_operational_reauth_required' => 'boolean',
            'bank_cooldown_hours' => 'integer',
            'withdrawal_otp_required' => 'boolean',
            'session_lifetime_minutes' => 'integer',
            'last_reconciled_at' => 'datetime',
            'addlivetag_last_conversion_sync_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::saved(static fn () => static::clearCache());
        static::deleted(static fn () => static::clearCache());
    }

    /**
     * @return array<string, mixed>
     */
    public static function defaults(): array
    {
        return [
            'brand_name' => (string) config('app.name', 'Shopee Cashback'),
            'brand_slogan' => 'Hoàn tiền Shopee minh bạch — rút tiền nhanh về ngân hàng',
            'support_url' => null,
            'telegram_bot_username' => config('services.telegram.bot_username') ?: null,
            'telegram_bot_token' => null,
            'telegram_webhook_secret' => null,
            'telegram_webhook_url' => null,
            'telegram_welcome_message' => null,
            'google_client_id' => null,
            'google_client_secret' => null,
            'google_redirect_uri' => null,
            'shopee_open_api_app_id' => null,
            'shopee_open_api_secret' => null,
            'shopee_data_api_url' => null,
            'shopee_data_api_key' => null,
            'shopee_data_api_base_rate' => null,
            'shopee_data_api_cap_vnd' => null,
            'shopee_shortlink_enabled' => false,
            'shopee_shortlink_aff_id' => null,
            'default_cashback_rate' => 70,
            'auto_unlock_completed' => false,
            'first_withdrawal_min_vnd' => 50000,
            'subsequent_withdrawal_min_vnd' => 10000,
            'withdrawal_fee_vnd' => 0,
            'bank_transfer_prefix' => 'HOANTIEN',
            'profile_reauth_required' => false,
            'google_step_up_enabled' => true,
            'telegram_step_up_enabled' => true,
            'bank_cooldown_hours' => 0,
            'withdrawal_otp_required' => true,
            'session_lifetime_minutes' => 43200,
            'admin_operational_reauth_required' => false,
            'last_reconciled_at' => null,
            'addlivetag_last_conversion_sync_at' => null,
        ];
    }

    /**
     * Returns the singleton AppSetting model.
     * Caches raw attribute arrays (keeps encrypted columns as ciphertext & Laravel 13 cache safe).
     */
    public static function current(bool $fresh = false): self
    {
        if ($fresh) {
            static::clearCache();
        }

        $attributes = Cache::get(self::CACHE_KEY);

        if (! is_array($attributes) || ! isset($attributes['id'])) {
            $model = static::query()->orderBy('id')->first()
                ?? static::query()->firstOrCreate(['id' => 1], static::defaults());

            $attributes = $model->getAttributes();
            Cache::put(self::CACHE_KEY, $attributes, 3600);

            return $model;
        }

        $instance = new static;
        $instance->setRawAttributes($attributes, true);
        $instance->exists = true;

        return $instance;
    }

    public static function clearCache(): void
    {
        Cache::forget(self::CACHE_KEY);
        Cache::forget('app_settings.current.v3');
        Cache::forget('app_settings.current.v2');
        Cache::forget('app_settings.current.v1');
    }

    public function effectiveTelegramBotUsername(): ?string
    {
        $raw = trim((string) ($this->telegram_bot_username ?: config('services.telegram.bot_username', '')));
        $clean = ltrim($raw, '@');

        return $clean !== '' ? $clean : null;
    }

    public function effectiveTelegramBotToken(): string
    {
        $dbToken = $this->safeDecrypted('telegram_bot_token');

        return $dbToken !== '' ? $dbToken : trim((string) config('services.telegram.bot_token', ''));
    }

    public function effectiveTelegramWebhookSecret(): string
    {
        $dbSecret = $this->safeDecrypted('telegram_webhook_secret');

        return $dbSecret !== '' ? $dbSecret : trim((string) config('services.telegram.webhook_secret', ''));
    }

    public function effectiveTelegramWebhookUrl(): string
    {
        $custom = trim((string) ($this->telegram_webhook_url ?? ''));
        if ($custom !== '') {
            return $custom;
        }

        return rtrim((string) config('app.url', ''), '/').'/api/telegram/webhook';
    }

    public function effectiveGoogleClientId(): string
    {
        $dbVal = trim((string) ($this->google_client_id ?? ''));

        return $dbVal !== '' ? $dbVal : trim((string) config('services.google.client_id', ''));
    }

    public function effectiveGoogleClientSecret(): string
    {
        $dbVal = $this->safeDecrypted('google_client_secret');

        return $dbVal !== '' ? $dbVal : trim((string) config('services.google.client_secret', ''));
    }

    public function effectiveGoogleRedirectUri(): string
    {
        $dbVal = trim((string) ($this->google_redirect_uri ?? ''));
        if ($dbVal !== '') {
            return $dbVal;
        }

        $envVal = trim((string) config('services.google.redirect', ''));

        return $envVal !== '' ? $envVal : rtrim((string) config('app.url', ''), '/').'/auth/google/callback';
    }

    public function isTelegramConfigured(): bool
    {
        return $this->effectiveTelegramBotToken() !== '';
    }

    public function isTelegramWidgetEnabled(): bool
    {
        return $this->isTelegramConfigured() && $this->effectiveTelegramBotUsername() !== null;
    }

    public function isGoogleConfigured(): bool
    {
        return $this->effectiveGoogleClientId() !== '' && $this->effectiveGoogleClientSecret() !== '';
    }

    public function effectiveShopeeOpenApiAppId(): string
    {
        $dbVal = trim((string) ($this->shopee_open_api_app_id ?? ''));

        return $dbVal !== '' ? $dbVal : trim((string) config('shopee.open_api_app_id', ''));
    }

    public function effectiveShopeeOpenApiSecret(): string
    {
        $dbVal = $this->safeDecrypted('shopee_open_api_secret');

        return $dbVal !== '' ? $dbVal : trim((string) config('shopee.open_api_secret', ''));
    }

    public function isShopeeOpenApiConfigured(): bool
    {
        return $this->effectiveShopeeOpenApiAppId() !== '' && $this->effectiveShopeeOpenApiSecret() !== '';
    }

    public function effectiveShopeeDataApiUrl(): string
    {
        $dbVal = trim((string) ($this->shopee_data_api_url ?? ''));
        if ($dbVal !== '') {
            return $dbVal;
        }

        $envVal = trim((string) config('shopee.data_api_url', ''));

        return $envVal !== '' ? $envVal : self::DEFAULT_SHOPEE_DATA_API_URL;
    }

    public function effectiveShopeeDataApiKey(): string
    {
        $dbVal = $this->safeDecrypted('shopee_data_api_key');

        return $dbVal !== '' ? $dbVal : trim((string) config('shopee.data_api_key', ''));
    }

    /**
     * @return list<string>
     */
    public function effectiveShopeeDataApiKeys(): array
    {
        try {
            $extraKeys = $this->shopee_data_api_extra_keys ?? [];
        } catch (DecryptException) {
            $extraKeys = [];
        }

        $keys = array_map(trim(...), [$this->effectiveShopeeDataApiKey(), ...$extraKeys]);

        return array_values(array_unique(array_filter($keys, fn (string $key): bool => $key !== '')));
    }

    public function isShopeeDataApiConfigured(): bool
    {
        return $this->effectiveShopeeDataApiKeys() !== [] && $this->effectiveShopeeDataApiUrl() !== '';
    }

    public function effectiveShopeeDataApiBaseRate(): ?float
    {
        $val = $this->shopee_data_api_base_rate;
        if ($val === null || (float) $val <= 0) {
            return null;
        }

        return round((float) $val, 2);
    }

    public function effectiveShopeeDataApiCapVnd(): ?int
    {
        $val = $this->shopee_data_api_cap_vnd;
        if ($val === null || (int) $val <= 0) {
            return null;
        }

        return (int) $val;
    }

    public function effectiveShopeeBrowserWorkerToken(): string
    {
        return $this->safeDecrypted('shopee_browser_worker_token');
    }

    public function isShopeeShortlinkEnabled(): bool
    {
        return (bool) $this->shopee_shortlink_enabled && $this->effectiveShopeeDataApiKey() !== '';
    }

    public function effectiveShopeeShortlinkAffId(): ?string
    {
        $val = trim((string) ($this->shopee_shortlink_aff_id ?? ''));

        return $val !== '' ? $val : null;
    }

    public function verificationMethodEnabled(string $method): bool
    {
        return match ($method) {
            'google' => $this->google_step_up_enabled ?? true,
            'telegram' => $this->telegram_step_up_enabled ?? true,
            default => false,
        };
    }

    public function operationalReauthRequired(): bool
    {
        return $this->admin_operational_reauth_required ?? false;
    }

    public function profileReauthRequired(): bool
    {
        return (bool) ($this->profile_reauth_required ?? false);
    }

    public function bankCooldownHours(): int
    {
        return max(0, min(168, (int) ($this->bank_cooldown_hours ?? 0)));
    }

    public function sessionLifetimeMinutes(): int
    {
        // DB setting wins over SESSION_LIFETIME env (owner-tunable in admin, no hardcode in env).
        $minutes = $this->session_lifetime_minutes === null ? (int) config('session.lifetime', 43200) : (int) $this->session_lifetime_minutes;

        return max(1, min(525600, $minutes));
    }

    public function sanitizedTransferPrefix(): string
    {
        $raw = strtoupper(preg_replace('/[^A-Z0-9]/i', '', (string) ($this->bank_transfer_prefix ?? '')) ?? '');

        return $raw !== '' ? substr($raw, 0, 16) : 'HOANTIEN';
    }

    private function safeDecrypted(string $attribute): string
    {
        try {
            return trim((string) ($this->getAttribute($attribute) ?? ''));
        } catch (Throwable) {
            return '';
        }
    }
}
