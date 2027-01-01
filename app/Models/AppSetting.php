<?php

namespace App\Models;

use App\Services\PromoFlashService;
use App\Services\ShopeeBrowserConversionClient;
use App\Services\VipService;
use App\Support\VietnamBanks;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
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

    public const DEFAULT_HOME_HERO_TITLE = 'Tạo link Hoàn Tiền';

    public const DEFAULT_HOME_HERO_SUBTITLE = 'Dán link sản phẩm, mua sắm và nhận hoàn tiền.';

    public const DEFAULT_FOOTER_DESCRIPTION = 'Mua sắm thông minh, tiết kiệm hơn với hoàn tiền, voucher và công cụ theo dõi giá sản phẩm.';

    public const DEFAULT_FOOTER_DISCLOSURE = 'Nền tảng độc lập, không phải website chính thức của sàn thương mại điện tử đối tác. Website có sử dụng liên kết tiếp thị và có thể nhận hoa hồng từ giao dịch đủ điều kiện.';

    public const DEFAULT_RSS_TITLE = 'Hướng dẫn hoàn tiền mua sắm';

    public const DEFAULT_RSS_DESCRIPTION = 'Bài hướng dẫn mua sắm, săn voucher và theo dõi hoàn tiền mua sắm đã được duyệt.';

    public const DEFAULT_VIP_TRANSFER_PREFIX = 'VIP';

    public const VIP_BANK_ACCOUNT_ENCRYPTED_KEY = 'vip_receiving_bank_account_encrypted';

    public const SHOPEE_PORTAL_COOKIE_ENCRYPTED_KEY = 'shopee_portal_cookie_encrypted';

    public const SHOPEE_PORTAL_COOKIE_META_KEY = 'shopee_portal_cookie_meta';

    public const SHOPEE_PORTAL_API_TOKEN_ENCRYPTED_KEY = 'shopee_portal_api_token_encrypted';

    public const HISTORICAL_RECONCILE_STATE_KEY = '_historical_reconcile_state';

    /**
     * @var list<string>
     */
    public const MONETIZATION_SECTION_KEYS = [
        'margin_guardrails',
        'referral',
        'vip_membership',
        'promotions_missions',
    ];

    /**
     * @var list<string>
     */
    public const REFERRAL_TIER_ORDER = ['bronze', 'silver', 'gold', 'diamond'];

    /**
     * @var array<string, array{min_referees: int, min_comm_vnd: int, order_rate: int, vip_rate: int}>
     */
    public const DEFAULT_REFERRAL_TIER_CONFIG = [
        'bronze' => ['min_referees' => 0, 'min_comm_vnd' => 0, 'order_rate' => 5, 'vip_rate' => 10],
        'silver' => ['min_referees' => 5, 'min_comm_vnd' => 500000, 'order_rate' => 7, 'vip_rate' => 15],
        'gold' => ['min_referees' => 20, 'min_comm_vnd' => 2500000, 'order_rate' => 10, 'vip_rate' => 20],
        'diamond' => ['min_referees' => 50, 'min_comm_vnd' => 10000000, 'order_rate' => 12, 'vip_rate' => 25],
    ];

    /**
     * @var list<int>
     */
    public const DEFAULT_CHECKIN_STREAK_REWARDS = [100, 150, 200, 250, 300, 400, 1000];

    public const DEFAULT_ORDER_SYNC_INTERVAL_MINUTES = 360;

    /**
     * @var array<int, string>
     */
    public const ORDER_SYNC_INTERVAL_OPTIONS = [
        5 => '5 phút (Gần thời gian thực)',
        15 => '15 phút',
        30 => '30 phút',
        60 => '1 giờ',
        120 => '2 giờ',
        180 => '3 giờ',
        360 => '6 giờ (Mặc định)',
        720 => '12 giờ',
        1440 => '24 giờ (1 lần/ngày)',
    ];

    /**
     * @var array<string, string>
     */
    public const ORDER_SYNC_PROVIDER_OPTIONS = [
        'auto' => 'Tự động (Ưu tiên LG Worker → AddLiveTag → Shopee Open API)',
        'lg_worker' => 'LG Shopee Worker (Cookie trực tiếp trên LG)',
        'addlivetag' => 'AddLiveTag Conversion API',
        'shopee_open_api' => 'Shopee Affiliate Open API (GraphQL)',
    ];

    public const SHORTLINK_FALLBACK_CHAIN_EXTRA_KEY = 'shopee_shortlink_fallback_chain';

    public const SHORTLINK_PROVIDER_PORTAL_COOKIE = 'portal_cookie';

    public const SHORTLINK_PROVIDER_BROWSER_WORKER = 'browser_worker';

    public const SHORTLINK_PROVIDER_INTERNAL_GO = 'internal_go';

    public const SHORTLINK_PROVIDER_ADDLIVETAG = 'addlivetag';

    public const SHORTLINK_PROVIDER_DIRECT_AN_REDIR = 'direct_an_redir';

    /**
     * Default ordered list of Shopee VN shortlink resolution strategies.
     *
     * @var list<array{key: string, enabled: bool}>
     */
    public const DEFAULT_SHORTLINK_FALLBACK_CHAIN = [
        ['key' => self::SHORTLINK_PROVIDER_PORTAL_COOKIE, 'enabled' => true],
        ['key' => self::SHORTLINK_PROVIDER_BROWSER_WORKER, 'enabled' => true],
        ['key' => self::SHORTLINK_PROVIDER_INTERNAL_GO, 'enabled' => true],
        ['key' => self::SHORTLINK_PROVIDER_ADDLIVETAG, 'enabled' => true],
        ['key' => self::SHORTLINK_PROVIDER_DIRECT_AN_REDIR, 'enabled' => true],
    ];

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
            'shopee_order_sync_enabled',
            'shopee_order_sync_interval_minutes',
            'shopee_order_sync_provider',
            'shopee_order_sync_lookback_days',
            'shopee_order_sync_reconcile_days',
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
        'margin_guardrails' => [
            'min_platform_margin_percent',
            'max_buyer_boost_percent',
            'max_order_bonus_vnd',
            'promo_daily_budget_vnd',
            'promo_monthly_budget_vnd',
            'margin_alert_buffer_percent',
        ],
        'referral' => [
            'referral_enabled',
            'referral_attribution_mode',
            'referral_cookie_ttl_days',
            'referral_post_signup_bind_hours',
            'referral_reward_duration_days',
            'referral_hold_days',
            'referral_activation_bonus_enabled',
            'referral_qualifying_comm_min_vnd',
            'referral_referrer_fixed_bonus_vnd',
            'referral_referee_welcome_bonus_vnd',
            'referral_max_commission_per_order_vnd',
            'referral_tier_config',
            'referral_auto_flag_ip_daily_limit',
            'referral_block_same_bank_account',
        ],
        'vip_membership' => [
            'vip_enabled',
            'vip_wallet_conversion_enabled',
            'vip_wallet_discount_percent',
            'vip_vietqr_enabled',
            'vip_receiving_bank_code',
            'vip_receiving_bank_account',
            'vip_receiving_bank_name',
            'vip_transfer_prefix',
        ],
        'promotions_missions' => [
            'promo_codes_enabled',
            'flash_deals_enabled',
            'missions_enabled',
            'missions_daily_budget_vnd',
            'checkin_streak_rewards',
            'checkin_day3_boost_percent',
            'checkin_day7_boost_percent',
            'share_cards_enabled',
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
        'seo_openrouter_key',
        'telegram_bot_token',
        'telegram_webhook_secret',
        'google_client_secret',
        'shopee_open_api_secret',
        'shopee_data_api_key',
        'shopee_data_api_extra_keys',
        'accesstrade_api_token',
        'shopee_browser_worker_token',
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
            'shopee_browser_worker_token' => 'encrypted',
            'addlivetag_vouchers_enabled' => 'boolean',
            'shopee_data_api_base_rate' => 'float',
            'shopee_data_api_cap_vnd' => 'integer',
            'shopee_shortlink_enabled' => 'boolean',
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
     * Core 12 settings center sections (preserved for backward-compatible callers).
     *
     * @return list<string>
     */
    public static function sectionKeys(): array
    {
        return array_values(array_diff(array_keys(self::SECTION_FIELD_MAP), self::MONETIZATION_SECTION_KEYS));
    }

    /**
     * Monetization & growth dynamic control center sections.
     *
     * @return list<string>
     */
    public static function monetizationSectionKeys(): array
    {
        return self::MONETIZATION_SECTION_KEYS;
    }

    /**
     * All settings sections (12 core + 4 monetization/growth).
     *
     * @return list<string>
     */
    public static function allSectionKeys(): array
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

    /** Detect persisted ciphertext without assuming it can be decrypted. */
    public function hasPersistedSecret(string $attribute): bool
    {
        return in_array($attribute, self::secretAttributes(), true)
            && filled($this->getRawOriginal($attribute));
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
            'brand_name' => (string) config('seo.site_name', 'Mua Sắm Hoàn Tiền'),
            'brand_slogan' => 'Hoàn tiền minh bạch khi mua sắm online — rút tiền nhanh về ngân hàng',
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
            'auto_unlock_completed' => true,
            'first_withdrawal_min_vnd' => 50000,
            'subsequent_withdrawal_min_vnd' => 10000,
            'withdrawal_fee_vnd' => 0,
            'bank_transfer_prefix' => self::DEFAULT_TRANSFER_PREFIX,
            'profile_reauth_required' => true,
            'google_step_up_enabled' => true,
            'telegram_step_up_enabled' => true,
            'bank_cooldown_hours' => 24,
            'withdrawal_otp_required' => true,
            'session_lifetime_minutes' => 43200,
            'admin_operational_reauth_required' => true,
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

    /** Read current configuration without initializing or refreshing a stored row. */
    public static function currentForValidation(): self
    {
        return static::query()->orderBy('id')->first() ?? new static(static::defaults());
    }

    public static function clearCache(): void
    {
        Cache::forget(self::CACHE_KEY);
        Cache::forget('app_settings.current.v4');
        Cache::forget('app_settings.current.v3');
        Cache::forget('app_settings.current.v2');
        Cache::forget('app_settings.current.v1');
        Cache::forget('growth.tiers.v1');
        Cache::forget(VipService::CACHE_PLANS_KEY);
        Cache::forget('growth.vip_plans.v1');
        Cache::forget(PromoFlashService::CACHE_FLASH_KEY);
        Cache::forget('growth.flash_active.v1');
        Cache::forget('growth.missions_active.v1');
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
                // Secrets never enter Livewire/form state; a blank list keeps stored keys.
                $state[$field] = [];

                continue;
            }

            if ($field === 'vip_receiving_bank_account') {
                $state[$field] = null;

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
                'shopee_order_sync_enabled' => $this->isShopeeOrderSyncEnabled(),
                'shopee_order_sync_interval_minutes' => $this->effectiveShopeeOrderSyncIntervalMinutes(),
                'shopee_order_sync_provider' => $this->effectiveShopeeOrderSyncProvider(),
                'shopee_order_sync_lookback_days' => $this->effectiveShopeeOrderSyncLookbackDays(),
                'shopee_order_sync_reconcile_days' => $this->effectiveShopeeOrderSyncReconcileDays(),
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
                'min_platform_margin_percent' => $this->effectiveMinPlatformMarginPercent(),
                'max_buyer_boost_percent' => $this->effectiveMaxBuyerBoostPercent(),
                'max_order_bonus_vnd' => $this->effectiveMaxOrderBonusVnd(),
                'promo_daily_budget_vnd' => $this->effectivePromoDailyBudgetVnd(),
                'promo_monthly_budget_vnd' => $this->effectivePromoMonthlyBudgetVnd(),
                'margin_alert_buffer_percent' => $this->effectiveMarginAlertBufferPercent(),
                'referral_enabled' => $this->isReferralEnabled(),
                'referral_attribution_mode' => $this->effectiveReferralAttributionMode(),
                'referral_cookie_ttl_days' => $this->effectiveReferralCookieTtlDays(),
                'referral_post_signup_bind_hours' => $this->effectiveReferralPostSignupBindHours(),
                'referral_reward_duration_days' => $this->effectiveReferralRewardDurationDays(),
                'referral_hold_days' => $this->effectiveReferralHoldDays(),
                'referral_activation_bonus_enabled' => $this->isReferralActivationBonusEnabled(),
                'referral_qualifying_comm_min_vnd' => $this->effectiveReferralQualifyingCommMinVnd(),
                'referral_referrer_fixed_bonus_vnd' => $this->effectiveReferralReferrerFixedBonusVnd(),
                'referral_referee_welcome_bonus_vnd' => $this->effectiveReferralRefereeWelcomeBonusVnd(),
                'referral_max_commission_per_order_vnd' => $this->effectiveReferralMaxCommissionPerOrderVnd(),
                'referral_tier_config' => $this->effectiveReferralTierConfig(),
                'referral_auto_flag_ip_daily_limit' => $this->effectiveReferralAutoFlagIpDailyLimit(),
                'referral_block_same_bank_account' => $this->shouldReferralBlockSameBankAccount(),
                'vip_enabled' => $this->isVipEnabled(),
                'vip_wallet_conversion_enabled' => $this->isVipWalletConversionEnabled(),
                'vip_wallet_discount_percent' => $this->effectiveVipWalletDiscountPercent(),
                'vip_vietqr_enabled' => $this->isVipVietQrEnabled(),
                'vip_receiving_bank_code' => $this->effectiveVipReceivingBankCode(),
                'vip_receiving_bank_name' => $this->effectiveVipReceivingBankName(),
                'vip_transfer_prefix' => $this->effectiveVipTransferPrefix(),
                'promo_codes_enabled' => $this->isPromoCodesEnabled(),
                'flash_deals_enabled' => $this->isFlashDealsEnabled(),
                'missions_enabled' => $this->isMissionsEnabled(),
                'missions_daily_budget_vnd' => $this->effectiveMissionsDailyBudgetVnd(),
                'checkin_streak_rewards' => $this->effectiveCheckinStreakRewards(),
                'checkin_day3_boost_percent' => $this->effectiveCheckinDay3BoostPercent(),
                'checkin_day7_boost_percent' => $this->effectiveCheckinDay7BoostPercent(),
                'share_cards_enabled' => $this->isShareCardsEnabled(),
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
        return DB::transaction(function () use ($section, $payload): array {
            $this->lockFreshRow();

            return $this->applySectionPayloadLocked($section, $payload);
        });
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{saved_secrets: list<string>}
     */
    private function applySectionPayloadLocked(string $section, array $payload): array
    {
        $scoped = $this->validatedSectionPayload($section, $payload);
        $allowedFields = self::sectionFields($section);

        $columnUpdates = [];
        $extraUpdates = $this->extraSettings();
        $changedSecretFields = [];

        foreach ($allowedFields as $field) {
            if (! array_key_exists($field, $scoped)) {
                continue;
            }

            $raw = $scoped[$field];

            if ($field === 'vip_receiving_bank_account') {
                unset($extraUpdates['vip_receiving_bank_account']);
                $normalizedAccount = filled($raw) ? VietnamBanks::normalizeAccountNumber((string) $raw) : '';
                if ($normalizedAccount === '') {
                    continue;
                }

                if ($normalizedAccount !== $this->decryptedVipReceivingBankAccount()) {
                    $changedSecretFields[] = 'vip_receiving_bank_account';
                }

                $extraUpdates[self::VIP_BANK_ACCOUNT_ENCRYPTED_KEY] = Crypt::encryptString($normalizedAccount);

                continue;
            }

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
                    // Blank-keep on the replace field; use clearSecretAction to remove stored keys.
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
     * Preflight only: reuse the same domain validation as the locked write.
     *
     * @param  array<string, mixed>  $payload
     */
    public function assertSectionPayloadValid(string $section, array $payload): void
    {
        $this->validatedSectionPayload($section, $payload);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function validatedSectionPayload(string $section, array $payload): array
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

        if (in_array($section, self::MONETIZATION_SECTION_KEYS, true)) {
            $this->validateMonetizationSectionPayload($section, $scoped);
        }

        if ($section === 'cashback' || $section === 'margin_guardrails') {
            $nextCashbackRate = ($section === 'cashback' && array_key_exists('default_cashback_rate', $scoped))
                ? max(0, min(100, (int) ($scoped['default_cashback_rate'] ?? 0)))
                : (int) $this->default_cashback_rate;

            $nextMinMargin = ($section === 'margin_guardrails' && array_key_exists('min_platform_margin_percent', $scoped))
                ? (int) $scoped['min_platform_margin_percent']
                : $this->effectiveMinPlatformMarginPercent();

            $maxAllowedCashback = 100 - $nextMinMargin;
            if ($nextCashbackRate > $maxAllowedCashback) {
                $errorKey = $section === 'cashback'
                    ? 'data.default_cashback_rate'
                    : 'data.min_platform_margin_percent';

                throw ValidationException::withMessages([
                    $errorKey => "Tỷ lệ hoàn tiền mặc định ({$nextCashbackRate}%) vượt quá trần chi trả cho phép ({$maxAllowedCashback}%) khi biên lợi nhuận tối thiểu là {$nextMinMargin}%.",
                ]);
            }
        }

        if ($section === 'vip_membership' && array_key_exists('vip_receiving_bank_account', $scoped)) {
            $raw = $scoped['vip_receiving_bank_account'];
            $normalized = filled($raw) ? VietnamBanks::normalizeAccountNumber((string) $raw) : '';
            if ($normalized !== '' && (strlen($normalized) < 4 || strlen($normalized) > 32)) {
                throw ValidationException::withMessages([
                    'data.vip_receiving_bank_account' => 'Số tài khoản ngân hàng nhận VIP phải từ 4 đến 32 ký tự chữ hoặc số.',
                ]);
            }
        }

        return $scoped;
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

        DB::transaction(function () use ($section, $allowedFields): void {
            $this->lockFreshRow();

            $defaults = static::defaults();
            $secretSet = array_flip(self::secretAttributes());
            $columnUpdates = [];
            $extra = $this->extraSettings();

            foreach ($allowedFields as $field) {
                if (isset($secretSet[$field]) || $field === 'vip_receiving_bank_account') {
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

            $this->validateResetToDefaults($section, $columnUpdates, $extra);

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
        });
    }

    /**
     * Validates the post-reset section state with the same cross-field rules used on save.
     *
     * @param  array<string, mixed>  $columnUpdates
     * @param  array<string, mixed>  $extra
     */
    private function validateResetToDefaults(string $section, array $columnUpdates, array $extra): void
    {
        $probe = clone $this;
        if ($columnUpdates !== []) {
            $probe->fill($columnUpdates);
        }
        $probe->extra_settings = $extra !== [] ? $extra : null;

        if (in_array($section, self::MONETIZATION_SECTION_KEYS, true)) {
            $state = array_diff_key(
                $probe->formStateForSection($section),
                array_flip([...self::secretAttributes(), 'vip_receiving_bank_account']),
            );
            $probe->validateMonetizationSectionPayload($section, $state);
        }

        if ($section === 'cashback' || $section === 'margin_guardrails') {
            $nextCashbackRate = max(0, min(100, (int) ($probe->default_cashback_rate ?? 0)));
            $nextMinMargin = $probe->effectiveMinPlatformMarginPercent();
            $maxAllowedCashback = 100 - $nextMinMargin;

            if ($nextCashbackRate > $maxAllowedCashback) {
                $errorKey = $section === 'cashback'
                    ? 'data.default_cashback_rate'
                    : 'data.min_platform_margin_percent';

                throw ValidationException::withMessages([
                    $errorKey => "Tỷ lệ hoàn tiền mặc định ({$nextCashbackRate}%) vượt quá trần chi trả cho phép ({$maxAllowedCashback}%) khi biên lợi nhuận tối thiểu là {$nextMinMargin}%.",
                ]);
            }
        }
    }

    private function lockFreshRow(): void
    {
        $locked = static::query()->orderBy('id')->lockForUpdate()->first();

        if ($locked === null) {
            static::query()->firstOrCreate(['id' => 1], static::defaults());
            $locked = static::query()->orderBy('id')->lockForUpdate()->firstOrFail();
        }

        $this->setRawAttributes($locked->getAttributes(), true);
        $this->exists = true;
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

        return trim((string) config('seo.site_name', 'Mua Sắm Hoàn Tiền'));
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

        return $clean !== '' ? substr($clean, 0, 32) : '';
    }

    // -------------------------------------------------------------------------
    // Section 4: Withdrawals & OTP
    // -------------------------------------------------------------------------

    public function bankCooldownHours(): int
    {
        return max(0, min(168, (int) ($this->bank_cooldown_hours ?? 24)));
    }

    public function configuredExtraApiKeyCount(): int
    {
        return count($this->safeDecryptedArray('shopee_data_api_extra_keys'));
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

    /**
     * @return list<string>
     */
    public static function shortlinkFallbackProviderKeys(): array
    {
        return array_column(self::DEFAULT_SHORTLINK_FALLBACK_CHAIN, 'key');
    }

    /**
     * Normalizes a persisted or submitted shortlink fallback chain so every supported
     * provider appears exactly once in valid priority order.
     *
     * @return list<array{key: string, enabled: bool}>
     */
    public static function normalizeShortlinkFallbackChain(mixed $raw): array
    {
        $defaultsByKey = [];
        foreach (self::DEFAULT_SHORTLINK_FALLBACK_CHAIN as $defaultStep) {
            $defaultsByKey[$defaultStep['key']] = $defaultStep['enabled'];
        }

        $normalized = [];
        $seen = [];

        if (is_array($raw)) {
            foreach ($raw as $entry) {
                if (is_string($entry)) {
                    $key = trim($entry);
                    $enabled = $defaultsByKey[$key] ?? true;
                } elseif (is_array($entry) && is_string($entry['key'] ?? null)) {
                    $key = trim($entry['key']);
                    $enabled = array_key_exists('enabled', $entry)
                        ? (bool) $entry['enabled']
                        : ($defaultsByKey[$key] ?? true);
                } else {
                    continue;
                }

                if (! array_key_exists($key, $defaultsByKey) || isset($seen[$key])) {
                    continue;
                }

                $seen[$key] = true;
                $normalized[] = [
                    'key' => $key,
                    'enabled' => $enabled,
                ];
            }
        }

        foreach (self::DEFAULT_SHORTLINK_FALLBACK_CHAIN as $defaultStep) {
            if (! isset($seen[$defaultStep['key']])) {
                $normalized[] = $defaultStep;
            }
        }

        return $normalized;
    }

    /**
     * @return list<array{key: string, enabled: bool}>
     */
    public function effectiveShortlinkFallbackChain(): array
    {
        return self::normalizeShortlinkFallbackChain($this->extra(self::SHORTLINK_FALLBACK_CHAIN_EXTRA_KEY));
    }

    /**
     * Persists the ordered shortlink fallback priority chain under extra_settings.
     *
     * @param  array<int, mixed>  $chain
     */
    public function saveShortlinkFallbackChain(array $chain): self
    {
        $normalized = self::normalizeShortlinkFallbackChain($chain);

        return DB::transaction(function () use ($normalized): self {
            $this->lockFreshRow();
            $extra = $this->extraSettings();
            $extra[self::SHORTLINK_FALLBACK_CHAIN_EXTRA_KEY] = $normalized;
            $this->forceFill(['extra_settings' => $extra])->save();

            return $this->fresh() ?? $this;
        });
    }

    public function decryptedShopeePortalCookie(): string
    {
        $ciphertext = $this->extra(self::SHOPEE_PORTAL_COOKIE_ENCRYPTED_KEY);
        if (! is_string($ciphertext) || trim($ciphertext) === '') {
            return '';
        }

        try {
            return trim(Crypt::decryptString($ciphertext));
        } catch (Throwable) {
            if (! isset(self::$decryptWarned[self::SHOPEE_PORTAL_COOKIE_ENCRYPTED_KEY])) {
                self::$decryptWarned[self::SHOPEE_PORTAL_COOKIE_ENCRYPTED_KEY] = true;
                Log::warning('app_setting.decrypt_failed', ['attribute' => self::SHOPEE_PORTAL_COOKIE_ENCRYPTED_KEY]);
            }

            return '';
        }
    }

    public function hasShopeePortalCookie(): bool
    {
        return $this->decryptedShopeePortalCookie() !== '';
    }

    /**
     * @return array{
     *     status: string,
     *     affiliate_id: ?string,
     *     user_name: ?string,
     *     cookie_names: list<string>,
     *     endpoint_used: ?string,
     *     last_error_code: ?string,
     *     last_error_message: ?string,
     *     last_checked_at: ?string,
     *     last_refreshed_at: ?string,
     *     last_success_at: ?string,
     *     updated_at: ?string
     * }
     */
    public function shopeePortalCookieMeta(): array
    {
        $raw = $this->extra(self::SHOPEE_PORTAL_COOKIE_META_KEY);
        $meta = is_array($raw) ? $raw : [];

        $cookieNames = [];
        if (is_array($meta['cookie_names'] ?? null)) {
            foreach ($meta['cookie_names'] as $name) {
                if (is_string($name) && trim($name) !== '') {
                    $cookieNames[] = trim($name);
                }
            }
        }

        return [
            'status' => is_string($meta['status'] ?? null) && trim($meta['status']) !== ''
                ? trim($meta['status'])
                : ($this->hasShopeePortalCookie() ? 'unverified' : 'unconfigured'),
            'affiliate_id' => is_string($meta['affiliate_id'] ?? null) && trim($meta['affiliate_id']) !== ''
                ? trim($meta['affiliate_id'])
                : null,
            'user_name' => is_string($meta['user_name'] ?? null) && trim($meta['user_name']) !== ''
                ? trim($meta['user_name'])
                : null,
            'cookie_names' => array_values(array_unique($cookieNames)),
            'endpoint_used' => is_string($meta['endpoint_used'] ?? null) && trim($meta['endpoint_used']) !== ''
                ? trim($meta['endpoint_used'])
                : null,
            'last_error_code' => is_string($meta['last_error_code'] ?? null) && trim($meta['last_error_code']) !== ''
                ? trim($meta['last_error_code'])
                : null,
            'last_error_message' => is_string($meta['last_error_message'] ?? null) && trim($meta['last_error_message']) !== ''
                ? trim($meta['last_error_message'])
                : null,
            'last_checked_at' => is_string($meta['last_checked_at'] ?? null) ? $meta['last_checked_at'] : null,
            'last_refreshed_at' => is_string($meta['last_refreshed_at'] ?? null) ? $meta['last_refreshed_at'] : null,
            'last_success_at' => is_string($meta['last_success_at'] ?? null) ? $meta['last_success_at'] : null,
            'updated_at' => is_string($meta['updated_at'] ?? null) ? $meta['updated_at'] : null,
        ];
    }

    /**
     * @param  array<string, mixed>  $meta
     */
    public function saveShopeePortalCookie(string $cookieHeader, array $meta = []): self
    {
        return DB::transaction(function () use ($cookieHeader, $meta): self {
            $this->lockFreshRow();
            $extra = $this->extraSettings();
            $currentMeta = is_array($extra[self::SHOPEE_PORTAL_COOKIE_META_KEY] ?? null)
                ? $extra[self::SHOPEE_PORTAL_COOKIE_META_KEY]
                : [];
            $extra[self::SHOPEE_PORTAL_COOKIE_ENCRYPTED_KEY] = Crypt::encryptString(trim($cookieHeader));
            $extra[self::SHOPEE_PORTAL_COOKIE_META_KEY] = array_merge($currentMeta, $meta, [
                'updated_at' => now()->toIso8601String(),
            ]);
            $this->forceFill(['extra_settings' => $extra])->save();

            return $this->fresh() ?? $this;
        });
    }

    /**
     * @param  array<string, mixed>  $meta
     */
    public function updateShopeePortalCookieMeta(array $meta): self
    {
        return DB::transaction(function () use ($meta): self {
            $this->lockFreshRow();
            $extra = $this->extraSettings();
            $currentMeta = is_array($extra[self::SHOPEE_PORTAL_COOKIE_META_KEY] ?? null)
                ? $extra[self::SHOPEE_PORTAL_COOKIE_META_KEY]
                : [];
            $extra[self::SHOPEE_PORTAL_COOKIE_META_KEY] = array_merge($currentMeta, $meta);
            $this->forceFill(['extra_settings' => $extra])->save();

            return $this->fresh() ?? $this;
        });
    }

    public function clearShopeePortalCookie(): self
    {
        return DB::transaction(function (): self {
            $this->lockFreshRow();
            $extra = $this->extraSettings();
            unset(
                $extra[self::SHOPEE_PORTAL_COOKIE_ENCRYPTED_KEY],
                $extra[self::SHOPEE_PORTAL_COOKIE_META_KEY],
            );
            $this->forceFill(['extra_settings' => $extra !== [] ? $extra : null])->save();

            return $this->fresh() ?? $this;
        });
    }

    public function decryptedShopeePortalApiToken(): string
    {
        $ciphertext = $this->extra(self::SHOPEE_PORTAL_API_TOKEN_ENCRYPTED_KEY);
        if (! is_string($ciphertext) || trim($ciphertext) === '') {
            return '';
        }

        try {
            return trim(Crypt::decryptString($ciphertext));
        } catch (Throwable) {
            if (! isset(self::$decryptWarned[self::SHOPEE_PORTAL_API_TOKEN_ENCRYPTED_KEY])) {
                self::$decryptWarned[self::SHOPEE_PORTAL_API_TOKEN_ENCRYPTED_KEY] = true;
                Log::warning('app_setting.decrypt_failed', ['attribute' => self::SHOPEE_PORTAL_API_TOKEN_ENCRYPTED_KEY]);
            }

            return '';
        }
    }

    public function hasShopeePortalApiToken(): bool
    {
        return $this->decryptedShopeePortalApiToken() !== '';
    }

    public function saveShopeePortalApiToken(string $token): self
    {
        return DB::transaction(function () use ($token): self {
            $this->lockFreshRow();
            $extra = $this->extraSettings();
            $extra[self::SHOPEE_PORTAL_API_TOKEN_ENCRYPTED_KEY] = Crypt::encryptString(trim($token));
            $this->forceFill(['extra_settings' => $extra])->save();

            return $this->fresh() ?? $this;
        });
    }

    public function clearShopeePortalApiToken(): self
    {
        return DB::transaction(function (): self {
            $this->lockFreshRow();
            $extra = $this->extraSettings();
            unset($extra[self::SHOPEE_PORTAL_API_TOKEN_ENCRYPTED_KEY]);
            $this->forceFill(['extra_settings' => $extra !== [] ? $extra : null])->save();

            return $this->fresh() ?? $this;
        });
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

    public function isShopeeOrderSyncEnabled(): bool
    {
        return (bool) $this->extra('shopee_order_sync_enabled', (bool) config('shopee.order_sync.enabled', true));
    }

    public function effectiveShopeeOrderSyncIntervalMinutes(): int
    {
        $raw = $this->extra(
            'shopee_order_sync_interval_minutes',
            config('shopee.order_sync.interval_minutes', self::DEFAULT_ORDER_SYNC_INTERVAL_MINUTES),
        );
        $minutes = is_numeric($raw) ? (int) $raw : self::DEFAULT_ORDER_SYNC_INTERVAL_MINUTES;

        return array_key_exists($minutes, self::ORDER_SYNC_INTERVAL_OPTIONS)
            ? $minutes
            : self::DEFAULT_ORDER_SYNC_INTERVAL_MINUTES;
    }

    public function effectiveShopeeOrderSyncProvider(): string
    {
        $provider = trim((string) ($this->extra(
            'shopee_order_sync_provider',
            config('shopee.order_sync.provider', 'auto'),
        ) ?? 'auto'));

        return array_key_exists($provider, self::ORDER_SYNC_PROVIDER_OPTIONS) ? $provider : 'auto';
    }

    public function effectiveShopeeOrderSyncLookbackDays(): int
    {
        return $this->extraInt('shopee_order_sync_lookback_days', (int) config('shopee.order_sync.lookback_days', 7), 1, 90);
    }

    public function effectiveShopeeOrderSyncReconcileDays(): int
    {
        return $this->extraInt('shopee_order_sync_reconcile_days', (int) config('shopee.order_sync.reconcile_days', 30), 7, 90);
    }

    public function shopeeOrderSyncCronExpression(): string
    {
        return match ($this->effectiveShopeeOrderSyncIntervalMinutes()) {
            5 => '*/5 * * * *',
            15 => '*/15 * * * *',
            30 => '*/30 * * * *',
            60 => '0 * * * *',
            120 => '0 */2 * * *',
            180 => '0 */3 * * *',
            360 => '0 */6 * * *',
            720 => '0 */12 * * *',
            1440 => '0 0 * * *',
            default => '0 */6 * * *',
        };
    }

    public function shopeeOrderSyncIntervalLabel(): string
    {
        return self::ORDER_SYNC_INTERVAL_OPTIONS[$this->effectiveShopeeOrderSyncIntervalMinutes()]
            ?? self::ORDER_SYNC_INTERVAL_OPTIONS[self::DEFAULT_ORDER_SYNC_INTERVAL_MINUTES];
    }

    public function shopeeOrderSyncProviderLabel(?string $provider = null): string
    {
        $key = $provider ?? $this->effectiveShopeeOrderSyncProvider();

        return self::ORDER_SYNC_PROVIDER_OPTIONS[$key] ?? self::ORDER_SYNC_PROVIDER_OPTIONS['auto'];
    }

    public function canAutoSyncShopeeOrders(?string $providerOverride = null): bool
    {
        $provider = $providerOverride ?? $this->effectiveShopeeOrderSyncProvider();
        $hasLgWorker = app(ShopeeBrowserConversionClient::class)->isAvailable();
        $hasAddLiveTag = $this->effectiveShopeeDataApiKey() !== '';
        $hasOpenApi = $this->isShopeeOpenApiConfigured();

        return match ($provider) {
            'lg_worker' => $hasLgWorker,
            'addlivetag' => $hasAddLiveTag,
            'shopee_open_api' => $hasOpenApi,
            default => $hasLgWorker || $hasAddLiveTag || $hasOpenApi,
        };
    }

    public function hasCompletedInitialOrderSync(): bool
    {
        $val = $this->extra('_order_sync_initial_backfill_at');

        return is_string($val) && trim($val) !== '';
    }

    public function shouldRunScheduledOrderSync(): bool
    {
        return $this->isShopeeOrderSyncEnabled() && $this->canAutoSyncShopeeOrders();
    }

    /**
     * Records runtime telemetry for an order sync run under internal extra_settings keys
     * outside SECTION_FIELD_MAP so settings form saves and resets never wipe telemetry.
     *
     * @param  array<string, mixed>  $summary
     */
    public function recordOrderSyncTelemetry(
        string $status,
        string $source,
        ?string $error = null,
        ?string $errorCode = null,
        array $summary = [],
        bool $markReconciled = false,
        bool $markInitialBackfill = false,
    ): self {
        $safeStatus = in_array($status, ['ok', 'empty', 'error'], true) ? $status : 'error';
        $now = now();
        $runAt = $now->toIso8601String();
        $cleanError = $error !== null && trim($error) !== '' ? mb_substr(trim($error), 0, 500) : null;
        $cleanErrorCode = $errorCode !== null && trim($errorCode) !== '' ? mb_substr(trim($errorCode), 0, 64) : null;

        return DB::transaction(function () use (
            $safeStatus,
            $source,
            $runAt,
            $now,
            $cleanError,
            $cleanErrorCode,
            $summary,
            $markReconciled,
            $markInitialBackfill,
        ): self {
            $this->lockFreshRow();
            $extra = $this->extraSettings();

            $runEntry = [
                'run_at' => $runAt,
                'status' => $safeStatus,
                'source' => $source,
                'error' => $cleanError,
                'error_code' => $cleanErrorCode,
                'summary' => $summary,
            ];

            $recent = is_array($extra['_order_sync_recent_runs'] ?? null)
                ? array_values(array_filter($extra['_order_sync_recent_runs'], 'is_array'))
                : [];
            array_unshift($recent, $runEntry);
            $recent = array_slice($recent, 0, 10);

            $extra['_order_sync_last_run_at'] = $runAt;
            $extra['_order_sync_last_status'] = $safeStatus;
            $extra['_order_sync_last_source'] = $source;
            $extra['_order_sync_last_error'] = $cleanError;
            $extra['_order_sync_last_error_code'] = $cleanErrorCode;
            $extra['_order_sync_last_summary'] = $summary;
            $extra['_order_sync_recent_runs'] = $recent;

            if ($markInitialBackfill) {
                $extra['_order_sync_initial_backfill_at'] = $runAt;
            }

            $updates = [
                'extra_settings' => $extra,
            ];

            if ($markReconciled) {
                $updates['last_reconciled_at'] = $now;
                $updates['addlivetag_last_conversion_sync_at'] = $now;
            }

            $this->forceFill($updates)->save();

            return $this->fresh() ?? $this;
        });
    }

    /**
     * @return array{
     *   last_run_at: ?string,
     *   last_status: ?string,
     *   last_source: ?string,
     *   last_error: ?string,
     *   last_error_code: ?string,
     *   last_summary: array<string, mixed>,
     *   recent_runs: list<array<string, mixed>>,
     *   last_reconciled_at: ?string,
     *   last_conversion_sync_at: ?string
     * }
     */
    public function orderSyncTelemetry(): array
    {
        $extra = $this->extraSettings();
        $recent = is_array($extra['_order_sync_recent_runs'] ?? null)
            ? array_values(array_filter($extra['_order_sync_recent_runs'], 'is_array'))
            : [];

        return [
            'last_run_at' => is_string($extra['_order_sync_last_run_at'] ?? null) ? $extra['_order_sync_last_run_at'] : null,
            'last_status' => is_string($extra['_order_sync_last_status'] ?? null) ? $extra['_order_sync_last_status'] : null,
            'last_source' => is_string($extra['_order_sync_last_source'] ?? null) ? $extra['_order_sync_last_source'] : null,
            'last_error' => is_string($extra['_order_sync_last_error'] ?? null) ? $extra['_order_sync_last_error'] : null,
            'last_error_code' => is_string($extra['_order_sync_last_error_code'] ?? null) ? $extra['_order_sync_last_error_code'] : null,
            'last_summary' => is_array($extra['_order_sync_last_summary'] ?? null) ? $extra['_order_sync_last_summary'] : [],
            'recent_runs' => array_slice($recent, 0, 10),
            'last_reconciled_at' => $this->last_reconciled_at?->toIso8601String(),
            'last_conversion_sync_at' => $this->addlivetag_last_conversion_sync_at?->toIso8601String(),
            'initial_backfill_at' => is_string($extra['_order_sync_initial_backfill_at'] ?? null) ? $extra['_order_sync_initial_backfill_at'] : null,
        ];
    }

    public function isHistoricalReconcileEnabled(): bool
    {
        return (bool) $this->extra(
            'historical_reconcile_enabled',
            (bool) config('shopee.historical_reconcile.enabled', true),
        );
    }

    public function effectiveHistoricalReconcileMaxDays(): int
    {
        return $this->extraInt(
            'historical_reconcile_max_days',
            (int) config('shopee.historical_reconcile.max_days', 365),
            30,
            730,
        );
    }

    public function effectiveHistoricalReconcileBatchSize(): int
    {
        return $this->extraInt(
            'historical_reconcile_batch_size',
            (int) config('shopee.historical_reconcile.batch_size', 100),
            10,
            500,
        );
    }

    public function effectiveHistoricalReconcileAnomalyMaxRowDeltaVnd(): int
    {
        return $this->extraInt(
            'historical_reconcile_anomaly_max_row_delta_vnd',
            (int) config('shopee.historical_reconcile.anomaly_max_row_delta_vnd', 5_000_000),
            100_000,
            100_000_000,
        );
    }

    public function effectiveHistoricalReconcileAnomalyMaxBatchDeltaVnd(): int
    {
        return $this->extraInt(
            'historical_reconcile_anomaly_max_batch_delta_vnd',
            (int) config('shopee.historical_reconcile.anomaly_max_batch_delta_vnd', 50_000_000),
            500_000,
            1_000_000_000,
        );
    }

    /**
     * Separate historical-reconciliation state stored outside SECTION_FIELD_MAP and distinct from
     * the recent-sync LG conversion cursor.
     *
     * @return array{
     *   status: ?string,
     *   cursor: ?array<string, mixed>,
     *   window_from: ?string,
     *   window_to: ?string,
     *   last_run_at: ?string,
     *   last_completed_at: ?string,
     *   last_error: ?string,
     *   last_error_code: ?string,
     *   processed_batches: int,
     *   total_checked: int,
     *   total_updated: int,
     *   total_delta_vnd: int,
     *   dry_run_summary: ?array<string, mixed>,
     *   anomaly_blocked_count: int,
     *   image_backfill_after_id: int
     * }
     */
    public function historicalReconcileState(): array
    {
        $raw = $this->extra(self::HISTORICAL_RECONCILE_STATE_KEY);
        $state = is_array($raw) ? $raw : [];

        return [
            'status' => is_string($state['status'] ?? null) ? $state['status'] : null,
            'cursor' => is_array($state['cursor'] ?? null) ? $state['cursor'] : null,
            'window_from' => is_string($state['window_from'] ?? null) ? $state['window_from'] : null,
            'window_to' => is_string($state['window_to'] ?? null) ? $state['window_to'] : null,
            'last_run_at' => is_string($state['last_run_at'] ?? null) ? $state['last_run_at'] : null,
            'last_completed_at' => is_string($state['last_completed_at'] ?? null) ? $state['last_completed_at'] : null,
            'last_error' => is_string($state['last_error'] ?? null) ? $state['last_error'] : null,
            'last_error_code' => is_string($state['last_error_code'] ?? null) ? $state['last_error_code'] : null,
            'processed_batches' => max(0, (int) ($state['processed_batches'] ?? 0)),
            'total_checked' => max(0, (int) ($state['total_checked'] ?? 0)),
            'total_updated' => max(0, (int) ($state['total_updated'] ?? 0)),
            'total_delta_vnd' => (int) ($state['total_delta_vnd'] ?? 0),
            'dry_run_summary' => is_array($state['dry_run_summary'] ?? null) ? $state['dry_run_summary'] : null,
            'anomaly_blocked_count' => max(0, (int) ($state['anomaly_blocked_count'] ?? 0)),
            'image_backfill_after_id' => max(0, (int) ($state['image_backfill_after_id'] ?? 0)),
        ];
    }

    /**
     * Atomically merges updates into `_historical_reconcile_state` without touching sync cursors or settings.
     *
     * @param  array<string, mixed>  $patch
     */
    public function updateHistoricalReconcileState(array $patch): self
    {
        return DB::transaction(function () use ($patch): self {
            $this->lockFreshRow();
            $extra = $this->extraSettings();
            $current = $this->historicalReconcileState();
            $merged = array_merge($current, $patch);

            if (isset($merged['last_error']) && is_string($merged['last_error'])) {
                $merged['last_error'] = trim($merged['last_error']) !== ''
                    ? mb_substr(trim($merged['last_error']), 0, 500)
                    : null;
            }
            if (isset($merged['last_error_code']) && is_string($merged['last_error_code'])) {
                $merged['last_error_code'] = trim($merged['last_error_code']) !== ''
                    ? mb_substr(trim($merged['last_error_code']), 0, 64)
                    : null;
            }

            $extra[self::HISTORICAL_RECONCILE_STATE_KEY] = $merged;
            $this->forceFill(['extra_settings' => $extra])->save();

            return $this->fresh() ?? $this;
        });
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

        return "Soạn bản nháp hướng dẫn mua sắm tiếng Việt cho {$siteName}, nền tảng độc lập với sàn thương mại điện tử đối tác. Tuyệt đối không nhắc tên thương hiệu của bất kỳ sàn nào; dùng cách gọi chung như \"sàn đối tác\", \"trang mua hàng\". Chỉ dùng thông tin được cung cấp và kiến thức phổ thông; không bịa giá, voucher, thống kê, quy định, nguồn hoặc cam kết hoàn tiền. Không giả vờ đã nghiên cứu web. Ví dụ giả định phải ghi rõ minh họa. Chỉ dùng Markdown, không HTML, không link ngoài. Link nội bộ nếu phù hợp: /check-gia, /check-hoan-tien, /lich-su-gia-san-pham, /ma-giam-gia, /chinh-sach-hoan-tien. Trả duy nhất JSON với title, summary, body, seo_title, seo_description; body là Markdown tiếng Việt có H2 và các bước hữu ích, tối thiểu 600 ký tự. Không tự nhận đã xác minh bài.";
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
        return (bool) ($this->admin_operational_reauth_required ?? true);
    }

    public function profileReauthRequired(): bool
    {
        return (bool) ($this->profile_reauth_required ?? true);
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
    // Section 13: Margin Guardrails & Budgets
    // -------------------------------------------------------------------------

    public function effectiveMinPlatformMarginPercent(): int
    {
        return $this->extraInt('min_platform_margin_percent', 15, 5, 60);
    }

    public function effectiveMaxBuyerBoostPercent(): int
    {
        return $this->extraInt('max_buyer_boost_percent', 10, 0, 30);
    }

    /** Configured theoretical Flash ceiling relative to the default cashback rate, not an order payout. */
    public function flashBoostCeilingFromDefaultCashbackPercent(): int
    {
        return min($this->effectiveMaxBuyerBoostPercent(), max(0, 100 - $this->effectiveMinPlatformMarginPercent() - (int) $this->default_cashback_rate));
    }

    public function effectiveMaxOrderBonusVnd(): int
    {
        return $this->extraInt('max_order_bonus_vnd', 100000, 0, 5000000);
    }

    public function effectivePromoDailyBudgetVnd(): int
    {
        return $this->extraInt('promo_daily_budget_vnd', 500000, 0, 100000000);
    }

    public function effectivePromoMonthlyBudgetVnd(): int
    {
        return $this->extraInt('promo_monthly_budget_vnd', 10000000, 0, 2000000000);
    }

    public function effectiveMarginAlertBufferPercent(): int
    {
        return $this->extraInt('margin_alert_buffer_percent', 3, 1, 15);
    }

    // -------------------------------------------------------------------------
    // Section 14: Referral & Affiliate Program
    // -------------------------------------------------------------------------

    public function isReferralEnabled(): bool
    {
        return (bool) $this->extra('referral_enabled', false);
    }

    public function effectiveReferralAttributionMode(): string
    {
        $mode = trim((string) ($this->extra('referral_attribution_mode') ?? ''));

        return in_array($mode, ['first_touch', 'last_touch'], true) ? $mode : 'first_touch';
    }

    public function effectiveReferralCookieTtlDays(): int
    {
        return $this->extraInt('referral_cookie_ttl_days', 30, 1, 180);
    }

    public function effectiveReferralPostSignupBindHours(): int
    {
        return $this->extraInt('referral_post_signup_bind_hours', 24, 0, 168);
    }

    public function effectiveReferralRewardDurationDays(): int
    {
        return $this->extraInt('referral_reward_duration_days', 365, 0, 3650);
    }

    public function effectiveReferralHoldDays(): int
    {
        return $this->extraInt('referral_hold_days', 7, 0, 90);
    }

    public function isReferralActivationBonusEnabled(): bool
    {
        return (bool) $this->extra('referral_activation_bonus_enabled', false);
    }

    public function effectiveReferralQualifyingCommMinVnd(): int
    {
        return $this->extraInt('referral_qualifying_comm_min_vnd', 50000, 10000, 1000000);
    }

    public function effectiveReferralReferrerFixedBonusVnd(): int
    {
        return $this->extraInt('referral_referrer_fixed_bonus_vnd', 5000, 0, 200000);
    }

    public function effectiveReferralRefereeWelcomeBonusVnd(): int
    {
        return $this->extraInt('referral_referee_welcome_bonus_vnd', 5000, 0, 200000);
    }

    public function effectiveReferralMaxCommissionPerOrderVnd(): int
    {
        return $this->extraInt('referral_max_commission_per_order_vnd', 200000, 0, 5000000);
    }

    /**
     * @return array<string, array{min_referees: int, min_comm_vnd: int, order_rate: int, vip_rate: int}>
     */
    public function effectiveReferralTierConfig(): array
    {
        $raw = $this->extra('referral_tier_config');
        if (! is_array($raw)) {
            return self::DEFAULT_REFERRAL_TIER_CONFIG;
        }

        $normalized = [];
        foreach (self::REFERRAL_TIER_ORDER as $tierKey) {
            $default = self::DEFAULT_REFERRAL_TIER_CONFIG[$tierKey];
            $entry = is_array($raw[$tierKey] ?? null) ? $raw[$tierKey] : $default;

            $normalized[$tierKey] = [
                'min_referees' => max(0, is_numeric($entry['min_referees'] ?? null) ? (int) $entry['min_referees'] : $default['min_referees']),
                'min_comm_vnd' => max(0, is_numeric($entry['min_comm_vnd'] ?? null) ? (int) $entry['min_comm_vnd'] : $default['min_comm_vnd']),
                'order_rate' => max(0, min(40, is_numeric($entry['order_rate'] ?? null) ? (int) $entry['order_rate'] : $default['order_rate'])),
                'vip_rate' => max(0, min(40, is_numeric($entry['vip_rate'] ?? null) ? (int) $entry['vip_rate'] : $default['vip_rate'])),
            ];
        }

        return $normalized;
    }

    public function effectiveReferralAutoFlagIpDailyLimit(): int
    {
        return $this->extraInt('referral_auto_flag_ip_daily_limit', 3, 1, 50);
    }

    public function shouldReferralBlockSameBankAccount(): bool
    {
        return (bool) $this->extra('referral_block_same_bank_account', true);
    }

    // -------------------------------------------------------------------------
    // Section 15: VIP Membership & VietQR Checkout
    // -------------------------------------------------------------------------

    public function isVipEnabled(): bool
    {
        return (bool) $this->extra('vip_enabled', false);
    }

    public function isVipWalletConversionEnabled(): bool
    {
        return (bool) $this->extra('vip_wallet_conversion_enabled', false);
    }

    public function effectiveVipWalletDiscountPercent(): int
    {
        return $this->extraInt('vip_wallet_discount_percent', 10, 0, 30);
    }

    public function isVipVietQrEnabled(): bool
    {
        return (bool) $this->extra('vip_vietqr_enabled', false);
    }

    public function effectiveVipReceivingBankCode(): string
    {
        $code = strtoupper(trim((string) ($this->extra('vip_receiving_bank_code') ?? '')));

        return $code !== '' ? substr($code, 0, 32) : '';
    }

    public function decryptedVipReceivingBankAccount(): string
    {
        $ciphertext = $this->extra(self::VIP_BANK_ACCOUNT_ENCRYPTED_KEY);
        if (! is_string($ciphertext) || trim($ciphertext) === '') {
            return '';
        }

        try {
            return trim(Crypt::decryptString($ciphertext));
        } catch (Throwable) {
            if (! isset(self::$decryptWarned[self::VIP_BANK_ACCOUNT_ENCRYPTED_KEY])) {
                self::$decryptWarned[self::VIP_BANK_ACCOUNT_ENCRYPTED_KEY] = true;
                Log::warning('app_setting.decrypt_failed', ['attribute' => self::VIP_BANK_ACCOUNT_ENCRYPTED_KEY]);
            }

            return '';
        }
    }

    public function hasPersistedVipReceivingBankAccount(): bool
    {
        return filled($this->extra(self::VIP_BANK_ACCOUNT_ENCRYPTED_KEY));
    }

    public function hasVipReceivingBankAccount(): bool
    {
        return $this->decryptedVipReceivingBankAccount() !== '';
    }

    public function clearVipReceivingBankAccount(): void
    {
        DB::transaction(function (): void {
            $this->lockFreshRow();
            $extra = $this->extraSettings();
            unset($extra[self::VIP_BANK_ACCOUNT_ENCRYPTED_KEY], $extra['vip_receiving_bank_account']);
            $this->extra_settings = $extra !== [] ? $extra : null;
            $this->save();
        });
    }

    public function effectiveVipReceivingBankName(): string
    {
        $name = trim((string) ($this->extra('vip_receiving_bank_name') ?? ''));

        return $name !== '' ? mb_substr($name, 0, 120) : '';
    }

    public function effectiveVipTransferPrefix(): string
    {
        $raw = strtoupper(preg_replace('/[^A-Z0-9]/i', '', (string) ($this->extra('vip_transfer_prefix') ?? '')) ?? '');

        return preg_match('/^[A-Z0-9]{2,8}$/', $raw) === 1 ? $raw : self::DEFAULT_VIP_TRANSFER_PREFIX;
    }

    public function isVipVietQrConfigured(): bool
    {
        return $this->isVipVietQrEnabled()
            && $this->effectiveVipReceivingBankCode() !== ''
            && $this->decryptedVipReceivingBankAccount() !== ''
            && $this->effectiveVipReceivingBankName() !== '';
    }

    // -------------------------------------------------------------------------
    // Section 16: Promotions, Flash Deals, Check-in & Missions
    // -------------------------------------------------------------------------

    public function isPromoCodesEnabled(): bool
    {
        return (bool) $this->extra('promo_codes_enabled', false);
    }

    public function isFlashDealsEnabled(): bool
    {
        return (bool) $this->extra('flash_deals_enabled', false);
    }

    public function isMissionsEnabled(): bool
    {
        return (bool) $this->extra('missions_enabled', false);
    }

    public function effectiveMissionsDailyBudgetVnd(): int
    {
        return $this->extraInt('missions_daily_budget_vnd', 200000, 0, 50000000);
    }

    /**
     * @return list<int>
     */
    public function effectiveCheckinStreakRewards(): array
    {
        $raw = $this->extra('checkin_streak_rewards');
        if (! is_array($raw) || count($raw) !== 7) {
            return self::DEFAULT_CHECKIN_STREAK_REWARDS;
        }

        $rewards = [];
        foreach (array_values($raw) as $index => $amount) {
            $default = self::DEFAULT_CHECKIN_STREAK_REWARDS[$index] ?? 0;
            $rewards[] = max(0, min(50000, is_numeric($amount) ? (int) $amount : $default));
        }

        return $rewards;
    }

    public function effectiveCheckinDay3BoostPercent(): int
    {
        return $this->extraInt('checkin_day3_boost_percent', 5, 0, 20);
    }

    public function effectiveCheckinDay7BoostPercent(): int
    {
        return $this->extraInt('checkin_day7_boost_percent', 8, 0, 25);
    }

    public function isShareCardsEnabled(): bool
    {
        return (bool) $this->extra('share_cards_enabled', false);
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
            'shopee_order_sync_interval_minutes' => array_key_exists((int) ($raw ?? self::DEFAULT_ORDER_SYNC_INTERVAL_MINUTES), self::ORDER_SYNC_INTERVAL_OPTIONS)
                ? (int) ($raw ?? self::DEFAULT_ORDER_SYNC_INTERVAL_MINUTES)
                : self::DEFAULT_ORDER_SYNC_INTERVAL_MINUTES,
            'shopee_order_sync_provider' => array_key_exists(trim((string) ($raw ?? 'auto')), self::ORDER_SYNC_PROVIDER_OPTIONS)
                ? trim((string) ($raw ?? 'auto'))
                : 'auto',
            'shopee_order_sync_lookback_days' => max(1, min(90, (int) ($raw ?? 7))),
            'shopee_order_sync_reconcile_days' => max(7, min(90, (int) ($raw ?? 30))),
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
            'min_platform_margin_percent' => max(5, min(60, (int) ($raw ?? 15))),
            'max_buyer_boost_percent' => max(0, min(30, (int) ($raw ?? 10))),
            'max_order_bonus_vnd' => max(0, min(5000000, (int) ($raw ?? 100000))),
            'promo_daily_budget_vnd' => max(0, min(100000000, (int) ($raw ?? 500000))),
            'promo_monthly_budget_vnd' => max(0, min(2000000000, (int) ($raw ?? 10000000))),
            'margin_alert_buffer_percent' => max(1, min(15, (int) ($raw ?? 3))),
            'referral_attribution_mode' => in_array(trim((string) ($raw ?? '')), ['first_touch', 'last_touch'], true)
                ? trim((string) $raw)
                : 'first_touch',
            'referral_cookie_ttl_days' => max(1, min(180, (int) ($raw ?? 30))),
            'referral_post_signup_bind_hours' => max(0, min(168, (int) ($raw ?? 24))),
            'referral_reward_duration_days' => max(0, min(3650, (int) ($raw ?? 365))),
            'referral_hold_days' => max(0, min(90, (int) ($raw ?? 7))),
            'referral_qualifying_comm_min_vnd' => max(10000, min(1000000, (int) ($raw ?? 50000))),
            'referral_referrer_fixed_bonus_vnd' => max(0, min(200000, (int) ($raw ?? 5000))),
            'referral_referee_welcome_bonus_vnd' => max(0, min(200000, (int) ($raw ?? 5000))),
            'referral_max_commission_per_order_vnd' => max(0, min(5000000, (int) ($raw ?? 200000))),
            'referral_tier_config' => $this->normalizeReferralTierConfig($raw),
            'referral_auto_flag_ip_daily_limit' => max(1, min(50, (int) ($raw ?? 3))),
            'vip_wallet_discount_percent' => max(0, min(30, (int) ($raw ?? 10))),
            'vip_receiving_bank_code' => ($code = strtoupper(trim((string) ($raw ?? '')))) !== '' ? substr($code, 0, 32) : '',
            'vip_receiving_bank_name' => filled($raw) ? VietnamBanks::normalizeAccountName((string) $raw) : '',
            'vip_transfer_prefix' => ($prefix = strtoupper(preg_replace('/[^A-Z0-9]/i', '', (string) ($raw ?? '')) ?? '')) !== ''
                ? substr($prefix, 0, 8)
                : self::DEFAULT_VIP_TRANSFER_PREFIX,
            'missions_daily_budget_vnd' => max(0, min(50000000, (int) ($raw ?? 200000))),
            'checkin_streak_rewards' => $this->normalizeCheckinStreakRewards($raw),
            'checkin_day3_boost_percent' => max(0, min(20, (int) ($raw ?? 5))),
            'checkin_day7_boost_percent' => max(0, min(25, (int) ($raw ?? 8))),
            'auto_unlock_completed',
            'shopee_shortlink_enabled',
            'shopee_order_sync_enabled',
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
            'admin_notify_failed_job',
            'referral_enabled',
            'referral_activation_bonus_enabled',
            'referral_block_same_bank_account',
            'vip_enabled',
            'vip_wallet_conversion_enabled',
            'vip_vietqr_enabled',
            'promo_codes_enabled',
            'flash_deals_enabled',
            'missions_enabled',
            'share_cards_enabled' => (bool) ($raw ?? false),
            default => filled($raw) ? trim((string) $raw) : null,
        };
    }

    /**
     * Enforces strict server-side bounds on monetization & growth sections before persisting.
     *
     * @param  array<string, mixed>  $scoped
     */
    private function validateMonetizationSectionPayload(string $section, array $scoped): void
    {
        $intBounds = match ($section) {
            'margin_guardrails' => [
                'min_platform_margin_percent' => [5, 60],
                'max_buyer_boost_percent' => [0, 30],
                'max_order_bonus_vnd' => [0, 5000000],
                'promo_daily_budget_vnd' => [0, 100000000],
                'promo_monthly_budget_vnd' => [0, 2000000000],
                'margin_alert_buffer_percent' => [1, 15],
            ],
            'referral' => [
                'referral_cookie_ttl_days' => [1, 180],
                'referral_post_signup_bind_hours' => [0, 168],
                'referral_reward_duration_days' => [0, 3650],
                'referral_hold_days' => [0, 90],
                'referral_qualifying_comm_min_vnd' => [10000, 1000000],
                'referral_referrer_fixed_bonus_vnd' => [0, 200000],
                'referral_referee_welcome_bonus_vnd' => [0, 200000],
                'referral_max_commission_per_order_vnd' => [0, 5000000],
                'referral_auto_flag_ip_daily_limit' => [1, 50],
            ],
            'vip_membership' => [
                'vip_wallet_discount_percent' => [0, 30],
            ],
            'promotions_missions' => [
                'missions_daily_budget_vnd' => [0, 50000000],
                'checkin_day3_boost_percent' => [0, 20],
                'checkin_day7_boost_percent' => [0, 25],
            ],
            default => [],
        };

        $errors = [];

        foreach ($intBounds as $field => [$min, $max]) {
            if (! array_key_exists($field, $scoped)) {
                continue;
            }

            $raw = $scoped[$field];
            if (! is_numeric($raw) || (float) $raw != (int) $raw) {
                $errors["data.{$field}"] = "Giá trị {$field} phải là số nguyên trong khoảng {$min}..{$max}.";

                continue;
            }

            $val = (int) $raw;
            if ($val < $min || $val > $max) {
                $errors["data.{$field}"] = "Giá trị {$field} phải nằm trong khoảng từ {$min} đến {$max}.";
            }
        }

        if ($section === 'referral') {
            if (array_key_exists('referral_attribution_mode', $scoped)) {
                $mode = trim((string) ($scoped['referral_attribution_mode'] ?? ''));
                if (! in_array($mode, ['first_touch', 'last_touch'], true)) {
                    $errors['data.referral_attribution_mode'] = 'Chế độ ghi nhận phải là first_touch hoặc last_touch.';
                }
            }

            if (array_key_exists('referral_tier_config', $scoped)) {
                $tierError = $this->validateReferralTierConfig($scoped['referral_tier_config']);
                if ($tierError !== null) {
                    $errors['data.referral_tier_config'] = $tierError;
                }
            }
        }

        if ($section === 'margin_guardrails') {
            $nextPromoDaily = array_key_exists('promo_daily_budget_vnd', $scoped) && ! isset($errors['data.promo_daily_budget_vnd'])
                ? (int) $scoped['promo_daily_budget_vnd']
                : $this->effectivePromoDailyBudgetVnd();
            $nextPromoMonthly = array_key_exists('promo_monthly_budget_vnd', $scoped) && ! isset($errors['data.promo_monthly_budget_vnd'])
                ? (int) $scoped['promo_monthly_budget_vnd']
                : $this->effectivePromoMonthlyBudgetVnd();

            if (
                (array_key_exists('promo_daily_budget_vnd', $scoped) || array_key_exists('promo_monthly_budget_vnd', $scoped))
                && ! isset($errors['data.promo_daily_budget_vnd'])
                && ! isset($errors['data.promo_monthly_budget_vnd'])
                && $nextPromoMonthly > 0
                && $nextPromoDaily > $nextPromoMonthly
            ) {
                $errors['data.promo_daily_budget_vnd'] = 'Ngân sách khuyến mãi mỗi ngày không được vượt quá ngân sách khuyến mãi mỗi tháng.';
            }

            if (
                array_key_exists('promo_daily_budget_vnd', $scoped)
                && ! isset($errors['data.promo_daily_budget_vnd'])
                && $nextPromoDaily > 0
                && $this->effectiveMissionsDailyBudgetVnd() > $nextPromoDaily
            ) {
                $errors['data.promo_daily_budget_vnd'] = 'Ngân sách khuyến mãi mỗi ngày không được nhỏ hơn ngân sách nhiệm vụ & điểm danh mỗi ngày hiện tại.';
            }
        }

        if ($section === 'vip_membership') {
            if (array_key_exists('vip_transfer_prefix', $scoped)) {
                $prefix = strtoupper(trim((string) ($scoped['vip_transfer_prefix'] ?? '')));
                if ($prefix !== '' && preg_match('/^[A-Z0-9]{2,8}$/', $prefix) !== 1) {
                    $errors['data.vip_transfer_prefix'] = 'Tiền tố chuyển khoản VIP chỉ gồm chữ in hoa và số (2–8 ký tự).';
                }
            }

            if (array_key_exists('vip_receiving_bank_code', $scoped)) {
                $bankCode = strtoupper(trim((string) ($scoped['vip_receiving_bank_code'] ?? '')));
                if ($bankCode !== '' && ! VietnamBanks::isValid($bankCode)) {
                    $errors['data.vip_receiving_bank_code'] = 'Mã ngân hàng nhận thanh toán VIP không hợp lệ.';
                }
            }

            $nextVietQrEnabled = array_key_exists('vip_vietqr_enabled', $scoped)
                ? (bool) $scoped['vip_vietqr_enabled']
                : $this->isVipVietQrEnabled();

            if ($nextVietQrEnabled) {
                $nextBankCode = array_key_exists('vip_receiving_bank_code', $scoped)
                    ? strtoupper(trim((string) ($scoped['vip_receiving_bank_code'] ?? '')))
                    : $this->effectiveVipReceivingBankCode();
                $nextBankName = array_key_exists('vip_receiving_bank_name', $scoped)
                    ? VietnamBanks::normalizeAccountName((string) ($scoped['vip_receiving_bank_name'] ?? ''))
                    : $this->effectiveVipReceivingBankName();
                $nextBankAccount = array_key_exists('vip_receiving_bank_account', $scoped) && filled($scoped['vip_receiving_bank_account'])
                    ? VietnamBanks::normalizeAccountNumber((string) $scoped['vip_receiving_bank_account'])
                    : $this->decryptedVipReceivingBankAccount();

                if ($nextBankCode === '' || $nextBankName === '' || $nextBankAccount === '') {
                    $errors['data.vip_vietqr_enabled'] = 'Vui lòng cấu hình đầy đủ mã ngân hàng, số tài khoản và tên chủ tài khoản nhận tiền trước khi bật thanh toán VIP VietQR.';
                }
            }
        }

        if ($section === 'promotions_missions') {
            if (array_key_exists('missions_daily_budget_vnd', $scoped) && ! isset($errors['data.missions_daily_budget_vnd'])) {
                $nextMissionsDaily = (int) $scoped['missions_daily_budget_vnd'];
                $promoDaily = $this->effectivePromoDailyBudgetVnd();
                if ($promoDaily > 0 && $nextMissionsDaily > $promoDaily) {
                    $errors['data.missions_daily_budget_vnd'] = 'Ngân sách nhiệm vụ & điểm danh mỗi ngày không được vượt quá ngân sách khuyến mãi mỗi ngày.';
                }
            }

            if (array_key_exists('checkin_streak_rewards', $scoped)) {
                $rewards = $scoped['checkin_streak_rewards'];
                if (! is_array($rewards) || count($rewards) !== 7) {
                    $errors['data.checkin_streak_rewards'] = 'Phần thưởng chuỗi điểm danh phải gồm đúng 7 ngày.';
                } else {
                    foreach (array_values($rewards) as $idx => $amount) {
                        if (! is_numeric($amount) || (float) $amount != (int) $amount || (int) $amount < 0 || (int) $amount > 50000) {
                            $day = $idx + 1;
                            $errors['data.checkin_streak_rewards'] = "Thưởng điểm danh ngày {$day} phải là số nguyên từ 0 đến 50.000đ.";

                            break;
                        }
                    }
                }
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    private function validateReferralTierConfig(mixed $raw): ?string
    {
        if (! is_array($raw)) {
            return 'Cấu hình hạng cộng tác viên không hợp lệ.';
        }

        $indexed = $this->indexReferralTierInput($raw);
        $prev = null;

        foreach (self::REFERRAL_TIER_ORDER as $tierKey) {
            $entry = $indexed[$tierKey] ?? null;
            if (! is_array($entry)) {
                return "Thiếu cấu hình cho hạng {$tierKey}.";
            }

            foreach (['min_referees', 'min_comm_vnd', 'order_rate', 'vip_rate'] as $metric) {
                if (! array_key_exists($metric, $entry) || ! is_numeric($entry[$metric]) || (float) $entry[$metric] != (int) $entry[$metric]) {
                    return "Chỉ số {$metric} của hạng {$tierKey} phải là số nguyên.";
                }
            }

            $minReferees = (int) $entry['min_referees'];
            $minCommVnd = (int) $entry['min_comm_vnd'];
            $orderRate = (int) $entry['order_rate'];
            $vipRate = (int) $entry['vip_rate'];

            if ($minReferees < 0 || $minCommVnd < 0) {
                return "Ngưỡng đạt hạng {$tierKey} không được âm.";
            }

            if ($orderRate < 0 || $orderRate > 40 || $vipRate < 0 || $vipRate > 40) {
                return "Tỷ lệ hoa hồng của hạng {$tierKey} phải nằm trong khoảng 0%–40%.";
            }

            if ($prev !== null) {
                if ($minReferees < $prev['min_referees'] || $minCommVnd < $prev['min_comm_vnd']) {
                    return "Ngưỡng đạt hạng {$tierKey} phải lớn hơn hoặc bằng hạng trước đó.";
                }
                if ($orderRate < $prev['order_rate'] || $vipRate < $prev['vip_rate']) {
                    return "Tỷ lệ hoa hồng hạng {$tierKey} phải lớn hơn hoặc bằng hạng trước đó.";
                }
            }

            $prev = [
                'min_referees' => $minReferees,
                'min_comm_vnd' => $minCommVnd,
                'order_rate' => $orderRate,
                'vip_rate' => $vipRate,
            ];
        }

        return null;
    }

    /**
     * @param  array<mixed, mixed>  $raw
     * @return array<string, array<string, mixed>>
     */
    private function indexReferralTierInput(array $raw): array
    {
        $indexed = [];
        foreach ($raw as $key => $entry) {
            if (! is_array($entry)) {
                continue;
            }

            if (is_string($key) && in_array($key, self::REFERRAL_TIER_ORDER, true)) {
                $indexed[$key] = $entry;
            } elseif (isset($entry['key']) && is_string($entry['key']) && in_array($entry['key'], self::REFERRAL_TIER_ORDER, true)) {
                $indexed[$entry['key']] = $entry;
            }
        }

        return $indexed;
    }

    /**
     * @return array<string, array{min_referees: int, min_comm_vnd: int, order_rate: int, vip_rate: int}>
     */
    private function normalizeReferralTierConfig(mixed $raw): array
    {
        if (! is_array($raw)) {
            return self::DEFAULT_REFERRAL_TIER_CONFIG;
        }

        $indexed = $this->indexReferralTierInput($raw);
        $normalized = [];

        foreach (self::REFERRAL_TIER_ORDER as $tierKey) {
            $default = self::DEFAULT_REFERRAL_TIER_CONFIG[$tierKey];
            $entry = $indexed[$tierKey] ?? $default;

            $normalized[$tierKey] = [
                'min_referees' => max(0, (int) ($entry['min_referees'] ?? $default['min_referees'])),
                'min_comm_vnd' => max(0, (int) ($entry['min_comm_vnd'] ?? $default['min_comm_vnd'])),
                'order_rate' => max(0, min(40, (int) ($entry['order_rate'] ?? $default['order_rate']))),
                'vip_rate' => max(0, min(40, (int) ($entry['vip_rate'] ?? $default['vip_rate']))),
            ];
        }

        return $normalized;
    }

    /**
     * @return list<int>
     */
    private function normalizeCheckinStreakRewards(mixed $raw): array
    {
        if (! is_array($raw) || count($raw) !== 7) {
            return self::DEFAULT_CHECKIN_STREAK_REWARDS;
        }

        $rewards = [];
        foreach (array_values($raw) as $idx => $amount) {
            $default = self::DEFAULT_CHECKIN_STREAK_REWARDS[$idx] ?? 0;
            $rewards[] = max(0, min(50000, is_numeric($amount) ? (int) $amount : $default));
        }

        return $rewards;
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
