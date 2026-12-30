<?php

namespace App\Services;

use App\Exceptions\ShopeeLinkException;
use App\Models\AffiliateAccount;
use App\Models\AppSetting;
use App\Models\ConvertedLink;
use App\Models\User;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class ShopeeAffiliateService
{
    private const URL_IN_TEXT_PATTERN = '/https?:\/\/[^\s<>"\'`]+/i';

    private const BULK_URL_PATTERN = '/(?:https?:\/\/[^\s<>"\'`]+|(?<![\/\w@])(?:(?:www\.|m\.|s\.)?shopee\.[a-z.]+|(?:[a-z]{2}\.)?shp\.ee|shope\.ee|shopee\.ee)\/[^\s<>"\'`]+)/i';

    private const SUB_PART_PATTERN = '/^[a-zA-Z0-9_]*$/';

    private const AFFILIATE_ID_PATTERN = '/^\d{5,20}$/';

    private const SHORT_RESOLVE_CACHE_SECONDS = 300;

    /** @var list<string> Non-web channel labels used for random sub3 tracking. */
    public const TRACKING_CHANNELS = [
        'messenger',
        'threads',
        'facebook',
        'instagram',
        'zalo',
        'tiktok',
        'youtube',
    ];

    /** @var array<string, array{storefront: string, redir: string, label: string}> */
    private array $countries;

    /** @var array<string, string> */
    private array $storefrontToCountry = [];

    /** @var array<string, true> */
    private array $shortHosts = [
        'shp.ee' => true,
        'shope.ee' => true,
        'shopee.ee' => true,
    ];

    /** @var array<string, true> */
    private array $allowedHosts = [
        'shp.ee' => true,
        'shope.ee' => true,
        'shopee.ee' => true,
    ];

    public function __construct()
    {
        $this->countries = config('shopee.countries', []);

        foreach ($this->countries as $code => $cfg) {
            $storefront = strtolower($cfg['storefront']);
            foreach ([$storefront, "www.{$storefront}", "m.{$storefront}"] as $host) {
                $this->storefrontToCountry[$host] = $code;
                $this->allowedHosts[$host] = true;
            }

            foreach (["s.{$storefront}", "{$code}.shp.ee"] as $shortHost) {
                $this->shortHosts[$shortHost] = true;
                $this->allowedHosts[$shortHost] = true;
            }
        }
    }

    public function isShopeeUrl(string $rawUrl): bool
    {
        $candidate = preg_match('/^https?:\/\//i', $rawUrl) ? $rawUrl : 'https://'.$rawUrl;
        $parts = parse_url($candidate);

        if (! is_array($parts) || empty($parts['host'])) {
            return false;
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        if ($scheme !== 'https' && $scheme !== 'http') {
            return false;
        }

        return isset($this->allowedHosts[strtolower($parts['host'])]);
    }

    public function extractUrl(string $rawInput): string
    {
        $trimmed = trim($rawInput);
        if ($trimmed === '') {
            throw new ShopeeLinkException('Vui lòng dán link sản phẩm Shopee.', 'EMPTY_INPUT');
        }

        if (preg_match(self::URL_IN_TEXT_PATTERN, $trimmed, $matches)) {
            return rtrim($matches[0], '),.;!?');
        }

        // Allow pasting without scheme like "shopee.vn/product/123/456"
        if (preg_match('/^(?:www\.|m\.|s\.)?shopee\.[a-z.]+\/|^(?:[a-z]{2}\.)?shp\.ee\//i', $trimmed)) {
            $token = preg_split('/\s+/', $trimmed)[0] ?? '';

            return 'https://'.rtrim($token, '),.;!?');
        }

        throw new ShopeeLinkException('Không tìm thấy URL hợp lệ trong nội dung đã dán.', 'NO_URL');
    }

    /**
     * Parses and cleans a Shopee product URL into canonical https://shopee.<domain>/product/<shop_id>/<item_id>.
     * Returns null if the URL is a valid Shopee short link that still requires redirect resolution.
     *
     * @return array{country: string, shop_id: string, item_id: string, clean_landing_url: string}|null
     */
    public function parseCleanProductUrl(string $rawUrl): ?array
    {
        $parts = $this->unwrapKnownRedirect($this->parseAllowedUrl($rawUrl));
        $host = strtolower($parts['host']);
        $country = $this->storefrontToCountry[$host] ?? null;

        if ($country === null) {
            if (isset($this->shortHosts[$host])) {
                return null;
            }

            throw new ShopeeLinkException("Domain \"{$host}\" không được hỗ trợ.", 'UNSUPPORTED_DOMAIN');
        }

        $path = $parts['path'] ?? '/';
        $matched = preg_match('/-i\.([1-9]\d{0,19})\.([1-9]\d{0,19})(?:\/|$)/', $path, $m)
            || preg_match('/^\/(?:universal-link\/)?(?:product|opaanlp)\/([1-9]\d{0,19})\/([1-9]\d{0,19})(?:\/|$)/i', $path, $m);

        if (! $matched) {
            if (preg_match('/-i\.\d+\.\d+|^\/(?:universal-link\/)?(?:product|opaanlp)\/\d+\/\d+/i', $path) === 1) {
                throw new ShopeeLinkException(
                    'Mã sản phẩm Shopee (shop_id/item_id) không hợp lệ (mỗi mã từ 1 đến 20 chữ số, không bắt đầu bằng 0).',
                    'INVALID_PRODUCT_URL'
                );
            }

            throw new ShopeeLinkException(
                'Link này không phải link sản phẩm Shopee (cần dạng shopee.vn/...-i.shop_id.item_id hoặc shopee.vn/product/shop_id/item_id).',
                'NOT_PRODUCT_URL'
            );
        }

        [, $shopId, $itemId] = $m;
        $storefront = $this->countries[$country]['storefront'];
        $slugName = app(ShopeeProductMetadataService::class)->extractNameFromSlugUrl($this->rebuildUrl($parts));

        return [
            'country' => $country,
            'shop_id' => $shopId,
            'item_id' => $itemId,
            'clean_landing_url' => "https://{$storefront}/product/{$shopId}/{$itemId}",
            'product_slug_name' => $slugName,
        ];
    }

    /**
     * Resolves Shopee short links hop-by-hop while enforcing the Shopee host allowlist on every hop (anti-SSRF).
     *
     * @return array{country: string, shop_id: string, item_id: string, clean_landing_url: string, was_short_link: bool}
     */
    public function resolveUrl(string $rawUrl): array
    {
        $unwrapped = $this->unwrapKnownRedirect($this->parseAllowedUrl($rawUrl));
        $currentUrl = $this->rebuildUrl($unwrapped);

        $direct = $this->parseCleanProductUrl($currentUrl);
        if ($direct !== null) {
            return [...$direct, 'was_short_link' => false];
        }

        $cacheKey = 'shopee.short_resolve.v1.'.hash('sha256', $currentUrl);
        $cached = Cache::get($cacheKey);
        if (is_array($cached) && isset($cached['country'], $cached['shop_id'], $cached['item_id'], $cached['clean_landing_url'])) {
            return [...$cached, 'was_short_link' => true];
        }

        $settings = AppSetting::current();
        $maxHops = $settings->effectiveShopeeMaxRedirectHops();
        $timeout = $settings->effectiveShopeeResolveTimeoutSeconds();

        for ($hop = 0; $hop < $maxHops; $hop++) {
            try {
                $response = Http::withoutRedirecting()
                    ->timeout($timeout)
                    ->withHeaders([
                        'User-Agent' => 'Mozilla/5.0 (compatible; ShopeeAffConverter/1.0)',
                        'Accept' => 'text/html,application/xhtml+xml,*/*;q=0.8',
                    ])
                    ->get($currentUrl);
            } catch (ConnectionException) {
                throw new ShopeeLinkException('Không thể kết nối hoặc quá thời gian giải mã link rút gọn Shopee.', 'RESOLVE_FAILED');
            }

            $status = $response->status();
            $location = $response->header('Location');

            if ($status >= 300 && $status < 400 && is_string($location) && $location !== '') {
                $nextUrl = $this->resolveRelativeUrl($location, $currentUrl);
                $nextParts = $this->unwrapKnownRedirect($this->parseAllowedUrl($nextUrl));
                $nextUrlClean = $this->rebuildUrl($nextParts);

                $parsed = $this->parseCleanProductUrl($nextUrlClean);
                if ($parsed !== null) {
                    $result = [...$parsed, 'was_short_link' => true];
                    Cache::put($cacheKey, $result, self::SHORT_RESOLVE_CACHE_SECONDS);

                    return $result;
                }

                $currentUrl = $nextUrlClean;

                continue;
            }

            if ($status >= 200 && $status < 300) {
                $fromHtml = $this->extractProductUrlFromHtml(substr($response->body(), 0, 32768));
                if ($fromHtml !== null) {
                    $result = [...$fromHtml, 'was_short_link' => true];
                    Cache::put($cacheKey, $result, self::SHORT_RESOLVE_CACHE_SECONDS);

                    return $result;
                }
            }

            throw new ShopeeLinkException(
                'Không giải mã được link rút gọn này sang trang sản phẩm Shopee (có thể link đã hết hạn hoặc không phải link sản phẩm).',
                'UNRESOLVABLE_SHORT_LINK'
            );
        }

        throw new ShopeeLinkException('Link rút gọn chuyển hướng quá nhiều lần.', 'TOO_MANY_REDIRECTS');
    }

    public function configuredTrackingChannel(?string $preferred = null): ?string
    {
        $clean = strtolower(preg_replace('/[^a-zA-Z0-9_]/', '', trim((string) ($preferred ?? ''))) ?? '');

        if ($clean === '' || $clean === 'web') {
            return null;
        }

        return substr($clean, 0, 32);
    }

    public function resolveTrackingChannel(?string $preferred = null): string
    {
        $configured = $this->configuredTrackingChannel($preferred);
        if ($configured !== null) {
            return $configured;
        }

        return self::TRACKING_CHANNELS[random_int(0, count(self::TRACKING_CHANNELS) - 1)];
    }

    private function resolveChannelForAccount(?AffiliateAccount $account, AppSetting $settings): string
    {
        return $this->resolveTrackingChannel(
            $this->configuredTrackingChannel($account?->default_sub3) ?? $settings->effectiveDefaultSub3Source()
        );
    }

    /**
     * @param  array<int, string|null>  $subIds
     */
    public function formatSubId(array $subIds = []): string
    {
        if (count($subIds) > 5) {
            throw new ShopeeLinkException('sub_id chỉ hỗ trợ tối đa 5 vị trí (sub1 đến sub5).', 'INVALID_SUB_ID');
        }

        $parts = [];
        foreach (array_values($subIds) as $index => $raw) {
            $val = trim((string) ($raw ?? ''));
            if (str_contains($val, '-')) {
                $slot = $index + 1;
                throw new ShopeeLinkException("sub{$slot} không được chứa dấu \"-\" bên trong.", 'INVALID_SUB_ID');
            }
            if (! preg_match(self::SUB_PART_PATTERN, $val)) {
                $slot = $index + 1;
                throw new ShopeeLinkException("sub{$slot} chỉ nên dùng chữ không dấu, số và dấu gạch dưới (_).", 'INVALID_SUB_ID');
            }
            if (strlen($val) > 50) {
                $slot = $index + 1;
                throw new ShopeeLinkException("sub{$slot} tối đa 50 ký tự.", 'INVALID_SUB_ID');
            }
            $parts[] = $val;
        }

        // Preserve empty middle slots for positional tracking; drop trailing empty slots.
        while ($parts !== [] && end($parts) === '') {
            array_pop($parts);
        }

        $subId = implode('-', $parts);
        if (strlen($subId) > 255) {
            throw new ShopeeLinkException('Tổng sub_id tối đa 255 ký tự.', 'INVALID_SUB_ID');
        }

        return $subId;
    }

    /**
     * Splits a combined Shopee sub_id string (e.g. "u12-cb-web-c55-note") into positional sub1..sub5.
     *
     * @return array{sub1: ?string, sub2: ?string, sub3: ?string, sub4: ?string, sub5: ?string}
     */
    public static function parseSubIds(?string $subId): array
    {
        $parts = $subId !== null && trim($subId) !== ''
            ? explode('-', trim($subId), 5)
            : [];

        $result = [];
        for ($i = 0; $i < 5; $i++) {
            $val = isset($parts[$i]) ? trim($parts[$i]) : '';
            $result['sub'.($i + 1)] = $val !== '' ? $val : null;
        }

        return $result;
    }

    public function validateAffiliateId(?string $affiliateId): string
    {
        $id = trim((string) ($affiliateId ?? ''));
        if (! preg_match(self::AFFILIATE_ID_PATTERN, $id)) {
            throw new ShopeeLinkException(
                'Affiliate ID không hợp lệ (chỉ gồm chữ số, từ 5 đến 20 số). Sai/thiếu affiliate_id sẽ không ghi nhận hoa hồng.',
                'INVALID_AFFILIATE_ID'
            );
        }

        return $id;
    }

    /**
     * Pure synchronous an_redir builder (Step 1 -> Step 4 of 2026 spec).
     *
     * @param  array<int, string|null>  $subIds
     * @return array{country: string, shop_id: string, item_id: string, clean_landing_url: string, affiliate_id: string, sub_id: string, affiliate_link: string}
     */
    public function buildAffiliateLink(string $originUrl, ?string $affiliateId, array $subIds = []): array
    {
        $affId = $this->validateAffiliateId($affiliateId);
        $parsed = $this->parseCleanProductUrl($originUrl);

        if ($parsed === null) {
            throw new ShopeeLinkException(
                'Không được đưa link rút gọn vào origin_link — hãy giải mã sang link sản phẩm sạch trước.',
                'SHORT_URL_NOT_ALLOWED'
            );
        }

        $subId = $this->formatSubId($subIds);
        $redirBase = $this->countries[$parsed['country']]['redir'];
        $encodedLanding = rawurlencode($parsed['clean_landing_url']);

        $affiliateLink = "{$redirBase}?origin_link={$encodedLanding}&affiliate_id={$affId}";
        if ($subId !== '') {
            $affiliateLink .= '&sub_id='.rawurlencode($subId);
        }

        return [
            ...$parsed,
            'affiliate_id' => $affId,
            'sub_id' => $subId,
            'affiliate_link' => $affiliateLink,
        ];
    }

    /**
     * Wraps a general Shopee campaign/shop URL (e.g., https://shopee.vn/m/...) with an_redir tracking.
     * Rejects non-HTTPS or non-Shopee URLs (returns ''), resolves Shopee short links to product URLs first,
     * and returns the validated Shopee URL unwrapped when no affiliate account is configured.
     */
    public function buildGeneralAffiliateUrl(
        string $targetUrl,
        ?User $user = null,
        string $campaign = 'voucher_hub',
    ): string {
        $trimmed = trim($targetUrl);
        if ($trimmed === '') {
            return '';
        }

        $rawParts = parse_url($trimmed);
        if (! is_array($rawParts)
            || strtolower((string) ($rawParts['scheme'] ?? '')) !== 'https'
            || empty($rawParts['host'])
            || isset($rawParts['user'])
            || isset($rawParts['pass'])
            || isset($rawParts['port'])) {
            Log::warning('Rejected outbound offer URL with invalid scheme or authority.', [
                'host' => is_array($rawParts) ? (string) ($rawParts['host'] ?? '') : '',
            ]);

            return '';
        }

        try {
            $parts = $this->parseAllowedUrl($trimmed);
            $host = strtolower($parts['host']);
            if (isset($this->shortHosts[$host])) {
                // Resolved below after the affiliate account is verified so we fail fast on misconfiguration.
                $country = null;
                $cleanUrl = '';
            } else {
                $country = $this->storefrontToCountry[$host] ?? null;
                if ($country === null) {
                    throw new ShopeeLinkException("Domain \"{$host}\" không thuộc storefront Shopee được hỗ trợ.", 'UNSUPPORTED_DOMAIN');
                }
                $storefront = $this->countries[$country]['storefront'];
                $path = $parts['path'] ?? '/';
                $query = $this->sanitizeGeneralQuery($parts['query'] ?? '');
                $cleanUrl = "https://{$storefront}{$path}".($query !== '' ? '?'.$query : '');
            }
        } catch (ShopeeLinkException) {
            Log::warning('Rejected outbound offer URL outside the Shopee allowlist.', [
                'host' => strtolower((string) ($rawParts['host'] ?? '')),
            ]);

            return '';
        }

        try {
            $resolvedAccount = $this->resolveActiveAffiliateAccount();
        } catch (ShopeeLinkException) {
            $this->alertMissingAffiliateConfiguration();

            return '';
        }

        if ($country === null) {
            try {
                $resolved = $this->resolveUrl($trimmed);
                $country = $resolved['country'];
                $cleanUrl = $resolved['clean_landing_url'];
            } catch (ShopeeLinkException) {
                Log::warning('Rejected unresolvable Shopee short offer URL.', [
                    'host' => strtolower((string) ($rawParts['host'] ?? '')),
                ]);

                return '';
            }
        }

        $settings = AppSetting::current();
        $sub1 = $user !== null ? $user->attribution_code : 'guest';
        $rawCampaign = trim($campaign);

        if ($rawCampaign === '' || $rawCampaign === ConvertedLink::SOURCE_WEB || $rawCampaign === ConvertedLink::SOURCE_TELEGRAM) {
            $sub2 = $this->accountDefaultSub2($resolvedAccount['account'], $settings);
            $sub3 = $rawCampaign === ConvertedLink::SOURCE_TELEGRAM
                ? ConvertedLink::SOURCE_TELEGRAM
                : $this->resolveChannelForAccount($resolvedAccount['account'], $settings);
        } else {
            $sanitizedCampaign = preg_replace('/[^a-zA-Z0-9_]/', '', $rawCampaign) ?? '';
            $sub2 = $sanitizedCampaign !== ''
                ? substr($sanitizedCampaign, 0, 32)
                : $this->accountDefaultSub2($resolvedAccount['account'], $settings);
            $sub3 = $this->resolveChannelForAccount($resolvedAccount['account'], $settings);
        }

        try {
            $subId = $this->formatSubId([$sub1, $sub2, $sub3]);
        } catch (ShopeeLinkException) {
            Log::warning('Rejected outbound offer link with invalid tracking sub_id.', [
                'account_id' => $resolvedAccount['account']?->id,
            ]);

            return '';
        }
        $redirBase = $this->countries[$country]['redir'];
        $url = "{$redirBase}?origin_link=".rawurlencode($cleanUrl).'&affiliate_id='.$resolvedAccount['affiliate_id'];

        return $subId !== '' ? $url.'&sub_id='.rawurlencode($subId) : $url;
    }

    private function accountDefaultSub2(?AffiliateAccount $account, AppSetting $settings): string
    {
        $stored = trim((string) ($account?->default_sub2 ?? ''));

        return $stored !== '' ? substr($stored, 0, 50) : $settings->effectiveDefaultSub2Campaign();
    }

    private function alertMissingAffiliateConfiguration(): void
    {
        if (! Cache::add('shopee.affiliate.missing_alerted', true, now()->addHour())) {
            return;
        }

        Log::warning('Shopee affiliate account is not configured; outbound offer links are hidden.');

        try {
            app(AdminNotificationService::class)->send(
                'Thiếu cấu hình Affiliate Shopee',
                'Chưa có AffiliateAccount đang hoạt động hoặc affiliate ID dự phòng. Link ưu đãi và voucher đang bị ẩn để tránh mất hoa hồng.',
                'warning',
                route('filament.admin.resources.affiliate-accounts.index'),
                'shopee-missing-affiliate-configuration',
            );
        } catch (\Throwable) {
            Log::warning('Could not queue missing-affiliate admin notification.');
        }
    }

    private function sanitizeGeneralQuery(string $query): string
    {
        if ($query === '') {
            return '';
        }

        parse_str($query, $params);
        $blocked = ['redir', 'url', 'origin_link', 'affiliate_id', 'sub_id', 'utm_source', 'utm_content', 'utm_medium', 'utm_campaign'];
        $safe = [];
        foreach ($params as $key => $value) {
            if (! is_string($key) || ! is_scalar($value) || preg_match('/^[A-Za-z0-9_.-]{1,64}$/D', $key) !== 1) {
                continue;
            }
            if (in_array(strtolower($key), $blocked, true)) {
                continue;
            }
            $safe[$key] = (string) $value;
        }

        return $safe === [] ? '' : http_build_query($safe, '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * End-to-end conversion accepting pasted share text, dirty UTM links, universal-links, or short links.
     *
     * @param  array<int, string|null>  $subIds
     * @return array{country: string, shop_id: string, item_id: string, clean_landing_url: string, affiliate_id: string, sub_id: string, affiliate_link: string, was_short_link: bool}
     */
    public function convert(string $input, ?string $affiliateId, array $subIds = []): array
    {
        $affId = $this->validateAffiliateId($affiliateId);
        $this->formatSubId($subIds); // Fail fast before any outbound HTTP request.

        $extractedUrl = $this->extractUrl($input);
        $resolved = $this->resolveUrl($extractedUrl);
        $built = $this->buildAffiliateLink($resolved['clean_landing_url'], $affId, $subIds);

        return [
            ...$built,
            'was_short_link' => $resolved['was_short_link'],
        ];
    }

    /**
     * Resolves the server-locked active AffiliateAccount or configured fallback affiliate ID.
     * `$adminOverrideAffiliateId` is only for authenticated admin input and is never used as a
     * server fallback when an active account or configured fallback exists.
     *
     * @return array{account: ?AffiliateAccount, affiliate_id: string}
     */
    public function resolveActiveAffiliateAccount(?string $adminOverrideAffiliateId = null): array
    {
        $activeAccount = AffiliateAccount::active();
        $configuredFallback = AppSetting::current()->effectiveShopeeFallbackAffiliateId();

        $affiliateId = $activeAccount?->affiliate_id
            ?? ($configuredFallback ?? $adminOverrideAffiliateId);

        if ($affiliateId === null || trim($affiliateId) === '') {
            throw new ShopeeLinkException(
                'Chưa cấu hình Shopee Affiliate ID đang hoạt động. Vui lòng liên hệ quản trị viên.',
                'INVALID_AFFILIATE_ID'
            );
        }

        return [
            'account' => $activeAccount,
            'affiliate_id' => $this->validateAffiliateId($affiliateId),
        ];
    }

    /**
     * Resolves product metadata and cashback without persisting a link or calling a shortlink worker.
     * Used to paint product/cashback details while the official shortlink is still being created.
     *
     * @return array<string, mixed>
     */
    public function previewForUser(
        string $input,
        ?User $user = null,
        ?string $fallbackAffiliateId = null,
    ): array {
        $resolvedAccount = $this->resolveActiveAffiliateAccount($fallbackAffiliateId);
        $settings = AppSetting::current();
        $rateSnapshot = $user !== null
            ? $user->effectiveCashbackRate($settings)
            : (int) $settings->default_cashback_rate;

        $extractedUrl = $this->extractUrl($input);
        $resolved = $this->resolveUrl($extractedUrl);
        $metadata = app(ShopeeProductMetadataService::class)->resolveMetadata(
            country: $resolved['country'],
            shopId: $resolved['shop_id'],
            itemId: $resolved['item_id'],
            slugName: $resolved['product_slug_name'] ?? null,
            rawInput: $input,
            userCashbackRate: $rateSnapshot,
        );

        return [
            ...$resolved,
            ...$metadata,
            'affiliate_id' => $resolvedAccount['affiliate_id'],
            'cashback_rate_snapshot' => $rateSnapshot,
            'source' => ConvertedLink::SOURCE_WEB,
        ];
    }

    /**
     * Converts a Shopee link for a user (or guest), locking cashback_rate_snapshot and assigning
     * 5-slot tracking sub_id: opaque member and link codes for authenticated users; guest links retain their existing format.
     *
     * @return array{
     *     country: string,
     *     shop_id: string,
     *     item_id: string,
     *     clean_landing_url: string,
     *     affiliate_id: string,
     *     sub_id: string,
     *     affiliate_link: string,
     *     short_code: ?string,
     *     short_link: ?string,
     *     share_link: string,
     *     is_short_affiliate_link: bool,
     *     was_short_link: bool,
     *     source: string,
     *     cashback_rate_snapshot: int,
     *     converted_link_id: int,
     *     converted_link: ConvertedLink
     * }
     */
    public function convertForUser(
        string $input,
        ?User $user = null,
        string $source = ConvertedLink::SOURCE_WEB,
        ?string $campaign = null,
        ?string $sub5 = null,
        ?string $fallbackAffiliateId = null,
    ): array {
        $resolvedAccount = $this->resolveActiveAffiliateAccount($fallbackAffiliateId);
        $activeAccount = $resolvedAccount['account'];
        $affiliateId = $resolvedAccount['affiliate_id'];

        $safeSource = in_array($source, [ConvertedLink::SOURCE_WEB, ConvertedLink::SOURCE_TELEGRAM], true)
            ? $source
            : ConvertedLink::SOURCE_WEB;

        $settings = AppSetting::current();

        $sub1 = $user !== null ? $user->attribution_code : 'guest';
        $sub2 = $campaign !== null && trim($campaign) !== ''
            ? trim($campaign)
            : $this->accountDefaultSub2($activeAccount, $settings);
        $sub3 = $safeSource === ConvertedLink::SOURCE_WEB
            ? $this->resolveChannelForAccount($activeAccount, $settings)
            : $safeSource;
        $sub5Val = trim((string) ($sub5 ?? ''));

        // Fail fast before outbound HTTP redirect resolution.
        $this->formatSubId([$sub1, $sub2, $sub3, 'c0', $sub5Val]);

        $extractedUrl = $this->extractUrl($input);
        $resolved = $this->resolveUrl($extractedUrl);

        $rateSnapshot = $user !== null
            ? $user->effectiveCashbackRate($settings)
            : (int) $settings->default_cashback_rate;

        $metadata = app(ShopeeProductMetadataService::class)->resolveMetadata(
            country: $resolved['country'],
            shopId: $resolved['shop_id'],
            itemId: $resolved['item_id'],
            slugName: $resolved['product_slug_name'] ?? null,
            rawInput: $input,
            userCashbackRate: $rateSnapshot,
            cachedAccountOfferOnly: true,
        );

        $preliminary = $this->buildAffiliateLink(
            $resolved['clean_landing_url'],
            $affiliateId,
            [$sub1, $sub2, $sub3, '', $sub5Val]
        );

        /** @var array{converted_link: ConvertedLink, built: array{country: string, shop_id: string, item_id: string, clean_landing_url: string, affiliate_id: string, sub_id: string, affiliate_link: string}} $persisted */
        $persisted = DB::transaction(function () use (
            $user,
            $activeAccount,
            $affiliateId,
            $resolved,
            $metadata,
            $preliminary,
            $safeSource,
            $rateSnapshot,
            $sub1,
            $sub2,
            $sub3,
            $sub5Val
        ): array {
            $convertedLink = ConvertedLink::create([
                'user_id' => $user?->id,
                'affiliate_account_id' => $activeAccount?->id,
                'affiliate_id' => $affiliateId,
                'country' => $resolved['country'],
                'shop_id' => $resolved['shop_id'],
                'item_id' => $resolved['item_id'],
                'product_name' => $metadata['product_name'],
                'product_image' => $metadata['product_image'],
                'product_price_vnd' => $metadata['product_price_vnd'],
                'product_rating' => $metadata['product_rating'],
                'product_sales' => $metadata['product_sales'],
                'shop_name' => $metadata['shop_name'],
                'category_name' => $metadata['category_name'] ?? null,
                'estimated_commission_rate' => $metadata['estimated_commission_rate'],
                'is_xtra' => (bool) ($metadata['is_xtra'] ?? false),
                'raw_input' => $resolved['clean_landing_url'],
                'clean_landing_url' => $resolved['clean_landing_url'],
                'affiliate_link' => $preliminary['affiliate_link'],
                'sub_id' => $preliminary['sub_id'] !== '' ? $preliminary['sub_id'] : null,
                'source' => $safeSource,
                'shortlink_provider' => $resolved['country'] === 'vn' ? null : AppSetting::SHORTLINK_PROVIDER_INTERNAL_GO,
                'cashback_rate_snapshot' => $rateSnapshot,
                'was_short_link' => $resolved['was_short_link'],
            ]);

            $finalBuilt = $this->buildAffiliateLink(
                $resolved['clean_landing_url'],
                $affiliateId,
                [$sub1, $sub2, $sub3, $convertedLink->attribution_code ?? 'c'.$convertedLink->id, $sub5Val]
            );

            $convertedLink->update([
                'sub_id' => $finalBuilt['sub_id'] !== '' ? $finalBuilt['sub_id'] : null,
                'affiliate_link' => $finalBuilt['affiliate_link'],
            ]);

            return [
                'converted_link' => $convertedLink->fresh(),
                'built' => $finalBuilt,
            ];
        });

        $convertedLink = $persisted['converted_link'];
        $finalAffiliateLink = $persisted['built']['affiliate_link'];
        $isShortAffiliateLink = false;
        if ($resolved['country'] === 'vn') {
            try {
                $shortOutcome = $this->resolveShortlinkOutcome(
                    $resolved['clean_landing_url'],
                    $affiliateId,
                    [$sub1, $sub2, $sub3, $convertedLink->attribution_code ?? 'c'.$convertedLink->id, $sub5Val],
                    $settings,
                );
            } catch (ShopeeLinkException $e) {
                $convertedLink->delete();

                throw $e;
            }

            if ($shortOutcome['short_link'] !== null) {
                $finalAffiliateLink = $shortOutcome['short_link'];
                $isShortAffiliateLink = true;
                $convertedLink->update([
                    'affiliate_link' => $shortOutcome['short_link'],
                    'shortlink_provider' => $shortOutcome['strategy'],
                ]);
                $convertedLink->refresh();
            } elseif ($shortOutcome['strategy'] === AppSetting::SHORTLINK_PROVIDER_DIRECT_AN_REDIR) {
                $convertedLink->update([
                    'short_code' => null,
                    'shortlink_provider' => $shortOutcome['strategy'],
                ]);
                $convertedLink->refresh();
            } else {
                $convertedLink->update([
                    'shortlink_provider' => $shortOutcome['strategy'],
                ]);
                $convertedLink->refresh();
            }
        }

        return [
            ...$persisted['built'],
            ...$metadata,
            'affiliate_link' => $finalAffiliateLink,
            'short_code' => $convertedLink->short_code,
            'short_link' => $convertedLink->shortUrl(),
            'share_link' => $convertedLink->shareUrl(),
            'is_short_affiliate_link' => $isShortAffiliateLink,
            'was_short_link' => $resolved['was_short_link'],
            'source' => $safeSource,
            'cashback_rate_snapshot' => $rateSnapshot,
            'converted_link_id' => $convertedLink->id,
            'converted_link' => $convertedLink,
        ];
    }

    /**
     * Resolves the Shopee VN shortlink outcome according to the admin-configured fallback priority chain.
     *
     * @param  array<int, string|null>  $subIds
     * @return array{strategy: string, short_link: ?string}
     *
     * @throws ShopeeLinkException
     */
    public function resolveShortlinkOutcome(
        string $cleanLandingUrl,
        string $affiliateId,
        array $subIds = [],
        ?AppSetting $settings = null,
    ): array {
        $settings ??= AppSetting::current();
        $chain = $settings->effectiveShortlinkFallbackChain();

        foreach ($chain as $step) {
            if (! $step['enabled']) {
                continue;
            }

            $key = $step['key'];

            if ($key === AppSetting::SHORTLINK_PROVIDER_PORTAL_COOKIE) {
                $portal = app(ShopeePortalShortlinkClient::class);
                if ($portal->enabled($settings)) {
                    $portalOutcome = $portal->createWithMeta($cleanLandingUrl, $affiliateId, $subIds, $settings);
                    if ($portalOutcome !== null) {
                        $endpoint = (string) ($portalOutcome['endpoint_used'] ?? '');

                        return [
                            'strategy' => str_starts_with($endpoint, 'lg_chromium:')
                                ? ConvertedLink::SHORTLINK_PROVIDER_PORTAL_COOKIE_LG
                                : $key,
                            'short_link' => $portalOutcome['short_link'],
                        ];
                    }
                }

                continue;
            }

            if ($key === AppSetting::SHORTLINK_PROVIDER_BROWSER_WORKER) {
                $browser = app(ShopeeBrowserShortlinkClient::class);
                if ($browser->enabled()) {
                    $short = $browser->create($cleanLandingUrl, $affiliateId, $subIds);
                    if ($short !== null) {
                        return [
                            'strategy' => $key,
                            'short_link' => $short,
                        ];
                    }
                }

                continue;
            }

            if ($key === AppSetting::SHORTLINK_PROVIDER_INTERNAL_GO) {
                return [
                    'strategy' => $key,
                    'short_link' => null,
                ];
            }

            if ($key === AppSetting::SHORTLINK_PROVIDER_ADDLIVETAG) {
                if (! $settings->isShopeeShortlinkEnabled()) {
                    continue;
                }

                $res = app(AddLiveTagClient::class)->createShortLinks([$cleanLandingUrl], $affiliateId, $subIds, $settings);
                if (! $res['ok']) {
                    continue;
                }

                foreach ($res['data'] as $item) {
                    if (! empty($item['ok'])
                        && ($item['input'] ?? null) === $cleanLandingUrl
                        && is_string($item['short_link'] ?? null)
                        && $item['short_link'] !== '') {
                        return [
                            'strategy' => $key,
                            'short_link' => $item['short_link'],
                        ];
                    }
                }

                continue;
            }

            if ($key === AppSetting::SHORTLINK_PROVIDER_DIRECT_AN_REDIR) {
                return [
                    'strategy' => $key,
                    'short_link' => null,
                ];
            }
        }

        throw new ShopeeLinkException(
            'Hệ thống tạm thời chưa tạo được link rút gọn theo thứ tự fallback hiện tại. Vui lòng thử lại sau ít phút.',
            'SHORTLINK_UNAVAILABLE'
        );
    }

    /**
     * Attempts configured Shopee VN shortlink providers in priority order, returning
     * an external short URL or null when an internal/direct fallback handles the link.
     *
     * @param  array<int, string|null>  $subIds
     */
    public function tryShortenAffiliateLink(string $cleanLandingUrl, string $affiliateId, array $subIds = [], ?AppSetting $settings = null): ?string
    {
        return $this->resolveShortlinkOutcome($cleanLandingUrl, $affiliateId, $subIds, $settings)['short_link'];
    }

    /**
     * Replaces every Shopee product/short URL inside a multi-line post while preserving
     * surrounding captions, emojis, formatting, and non-Shopee URLs verbatim.
     *
     * @return array{
     *     text: string,
     *     converted_count: int,
     *     failed_count: int,
     *     converted: array<int, array<string, mixed>>,
     *     failed: array<int, array{url: string, code: string, error: string}>
     * }
     */
    public function convertBulkText(
        string $text,
        ?User $user = null,
        string $source = ConvertedLink::SOURCE_TELEGRAM,
        ?string $campaign = null,
        ?string $sub5 = null,
        ?string $fallbackAffiliateId = null,
    ): array {
        // Validate affiliate account & campaign/sub5 up front before scanning URLs.
        $this->resolveActiveAffiliateAccount($fallbackAffiliateId);
        if ($campaign !== null && trim($campaign) !== '') {
            $this->formatSubId(['u0', trim($campaign), $source, 'c0', trim((string) ($sub5 ?? ''))]);
        }

        if (! preg_match_all(self::BULK_URL_PATTERN, $text, $matches, PREG_OFFSET_CAPTURE)) {
            return [
                'text' => $text,
                'converted_count' => 0,
                'failed_count' => 0,
                'converted' => [],
                'failed' => [],
            ];
        }

        $converted = [];
        $failed = [];
        $output = '';
        $cursor = 0;

        // Pre-warm metadata cache in 1 Batch API request for direct VN product links in the post.
        $directItemIds = [];
        foreach ($matches[0] as [$rawToken]) {
            $token = rtrim($rawToken, '),.;!?');
            if (! $this->isShopeeUrl($token)) {
                continue;
            }
            try {
                $parsedDirect = $this->parseCleanProductUrl(preg_match('/^https?:\/\//i', $token) ? $token : 'https://'.$token);
                if ($parsedDirect !== null && $parsedDirect['country'] === 'vn') {
                    $directItemIds[] = $parsedDirect['item_id'];
                }
            } catch (ShopeeLinkException) {
                // Handled per-item below.
            }
        }
        if (count($directItemIds) >= 2) {
            app(ShopeeProductMetadataService::class)->prewarmBatchCache($directItemIds);
        }

        foreach ($matches[0] as [$rawMatch, $offset]) {
            $output .= substr($text, $cursor, $offset - $cursor);

            $cleanToken = rtrim($rawMatch, '),.;!?');
            $trailingPunctuation = substr($rawMatch, strlen($cleanToken));

            if (! $this->isShopeeUrl($cleanToken)) {
                $output .= $rawMatch;
                $cursor = $offset + strlen($rawMatch);

                continue;
            }

            try {
                $result = $this->convertForUser(
                    input: $cleanToken,
                    user: $user,
                    source: $source,
                    campaign: $campaign,
                    sub5: $sub5,
                    fallbackAffiliateId: $fallbackAffiliateId,
                );

                $output .= $result['affiliate_link'].$trailingPunctuation;
                $converted[] = $result;
            } catch (ShopeeLinkException $e) {
                $output .= $rawMatch;
                $failed[] = [
                    'url' => $cleanToken,
                    'code' => $e->errorCode,
                    'error' => $e->getMessage(),
                ];
            }

            $cursor = $offset + strlen($rawMatch);
        }

        $output .= substr($text, $cursor);

        return [
            'text' => $output,
            'converted_count' => count($converted),
            'failed_count' => count($failed),
            'converted' => $converted,
            'failed' => $failed,
        ];
    }

    /**
     * @return array{scheme: string, host: string, path: string, query?: string}
     */
    private function parseAllowedUrl(string $rawUrl): array
    {
        $parts = parse_url($rawUrl);
        if (! is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            throw new ShopeeLinkException('URL không đúng định dạng.', 'BAD_URL');
        }

        $scheme = strtolower($parts['scheme']);
        if ($scheme !== 'https' && $scheme !== 'http') {
            throw new ShopeeLinkException('Chỉ hỗ trợ URL http/https.', 'BAD_PROTOCOL');
        }

        $host = strtolower($parts['host']);
        if (! isset($this->allowedHosts[$host])) {
            throw new ShopeeLinkException(
                "Domain \"{$host}\" không thuộc danh sách domain Shopee được hỗ trợ.",
                'UNSUPPORTED_DOMAIN'
            );
        }

        return [
            'scheme' => $scheme,
            'host' => $host,
            'path' => $parts['path'] ?? '/',
            ...(isset($parts['query']) ? ['query' => $parts['query']] : []),
        ];
    }

    /**
     * @param  array{scheme: string, host: string, path: string, query?: string}  $parts
     * @return array{scheme: string, host: string, path: string, query?: string}
     */
    private function unwrapKnownRedirect(array $parts, int $maxDepth = 5): array
    {
        $current = $parts;
        for ($i = 0; $i < $maxDepth; $i++) {
            $path = strtolower($current['path']);
            parse_str($current['query'] ?? '', $query);

            if ($path === '/an_redir' || str_starts_with($path, '/an_redir/')) {
                $origin = $query['origin_link'] ?? null;
                if (! is_string($origin) || $origin === '') {
                    break;
                }
                $current = $this->parseAllowedUrl($origin);

                continue;
            }

            if ($path === '/universal-link' || str_starts_with($path, '/universal-link/')) {
                $redir = $query['redir'] ?? $query['url'] ?? null;
                if (! is_string($redir) || $redir === '') {
                    break;
                }
                $current = $this->parseAllowedUrl($redir);

                continue;
            }

            break;
        }

        return $current;
    }

    /**
     * @param  array{scheme: string, host: string, path: string, query?: string}  $parts
     */
    private function rebuildUrl(array $parts): string
    {
        $url = "{$parts['scheme']}://{$parts['host']}{$parts['path']}";
        if (isset($parts['query']) && $parts['query'] !== '') {
            $url .= '?'.$parts['query'];
        }

        return $url;
    }

    private function resolveRelativeUrl(string $location, string $baseUrl): string
    {
        if (preg_match('/^https?:\/\//i', $location)) {
            return $location;
        }

        $base = parse_url($baseUrl);
        $scheme = $base['scheme'] ?? 'https';
        $host = $base['host'] ?? '';

        if (str_starts_with($location, '//')) {
            return "{$scheme}:{$location}";
        }

        $path = str_starts_with($location, '/') ? $location : '/'.$location;

        return "{$scheme}://{$host}{$path}";
    }

    /**
     * @return array{country: string, shop_id: string, item_id: string, clean_landing_url: string}|null
     */
    private function extractProductUrlFromHtml(string $html): ?array
    {
        if (! preg_match_all('/https?:\/\/(?:www\.|m\.|s\.)?shopee\.[a-z.]+\/[^\s"\'<>\\\\]+/i', $html, $matches)) {
            return null;
        }

        foreach ($matches[0] as $raw) {
            $cleaned = html_entity_decode(str_ireplace('\\u002F', '/', $raw), ENT_QUOTES);
            try {
                $parsed = $this->parseCleanProductUrl($cleaned);
                if ($parsed !== null) {
                    return $parsed;
                }
            } catch (ShopeeLinkException) {
                // Keep scanning other candidates.
            }
        }

        return null;
    }
}
