<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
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
    'extra_settings',
])]
class AppSetting extends Model
{
    public const CACHE_KEY = 'app_settings.current.v5';

    public const DEFAULT_SHOPEE_DATA_API_URL = 'https://data.addlivetag.com/product-data/product-data.php';

    public const DEFAULT_BRAND_PRIMARY_COLOR = '#e85a1c';

    public const DEFAULT_ADMIN_BRAND_LABEL = 'QUẢN TRỊ';

    public const DEFAULT_FAVICON_URL = '/favicon.svg';

    public const DEFAULT_TRANSFER_PREFIX = 'RT';

    public const DEFAULT_PROBE_ITEM_ID = '1589295236';

    public const DEFAULT_HOME_HERO_TITLE = 'Đổi link Hoàn Tiền Shopee';

    public const DEFAULT_HOME_HERO_SUBTITLE = 'Dán link sản phẩm, mua sắm và nhận hoàn tiền.';

    public const DEFAULT_FOOTER_DESCRIPTION = 'Mua sắm thông minh, tiết kiệm hơn với hoàn tiền, voucher và công cụ theo dõi giá Shopee.';

    public const DEFAULT_FOOTER_DISCLOSURE = 'Nền tảng độc lập, không phải website chính thức của Shopee. Website có sử dụng liên kết tiếp thị và có thể nhận hoa hồng từ giao dịch đủ điều kiện.';

    public const DEFAULT_RSS_TITLE = 'Hướng dẫn hoàn tiền Shopee';

    public const DEFAULT_RSS_DESCRIPTION = 'Bài hướng dẫn mua sắm, săn voucher và theo dõi hoàn tiền Shopee đã được duyệt.';

    /**
     * @var array<string, list<string>>
     */
    private const SECTION_FIELD_MAP = [
        'general' => [
            'brand_name',
            'brand_slogan',
            'support_url',
            'seo_site_name',
            'contact_operator_name',
            'contact_author_name',
            'contact_email',
            'contact_zalo_number',
            'admin_brand_label',
            'brand_primary_color',
            'brand_logo_url',
            'brand_favicon_url',
        ],
        'storefront' => [
            'announcement_enabled',
            'announcement_text',
            'announcement_url',
            'home_hero_title',
            'home_hero_subtitle',
            'footer_description',
            'footer_disclosure',
            'deals_per_page',
            'deals_filtered_limit',
            'deals_campaigns_per_page',
            'vouchers_per_page',
            'articles_per_page',
            'price_history_per_page',
            'recent_links_limit',
            'orders_per_page',
            'wallet_per_page',
        ],
        'cashback' => [
            'default_cashback_rate',
            'auto_unlock_completed',
            'default_sub2_campaign',
            'default_sub3_source',
        ],
        'withdrawals' => [
            'first_withdrawal_min_vnd',
            'subsequent_withdrawal_min_vnd',
            'withdrawal_fee_vnd',
            'bank_cooldown_hours',
            'bank_transfer_prefix',
            'withdrawal_otp_ttl_minutes',
            'withdrawal_otp_max_attempts',
            'withdrawal_otp_resend_cooldown_seconds',
            'withdrawal_otp_hourly_limit',
            'withdrawal_confirmation_ttl_minutes',
        ],
        'shopee' => [
            'shopee_open_api_app_id',
            'shopee_open_api_secret',
            'shopee_data_api_url',
            'shopee_data_api_key',
            'shopee_data_api_extra_keys',
            'shopee_data_api_base_rate',
            'shopee_data_api_cap_vnd',
            'shopee_shortlink_enabled',
            'shopee_shortlink_aff_id',
            'shopee_fallback_affiliate_id',
            'addlivetag_data_base_url',
            'addlivetag_api_base_url',
            'shopee_resolve_timeout_seconds',
            'shopee_max_redirect_hops',
            'shopee_open_api_cache_ttl_seconds',
            'shopee_offers_cache_ttl_seconds',
            'shopee_probe_item_id',
        ],
        'telegram' => [
            'telegram_bot_username',
            'telegram_bot_token',
            'telegram_webhook_secret',
            'telegram_webhook_url',
            'telegram_welcome_message',
            'telegram_link_token_ttl_minutes',
            'telegram_notify_admin_withdrawal',
            'telegram_notify_user_unlock',
            'telegram_notify_user_withdrawal',
        ],
        'google' => [
            'google_client_id',
            'google_client_secret',
            'google_redirect_uri',
        ],
        'vouchers' => [
            'accesstrade_api_token',
            'accesstrade_shopee_merchant',
            'addlivetag_vouchers_enabled',
            'voucher_fresh_minutes',
            'voucher_retention_hours',
        ],
        'seo' => [
            'seo_origin',
            'seo_google_verification',
            'seo_bing_verification',
            'seo_indexnow_key',
            'seo_product_sync_enabled',
            'seo_candidate_collection_enabled',
            'seo_weekly_report_enabled',
            'seo_product_sync_limit',
            'seo_product_sync_interval_hours',
            'seo_rss_title',
            'seo_rss_description',
            'seo_rss_limit',
            'seo_product_freshness_days',
        ],
        'analytics' => [
            'internal_analytics_enabled',
            'ga4_enabled',
            'ga4_measurement_id',
            'ga4_dns_over_https',
            'seo_google_reporting_enabled',
            'seo_gsc_property',
            'seo_ga4_property_id',
        ],
        'ai' => [
            'seo_openrouter_key',
            'seo_openrouter_model',
            'seo_openrouter_daily_limit',
            'seo_openrouter_max_tokens',
            'seo_openrouter_system_prompt',
        ],
        'security' => [
            'profile_reauth_required',
            'google_step_up_enabled',
            'telegram_step_up_enabled',
            'admin_operational_reauth_required',
            'session_lifetime_minutes',
            'auth_require_verified_account',
            'admin_step_up_proof_minutes',
            'admin_step_up_max_failures',
            'admin_step_up_throttle_minutes',
            'admin_notifications_polling_seconds',
            'admin_notify_new_member',
            'admin_notify_failed_job',
            'privacy_response_due_days',
        ],
    ];

    /**
     * @var list<string>
     */
    private const COLUMN_FIELDS = [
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
    ];

    /**
     * @var list<string>
     */
    private const SINGLETON_SECRET_FIELDS = [
        'telegram_bot_token',
        'telegram_webhook_secret',
        'google_client_secret',
        'shopee_open_api_secret',
        'shopee_data_api_key',
        'accesstrade_api_token',
        'seo_openrouter_key',
    ];

    /**
     * @var array<string, ?string>
     */
    private const SECRET_CONFIG_KEYS = [
        'telegram_bot_token' => 'services.telegram.bot_token',
        'telegram_webhook_secret' => 'services.telegram.webhook_secret',
        'google_client_secret' => 'services.google.client_secret',
        'shopee_open_api_secret' => 'shopee.open_api_secret',
        'shopee_data_api_key' => 'shopee.data_api_key',
        'accesstrade_api_token' => 'vouchers.accesstrade_token',
        'seo_openrouter_key' => null,
    ];

    /**
     * Tracks decrypt warning logs per attribute in the current process to avoid log spam.
     *
     * @var array<string, bool>
     */
    private static array $decryptWarned = [];

    private bool $skipAddLiveTagOverrideSync = false;

    protected $hidden = [
        'shopee_browser_worker_token',
        'seo_openrouter_key',
        'telegram_bot_token',
        'telegram_webhook_secret',
        'google_client_secret',
        'shopee_open_api_secret',
        'shopee_data_api_key',
        'shopee_data_api_extra_keys',
        'accesstrade_api_token',
    ];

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
            'extra_settings' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::saving(static function (self $model): void {
            if (! $model->skipAddLiveTagOverrideSync && $model->exists && $model->isDirty('addlivetag_vouchers_enabled')) {
                $extra = $model->extraSettings();
                $extra['addlivetag_vouchers_enabled'] = (bool) $model->addlivetag_vouchers_enabled;
                $model->extra_settings = $extra;
            }
        });

        static::saved(static fn () => static::clearCache());
        static::deleted(static fn () => static::clearCache());
    }

    /**
     * @return list<string>
     */
    public static function sectionKeys(): array
    {
        return array_keys(self::SECTION_FIELD_MAP);
    }

    /**
     * @return list<string>
     */
    public static function sectionFields(string $section): array
    {
        return self::SECTION_FIELD_MAP[$section] ?? [];
    }

    /**
     * All encrypted secret attributes (7 singletons + 1 encrypted array).
     *
     * @return list<string>
     */
    public static function secretAttributes(): array
    {
        return [
            ...self::SINGLETON_SECRET_FIELDS,
            'shopee_data_api_extra_keys',
        ];
    }

    /**
     * @return list<string>
     */
    public static function singletonSecretAttributes(): array
    {
        return self::SINGLETON_SECRET_FIELDS;
    }

    public static function secretConfigKey(string $attribute): ?string
    {
        return self::SECRET_CONFIG_KEYS[$attribute] ?? null;
    }

    /**
     * @return array{db: string, env: string}|null
     */
    public function secretSource(string $attribute): ?array
    {
        if (! array_key_exists($attribute, self::SECRET_CONFIG_KEYS)) {
            return null;
        }

        $configKey = self::SECRET_CONFIG_KEYS[$attribute];

        return [
            'db' => $this->safeDecrypted($attribute) ?? '',
            'env' => $configKey !== null ? trim((string) config($configKey, '')) : '',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function defaults(): array
    {
        return [
            'seo_openrouter_key' => null,
            'seo_openrouter_model' => null,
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
            'shopee_data_api_extra_keys' => null,
            'accesstrade_api_token' => null,
            'accesstrade_shopee_merchant' => null,
            'addlivetag_vouchers_enabled' => false,
            'shopee_data_api_base_rate' => null,
            'shopee_data_api_cap_vnd' => null,
            'shopee_shortlink_enabled' => false,
            'shopee_shortlink_aff_id' => null,
            'default_cashback_rate' => 70,
            'auto_unlock_completed' => false,
            'first_withdrawal_min_vnd' => 50000,
            'subsequent_withdrawal_min_vnd' => 10000,
            'withdrawal_fee_vnd' => 0,
            'bank_transfer_prefix' => self::DEFAULT_TRANSFER_PREFIX,
            'profile_reauth_required' => false,
            'google_step_up_enabled' => true,
            'telegram_step_up_enabled' => true,
            'bank_cooldown_hours' => 0,
            'withdrawal_otp_required' => true,
            'session_lifetime_minutes' => 43200,
            'admin_operational_reauth_required' => false,
            'last_reconciled_at' => null,
            'addlivetag_last_conversion_sync_at' => null,
            'extra_settings' => null,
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
            try {
                $model = static::query()->orderBy('id')->first()
                    ?? static::query()->firstOrCreate(['id' => 1], static::defaults());
            } catch (QueryException $e) {
                $message = strtolower($e->getMessage());
                if (str_contains($message, 'no such table') || str_contains($message, "doesn't exist") || str_contains($message, 'undefined table')) {
                    return new static(static::defaults());
                }

                throw $e;
            }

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
        Cache::forget('app_settings.current.v4');
        Cache::forget('app_settings.current.v3');
        Cache::forget('app_settings.current.v2');
        Cache::forget('app_settings.current.v1');
    }

    /**
     * Safely decrypts an encrypted attribute, returning null on missing/corrupt ciphertext.
     */
    public function safeDecrypted(string $attribute): ?string
    {
        try {
            $value = trim((string) ($this->getAttribute($attribute) ?? ''));

            return $value !== '' ? $value : null;
        } catch (Throwable) {
            if (! isset(self::$decryptWarned[$attribute])) {
                self::$decryptWarned[$attribute] = true;
                Log::warning('app_setting.decrypt_failed', ['attribute' => $attribute]);
            }

            return null;
        }
    }

    /**
     * Safely decrypts an encrypted array attribute.
     *
     * @return list<string>
     */
    public function safeDecryptedArray(string $attribute): array
    {
        try {
            $value = $this->getAttribute($attribute);

            if (! is_array($value)) {
                return [];
            }

            return array_values(array_filter(
                array_map(static fn (mixed $item): string => trim((string) $item), $value),
                static fn (string $item): bool => $item !== '',
            ));
        } catch (Throwable) {
            if (! isset(self::$decryptWarned[$attribute])) {
                self::$decryptWarned[$attribute] = true;
                Log::warning('app_setting.decrypt_failed', ['attribute' => $attribute]);
            }

            return [];
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function extraSettings(): array
    {
        $extra = $this->extra_settings;

        return is_array($extra) ? $extra : [];
    }

    public function extra(string $key, mixed $default = null): mixed
    {
        $extra = $this->extraSettings();

        if (array_key_exists($key, $extra) && $extra[$key] !== null) {
            return $extra[$key];
        }

        return $default;
    }

    /**
     * Builds initial Filament form state for a given settings section.
     * Singleton secrets stay blank to protect ciphertext and enable blank-keep semantics.
     *
     * @return array<string, mixed>
     */
    public function formStateForSection(string $section): array
    {
        $fields = self::sectionFields($section);
        $state = [];

        foreach ($fields as $field) {
            if (in_array($field, self::SINGLETON_SECRET_FIELDS, true)) {
                $state[$field] = null;

                continue;
            }

            if ($field === 'shopee_data_api_extra_keys') {
                // Write-only secret contract: never decrypt extra API keys into Livewire form state.
                $state[$field] = [];

                continue;
            }

            $state[$field] = match ($field) {
                'seo_site_name' => $this->effectiveSeoSiteName(),
                'contact_operator_name' => $this->effectiveContactOperatorName(),
                'contact_author_name' => $this->effectiveContactAuthorName(),
                'contact_email' => $this->effectiveContactEmail(),
                'contact_zalo_number' => $this->effectiveContactZaloNumber(),
                'admin_brand_label' => $this->effectiveAdminBrandLabel(),
                'brand_primary_color' => $this->effectiveBrandPrimaryColor(),
                'brand_logo_url' => $this->effectiveBrandLogoUrl(),
                'brand_favicon_url' => $this->effectiveBrandFaviconUrl(),
                'announcement_enabled' => $this->isAnnouncementEnabled(),
                'announcement_text' => $this->effectiveAnnouncementText(),
                'announcement_url' => $this->effectiveAnnouncementUrl(),
                'home_hero_title' => $this->effectiveHomeHeroTitle(),
                'home_hero_subtitle' => $this->effectiveHomeHeroSubtitle(),
                'footer_description' => $this->effectiveFooterDescription(),
                'footer_disclosure' => $this->effectiveFooterDisclosure(),
                'deals_per_page' => $this->effectiveDealsPerPage(),
                'deals_filtered_limit' => $this->effectiveDealsFilteredLimit(),
                'deals_campaigns_per_page' => $this->effectiveDealsCampaignsPerPage(),
                'vouchers_per_page' => $this->effectiveVouchersPerPage(),
                'articles_per_page' => $this->effectiveArticlesPerPage(),
                'price_history_per_page' => $this->effectivePriceHistoryPerPage(),
                'recent_links_limit' => $this->effectiveRecentLinksLimit(),
                'orders_per_page' => $this->effectiveOrdersPerPage(),
                'wallet_per_page' => $this->effectiveWalletPerPage(),
                'default_sub2_campaign' => $this->effectiveDefaultSub2Campaign(),
                'default_sub3_source' => $this->effectiveDefaultSub3Source(),
                'bank_cooldown_hours' => $this->bankCooldownHours(),
                'bank_transfer_prefix' => $this->sanitizedTransferPrefix(),
                'withdrawal_otp_ttl_minutes' => $this->effectiveWithdrawalOtpTtlMinutes(),
                'withdrawal_otp_max_attempts' => $this->effectiveWithdrawalOtpMaxAttempts(),
                'withdrawal_otp_resend_cooldown_seconds' => $this->effectiveWithdrawalOtpResendCooldownSeconds(),
                'withdrawal_otp_hourly_limit' => $this->effectiveWithdrawalOtpHourlyLimit(),
                'withdrawal_confirmation_ttl_minutes' => $this->effectiveWithdrawalConfirmationTtlMinutes(),
                'shopee_fallback_affiliate_id' => $this->effectiveShopeeFallbackAffiliateId(),
                'addlivetag_data_base_url' => $this->effectiveAddLiveTagDataBaseUrl(),
                'addlivetag_api_base_url' => $this->effectiveAddLiveTagApiBaseUrl(),
                'shopee_resolve_timeout_seconds' => $this->effectiveShopeeResolveTimeoutSeconds(),
                'shopee_max_redirect_hops' => $this->effectiveShopeeMaxRedirectHops(),
                'shopee_open_api_cache_ttl_seconds' => $this->effectiveShopeeOpenApiCacheTtlSeconds(),
                'shopee_offers_cache_ttl_seconds' => $this->effectiveShopeeOffersCacheTtlSeconds(),
                'shopee_probe_item_id' => $this->effectiveShopeeProbeItemId(),
                'telegram_link_token_ttl_minutes' => $this->effectiveTelegramLinkTokenTtlMinutes(),
                'telegram_notify_admin_withdrawal' => $this->shouldTelegramNotifyAdminWithdrawal(),
                'telegram_notify_user_unlock' => $this->shouldTelegramNotifyUserUnlock(),
                'telegram_notify_user_withdrawal' => $this->shouldTelegramNotifyUserWithdrawal(),
                'addlivetag_vouchers_enabled' => $this->effectiveAddLiveTagVouchersEnabled(),
                'voucher_fresh_minutes' => $this->effectiveVoucherFreshMinutes(),
                'voucher_retention_hours' => $this->effectiveVoucherRetentionHours(),
                'seo_origin' => $this->effectiveSeoOrigin(),
                'seo_google_verification' => $this->effectiveSeoGoogleVerification(),
                'seo_bing_verification' => $this->effectiveSeoBingVerification(),
                'seo_indexnow_key' => $this->effectiveSeoIndexNowKey(),
                'seo_product_sync_enabled' => $this->isSeoProductSyncEnabled(),
                'seo_candidate_collection_enabled' => $this->isSeoCandidateCollectionEnabled(),
                'seo_weekly_report_enabled' => $this->isSeoWeeklyReportEnabled(),
                'seo_product_sync_limit' => $this->effectiveSeoProductSyncLimit(),
                'seo_product_sync_interval_hours' => $this->effectiveSeoProductSyncIntervalHours(),
                'seo_rss_title' => $this->effectiveSeoRssTitle(),
                'seo_rss_description' => $this->effectiveSeoRssDescription(),
                'seo_rss_limit' => $this->effectiveSeoRssLimit(),
                'seo_product_freshness_days' => $this->effectiveSeoProductFreshnessDays(),
                'internal_analytics_enabled' => $this->isInternalAnalyticsEnabled(),
                'ga4_enabled' => $this->isGa4Enabled(),
                'ga4_measurement_id' => $this->effectiveGa4MeasurementId(),
                'ga4_dns_over_https' => $this->isGa4DnsOverHttpsEnabled(),
                'seo_google_reporting_enabled' => $this->isSeoGoogleReportingEnabled(),
                'seo_gsc_property' => $this->effectiveSeoGscProperty(),
                'seo_ga4_property_id' => $this->effectiveSeoGa4PropertyId(),
                'seo_openrouter_daily_limit' => $this->effectiveOpenRouterDailyLimit(),
                'seo_openrouter_max_tokens' => $this->effectiveOpenRouterMaxTokens(),
                'seo_openrouter_system_prompt' => $this->effectiveOpenRouterSystemPrompt(),
                'profile_reauth_required' => $this->profileReauthRequired(),
                'google_step_up_enabled' => $this->verificationMethodEnabled('google'),
                'telegram_step_up_enabled' => $this->verificationMethodEnabled('telegram'),
                'admin_operational_reauth_required' => $this->operationalReauthRequired(),
                'session_lifetime_minutes' => $this->sessionLifetimeMinutes(),
                'auth_require_verified_account' => $this->isVerifiedAccountRequired(),
                'admin_step_up_proof_minutes' => $this->effectiveAdminStepUpProofMinutes(),
                'admin_step_up_max_failures' => $this->effectiveAdminStepUpMaxFailures(),
                'admin_step_up_throttle_minutes' => $this->effectiveAdminStepUpThrottleMinutes(),
                'admin_notifications_polling_seconds' => $this->effectiveAdminNotificationsPollingSeconds(),
                'admin_notify_new_member' => $this->shouldAdminNotifyNewMember(),
                'admin_notify_failed_job' => $this->shouldAdminNotifyFailedJob(),
                'privacy_response_due_days' => $this->effectivePrivacyResponseDueDays(),
                default => $this->getAttribute($field),
            };
        }

        return $state;
    }

    /**
     * Applies a validated settings section payload, splitting DB columns vs extra_settings,
     * preserving blank-keep semantics on singleton secrets, and returning changed secret field names.
     *
     * @param  array<string, mixed>  $payload
     * @return array{saved_secrets: list<string>}
     */
    public function applySectionPayload(string $section, array $payload): array
    {
        $allowedFields = self::sectionFields($section);
        if ($allowedFields === []) {
            throw ValidationException::withMessages(['section' => 'Mục cài đặt không hợp lệ.']);
        }

        $scoped = array_intersect_key($payload, array_flip($allowedFields));

        if ($section === 'security') {
            $googleEnabled = array_key_exists('google_step_up_enabled', $scoped)
                ? (bool) $scoped['google_step_up_enabled']
                : $this->verificationMethodEnabled('google');
            $telegramEnabled = array_key_exists('telegram_step_up_enabled', $scoped)
                ? (bool) $scoped['telegram_step_up_enabled']
                : $this->verificationMethodEnabled('telegram');

            if (! $googleEnabled && ! $telegramEnabled) {
                throw ValidationException::withMessages([
                    'data.google_step_up_enabled' => 'Hãy bật ít nhất một phương thức xác minh Google hoặc Telegram.',
                ]);
            }
        }

        $columnUpdates = [];
        $extraUpdates = $this->extraSettings();
        $changedSecretFields = [];

        foreach ($allowedFields as $field) {
            if (! array_key_exists($field, $scoped)) {
                continue;
            }

            $raw = $scoped[$field];

            if (in_array($field, self::SINGLETON_SECRET_FIELDS, true)) {
                $trimmed = filled($raw) ? trim((string) $raw) : '';
                if ($trimmed === '') {
                    continue;
                }

                $currentSecret = $this->safeDecrypted($field) ?? '';
                if ($trimmed !== $currentSecret) {
                    $changedSecretFields[] = $field;
                }

                $columnUpdates[$field] = $trimmed;

                continue;
            }

            if ($field === 'shopee_data_api_extra_keys') {
                $normalizedExtraKeys = $this->normalizeExtraApiKeys($raw);
                if ($normalizedExtraKeys === []) {
                    // Blank/empty submission preserves existing encrypted keys; use explicit Clear action to wipe.
                    continue;
                }

                $currentExtraKeys = $this->safeDecryptedArray('shopee_data_api_extra_keys');
                if ($normalizedExtraKeys !== $currentExtraKeys) {
                    $changedSecretFields[] = 'shopee_data_api_extra_keys';
                }

                $columnUpdates[$field] = $normalizedExtraKeys;

                continue;
            }

            $normalized = $this->normalizeFieldValue($field, $raw);

            if (in_array($field, self::COLUMN_FIELDS, true)) {
                $columnUpdates[$field] = $normalized;

                if ($field === 'addlivetag_vouchers_enabled') {
                    $extraUpdates['addlivetag_vouchers_enabled'] = (bool) $normalized;
                }
            } else {
                $extraUpdates[$field] = $normalized;
            }
        }

        if ($columnUpdates !== []) {
            $this->fill($columnUpdates);
        }

        $this->extra_settings = $extraUpdates !== [] ? $extraUpdates : null;
        $this->save();

        return ['saved_secrets' => $changedSecretFields];
    }

    /**
     * Resets ONLY non-secret fields of a section to defaults; never wipes saved API secrets.
     */
    public function resetSectionToDefaults(string $section): void
    {
        $allowedFields = self::sectionFields($section);
        if ($allowedFields === []) {
            return;
        }

        $defaults = static::defaults();
        $secretSet = array_flip(self::secretAttributes());
        $columnUpdates = [];
        $extra = $this->extraSettings();

        foreach ($allowedFields as $field) {
            if (isset($secretSet[$field])) {
                continue;
            }

            if (in_array($field, self::COLUMN_FIELDS, true)) {
                if (array_key_exists($field, $defaults)) {
                    $columnUpdates[$field] = $defaults[$field];
                }

                if ($field === 'addlivetag_vouchers_enabled') {
                    unset($extra['addlivetag_vouchers_enabled']);
                }
            } else {
                unset($extra[$field]);
            }
        }

        if ($columnUpdates !== []) {
            $this->fill($columnUpdates);
        }

        $this->extra_settings = $extra !== [] ? $extra : null;

        if ($section === 'vouchers') {
            $this->skipAddLiveTagOverrideSync = true;
        }

        try {
            $this->save();
        } finally {
            $this->skipAddLiveTagOverrideSync = false;
        }
    }

    // -------------------------------------------------------------------------
    // Section 1: General & Branding
    // -------------------------------------------------------------------------

    public function effectiveSeoSiteName(): string
    {
        $custom = trim((string) ($this->extra('seo_site_name') ?? ''));
        if ($custom !== '') {
            return $custom;
        }

        return trim((string) config('seo.site_name', 'Hoàn Tiền Shopee Online'));
    }

    public function effectiveContactOperatorName(): string
    {
        $custom = trim((string) ($this->extra('contact_operator_name') ?? ''));

        return $custom !== '' ? $custom : trim((string) config('seo.identity.operator', 'Nguyễn Quang Trường'));
    }

    public function effectiveContactAuthorName(): string
    {
        $custom = trim((string) ($this->extra('contact_author_name') ?? ''));

        return $custom !== '' ? $custom : trim((string) config('seo.identity.author', 'Nguyễn Quang Trường'));
    }

    public function effectiveContactEmail(): string
    {
        $custom = trim((string) ($this->extra('contact_email') ?? ''));

        return $custom !== '' ? $custom : trim((string) config('seo.identity.email', 'nguyentruongk530042003@gmail.com'));
    }

    public function effectiveContactZaloNumber(): string
    {
        $custom = trim((string) ($this->extra('contact_zalo_number') ?? ''));

        return $custom !== '' ? $custom : trim((string) config('seo.identity.zalo_number', '0947890450'));
    }

    public function effectiveAdminBrandLabel(): string
    {
        $custom = trim((string) ($this->extra('admin_brand_label') ?? ''));

        return $custom !== '' ? $custom : self::DEFAULT_ADMIN_BRAND_LABEL;
    }

    public function effectiveBrandPrimaryColor(): string
    {
        $raw = trim((string) ($this->extra('brand_primary_color') ?? ''));

        return preg_match('/^#[0-9a-fA-F]{6}$/', $raw) === 1
            ? strtolower($raw)
            : self::DEFAULT_BRAND_PRIMARY_COLOR;
    }

    public function effectiveBrandLogoUrl(): ?string
    {
        return self::sanitizeAssetUrl($this->extra('brand_logo_url'));
    }

    public function effectiveBrandFaviconUrl(): string
    {
        return self::sanitizeAssetUrl($this->extra('brand_favicon_url')) ?? self::DEFAULT_FAVICON_URL;
    }

    // -------------------------------------------------------------------------
    // Section 2: Storefront & Pagination
    // -------------------------------------------------------------------------

    public function isAnnouncementEnabled(): bool
    {
        return (bool) $this->extra('announcement_enabled', false);
    }

    public function effectiveAnnouncementText(): ?string
    {
        $text = trim((string) ($this->extra('announcement_text') ?? ''));

        return $text !== '' ? $text : null;
    }

    public function effectiveAnnouncementUrl(): ?string
    {
        return self::sanitizeNavUrl($this->extra('announcement_url'));
    }

    public function effectiveHomeHeroTitle(): string
    {
        $text = trim((string) ($this->extra('home_hero_title') ?? ''));

        return $text !== '' ? $text : self::DEFAULT_HOME_HERO_TITLE;
    }

    public function effectiveHomeHeroSubtitle(): string
    {
        $text = trim((string) ($this->extra('home_hero_subtitle') ?? ''));

        return $text !== '' ? $text : self::DEFAULT_HOME_HERO_SUBTITLE;
    }

    public function effectiveFooterDescription(): string
    {
        $text = trim((string) ($this->extra('footer_description') ?? ''));

        return $text !== '' ? $text : self::DEFAULT_FOOTER_DESCRIPTION;
    }

    public function effectiveFooterDisclosure(): string
    {
        $text = trim((string) ($this->extra('footer_disclosure') ?? ''));

        return $text !== '' ? $text : self::DEFAULT_FOOTER_DISCLOSURE;
    }

    public function effectiveDealsPerPage(): int
    {
        return $this->extraInt('deals_per_page', 25, 4, 60);
    }

    public function effectiveDealsFilteredLimit(): int
    {
        return $this->extraInt('deals_filtered_limit', 50, 12, 120);
    }

    public function effectiveDealsCampaignsPerPage(): int
    {
        return $this->extraInt('deals_campaigns_per_page', 18, 4, 48);
    }

    public function effectiveVouchersPerPage(): int
    {
        return $this->extraInt('vouchers_per_page', 24, 6, 60);
    }

    public function effectiveArticlesPerPage(): int
    {
        return $this->extraInt('articles_per_page', 20, 6, 48);
    }

    public function effectivePriceHistoryPerPage(): int
    {
        return $this->extraInt('price_history_per_page', 50, 6, 100);
    }

    public function effectiveRecentLinksLimit(): int
    {
        return $this->extraInt('recent_links_limit', 5, 3, 50);
    }

    public function effectiveOrdersPerPage(): int
    {
        return $this->extraInt('orders_per_page', 10, 5, 100);
    }

    public function effectiveWalletPerPage(): int
    {
        return $this->extraInt('wallet_per_page', 10, 5, 100);
    }

    // -------------------------------------------------------------------------
    // Section 3: Cashback & Tracking
    // -------------------------------------------------------------------------

    public function effectiveDefaultSub2Campaign(): string
    {
        $clean = preg_replace('/[^A-Za-z0-9_]/', '', trim((string) ($this->extra('default_sub2_campaign') ?? ''))) ?? '';

        return $clean !== '' ? substr($clean, 0, 32) : 'cb';
    }

    public function effectiveDefaultSub3Source(): string
    {
        $clean = preg_replace('/[^A-Za-z0-9_]/', '', trim((string) ($this->extra('default_sub3_source') ?? ''))) ?? '';

        return $clean !== '' ? substr($clean, 0, 32) : 'web';
    }

    // -------------------------------------------------------------------------
    // Section 4: Withdrawals & OTP
    // -------------------------------------------------------------------------

    public function bankCooldownHours(): int
    {
        return max(0, min(168, (int) ($this->bank_cooldown_hours ?? 0)));
    }

    public function sanitizedTransferPrefix(): string
    {
        $raw = strtoupper(preg_replace('/[^A-Z0-9]/i', '', (string) ($this->bank_transfer_prefix ?? '')) ?? '');

        return $raw !== '' ? substr($raw, 0, 10) : self::DEFAULT_TRANSFER_PREFIX;
    }

    public function effectiveWithdrawalOtpTtlMinutes(): int
    {
        return $this->extraInt('withdrawal_otp_ttl_minutes', 5, 1, 30);
    }

    public function effectiveWithdrawalOtpMaxAttempts(): int
    {
        return $this->extraInt('withdrawal_otp_max_attempts', 5, 1, 10);
    }

    public function effectiveWithdrawalOtpResendCooldownSeconds(): int
    {
        return $this->extraInt('withdrawal_otp_resend_cooldown_seconds', 60, 15, 300);
    }

    public function effectiveWithdrawalOtpHourlyLimit(): int
    {
        return $this->extraInt('withdrawal_otp_hourly_limit', 3, 1, 20);
    }

    public function effectiveWithdrawalConfirmationTtlMinutes(): int
    {
        return $this->extraInt('withdrawal_confirmation_ttl_minutes', 5, 2, 60);
    }

    // -------------------------------------------------------------------------
    // Section 5: Shopee & AddLiveTag API
    // -------------------------------------------------------------------------

    public function effectiveShopeeOpenApiAppId(): string
    {
        $dbVal = trim((string) ($this->shopee_open_api_app_id ?? ''));

        return $dbVal !== '' ? $dbVal : trim((string) config('shopee.open_api_app_id', ''));
    }

    public function effectiveShopeeOpenApiSecret(): string
    {
        $dbVal = $this->safeDecrypted('shopee_open_api_secret') ?? '';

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
        $dbVal = $this->safeDecrypted('shopee_data_api_key') ?? '';

        return $dbVal !== '' ? $dbVal : trim((string) config('shopee.data_api_key', ''));
    }

    /**
     * @return list<string>
     */
    public function effectiveShopeeDataApiKeys(): array
    {
        $extraKeys = $this->safeDecryptedArray('shopee_data_api_extra_keys');

        $keys = array_map(trim(...), [$this->effectiveShopeeDataApiKey(), ...$extraKeys]);

        return array_values(array_unique(array_filter($keys, static fn (string $key): bool => $key !== '')));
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
        return $this->safeDecrypted('shopee_browser_worker_token') ?? '';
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

    public function effectiveShopeeFallbackAffiliateId(): ?string
    {
        $dbVal = trim((string) ($this->extra('shopee_fallback_affiliate_id') ?? ''));
        if ($dbVal !== '') {
            return $dbVal;
        }

        $envVal = trim((string) config('shopee.affiliate_id', ''));

        return $envVal !== '' ? $envVal : null;
    }

    public function effectiveAddLiveTagDataBaseUrl(): string
    {
        $custom = trim((string) ($this->extra('addlivetag_data_base_url') ?? ''));
        if ($custom !== '' && str_starts_with(strtolower($custom), 'https://')) {
            return rtrim($custom, '/');
        }

        return rtrim((string) config('shopee.addlivetag_data_base_url', 'https://data.addlivetag.com'), '/');
    }

    public function effectiveAddLiveTagApiBaseUrl(): string
    {
        $custom = trim((string) ($this->extra('addlivetag_api_base_url') ?? ''));
        if ($custom !== '' && str_starts_with(strtolower($custom), 'https://')) {
            return rtrim($custom, '/');
        }

        return rtrim((string) config('shopee.addlivetag_api_base_url', 'https://addlivetag.com/api/v1'), '/');
    }

    public function effectiveShopeeResolveTimeoutSeconds(): int
    {
        return $this->extraInt('shopee_resolve_timeout_seconds', (int) config('shopee.resolve_timeout_seconds', 8), 2, 30);
    }

    public function effectiveShopeeMaxRedirectHops(): int
    {
        return $this->extraInt('shopee_max_redirect_hops', (int) config('shopee.max_redirect_hops', 8), 1, 15);
    }

    public function effectiveShopeeOpenApiCacheTtlSeconds(): int
    {
        return $this->extraInt('shopee_open_api_cache_ttl_seconds', 1800, 60, 86400);
    }

    public function effectiveShopeeOffersCacheTtlSeconds(): int
    {
        return $this->extraInt('shopee_offers_cache_ttl_seconds', 900, 60, 86400);
    }

    public function effectiveShopeeProbeItemId(): string
    {
        $digits = preg_replace('/\D+/', '', (string) ($this->extra('shopee_probe_item_id') ?? '')) ?? '';

        return $digits !== '' ? substr($digits, 0, 32) : self::DEFAULT_PROBE_ITEM_ID;
    }

    // -------------------------------------------------------------------------
    // Section 6: Telegram
    // -------------------------------------------------------------------------

    public function effectiveTelegramBotUsername(): ?string
    {
        $raw = trim((string) ($this->telegram_bot_username ?: config('services.telegram.bot_username', '')));
        $clean = ltrim($raw, '@');

        return $clean !== '' ? $clean : null;
    }

    public function effectiveTelegramBotToken(): string
    {
        $dbToken = $this->safeDecrypted('telegram_bot_token') ?? '';

        return $dbToken !== '' ? $dbToken : trim((string) config('services.telegram.bot_token', ''));
    }

    public function effectiveTelegramWebhookSecret(): string
    {
        $dbSecret = $this->safeDecrypted('telegram_webhook_secret') ?? '';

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

    public function isTelegramConfigured(): bool
    {
        return $this->effectiveTelegramBotToken() !== '';
    }

    public function isTelegramWidgetEnabled(): bool
    {
        return $this->isTelegramConfigured() && $this->effectiveTelegramBotUsername() !== null;
    }

    public function effectiveTelegramLinkTokenTtlMinutes(): int
    {
        return $this->extraInt('telegram_link_token_ttl_minutes', 10, 5, 120);
    }

    public function shouldTelegramNotifyAdminWithdrawal(): bool
    {
        return (bool) $this->extra('telegram_notify_admin_withdrawal', true);
    }

    public function shouldTelegramNotifyUserUnlock(): bool
    {
        return (bool) $this->extra('telegram_notify_user_unlock', true);
    }

    public function shouldTelegramNotifyUserWithdrawal(): bool
    {
        return (bool) $this->extra('telegram_notify_user_withdrawal', true);
    }

    // -------------------------------------------------------------------------
    // Section 7: Google OAuth
    // -------------------------------------------------------------------------

    public function effectiveGoogleClientId(): string
    {
        $dbVal = trim((string) ($this->google_client_id ?? ''));

        return $dbVal !== '' ? $dbVal : trim((string) config('services.google.client_id', ''));
    }

    public function effectiveGoogleClientSecret(): string
    {
        $dbVal = $this->safeDecrypted('google_client_secret') ?? '';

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

    public function isGoogleConfigured(): bool
    {
        return $this->effectiveGoogleClientId() !== '' && $this->effectiveGoogleClientSecret() !== '';
    }

    // -------------------------------------------------------------------------
    // Section 8: Vouchers
    // -------------------------------------------------------------------------

    public function effectiveAccessTradeToken(): string
    {
        $dbVal = $this->safeDecrypted('accesstrade_api_token') ?? '';

        return $dbVal !== '' ? $dbVal : trim((string) config('vouchers.accesstrade_token', ''));
    }

    public function effectiveAccessTradeMerchant(): string
    {
        $dbVal = trim((string) ($this->accesstrade_shopee_merchant ?? ''));

        return $dbVal !== '' ? $dbVal : trim((string) config('vouchers.accesstrade_merchant', ''));
    }

    public function effectiveAddLiveTagVouchersEnabled(): bool
    {
        $extra = $this->extraSettings();
        if (array_key_exists('addlivetag_vouchers_enabled', $extra) && $extra['addlivetag_vouchers_enabled'] !== null) {
            return (bool) $extra['addlivetag_vouchers_enabled'];
        }

        return (bool) ($this->addlivetag_vouchers_enabled || config('vouchers.addlivetag_enabled', false));
    }

    public function effectiveVoucherFreshMinutes(): int
    {
        return $this->extraInt('voucher_fresh_minutes', (int) config('vouchers.fresh_minutes', 30), 5, 1440);
    }

    public function effectiveVoucherRetentionHours(): int
    {
        return $this->extraInt('voucher_retention_hours', (int) config('vouchers.retention_hours', 24), 1, 168);
    }

    // -------------------------------------------------------------------------
    // Section 9: SEO & Sitemap
    // -------------------------------------------------------------------------

    public function effectiveSeoOrigin(): string
    {
        $custom = rtrim(trim((string) ($this->extra('seo_origin') ?? '')), '/');
        if ($custom !== '' && preg_match('#^https?://[A-Za-z0-9.-]+(?::\d+)?$#', $custom) === 1) {
            return $custom;
        }

        return rtrim((string) config('seo.origin', 'https://hoantienshopee.online'), '/');
    }

    public function effectiveSeoGoogleVerification(): ?string
    {
        $val = trim((string) ($this->extra('seo_google_verification') ?? config('seo.google_verification', '')));

        return $val !== '' ? $val : null;
    }

    public function effectiveSeoBingVerification(): ?string
    {
        $val = trim((string) ($this->extra('seo_bing_verification') ?? config('seo.bing_verification', '')));

        return $val !== '' ? $val : null;
    }

    public function effectiveSeoIndexNowKey(): ?string
    {
        $val = trim((string) ($this->extra('seo_indexnow_key') ?? config('seo.indexnow_key', '')));

        return $val !== '' ? $val : null;
    }

    public function isSeoProductSyncEnabled(): bool
    {
        return (bool) $this->extra('seo_product_sync_enabled', (bool) config('seo.product_sync_enabled', false));
    }

    public function isSeoCandidateCollectionEnabled(): bool
    {
        return (bool) $this->extra('seo_candidate_collection_enabled', (bool) config('seo.candidate_collection_enabled', true));
    }

    public function isSeoWeeklyReportEnabled(): bool
    {
        return (bool) $this->extra('seo_weekly_report_enabled', (bool) config('seo.weekly_report_enabled', true));
    }

    public function effectiveSeoProductSyncLimit(): int
    {
        return $this->extraInt('seo_product_sync_limit', (int) config('seo.product_sync_limit', 5), 1, 100);
    }

    public function effectiveSeoProductSyncIntervalHours(): int
    {
        return $this->extraInt('seo_product_sync_interval_hours', (int) config('seo.product_sync_interval_hours', 6), 1, 48);
    }

    public function effectiveSeoRssTitle(): string
    {
        $custom = trim((string) ($this->extra('seo_rss_title') ?? ''));

        return $custom !== '' ? $custom : self::DEFAULT_RSS_TITLE;
    }

    public function effectiveSeoRssDescription(): string
    {
        $custom = trim((string) ($this->extra('seo_rss_description') ?? ''));

        return $custom !== '' ? $custom : self::DEFAULT_RSS_DESCRIPTION;
    }

    public function effectiveSeoRssLimit(): int
    {
        return $this->extraInt('seo_rss_limit', 30, 5, 100);
    }

    public function effectiveSeoProductFreshnessDays(): int
    {
        return $this->extraInt('seo_product_freshness_days', 7, 1, 90);
    }

    // -------------------------------------------------------------------------
    // Section 10: Analytics & Measurement
    // -------------------------------------------------------------------------

    public function isInternalAnalyticsEnabled(): bool
    {
        return (bool) $this->extra('internal_analytics_enabled', (bool) config('internal-analytics.enabled', true));
    }

    public function isGa4Enabled(): bool
    {
        return (bool) $this->extra('ga4_enabled', (bool) config('seo.ga4_enabled', false));
    }

    public function effectiveGa4MeasurementId(): ?string
    {
        $raw = trim((string) ($this->extra('ga4_measurement_id') ?? config('seo.ga4_measurement_id', '')));

        if ($raw === '' || preg_match('/^G-[A-Z0-9]+$/i', $raw) !== 1) {
            return null;
        }

        return strtoupper($raw);
    }

    public function isGa4DnsOverHttpsEnabled(): bool
    {
        return (bool) $this->extra('ga4_dns_over_https', (bool) config('seo.ga4_dns_over_https', false));
    }

    public function isSeoGoogleReportingEnabled(): bool
    {
        return (bool) $this->extra('seo_google_reporting_enabled', (bool) config('seo.google_reporting_enabled', false));
    }

    public function effectiveSeoGscProperty(): string
    {
        $custom = trim((string) ($this->extra('seo_gsc_property') ?? ''));

        return $custom !== '' ? $custom : trim((string) config('seo.gsc_property', 'sc-domain:hoantienshopee.online'));
    }

    public function effectiveSeoGa4PropertyId(): ?string
    {
        $val = trim((string) ($this->extra('seo_ga4_property_id') ?? config('seo.ga4_property_id', '')));

        return $val !== '' ? $val : null;
    }

    // -------------------------------------------------------------------------
    // Section 11: AI Content (OpenRouter)
    // -------------------------------------------------------------------------

    public function effectiveOpenRouterKey(): string
    {
        return $this->safeDecrypted('seo_openrouter_key') ?? '';
    }

    public function effectiveOpenRouterModel(): string
    {
        return trim((string) ($this->seo_openrouter_model ?? ''));
    }

    public function isOpenRouterConfigured(): bool
    {
        return $this->effectiveOpenRouterKey() !== '' && $this->effectiveOpenRouterModel() !== '';
    }

    public function effectiveOpenRouterDailyLimit(): int
    {
        return $this->extraInt('seo_openrouter_daily_limit', 5, 1, 50);
    }

    public function effectiveOpenRouterMaxTokens(): int
    {
        return $this->extraInt('seo_openrouter_max_tokens', 3000, 800, 8000);
    }

    public function effectiveOpenRouterSystemPrompt(): string
    {
        $custom = trim((string) ($this->extra('seo_openrouter_system_prompt') ?? ''));
        $siteName = $this->effectiveSeoSiteName();

        if ($custom !== '') {
            return str_replace('{brand}', $siteName, $custom);
        }

        return "Soạn bản nháp hướng dẫn mua sắm tiếng Việt cho {$siteName}, nền tảng độc lập với Shopee. Chỉ dùng thông tin được cung cấp và kiến thức phổ thông; không bịa giá, voucher, thống kê, quy định, nguồn hoặc cam kết hoàn tiền. Không giả vờ đã nghiên cứu web. Ví dụ giả định phải ghi rõ minh họa. Chỉ dùng Markdown, không HTML, không link ngoài. Link nội bộ nếu phù hợp: /check-gia-shopee, /check-hoan-tien-shopee, /lich-su-gia-shopee, /ma-giam-gia-shopee, /chinh-sach-hoan-tien. Trả duy nhất JSON với title, summary, body, seo_title, seo_description; body là Markdown tiếng Việt có H2 và các bước hữu ích, tối thiểu 600 ký tự. Không tự nhận đã xác minh bài.";
    }

    // -------------------------------------------------------------------------
    // Section 12: Security, Verification & Admin Notifications
    // -------------------------------------------------------------------------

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

    public function sessionLifetimeMinutes(): int
    {
        // DB setting wins over SESSION_LIFETIME env (owner-tunable in admin, no hardcode in env).
        $minutes = $this->session_lifetime_minutes === null ? (int) config('session.lifetime', 43200) : (int) $this->session_lifetime_minutes;

        return max(1, min(525600, $minutes));
    }

    public function isVerifiedAccountRequired(): bool
    {
        return (bool) $this->extra('auth_require_verified_account', (bool) config('auth.require_verified_account', false));
    }

    public function effectiveAdminStepUpProofMinutes(): int
    {
        return $this->extraInt('admin_step_up_proof_minutes', 10, 1, 60);
    }

    public function effectiveAdminStepUpMaxFailures(): int
    {
        return $this->extraInt('admin_step_up_max_failures', 5, 3, 20);
    }

    public function effectiveAdminStepUpThrottleMinutes(): int
    {
        return $this->extraInt('admin_step_up_throttle_minutes', 15, 1, 120);
    }

    public function effectiveAdminNotificationsPollingSeconds(): int
    {
        return $this->extraInt('admin_notifications_polling_seconds', 60, 10, 600);
    }

    public function shouldAdminNotifyNewMember(): bool
    {
        return (bool) $this->extra('admin_notify_new_member', true);
    }

    public function shouldAdminNotifyFailedJob(): bool
    {
        return (bool) $this->extra('admin_notify_failed_job', true);
    }

    public function effectivePrivacyResponseDueDays(): int
    {
        return $this->extraInt('privacy_response_due_days', 2, 1, 30);
    }

    // -------------------------------------------------------------------------
    // Internal Normalization Helpers
    // -------------------------------------------------------------------------

    private function extraInt(string $key, int $default, int $min, int $max): int
    {
        $raw = $this->extra($key);
        $value = is_numeric($raw) ? (int) $raw : $default;

        return max($min, min($max, $value));
    }

    /**
     * @return list<string>
     */
    private function normalizeExtraApiKeys(mixed $raw): array
    {
        $extraKeys = [];

        foreach ((array) ($raw ?? []) as $entry) {
            $key = is_array($entry) ? (string) ($entry['key'] ?? '') : (string) $entry;
            $key = trim($key);
            if ($key !== '') {
                $extraKeys[] = $key;
            }
        }

        return array_values(array_unique($extraKeys));
    }

    private function normalizeFieldValue(string $field, mixed $raw): mixed
    {
        return match ($field) {
            'brand_name' => trim((string) ($raw ?? '')),
            'telegram_bot_username' => ($clean = ltrim(trim((string) ($raw ?? '')), '@')) !== '' ? $clean : null,
            'bank_transfer_prefix' => ($clean = strtoupper(preg_replace('/[^A-Z0-9]/i', '', (string) ($raw ?? '')) ?? '')) !== ''
                ? substr($clean, 0, 10)
                : self::DEFAULT_TRANSFER_PREFIX,
            'brand_primary_color' => preg_match('/^#[0-9a-fA-F]{6}$/', trim((string) ($raw ?? ''))) === 1
                ? strtolower(trim((string) $raw))
                : self::DEFAULT_BRAND_PRIMARY_COLOR,
            'brand_logo_url' => self::sanitizeAssetUrl($raw),
            'brand_favicon_url' => self::sanitizeAssetUrl($raw),
            'announcement_url' => self::sanitizeNavUrl($raw),
            'seo_origin' => ($origin = rtrim(trim((string) ($raw ?? '')), '/')) !== '' ? $origin : null,
            'ga4_measurement_id' => ($ga = strtoupper(trim((string) ($raw ?? '')))) !== '' && preg_match('/^G-[A-Z0-9]+$/', $ga) === 1 ? $ga : null,
            'default_sub2_campaign', 'default_sub3_source' => ($sub = preg_replace('/[^A-Za-z0-9_]/', '', trim((string) ($raw ?? ''))) ?? '') !== '' ? substr($sub, 0, 32) : null,
            'shopee_probe_item_id' => ($digits = preg_replace('/\D+/', '', (string) ($raw ?? '')) ?? '') !== '' ? substr($digits, 0, 32) : null,
            'shopee_data_api_base_rate' => filled($raw) ? round((float) $raw, 2) : null,
            'shopee_data_api_cap_vnd' => filled($raw) ? max(0, (int) $raw) : null,
            'default_cashback_rate' => max(0, min(100, (int) ($raw ?? 0))),
            'first_withdrawal_min_vnd', 'subsequent_withdrawal_min_vnd', 'withdrawal_fee_vnd' => max(0, (int) ($raw ?? 0)),
            'bank_cooldown_hours' => max(0, min(168, (int) ($raw ?? 0))),
            'session_lifetime_minutes' => max(1, min(525600, (int) ($raw ?? 43200))),
            'deals_per_page' => max(4, min(60, (int) ($raw ?? 25))),
            'deals_filtered_limit' => max(12, min(120, (int) ($raw ?? 50))),
            'deals_campaigns_per_page' => max(4, min(48, (int) ($raw ?? 18))),
            'vouchers_per_page' => max(6, min(60, (int) ($raw ?? 24))),
            'articles_per_page' => max(6, min(48, (int) ($raw ?? 20))),
            'price_history_per_page' => max(6, min(100, (int) ($raw ?? 50))),
            'recent_links_limit' => max(3, min(50, (int) ($raw ?? 5))),
            'orders_per_page', 'wallet_per_page' => max(5, min(100, (int) ($raw ?? 10))),
            'withdrawal_otp_ttl_minutes' => max(1, min(30, (int) ($raw ?? 5))),
            'withdrawal_otp_max_attempts' => max(1, min(10, (int) ($raw ?? 5))),
            'withdrawal_otp_resend_cooldown_seconds' => max(15, min(300, (int) ($raw ?? 60))),
            'withdrawal_otp_hourly_limit' => max(1, min(20, (int) ($raw ?? 3))),
            'withdrawal_confirmation_ttl_minutes' => max(2, min(60, (int) ($raw ?? 5))),
            'shopee_resolve_timeout_seconds' => max(2, min(30, (int) ($raw ?? 8))),
            'shopee_max_redirect_hops' => max(1, min(15, (int) ($raw ?? 8))),
            'shopee_open_api_cache_ttl_seconds' => max(60, min(86400, (int) ($raw ?? 1800))),
            'shopee_offers_cache_ttl_seconds' => max(60, min(86400, (int) ($raw ?? 900))),
            'telegram_link_token_ttl_minutes' => max(5, min(120, (int) ($raw ?? 10))),
            'voucher_fresh_minutes' => max(5, min(1440, (int) ($raw ?? 30))),
            'voucher_retention_hours' => max(1, min(168, (int) ($raw ?? 24))),
            'seo_product_sync_limit' => max(1, min(100, (int) ($raw ?? 5))),
            'seo_product_sync_interval_hours' => max(1, min(48, (int) ($raw ?? 6))),
            'seo_rss_limit' => max(5, min(100, (int) ($raw ?? 30))),
            'seo_product_freshness_days' => max(1, min(90, (int) ($raw ?? 7))),
            'seo_openrouter_daily_limit' => max(1, min(50, (int) ($raw ?? 5))),
            'seo_openrouter_max_tokens' => max(800, min(8000, (int) ($raw ?? 3000))),
            'admin_step_up_proof_minutes' => max(1, min(60, (int) ($raw ?? 10))),
            'admin_step_up_max_failures' => max(3, min(20, (int) ($raw ?? 5))),
            'admin_step_up_throttle_minutes' => max(1, min(120, (int) ($raw ?? 15))),
            'admin_notifications_polling_seconds' => max(10, min(600, (int) ($raw ?? 60))),
            'privacy_response_due_days' => max(1, min(30, (int) ($raw ?? 2))),
            'auto_unlock_completed',
            'shopee_shortlink_enabled',
            'addlivetag_vouchers_enabled',
            'profile_reauth_required',
            'google_step_up_enabled',
            'telegram_step_up_enabled',
            'admin_operational_reauth_required',
            'announcement_enabled',
            'telegram_notify_admin_withdrawal',
            'telegram_notify_user_unlock',
            'telegram_notify_user_withdrawal',
            'seo_product_sync_enabled',
            'seo_candidate_collection_enabled',
            'seo_weekly_report_enabled',
            'internal_analytics_enabled',
            'ga4_enabled',
            'ga4_dns_over_https',
            'seo_google_reporting_enabled',
            'auth_require_verified_account',
            'admin_notify_new_member',
            'admin_notify_failed_job' => (bool) ($raw ?? false),
            default => filled($raw) ? trim((string) $raw) : null,
        };
    }

    private static function sanitizeAssetUrl(mixed $raw): ?string
    {
        $url = trim((string) ($raw ?? ''));
        if ($url === '' || preg_match('/[\x00-\x20"<>\']/', $url) === 1) {
            return null;
        }

        if (str_starts_with($url, '/') && ! str_starts_with($url, '//')) {
            return $url;
        }

        if (str_starts_with(strtolower($url), 'https://') && filter_var($url, FILTER_VALIDATE_URL) !== false) {
            return $url;
        }

        return null;
    }

    private static function sanitizeNavUrl(mixed $raw): ?string
    {
        $url = trim((string) ($raw ?? ''));
        if ($url === '' || preg_match('/[\x00-\x20"<>\']/', $url) === 1) {
            return null;
        }

        if (str_starts_with($url, '/') && ! str_starts_with($url, '//')) {
            return $url;
        }

        $lower = strtolower($url);
        if ((str_starts_with($lower, 'https://') || str_starts_with($lower, 'http://')) && filter_var($url, FILTER_VALIDATE_URL) !== false) {
            return $url;
        }

        return null;
    }
}
