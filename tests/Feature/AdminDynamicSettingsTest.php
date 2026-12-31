<?php

namespace Tests\Feature;

use App\Filament\Auth\AdminStepUp;
use App\Jobs\SendTelegramMessageJob;
use App\Models\AppSetting;
use App\Models\Article;
use App\Models\ArticleCategory;
use App\Models\CashbackOrder;
use App\Models\ConvertedLink;
use App\Models\PrivacyRequest;
use App\Models\ProductSeoSnapshot;
use App\Models\TelegramLinkToken;
use App\Models\User;
use App\Models\VoucherFeed;
use App\Services\AddLiveTagClient;
use App\Services\AuthPolicy;
use App\Services\GoogleSeoReporting;
use App\Services\InternalAnalyticsService;
use App\Services\OpenRouterSeo;
use App\Services\SeoManager;
use App\Services\ShopeeAffiliateService;
use App\Services\TelegramOtpRateLimit;
use App\Services\VoucherCatalog;
use App\Services\VoucherSyncService;
use App\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class AdminDynamicSettingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_app_setting_contract_exposes_all_12_sections_and_8_secrets(): void
    {
        $expectedSections = [
            'general',
            'storefront',
            'cashback',
            'withdrawals',
            'shopee',
            'telegram',
            'google',
            'vouchers',
            'seo',
            'analytics',
            'ai',
            'security',
        ];

        $this->assertSame($expectedSections, AppSetting::sectionKeys());
        $this->assertCount(8, AppSetting::secretAttributes());
        $this->assertCount(7, AppSetting::singletonSecretAttributes());
        $this->assertContains('seo_openrouter_key', AppSetting::secretAttributes());
        $this->assertContains('shopee_data_api_extra_keys', AppSetting::secretAttributes());

        foreach ($expectedSections as $section) {
            $this->assertNotEmpty(AppSetting::sectionFields($section), "Section {$section} should declare fields");
        }
    }

    public function test_form_state_masks_singleton_secrets_and_apply_section_payload_preserves_blank_keep(): void
    {
        $setting = AppSetting::current(fresh: true);
        $setting->update([
            'telegram_bot_token' => '111:KEEP_TOKEN',
            'seo_openrouter_key' => 'sk-or-keep-me',
            'shopee_data_api_key' => 'data-key-keep',
            'shopee_data_api_extra_keys' => ['extra-a', 'extra-b'],
        ]);

        $fresh = AppSetting::current(fresh: true);
        $telegramState = $fresh->formStateForSection('telegram');
        $aiState = $fresh->formStateForSection('ai');
        $shopeeState = $fresh->formStateForSection('shopee');

        $this->assertNull($telegramState['telegram_bot_token']);
        $this->assertNull($telegramState['telegram_webhook_secret']);
        $this->assertNull($aiState['seo_openrouter_key']);
        $this->assertNull($shopeeState['shopee_data_api_key']);
        $this->assertSame([], $shopeeState['shopee_data_api_extra_keys']);
        $this->assertStringNotContainsString('extra-a', json_encode($shopeeState, JSON_THROW_ON_ERROR));
        $this->assertSame(2, $fresh->configuredExtraApiKeyCount());

        // Blank singleton secret submission keeps stored secret and emits no changed secrets.
        $res = $fresh->applySectionPayload('telegram', [
            'telegram_bot_username' => '@UpdatedBot',
            'telegram_bot_token' => '',
            'brand_name' => 'CrossSectionAttemptShouldBeIgnored',
        ]);

        $this->assertSame([], $res['saved_secrets']);

        $reloaded = AppSetting::current(fresh: true);
        $this->assertSame('111:KEEP_TOKEN', $reloaded->effectiveTelegramBotToken());
        $this->assertSame('UpdatedBot', $reloaded->effectiveTelegramBotUsername());
        $this->assertNotSame('CrossSectionAttemptShouldBeIgnored', $reloaded->brand_name);

        // Changing a secret returns only the field name.
        $res2 = $reloaded->applySectionPayload('ai', [
            'seo_openrouter_key' => 'sk-or-rotated',
            'seo_openrouter_model' => 'openai/gpt-4o-mini',
        ]);

        $this->assertSame(['seo_openrouter_key'], $res2['saved_secrets']);
        $this->assertSame('sk-or-rotated', AppSetting::current(fresh: true)->effectiveOpenRouterKey());
    }

    public function test_blank_google_client_secret_preserves_configured_ciphertext_for_null_and_empty_string(): void
    {
        AppSetting::current(fresh: true)->update([
            'google_client_secret' => 'synthetic-fixture-secret-for-blank-keep',
        ]);

        $setting = AppSetting::current(fresh: true);
        $ciphertext = (string) $setting->getRawOriginal('google_client_secret');
        $this->assertNotSame('', $ciphertext);
        $this->assertNull($setting->formStateForSection('google')['google_client_secret']);

        foreach ([null, ''] as $empty) {
            $result = $setting->applySectionPayload('google', ['google_client_secret' => $empty]);
            $setting = AppSetting::current(fresh: true);

            $this->assertSame([], $result['saved_secrets']);
            $this->assertTrue(hash_equals($ciphertext, (string) $setting->getRawOriginal('google_client_secret')));
            $this->assertNull($setting->formStateForSection('google')['google_client_secret']);
        }
    }

    public function test_reset_section_to_defaults_restores_non_secrets_without_wiping_saved_secrets(): void
    {
        $setting = AppSetting::current(fresh: true);
        $setting->applySectionPayload('shopee', [
            'shopee_data_api_key' => 'keep-main-secret',
            'shopee_data_api_extra_keys' => ['keep-extra-secret'],
            'shopee_open_api_secret' => 'keep-open-secret',
            'shopee_resolve_timeout_seconds' => 25,
            'shopee_max_redirect_hops' => 14,
            'shopee_probe_item_id' => '999888777',
        ]);

        $setting = AppSetting::current(fresh: true);
        $setting->resetSectionToDefaults('shopee');

        $reloaded = AppSetting::current(fresh: true);
        $this->assertSame('keep-main-secret', $reloaded->effectiveShopeeDataApiKey());
        $this->assertSame(['keep-main-secret', 'keep-extra-secret'], $reloaded->effectiveShopeeDataApiKeys());
        $this->assertSame('keep-open-secret', $reloaded->effectiveShopeeOpenApiSecret());
        $this->assertSame(8, $reloaded->effectiveShopeeResolveTimeoutSeconds());
        $this->assertSame(8, $reloaded->effectiveShopeeMaxRedirectHops());
        $this->assertSame(AppSetting::DEFAULT_PROBE_ITEM_ID, $reloaded->effectiveShopeeProbeItemId());
    }

    public function test_safe_decrypted_returns_null_on_corrupt_ciphertext_without_throwing(): void
    {
        $setting = AppSetting::current(fresh: true);

        DB::table('app_settings')->where('id', $setting->id)->update([
            'telegram_bot_token' => 'not-valid-laravel-ciphertext',
            'shopee_data_api_extra_keys' => 'corrupt-encrypted-array',
            'accesstrade_api_token' => 'bad-cipher',
            'seo_openrouter_key' => 'bad-openrouter-cipher',
        ]);

        $corrupt = AppSetting::current(fresh: true);

        $this->assertNull($corrupt->safeDecrypted('telegram_bot_token'));
        $this->assertSame([], $corrupt->safeDecryptedArray('shopee_data_api_extra_keys'));
        $this->assertSame('', $corrupt->effectiveOpenRouterKey());
        $this->assertSame(['db' => '', 'env' => ''], $corrupt->secretSource('seo_openrouter_key'));
    }

    public function test_branding_identity_announcement_hero_and_footer_render_dynamically_on_storefront(): void
    {
        $setting = AppSetting::current(fresh: true);
        $setting->applySectionPayload('general', [
            'brand_name' => 'ShopeeGold',
            'brand_slogan' => 'Hoàn tiền siêu tốc mỗi ngày',
            'seo_site_name' => 'ShopeeGold Official',
            'contact_operator_name' => 'Công ty ShopeeGold',
            'contact_author_name' => 'Biên tập ShopeeGold',
            'contact_email' => 'care@shopeegold.vn',
            'contact_zalo_number' => '0901234567',
            'brand_primary_color' => '#12ab34',
            'brand_logo_url' => 'https://cdn.example.test/logo.png',
            'brand_favicon_url' => '/custom-favicon.png',
        ]);

        $setting->applySectionPayload('storefront', [
            'announcement_enabled' => true,
            'announcement_text' => 'Siêu sale 12.12 hoàn thêm 2%',
            'announcement_url' => '/san-deal',
            'home_hero_title' => 'Tạo link ShopeeGold ngay',
            'home_hero_subtitle' => 'Dán link nhận hoàn tiền tức thì.',
            'footer_description' => 'Mô tả chân trang tùy chỉnh ShopeeGold.',
            'footer_disclosure' => 'Tuyên bố miễn trừ tùy chỉnh ShopeeGold.',
        ]);

        $this->get(route('converter.index'))
            ->assertOk()
            ->assertSee('Tạo link ShopeeGold ngay')
            ->assertSee('Dán link nhận hoàn tiền tức thì.')
            ->assertSee('Siêu sale 12.12 hoàn thêm 2%')
            ->assertSee('href="/san-deal"', false)
            ->assertSee('Mô tả chân trang tùy chỉnh ShopeeGold.')
            ->assertSee('Tuyên bố miễn trừ tùy chỉnh ShopeeGold.')
            ->assertSee('--primary:#12ab34', false)
            ->assertSee('https://cdn.example.test/logo.png', false)
            ->assertSee('/custom-favicon.png', false)
            ->assertSee('care@shopeegold.vn')
            ->assertSee('0901234567');

        $this->get(route('seo.about'))
            ->assertOk()
            ->assertSee('Công ty ShopeeGold')
            ->assertSee('Biên tập ShopeeGold')
            ->assertSee('care@shopeegold.vn');

        $this->get(route('seo.contact'))
            ->assertOk()
            ->assertSee('Công ty ShopeeGold')
            ->assertSee('0901234567');

        // Reject unsafe javascript: URLs in logo/announcement settings.
        $setting->applySectionPayload('general', ['brand_logo_url' => 'javascript:alert(1)']);
        $setting->applySectionPayload('storefront', ['announcement_url' => 'javascript:alert(2)']);
        $fresh = AppSetting::current(fresh: true);
        $this->assertNull($fresh->effectiveBrandLogoUrl());
        $this->assertNull($fresh->effectiveAnnouncementUrl());
    }

    public function test_pagination_and_rss_settings_take_effect_across_controllers(): void
    {
        $category = ArticleCategory::query()->create(['slug' => 'huong-dan-chung', 'name' => 'Hướng dẫn chung']);
        for ($i = 1; $i <= 8; $i++) {
            Article::query()->create([
                'title' => "Bài hướng dẫn số {$i}",
                'slug' => "bai-huong-dan-so-{$i}",
                'summary' => 'Tóm tắt bài viết.',
                'body' => "## Nội dung {$i}\n\nChi tiết hướng dẫn.",
                'article_category_id' => $category->id,
                'status' => 'published',
                'reviewed' => true,
                'published_at' => now()->subMinutes(10 - $i),
            ]);
        }

        $setting = AppSetting::current(fresh: true);
        $setting->applySectionPayload('storefront', ['articles_per_page' => 6, 'recent_links_limit' => 3]);
        $setting->applySectionPayload('seo', [
            'seo_rss_title' => 'RSS Tùy Chỉnh Shopee',
            'seo_rss_description' => 'Mô tả RSS mới từ Admin',
            'seo_rss_limit' => 5,
        ]);

        // Articles pagination uses articles_per_page = 6 (page 2 exists for 8 articles).
        $this->get(route('articles.index', ['page' => 2]))->assertOk();

        // RSS feed uses custom title, description, and limit = 5.
        $this->app->detectEnvironment(static fn (): string => 'production');
        $rss = $this->get('https://hoantienshopee.online/rss.xml')->assertOk();
        $rss->assertSee('RSS Tùy Chỉnh Shopee', false)
            ->assertSee('Mô tả RSS mới từ Admin', false);
        $this->assertSame(5, substr_count($rss->getContent(), '<item>'));

        // Recent links limit = 3.
        $user = User::factory()->create();
        for ($i = 1; $i <= 5; $i++) {
            ConvertedLink::create([
                'user_id' => $user->id,
                'affiliate_id' => '17312345678',
                'country' => 'vn',
                'shop_id' => '100',
                'item_id' => (string) (2000 + $i),
                'product_name' => "Sản phẩm gần đây {$i}",
                'raw_input' => "https://shopee.vn/product/100/200{$i}",
                'clean_landing_url' => "https://shopee.vn/product/100/200{$i}",
                'affiliate_link' => "https://s.shopee.vn/an_redir?origin_link=https%3A%2F%2Fshopee.vn%2Fproduct%2F100%2F200{$i}&affiliate_id=17312345678",
                'source' => ConvertedLink::SOURCE_WEB,
                'cashback_rate_snapshot' => 70,
            ]);
        }

        $recentHtml = $this->actingAs($user)->get(route('converter.recent'))->assertOk()->getContent();
        $this->assertStringContainsString('Sản phẩm gần đây 5', $recentHtml);
        $this->assertStringContainsString('Sản phẩm gần đây 3', $recentHtml);
        $this->assertStringNotContainsString('Sản phẩm gần đây 1', $recentHtml);
    }

    public function test_cashback_tracking_and_shopee_settings_take_effect(): void
    {
        config(['shopee.affiliate_id' => null]);

        $setting = AppSetting::current(fresh: true);
        $setting->applySectionPayload('cashback', [
            'default_cashback_rate' => 80,
            'default_sub2_campaign' => 'tet2027',
            'default_sub3_source' => 'portal',
        ]);
        $setting->applySectionPayload('shopee', [
            'shopee_fallback_affiliate_id' => '17399988877',
            'addlivetag_data_base_url' => 'https://custom-data.example.test/',
            'addlivetag_api_base_url' => 'https://custom-api.example.test/v1/',
        ]);

        $service = app(ShopeeAffiliateService::class);
        $result = $service->convertForUser('https://shopee.vn/product/12345/67890');

        $this->assertSame('17399988877', $result['affiliate_id']);
        $this->assertSame('guest-tet2027-portal-c'.$result['converted_link_id'], $result['sub_id']);

        $client = app(AddLiveTagClient::class);
        $this->assertSame('https://custom-data.example.test', $client->dataBaseUrl());
        $this->assertSame('https://custom-api.example.test/v1', $client->apiBaseUrl());
    }

    public function test_withdrawal_transfer_prefix_otp_limits_and_telegram_notification_toggles_apply(): void
    {
        Queue::fake();

        $setting = AppSetting::current(fresh: true);
        $setting->applySectionPayload('withdrawals', [
            'bank_transfer_prefix' => 'HTPRO',
            'withdrawal_otp_ttl_minutes' => 8,
            'withdrawal_otp_max_attempts' => 4,
            'withdrawal_otp_resend_cooldown_seconds' => 30,
            'withdrawal_otp_hourly_limit' => 2,
            'withdrawal_confirmation_ttl_minutes' => 12,
        ]);
        $setting->applySectionPayload('telegram', [
            'telegram_notify_admin_withdrawal' => false,
            'telegram_notify_user_withdrawal' => false,
            'telegram_notify_user_unlock' => false,
        ]);

        $admin = User::factory()->create(['is_admin' => true, 'telegram_id' => 900001]);
        $member = User::factory()->create([
            'available_balance' => 150000,
            'pending_balance' => 30000,
            'telegram_id' => 900002,
            'bank_code' => 'VCB',
            'bank_account_number' => '0123456789',
            'bank_account_name' => 'NGUYEN VAN A',
        ]);

        $walletService = app(WalletService::class);
        $withdrawal = $walletService->createWithdrawal($member, 100000);

        $this->assertMatchesRegularExpression('/^HTPRO[0-9]{10}$/', $withdrawal->transfer_code);

        // Unlock order also suppresses Telegram when toggle is off.
        $order = CashbackOrder::create([
            'unique_item_key' => 'unlock-toggle-1',
            'user_id' => $member->id,
            'order_id' => 'ORD-TOGGLE-1',
            'item_id' => '12345',
            'shopee_status' => 'Completed',
            'payout_status' => CashbackOrder::PAYOUT_READY,
            'commission_certainty' => CashbackOrder::CERTAINTY_CONFIRMED,
            'cashback_amount_vnd' => 30000,
            'unlocked_amount_vnd' => 0,
        ]);
        $this->assertTrue($walletService->unlockOrder($order, $admin));

        Queue::assertNotPushed(SendTelegramMessageJob::class);

        // Hourly OTP limit from DB (2) is enforced by TelegramOtpRateLimit.
        $rateLimiter = app(TelegramOtpRateLimit::class);
        $rateLimiter->reserve('test-otp', $member->id);
        $this->travel(31)->seconds();
        $rateLimiter->reserve('test-otp', $member->id);
        $this->travel(31)->seconds();

        $this->expectException(ValidationException::class);
        $rateLimiter->reserve('test-otp', $member->id);
    }

    public function test_voucher_db_false_overrides_env_true_and_freshness_settings_apply(): void
    {
        $this->freezeTime();
        config(['vouchers.accesstrade_token' => null, 'vouchers.addlivetag_enabled' => true]);

        $sync = app(VoucherSyncService::class);
        // Before admin explicitly saves vouchers section, env=true is respected.
        $this->assertSame(['addlivetag'], $sync->enabledSources());

        // Admin explicitly disables addlivetag in settings -> DB false wins over env=true!
        $setting = AppSetting::current(fresh: true);
        $setting->applySectionPayload('vouchers', [
            'addlivetag_vouchers_enabled' => false,
            'voucher_fresh_minutes' => 15,
            'voucher_retention_hours' => 6,
        ]);

        $this->assertSame([], $sync->enabledSources());

        // Re-enable and verify custom freshness window (15 minutes).
        $setting->applySectionPayload('vouchers', ['addlivetag_vouchers_enabled' => true]);
        VoucherFeed::create([
            'source' => 'addlivetag',
            'synced_at' => now()->subMinutes(20),
            'items' => [['id' => 'alt:1', 'code' => 'TEST15', 'title' => 'Mã Shopee']],
        ]);

        $snapshot = app(VoucherCatalog::class)->snapshot($sync);
        $this->assertTrue($snapshot['sources'][0]['stale']);
    }

    public function test_seo_analytics_and_ai_settings_override_config_defaults(): void
    {
        config([
            'internal-analytics.enabled' => true,
            'seo.ga4_enabled' => false,
            'seo.ga4_measurement_id' => null,
            'seo.google_reporting_enabled' => false,
        ]);

        $setting = AppSetting::current(fresh: true);
        $setting->applySectionPayload('seo', [
            'seo_origin' => 'https://custom-seo.example.com',
            'seo_google_verification' => 'google-verify-db',
            'seo_bing_verification' => 'bing-verify-db',
            'seo_indexnow_key' => 'indexnowkey12345',
            'seo_product_freshness_days' => 14,
        ]);
        $setting->applySectionPayload('analytics', [
            'internal_analytics_enabled' => false,
            'ga4_enabled' => true,
            'ga4_measurement_id' => 'G-CUSTOM1234',
            'seo_google_reporting_enabled' => true,
            'seo_gsc_property' => 'sc-domain:custom-seo.example.com',
            'seo_ga4_property_id' => '123456789',
        ]);
        $setting->applySectionPayload('ai', [
            'seo_openrouter_key' => 'sk-or-custom',
            'seo_openrouter_model' => 'vendor/text:free',
            'seo_openrouter_daily_limit' => 2,
            'seo_openrouter_max_tokens' => 2200,
            'seo_openrouter_system_prompt' => 'Custom system prompt cho {brand}.',
        ]);
        $setting->applySectionPayload('general', ['seo_site_name' => 'BrandAI']);

        // Internal analytics DB false wins over config true.
        $request = Request::create('https://custom-seo.example.com/', 'GET', server: ['HTTP_USER_AGENT' => 'Mozilla/5.0']);
        $this->assertFalse(app(InternalAnalyticsService::class)->eligible($request));

        // SeoManager consumes dynamic origin, IndexNow key, and GA4 ID.
        $this->app->detectEnvironment(static fn (): string => 'production');
        $seo = app(SeoManager::class);
        $this->assertSame('https://custom-seo.example.com', $seo->origin());
        $this->assertSame('indexnowkey12345', $seo->indexNowKey());
        $this->assertSame('G-CUSTOM1234', $seo->analyticsId($request));

        // ProductSeoSnapshot respects 14-day freshness window.
        $snapshot = ProductSeoSnapshot::create([
            'item_id' => '123456789',
            'shop_id' => '98765',
            'slug' => 'san-pham-test',
            'name' => 'Sản phẩm test độ tươi',
            'price_points' => [
                now()->subDays(12)->toDateString() => 120000,
                now()->subDays(10)->toDateString() => 100000,
            ],
            'observed_at' => now()->subDays(10),
        ]);
        $this->assertTrue($snapshot->isEligibleForSeo());

        // OpenRouterSeo uses custom max_tokens & system prompt with {brand} substitution.
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        ArticleCategory::query()->create(['slug' => 'lich-su-gia', 'name' => 'Lịch sử giá']);
        $body = "## Hướng dẫn\n\n".str_repeat('Nội dung hướng dẫn kiểm tra giá sản phẩm minh bạch. ', 20);
        Http::preventStrayRequests();
        Http::fake(['https://openrouter.ai/api/v1/chat/completions' => Http::response(['choices' => [['message' => ['content' => json_encode([
            'title' => 'Bài viết AI kiểm thử',
            'summary' => 'Tóm tắt AI.',
            'body' => $body,
            'seo_title' => 'SEO AI',
            'seo_description' => 'Mô tả SEO AI.',
        ], JSON_THROW_ON_ERROR)]]]])]);

        app(OpenRouterSeo::class)->generate('check giá sản phẩm');
        Http::assertSent(static fn ($req): bool => $req['max_tokens'] === 2200
            && ($req['messages'][0]['content'] ?? '') === 'Custom system prompt cho BrandAI.');

        // GoogleSeoReporting checks enabled flag without throwing when credential file absent.
        $this->assertFalse(app(GoogleSeoReporting::class)->configured('gsc'));
    }

    public function test_security_step_up_privacy_due_days_and_telegram_token_ttl_apply(): void
    {
        $this->freezeTime();

        $setting = AppSetting::current(fresh: true);
        $setting->applySectionPayload('security', [
            'auth_require_verified_account' => true,
            'admin_step_up_proof_minutes' => 25,
            'admin_step_up_max_failures' => 3,
            'admin_step_up_throttle_minutes' => 20,
            'admin_notifications_polling_seconds' => 120,
            'admin_notify_new_member' => false,
            'admin_notify_failed_job' => false,
            'privacy_response_due_days' => 7,
        ]);
        $setting->applySectionPayload('telegram', [
            'telegram_link_token_ttl_minutes' => 30,
        ]);

        $member = User::factory()->create(['google_id' => null, 'telegram_id' => null]);
        $this->assertTrue(AuthPolicy::verificationRequired($member));
        $this->assertSame(25, AdminStepUp::proofMinutes());
        $this->assertSame(3, AdminStepUp::maxFailures());
        $this->assertSame(20, AdminStepUp::throttleMinutes());
        $this->assertStringContainsString('20 phút', AdminStepUp::throttleMessage());

        // PrivacyRequest uses configured 7-day due target.
        $privacyRequest = PrivacyRequest::submit($member, 'access', 'Xin bản sao dữ liệu cá nhân.');
        $this->assertSame(now()->addDays(7)->toDateTimeString(), $privacyRequest->response_due_at->toDateTimeString());

        // TelegramLinkToken::issue uses configured 30-minute TTL when omitted.
        $token = TelegramLinkToken::issue($member, TelegramLinkToken::PURPOSE_MAGIC_LOGIN);
        $this->assertSame(now()->addMinutes(30)->toDateTimeString(), $token->expires_at->toDateTimeString());

        // Admin notification for new member is suppressed when disabled.
        $admin = User::factory()->create(['is_admin' => true]);
        User::factory()->create(['is_admin' => false]);
        $this->assertSame(0, $admin->notifications()->count());
    }

    public function test_security_section_rejects_disabling_both_step_up_methods(): void
    {
        $this->expectException(ValidationException::class);

        AppSetting::current(fresh: true)->applySectionPayload('security', [
            'google_step_up_enabled' => false,
            'telegram_step_up_enabled' => false,
        ]);
    }
}
