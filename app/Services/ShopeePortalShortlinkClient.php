<?php

namespace App\Services;

use App\Exceptions\ShopeeLinkException;
use App\Models\AffiliateAccount;
use App\Models\AppSetting;
use App\Support\ShopeeOfferDiagnostics;
use App\Support\ShopeeOfferMissReason as Miss;
use App\Support\ShopeeOfferMissStage as Stage;
use App\Support\ShopeeOfferObservation;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class ShopeePortalShortlinkClient
{
    public const PORTAL_ORIGIN = 'https://affiliate.shopee.vn';

    public const SHOPEE_ORIGIN = 'https://shopee.vn';

    public const QR_GEN_PATH = '/api/v2/authentication/gen_qrcode';

    public const QR_STATUS_PATH = '/api/v2/authentication/qrcode_status';

    public const QR_LOGIN_PATH = '/api/v2/authentication/qrcode_login';

    public const CONFIG_PATH = '/api/v3/config/website';

    public const PROFILE_PATH = '/api/v3/user/profile';

    public const STATUS_PATH = '/api/v3/user/status';

    public const CONVERSION_PATH = '/api/v3/link/conversion';

    public const LEGACY_ITEM_PATH = '/api/v1/link/gen_by_item';

    public const LEGACY_CUSTOM_PATH = '/api/v1/link/gen_by_custom';

    public const GQL_BATCH_CUSTOM_PATH = '/api/v3/gql?q=batchCustomLink';

    private const LG_PORTAL_BASE_URL = 'http://127.0.0.1:8767';

    public const CSRF_CACHE_KEY = 'shopee.portal_cookie.csrf_token.v1';

    public const PREFERRED_STRATEGY_CACHE_KEY = 'shopee.portal_cookie.preferred_strategy.v1';

    public const META_TOUCH_CACHE_KEY = 'shopee.portal_cookie.meta_touch.v1';

    public const QR_SESSION_CACHE_PREFIX = 'shopee.portal_cookie.qr_session.v1.';

    public const QR_SESSION_TTL_SECONDS = 210;

    public const RATE_LIMIT_COOLDOWN_KEY = 'shopee.portal_cookie.rate_limit_until.v1';

    public const VERIFICATION_COOLDOWN_KEY = 'shopee.portal_cookie.verification_until.v1';

    public const MAX_BATCH_URLS = 5;

    private const MAX_COOKIE_HEADER_BYTES = 16384;

    private const PRODUCT_URL_PATTERN = '~^https://shopee\.vn/product/[0-9]+/[0-9]+$~D';

    private const AFFILIATE_ID_PATTERN = '/^[0-9]{5,20}$/D';

    private const SUB_SLOT_PATTERN = '/^[A-Za-z0-9_]{0,50}$/D';

    private const COOKIE_ATTRIBUTE_NAMES = [
        'path',
        'domain',
        'expires',
        'max-age',
        'secure',
        'httponly',
        'samesite',
        'priority',
        'partitioned',
    ];

    private const USER_AGENT = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/140.0.0.0 Safari/537.36';

    private const SZ_SDK_VERSION = '1.12.21';

    private const GQL_BATCH_CUSTOM_LINK_QUERY = "\n    query batchGetCustomLink(\$linkParams: [CustomLinkParam!], \$sourceCaller: SourceCaller){\n      batchCustomLink(linkParams: \$linkParams, sourceCaller: \$sourceCaller){\n        shortLink\n        longLink\n        failCode\n      }\n    }\n    ";

    public function __construct(
        private readonly ShopeeBrowserShortlinkClient $redirectVerifier,
        private readonly ShopeeAffiliateService $affiliateService,
    ) {}

    public function configured(?AppSetting $settings = null): bool
    {
        return ($settings ?? AppSetting::current())->hasShopeePortalCookie();
    }

    public function enabled(?AppSetting $settings = null): bool
    {
        $settings ??= AppSetting::current();
        if (! $settings->hasShopeePortalCookie()) {
            return false;
        }

        $meta = $settings->shopeePortalCookieMeta();
        if (in_array($meta['status'], ['cookie_expired', 'account_mismatch', 'needs_login'], true)) {
            return false;
        }

        $activeAccount = AffiliateAccount::active();
        if ($activeAccount !== null && $meta['affiliate_id'] !== null && $meta['affiliate_id'] !== (string) $activeAccount->affiliate_id) {
            return false;
        }

        return true;
    }

    /** @return array{source: string, offer: array<string, mixed>}|null */
    public function productOffer(AppSetting $settings, string $affiliateId, string $itemId, ?int $deadlineNs = null, ?ShopeeOfferObservation $observation = null): ?array
    {
        $deadlineNs ??= hrtime(true) + 15_000_000_000;
        if (! preg_match(self::AFFILIATE_ID_PATTERN, $affiliateId) || ! preg_match('/^[1-9]\d{0,19}$/D', $itemId)) {
            ShopeeOfferDiagnostics::record(Stage::Transport, Miss::InvalidInput, $observation);

            return null;
        }

        $cooldown = 'shopee.offers.transport.cooldown.'.$affiliateId;
        if ($this->cooldownRemainingSeconds() > 0 || Cache::has($cooldown)) {
            ShopeeOfferDiagnostics::record(Stage::Transport, Miss::Cooldown, $observation);

            return null;
        }

        // Select one authenticated session; a rejection is never a reason to switch identity or transport.
        // The offer endpoint is signed by Shopee's browser SDK, so a configured LG browser session is the
        // valid account-specific transport whenever it is the active provider. Portal Cookie REST remains
        // the direct transport only when no LG worker is configured.
        $directConfigured = $this->configured($settings);
        $token = $this->lgBridgeToken();
        $useLgWorker = $token !== '' && ($settings->shopee_browser_worker_location === 'lg' || ! $directConfigured);
        $direct = $directConfigured && ! $useLgWorker;
        $meta = $settings->shopeePortalCookieMeta();
        if ($direct && ($meta['affiliate_id'] !== $affiliateId || $meta['status'] !== 'ready' || ! $this->enabled($settings))) {
            ShopeeOfferDiagnostics::record(Stage::Direct, $this->offerSessionMissReason($meta['status'], $meta['affiliate_id'] !== null && $meta['affiliate_id'] !== $affiliateId), $observation);

            return null;
        }
        if ($useLgWorker && $meta['affiliate_id'] !== null && $meta['affiliate_id'] !== $affiliateId) {
            ShopeeOfferDiagnostics::record(Stage::Worker, Miss::AccountMismatch, $observation);

            return null;
        }

        $stage = $direct ? Stage::Direct : Stage::Worker;
        $directErrorCode = null;
        try {
            if ($direct) {
                $cookie = $settings->decryptedShopeePortalCookie();
                if ($cookie === '') {
                    ShopeeOfferDiagnostics::record($stage, Miss::CookieUnavailable, $observation);

                    return null;
                }

                // Read-only lookup: use an existing token, never refresh/navigate the operator's browser.
                $csrf = Cache::get(self::CSRF_CACHE_KEY) ?: ($this->parseHeaderToMap($cookie)['csrftoken'] ?? null);
                // Identify this as an application HTTP request, never as a browser or a human.
                $request = Http::acceptJson()->withoutRedirecting()->withUserAgent('ShopeeAffiliateWeb/1.0')
                    ->withHeaders(array_filter(['Cookie' => $cookie, 'CSRF-token' => is_string($csrf) ? $csrf : null]));
                $remaining = ($deadlineNs - hrtime(true)) / 1_000_000_000;
                if ($remaining <= 0.05) {
                    ShopeeOfferDiagnostics::record($stage, Miss::DeadlineExhausted, $observation);

                    return null;
                }
                $response = $request->connectTimeout(min(2, $remaining))->timeout(min(3, $remaining))
                    ->get(self::PORTAL_ORIGIN.'/api/v3/offer/product', ['item_id' => $itemId]);
                $classification = $this->classifyOfferResponseError($response);
                $status = $classification['status'] ?? null;
                $directErrorCode = $classification['error_code'] ?? null;
                $ok = $response->successful() && $status === null && in_array($response->json('code'), [0, '0'], true);
                $offer = $response->json('data');
            } else {
                if ($token === '') {
                    ShopeeOfferDiagnostics::record($stage, Miss::BridgeUnconfigured, $observation);

                    return null;
                }
                $request = Http::acceptJson()->withToken($token)->withoutRedirecting();
                $remaining = ($deadlineNs - hrtime(true)) / 1_000_000_000;
                if ($remaining <= 0.05) {
                    ShopeeOfferDiagnostics::record($stage, Miss::DeadlineExhausted, $observation);

                    return null;
                }
                $response = $request->connectTimeout(min(1, $remaining))->timeout(min(12, $remaining))
                    ->post(self::LG_PORTAL_BASE_URL.'/v1/product-offers', ['affiliate_id' => $affiliateId, 'item_ids' => [$itemId]]);
                $status = $response->json('error_code') ?? $response->json('status');
                $ok = $response->successful() && $response->json('ok') === true && $status === null
                    && $response->json('affiliate_id') === $affiliateId;
                $offer = $response->json('offers.0');
            }

            if ($ok && is_array($offer) && (is_int($offer['item_id'] ?? null) || is_string($offer['item_id'] ?? null))
                && (string) $offer['item_id'] === $itemId && is_array($offer['commission_rate_detail'] ?? null)) {
                return ['source' => $direct ? 'portal_cookie' : 'lg_worker', 'offer' => $offer];
            }

            $seconds = match (true) {
                $response->status() === 429, $status === 'rate_limited' => 60,
                $status === 'csrf_invalid' => 60,
                in_array($status, ['verification_required', 'forbidden', 'cookie_expired', 'login_required', 'account_mismatch', 'operator_required'], true),
                in_array($response->status(), [401, 403], true), $response->redirect(),
                $response->json('code') === 90309999, $response->json('code') === '90309999' => 300,
                in_array($status, ['busy', 'connecting'], true) => 2,
                $response->serverError(), $response->json() === null => 15,
                default => 0,
            };
            $retry = trim((string) $response->header('Retry-After'));
            if ($retry !== '') {
                $seconds = max($seconds, ctype_digit($retry) ? (int) $retry : (int) strtotime($retry) - now()->timestamp);
            }
            if ($seconds > 31536000) {
                // Beyond cache TTL portability: fail closed rather than retry before the provider allows it.
                Cache::forever($cooldown, true);
            } elseif ($seconds > 0) {
                Cache::put($cooldown, true, $seconds);
            }
            $this->recordOfferResponseMiss($stage, $response, $status, $directErrorCode, $ok, $offer, $affiliateId, $itemId, $observation);
        } catch (Throwable $exception) {
            Cache::put($cooldown, true, 15);
            ShopeeOfferDiagnostics::record($stage, $exception instanceof ConnectionException ? Miss::ConnectionFailure : Miss::TransportException, $observation);
        }

        return null;
    }

    /**
     * Executes one fixed-path request against the authenticated Shopee Affiliate portal API.
     * Used by the first-party portal data client; never accepts absolute URLs or arbitrary hosts.
     *
     * @return array{ok: bool, status: string, http_status: ?int, code: ?int, data: ?array<string, mixed>, error: ?string, error_code: ?string}
     */
    public function portalApiRequest(
        string $method,
        string $path,
        array $payload = [],
        string $refererPath = '/offer/custom_link',
        ?int $timeout = 12,
    ): array {
        $settings = AppSetting::current();
        if (! $this->configured($settings)) {
            return $this->portalApiFailure('unconfigured', 'Chưa có phiên Cookie Shopee Affiliate.');
        }
        if (! $this->enabled($settings)) {
            return $this->portalApiFailure('cookie_expired', 'Cookie Shopee Affiliate đã hết hạn hoặc không hợp lệ.');
        }

        $method = strtoupper($method);
        if (! in_array($method, ['GET', 'POST'], true)
            || preg_match('~^/api/v[0-9]+/[A-Za-z0-9_\-/]+$~D', $path) !== 1
            || preg_match('~^/[A-Za-z0-9_\-/]*$~D', $refererPath) !== 1) {
            return $this->portalApiFailure('invalid_input', 'Đường dẫn API Shopee không hợp lệ.');
        }

        $cookie = $settings->decryptedShopeePortalCookie();
        if ($cookie === '') {
            return $this->portalApiFailure('cookie_unavailable', 'Không đọc được phiên Cookie Shopee Affiliate.');
        }

        $csrf = $this->resolveCsrfToken($cookie);
        $timeout = max(2, min(30, $timeout ?? 12));

        try {
            $request = $this->portalHttp($cookie, $csrf, $timeout)
                ->withHeaders(['Referer' => self::PORTAL_ORIGIN.$refererPath]);
            $response = $method === 'GET'
                ? $request->get(self::PORTAL_ORIGIN.$path, $payload)
                : $request->post(self::PORTAL_ORIGIN.$path, $payload);
        } catch (ConnectionException) {
            return $this->portalApiFailure('network_error', 'Không kết nối được tới Shopee Affiliate.');
        } catch (Throwable) {
            return $this->portalApiFailure('transport_error', 'Lỗi gửi yêu cầu tới Shopee Affiliate.');
        }

        $classification = $this->classifyShopeeResponseError($response);
        if ($classification !== null) {
            return [
                'ok' => false,
                'status' => (string) ($classification['status'] ?? 'error'),
                'http_status' => $response->status(),
                'code' => null,
                'data' => null,
                'error' => (string) ($classification['message'] ?? 'Shopee Affiliate từ chối yêu cầu.'),
                'error_code' => (string) ($classification['error_code'] ?? 'api_error'),
            ];
        }

        $json = $response->json();
        if (! $response->successful() || ! is_array($json)) {
            return $this->portalApiFailure('error', 'Shopee Affiliate trả về phản hồi không hợp lệ.', $response->status());
        }

        $code = isset($json['code']) && is_numeric($json['code']) ? (int) $json['code'] : null;
        if ($code !== 0) {
            return [
                'ok' => false,
                'status' => 'error',
                'http_status' => $response->status(),
                'code' => $code,
                'data' => null,
                'error' => trim((string) ($json['msg'] ?? $json['message'] ?? '')),
                'error_code' => $code !== null ? 'shopee_code_'.$code : 'api_error',
            ];
        }

        $data = $json['data'] ?? null;

        return [
            'ok' => true,
            'status' => 'ready',
            'http_status' => $response->status(),
            'code' => 0,
            'data' => is_array($data) ? $data : null,
            'error' => null,
            'error_code' => null,
        ];
    }

    /**
     * @return array{ok: bool, status: string, http_status: ?int, code: null, data: null, error: string, error_code: string}
     */
    private function portalApiFailure(string $status, string $message, ?int $httpStatus = null, string $errorCode = ''): array
    {
        return [
            'ok' => false,
            'status' => $status,
            'http_status' => $httpStatus,
            'code' => null,
            'data' => null,
            'error' => $message,
            'error_code' => $errorCode !== '' ? $errorCode : $status,
        ];
    }

    private function offerSessionMissReason(string $status, bool $accountMismatch): Miss
    {
        return match (true) {
            $accountMismatch, $status === 'account_mismatch' => Miss::AccountMismatch,
            in_array($status, ['cookie_expired', 'login_required'], true) => Miss::AuthenticationRequired,
            $status === 'verification_required' => Miss::VerificationOrAccessRefused,
            $status === 'rate_limited' => Miss::RateLimited,
            $status === 'operator_required' => Miss::OperatorRequired,
            default => Miss::SessionUnverified,
        };
    }

    /**
     * Categorize only an already-rejected response. This method cannot affect the existing rejection/cooldown.
     * Only enum values reach the diagnostic sink; provider responses and requested identifiers stay local.
     */
    private function recordOfferResponseMiss(Stage $stage, Response $response, mixed $status, ?string $directErrorCode, bool $ok, mixed $offer, string $affiliateId, string $itemId, ?ShopeeOfferObservation $observation): void
    {
        try {
            $reason = match (true) {
                $response->status() === 429, $status === 'rate_limited' => Miss::RateLimited,
                $directErrorCode === 'csrf_invalid', $status === 'csrf_invalid' => Miss::CsrfRejected,
                $status === 'forbidden' => Miss::AccessRefused,
                $stage === Stage::Direct && $this->hasExplicitOfferVerificationSignal($response) => Miss::VerificationRequired,
                $stage === Stage::Direct && $status === 'verification_required' => Miss::VerificationOrAccessRefused,
                $status === 'verification_required' => Miss::VerificationRequired,
                in_array($response->json('code'), [90309999, '90309999'], true) => Miss::VerificationRequired,
                $response->status() === 401, in_array($status, ['cookie_expired', 'login_required'], true) => Miss::AuthenticationRequired,
                $status === 'account_mismatch' => Miss::AccountMismatch,
                $status === 'operator_required' => Miss::OperatorRequired,
                $status === 'offer_session_changed' => Miss::SessionChanged,
                $status === 'busy' => Miss::WorkerBusy,
                $status === 'connecting' => Miss::WorkerConnecting,
                $status === 'no_offer' => Miss::NoOffer,
                $status === 'invalid_job' => Miss::InvalidJob,
                $response->redirect() => Miss::HttpRedirect,
                $response->clientError() => Miss::HttpClientError,
                $response->serverError() => Miss::HttpServerError,
                ! is_array($response->json()) => Miss::MalformedEnvelope,
                $stage === Stage::Worker && $response->json('ok') === true && $response->json('affiliate_id') !== $affiliateId => Miss::AccountMismatch,
                ! $ok => Miss::ProviderRejected,
                ! is_array($offer), ! (is_int($offer['item_id'] ?? null) || is_string($offer['item_id'] ?? null)),
                ! preg_match('/^[1-9]\d{0,19}$/D', (string) ($offer['item_id'] ?? '')) => Miss::MalformedOffer,
                (string) $offer['item_id'] !== $itemId => Miss::ItemMismatch,
                ! is_array($offer['commission_rate_detail'] ?? null) => Miss::CommissionDetailMissing,
                default => Miss::MalformedOffer,
            };
            ShopeeOfferDiagnostics::record($stage, $reason, $observation);
        } catch (Throwable) {
            // Diagnostics must not change transport semantics even for a malformed response.
        }
    }

    /**
     * Classify offer responses without treating every HTTP 403 as a verification challenge.
     *
     * @return array{status: string, error_code: string, message: string, retry_after?: int}|null
     */
    private function classifyOfferResponseError(Response $response): ?array
    {
        $body = $response->json();
        $body = is_array($body) ? $body : [];
        $code = array_key_exists('code', $body) ? (int) $body['code'] : null;
        $msg = trim((string) ($body['msg'] ?? $body['message'] ?? ''));
        $lower = strtolower($msg);

        if ($response->status() === 401
            || ($body['is_login'] ?? null) === false
            || in_array($code, [30001, 30002], true)
            || str_contains($lower, 'no login')
            || str_contains($lower, 'cookie incorrect')) {
            return [
                'status' => 'cookie_expired',
                'error_code' => $code === 30001 || $code === 30002 ? (string) $code : 'cookie_expired',
                'message' => 'Cookie Shopee Affiliate đã hết hạn hoặc không hợp lệ. Vui lòng cập nhật Cookie mới.',
            ];
        }

        if (str_contains($lower, 'csrf')) {
            return [
                'status' => 'csrf_invalid',
                'error_code' => 'csrf_invalid',
                'message' => 'CSRF token đã hết hiệu lực. Bấm Làm mới để cấp lại token mới.',
            ];
        }

        if ($response->status() === 403 && ! $this->hasExplicitOfferVerificationSignal($response)) {
            return [
                'status' => 'forbidden',
                'error_code' => 'http_403',
                'message' => 'Shopee từ chối truy cập API offer (HTTP 403).',
            ];
        }

        $classification = $this->classifyShopeeResponseError($response);
        if (($classification['error_code'] ?? null) === 'csrf_invalid') {
            $classification['status'] = 'csrf_invalid';
        }

        return $classification;
    }

    /**
     * A generic 403 is not proof of a verification challenge. The shared shortlink classifier
     * and all transport rejection/cooldown behavior stay unchanged.
     */
    private function hasExplicitOfferVerificationSignal(Response $response): bool
    {
        $body = $response->json();
        if (is_array($body)) {
            foreach ([$body['error'] ?? null, $body['3'] ?? null, $body['code'] ?? null] as $code) {
                if (in_array($code, [90309999, '90309999'], true)) {
                    return true;
                }
            }
            if (in_array($body['action_type'] ?? $body['0'] ?? null, [2, '2'], true)
                && ($body['redirect_to_error_page'] ?? $body['9'] ?? false) === true) {
                return true;
            }
        }

        if (! $response->redirect()) {
            return false;
        }
        $location = parse_url((string) $response->header('Location'));
        if (! is_array($location) || isset($location['user']) || isset($location['pass']) || isset($location['port'])
            || (isset($location['scheme']) && ! in_array(strtolower($location['scheme']), ['http', 'https'], true))
            || (isset($location['host']) && ! in_array(strtolower($location['host']), ['affiliate.shopee.vn', 'shopee.vn', 'www.shopee.vn'], true))) {
            return false;
        }

        return is_string($location['path'] ?? null)
            && preg_match('~^/verify/(?:traffic|captcha)(?:/|$)~iD', $location['path']) === 1;
    }

    public function cooldownRemainingSeconds(): int
    {
        $rateUntil = (int) Cache::get(self::RATE_LIMIT_COOLDOWN_KEY, 0);
        $verifyUntil = (int) Cache::get(self::VERIFICATION_COOLDOWN_KEY, 0);

        return max(0, max($rateUntil, $verifyUntil) - time());
    }

    public function rateLimitCooldownRemainingSeconds(): int
    {
        return max(0, (int) Cache::get(self::RATE_LIMIT_COOLDOWN_KEY, 0) - time());
    }

    public function verificationCooldownRemainingSeconds(): int
    {
        return max(0, (int) Cache::get(self::VERIFICATION_COOLDOWN_KEY, 0) - time());
    }

    /**
     * Parses pasted cookies from raw Cookie header, cURL snippet, JSON array (Cookie-Editor/EditThisCookie),
     * key-value JSON object, Netscape format, or newline-separated pairs.
     *
     * @return array{ok: bool, header: string, names: list<string>, error: ?string}
     */
    public function parseCookieInput(string $raw): array
    {
        $trimmed = trim($raw);
        if ($trimmed === '') {
            return ['ok' => false, 'header' => '', 'names' => [], 'error' => 'Vui lòng dán chuỗi Cookie Shopee Affiliate.'];
        }

        $pairs = [];

        // 1. JSON array or object (Cookie-Editor / EditThisCookie / DevTools export).
        if (str_starts_with($trimmed, '[') || str_starts_with($trimmed, '{')) {
            $decoded = json_decode($trimmed, true);
            if (is_array($decoded)) {
                if (array_is_list($decoded)) {
                    foreach ($decoded as $item) {
                        if (! is_array($item)) {
                            continue;
                        }
                        $domain = strtolower(trim((string) ($item['domain'] ?? '')));
                        if ($domain !== '' && ! str_contains($domain, 'shopee.')) {
                            continue;
                        }
                        $name = trim((string) ($item['name'] ?? ''));
                        $value = (string) ($item['value'] ?? '');
                        $this->appendValidatedCookiePair($pairs, $name, $value);
                    }
                } else {
                    foreach ($decoded as $name => $value) {
                        if (is_string($name) && is_scalar($value)) {
                            $this->appendValidatedCookiePair($pairs, $name, (string) $value);
                        }
                    }
                }
            }
        }

        // 2. cURL snippet (-H 'cookie: ...' or -b '...').
        if ($pairs === [] && (preg_match('/(?:^|\s)-H\s+["\']cookie:\s*([^"\']+)["\']/i', $trimmed, $m) === 1
            || preg_match('/(?:^|\s)(?:-b|--cookie)\s+["\']([^"\']+)["\']/i', $trimmed, $m) === 1)) {
            $this->parseCookieHeaderPairs($pairs, $m[1]);
        }

        // 3. Raw Cookie header, Netscape tab-separated rows, or newline-separated pairs.
        if ($pairs === []) {
            $clean = preg_replace('/^cookie\s*:\s*/i', '', $trimmed) ?? $trimmed;
            $lines = preg_split('/\r\n|\r|\n/', $clean) ?: [];

            foreach ($lines as $line) {
                $line = trim($line);
                if ($line === '' || str_starts_with($line, '#')) {
                    continue;
                }

                if (str_contains($line, "\t")) {
                    $cols = explode("\t", $line);
                    if (count($cols) >= 7) {
                        $domain = strtolower(trim($cols[0]));
                        if ($domain === '' || str_contains($domain, 'shopee.')) {
                            $this->appendValidatedCookiePair($pairs, trim($cols[5]), trim($cols[6]));
                        }

                        continue;
                    }
                }

                $this->parseCookieHeaderPairs($pairs, $line);
            }
        }

        if ($pairs === []) {
            return [
                'ok' => false,
                'header' => '',
                'names' => [],
                'error' => 'Không nhận diện được cặp Cookie hợp lệ (hỗ trợ chuỗi Cookie header, cURL hoặc JSON từ Cookie-Editor).',
            ];
        }

        $header = $this->formatCookiePairs($pairs);
        if (strlen($header) > self::MAX_COOKIE_HEADER_BYTES) {
            return [
                'ok' => false,
                'header' => '',
                'names' => [],
                'error' => 'Chuỗi Cookie vượt quá kích thước cho phép (tối đa 16 KB).',
            ];
        }

        return [
            'ok' => true,
            'header' => $header,
            'names' => array_keys($pairs),
            'error' => null,
        ];
    }

    /**
     * Saves an encrypted Shopee Affiliate cookie string, refreshes CSRF + profile/status,
     * and verifies ownership against the active AffiliateAccount.
     *
     * @return array{
     *     ok: bool,
     *     status: string,
     *     affiliate_id: ?string,
     *     user_name: ?string,
     *     cookie_names: list<string>,
     *     diagnostic_link: ?string,
     *     error_code: ?string,
     *     message: string
     * }
     */
    public function saveAndVerifyCookie(string $rawCookieInput, bool $runDiagnostic = false, bool $syncLg = false): array
    {
        $parsed = $this->parseCookieInput($rawCookieInput);
        if (! $parsed['ok']) {
            return [
                'ok' => false,
                'status' => 'invalid_input',
                'affiliate_id' => null,
                'user_name' => null,
                'cookie_names' => [],
                'diagnostic_link' => null,
                'error_code' => 'invalid_cookie_format',
                'message' => (string) $parsed['error'],
            ];
        }

        $settings = AppSetting::current(fresh: true)->saveShopeePortalCookie($parsed['header'], [
            'status' => 'unverified',
            'cookie_names' => $parsed['names'],
            'last_error_code' => null,
            'last_error_message' => null,
        ]);

        $this->clearTransientCaches();

        return $this->refreshSession(runDiagnostic: $runDiagnostic, settings: $settings, syncLg: $syncLg);
    }

    /**
     * Clears transient verification/rate-limit lockouts and CSRF cache, re-bootstraps CSRF token
     * and session identity via Shopee Portal v3 endpoints (with automatic LG Chromium in-page fallback
     * when Shopee's SGW flags direct PHP HTTP calls with 90309999), merges rotated Set-Cookie values,
     * and optionally runs a live fail-closed diagnostic short-link check.
     *
     * @return array{
     *     ok: bool,
     *     status: string,
     *     affiliate_id: ?string,
     *     user_name: ?string,
     *     cookie_names: list<string>,
     *     diagnostic_link: ?string,
     *     error_code: ?string,
     *     message: string
     * }
     */
    public function refreshSession(bool $runDiagnostic = false, ?AppSetting $settings = null, bool $syncLg = false): array
    {
        $settings = $settings ?? AppSetting::current(fresh: true);
        $cookieHeader = $settings->decryptedShopeePortalCookie();

        if ($cookieHeader === '') {
            return [
                'ok' => false,
                'status' => 'unconfigured',
                'affiliate_id' => null,
                'user_name' => null,
                'cookie_names' => [],
                'diagnostic_link' => null,
                'error_code' => 'unconfigured',
                'message' => 'Chưa lưu Cookie Shopee Affiliate trong trang quản trị.',
            ];
        }

        $this->clearTransientCaches();

        $pairs = $this->parseHeaderToMap($cookieHeader);
        $csrfToken = null;
        $nowIso = now()->toIso8601String();
        $activeAccount = AffiliateAccount::active();
        $expectedAffiliateId = $activeAccount !== null ? (string) $activeAccount->affiliate_id : null;

        $affiliateId = null;
        $userName = null;
        $verifiedViaLg = false;
        $directFailure = null;

        // Step 1: Warm config/website to pick up fresh CSRF-token header & any rotated Set-Cookie.
        try {
            $configResp = $this->portalHttp($this->formatCookiePairs($pairs), timeout: 6)
                ->get(self::PORTAL_ORIGIN.self::CONFIG_PATH);

            $csrfToken = $this->extractCsrfToken($configResp) ?? $csrfToken;
            $pairs = $this->mergeSetCookieHeaders($pairs, $configResp);
        } catch (Throwable) {
            // Continue to profile/status check; network error will be reported cleanly there.
        }

        // Step 2: Check /api/v3/user/profile for active login + fresh CSRF token.
        $profileData = [];
        try {
            $profileResp = $this->portalHttp($this->formatCookiePairs($pairs), timeout: 8)
                ->get(self::PORTAL_ORIGIN.self::PROFILE_PATH);

            $csrfToken = $this->extractCsrfToken($profileResp) ?? $csrfToken;
            $pairs = $this->mergeSetCookieHeaders($pairs, $profileResp);
            $profileIssue = $this->classifyShopeeResponseError($profileResp);

            if ($profileIssue !== null) {
                $directFailure = $profileIssue;
            } else {
                $profileData = is_array($profileResp->json('data')) ? $profileResp->json('data') : [];
                $userName = $this->firstNonEmptyString([
                    $profileData['shopee_user_name'] ?? null,
                    $profileData['affiliate_name'] ?? null,
                    $profileData['user_name'] ?? null,
                    $profileData['name'] ?? null,
                ]);
            }
        } catch (Throwable) {
            $directFailure = [
                'status' => 'error',
                'error_code' => 'network_error',
                'message' => 'Không kết nối được tới affiliate.shopee.vn để làm mới phiên Cookie.',
            ];
        }

        // Step 3: Check /api/v3/user/status for authoritative affiliate_id.
        if ($directFailure === null) {
            try {
                $statusResp = $this->portalHttp($this->formatCookiePairs($pairs), timeout: 8)
                    ->get(self::PORTAL_ORIGIN.self::STATUS_PATH);

                $csrfToken = $this->extractCsrfToken($statusResp) ?? $csrfToken;
                $pairs = $this->mergeSetCookieHeaders($pairs, $statusResp);
                $statusIssue = $this->classifyShopeeResponseError($statusResp);

                if ($statusIssue !== null) {
                    $directFailure = $statusIssue;
                } else {
                    $statusData = is_array($statusResp->json('data')) ? $statusResp->json('data') : [];
                    $affiliateId = $this->extractAffiliateId($statusData, $profileData);
                    if ($userName === null) {
                        $userName = $this->firstNonEmptyString([
                            $statusData['user_name'] ?? null,
                            $statusData['affiliate_name'] ?? null,
                        ]);
                    }
                }
            } catch (Throwable) {
                $directFailure = [
                    'status' => 'error',
                    'error_code' => 'network_error',
                    'message' => 'Không đọc được trạng thái tài khoản từ affiliate.shopee.vn.',
                ];
            }
        }

        // If direct PHP hit SGW 90309999 / verification or network issue, recover via local LG Chromium session.
        if ($directFailure !== null && $directFailure['status'] === 'verification_required' && $this->lgBridgeAvailable()) {
            $lgSession = $this->requestLgPortalSession(
                $this->formatCookiePairs($pairs),
                $expectedAffiliateId,
                forceReload: true,
            );
            if ($lgSession !== null && $lgSession['ok']) {
                $verifiedViaLg = true;
                $directFailure = null;
                $affiliateId = $lgSession['affiliate_id'];
                $userName = $lgSession['user_name'] ?? $userName;
                if ($lgSession['csrf_token'] !== null && $lgSession['csrf_token'] !== '') {
                    $csrfToken = $lgSession['csrf_token'];
                }
                if ($lgSession['cookie_header'] !== '') {
                    $pairs = $this->mergeCookieHeaderString($pairs, $lgSession['cookie_header']);
                }
            }
        }

        if ($directFailure !== null) {
            return $this->recordSessionFailure(
                $settings,
                $directFailure['status'],
                $directFailure['error_code'],
                $directFailure['message'],
                array_keys($pairs),
                $directFailure['retry_after'] ?? null,
            );
        }

        // Sync newly verified QR/manual cookies into LG Chromium so its real sz-sdk session stays warm.
        if ($syncLg && ! $verifiedViaLg && $affiliateId !== null && $this->lgBridgeAvailable()) {
            $lgSync = $this->requestLgPortalSession(
                $this->formatCookiePairs($pairs),
                $expectedAffiliateId ?? $affiliateId,
                forceReload: true,
            );
            if ($lgSync !== null && $lgSync['ok']) {
                if ($lgSync['csrf_token'] !== null && $lgSync['csrf_token'] !== '') {
                    $csrfToken = $lgSync['csrf_token'];
                }
                if ($lgSync['cookie_header'] !== '') {
                    $pairs = $this->mergeCookieHeaderString($pairs, $lgSync['cookie_header']);
                }
            }
        }

        $updatedCookieHeader = $this->formatCookiePairs($pairs);
        $cookieNames = array_keys($pairs);

        if ($csrfToken !== null && $csrfToken !== '') {
            Cache::put(self::CSRF_CACHE_KEY, $csrfToken, now()->addMinutes(60));
        }

        if ($affiliateId === null) {
            $settings->saveShopeePortalCookie($updatedCookieHeader, [
                'status' => 'cookie_expired',
                'affiliate_id' => null,
                'user_name' => $userName,
                'cookie_names' => $cookieNames,
                'last_error_code' => 'affiliate_id_missing',
                'last_error_message' => 'Phiên Cookie không trả về Affiliate ID hợp lệ. Vui lòng đăng nhập lại và dán Cookie mới.',
                'last_checked_at' => $nowIso,
                'last_refreshed_at' => $nowIso,
            ]);

            return [
                'ok' => false,
                'status' => 'cookie_expired',
                'affiliate_id' => null,
                'user_name' => $userName,
                'cookie_names' => $cookieNames,
                'diagnostic_link' => null,
                'error_code' => 'affiliate_id_missing',
                'message' => 'Phiên Cookie không trả về Affiliate ID hợp lệ. Vui lòng đăng nhập lại và dán Cookie mới.',
            ];
        }

        if ($activeAccount !== null && (string) $activeAccount->affiliate_id !== $affiliateId) {
            $msg = "Cookie thuộc Affiliate ID {$affiliateId}, không khớp tài khoản đang kích hoạt ({$activeAccount->affiliate_id}).";
            $settings->saveShopeePortalCookie($updatedCookieHeader, [
                'status' => 'account_mismatch',
                'affiliate_id' => $affiliateId,
                'user_name' => $userName,
                'cookie_names' => $cookieNames,
                'last_error_code' => 'account_mismatch',
                'last_error_message' => $msg,
                'last_checked_at' => $nowIso,
                'last_refreshed_at' => $nowIso,
            ]);

            return [
                'ok' => false,
                'status' => 'account_mismatch',
                'affiliate_id' => $affiliateId,
                'user_name' => $userName,
                'cookie_names' => $cookieNames,
                'diagnostic_link' => null,
                'error_code' => 'account_mismatch',
                'message' => $msg,
            ];
        }

        $settings = $settings->saveShopeePortalCookie($updatedCookieHeader, [
            'status' => 'ready',
            'affiliate_id' => $affiliateId,
            'user_name' => $userName,
            'cookie_names' => $cookieNames,
            'last_error_code' => null,
            'last_error_message' => null,
            'last_checked_at' => $nowIso,
            'last_refreshed_at' => $nowIso,
        ]);

        $diagnosticLink = null;
        if ($runDiagnostic) {
            $diagnosticProduct = (string) config('shopee.browser_shortlink.diagnostic_product_url', 'https://shopee.vn/product/1608621545/43363310862');
            $diagnosticSubs = [
                'guest',
                'diagnostic',
                $this->affiliateService->resolveTrackingChannel(),
                'test'.bin2hex(random_bytes(4)),
                '',
            ];
            $batch = $this->createShortLinks(
                [$diagnosticProduct],
                $affiliateId,
                $diagnosticSubs,
                allowAutoRefresh: false,
                bypassCooldown: true,
                settings: $settings,
            );

            if (! $batch['ok']) {
                return [
                    'ok' => false,
                    'status' => $batch['status'],
                    'affiliate_id' => $affiliateId,
                    'user_name' => $userName,
                    'cookie_names' => $cookieNames,
                    'diagnostic_link' => null,
                    'error_code' => $batch['error_code'],
                    'message' => (string) ($batch['error'] ?? 'Làm mới phiên thành công nhưng chưa tạo được link kiểm thử.'),
                ];
            }

            $diagnosticLink = $batch['items'][0]['shortLink'] ?? null;
        }

        return [
            'ok' => true,
            'status' => 'ready',
            'affiliate_id' => $affiliateId,
            'user_name' => $userName,
            'cookie_names' => $cookieNames,
            'diagnostic_link' => $diagnosticLink,
            'error_code' => null,
            'message' => $diagnosticLink !== null
                ? "Đã làm mới phiên (Affiliate ID {$affiliateId}) và xác minh tạo short link thành công."
                : "Đã làm mới phiên Cookie & CSRF token thành công (Affiliate ID {$affiliateId}).",
        ];
    }

    public function clearCookie(): void
    {
        $this->clearTransientCaches(forgetPreferredStrategy: true);
        AppSetting::current(fresh: true)->clearShopeePortalCookie();
    }

    public function clearTransientCaches(bool $forgetPreferredStrategy = false): void
    {
        Cache::forget(self::CSRF_CACHE_KEY);
        Cache::forget(self::RATE_LIMIT_COOLDOWN_KEY);
        Cache::forget(self::VERIFICATION_COOLDOWN_KEY);
        Cache::forget(self::META_TOUCH_CACHE_KEY);
        if ($forgetPreferredStrategy) {
            Cache::forget(self::PREFERRED_STRATEGY_CACHE_KEY);
        }
    }

    /**
     * Starts an official Shopee QR login session so an admin can scan with the Shopee mobile app
     * and let the server automatically capture, encrypt, verify, and save session cookies.
     *
     * @return array{
     *     ok: bool,
     *     qr_session_id: ?string,
     *     qrcode_data_uri: ?string,
     *     status: string,
     *     expires_at: ?int,
     *     message: string
     * }
     */
    public function startQrLogin(int $adminId): array
    {
        try {
            $response = $this->shopeeAuthHttp(timeout: 8)
                ->get(self::SHOPEE_ORIGIN.self::QR_GEN_PATH);
        } catch (Throwable) {
            return [
                'ok' => false,
                'qr_session_id' => null,
                'qrcode_data_uri' => null,
                'status' => 'error',
                'expires_at' => null,
                'message' => 'Không kết nối được tới shopee.vn để tạo mã QR đăng nhập.',
            ];
        }

        $json = $response->json();
        $error = is_array($json) ? (int) ($json['error'] ?? -1) : -1;
        $data = is_array($json['data'] ?? null) ? $json['data'] : [];
        $qrcodeId = is_string($data['qrcode_id'] ?? null) ? trim($data['qrcode_id']) : '';
        $qrcodeBase64 = is_string($data['qrcode_base64'] ?? null) ? trim($data['qrcode_base64']) : '';

        if (! $response->successful() || $error !== 0 || $qrcodeId === '' || $qrcodeBase64 === ''
            || preg_match('/^[A-Za-z0-9+\/=\r\n]+$/', $qrcodeBase64) !== 1) {
            return [
                'ok' => false,
                'qr_session_id' => null,
                'qrcode_data_uri' => null,
                'status' => 'error',
                'expires_at' => null,
                'message' => 'Shopee không trả về mã QR đăng nhập hợp lệ. Vui lòng thử lại sau ít giây.',
            ];
        }

        $cookies = $this->mergeSetCookieHeaders([], $response);
        $csrfToken = $cookies['csrftoken'] ?? bin2hex(random_bytes(16));
        $cookies['csrftoken'] = $csrfToken;

        $sessionId = bin2hex(random_bytes(24));
        $expiresAt = time() + self::QR_SESSION_TTL_SECONDS;

        Cache::put(self::QR_SESSION_CACHE_PREFIX.$sessionId, [
            'admin_id' => $adminId,
            'qrcode_id' => $qrcodeId,
            'csrftoken' => $csrfToken,
            'cookies' => $cookies,
            'expires_at' => $expiresAt,
        ], now()->addSeconds(self::QR_SESSION_TTL_SECONDS + 30));

        return [
            'ok' => true,
            'qr_session_id' => $sessionId,
            'qrcode_data_uri' => 'data:image/png;base64,'.str_replace(["\r", "\n"], '', $qrcodeBase64),
            'status' => 'NEW',
            'expires_at' => $expiresAt,
            'message' => 'Mở ứng dụng Shopee trên điện thoại, quét mã QR và bấm Xác nhận đăng nhập.',
        ];
    }

    /**
     * Polls Shopee QR login status; when CONFIRMED, exchanges `qrcode_token` via `qrcode_login`,
     * captures all Set-Cookie auth cookies, encrypts & persists them, and verifies Affiliate ID.
     *
     * @return array{
     *     ok: bool,
     *     completed: bool,
     *     terminal: bool,
     *     status: string,
     *     affiliate_id: ?string,
     *     user_name: ?string,
     *     diagnostic_link: ?string,
     *     error_code: ?string,
     *     message: string
     * }
     */
    public function pollQrLogin(string $qrSessionId, int $adminId, bool $runDiagnostic = true): array
    {
        $sessionId = trim($qrSessionId);
        if (! preg_match('/^[0-9a-f]{48}$/D', $sessionId)) {
            return $this->qrPollResult(false, false, true, 'EXPIRED', 'Phiên mã QR không hợp lệ. Vui lòng tạo mã QR mới.', 'invalid_qr_session');
        }

        $cacheKey = self::QR_SESSION_CACHE_PREFIX.$sessionId;
        $lock = Cache::lock($cacheKey.'.lock', 15);
        if (! $lock->get()) {
            return $this->qrPollResult(true, false, false, 'POLLING', 'Đang kiểm tra trạng thái quét QR...');
        }

        try {
            $state = Cache::get($cacheKey);
            if (! is_array($state) || (int) ($state['admin_id'] ?? 0) !== $adminId) {
                return $this->qrPollResult(false, false, true, 'EXPIRED', 'Phiên mã QR đã hết hạn. Bấm Tạo mã QR mới để đăng nhập lại.', 'qr_expired');
            }

            if ((int) ($state['expires_at'] ?? 0) <= time()) {
                Cache::forget($cacheKey);

                return $this->qrPollResult(false, false, true, 'EXPIRED', 'Mã QR đã hết hạn. Bấm Tạo mã QR mới để đăng nhập lại.', 'qr_expired');
            }

            $cookies = is_array($state['cookies'] ?? null) ? $state['cookies'] : [];
            $qrcodeId = (string) ($state['qrcode_id'] ?? '');

            try {
                $statusResp = $this->shopeeAuthHttp($this->formatCookiePairs($cookies), timeout: 8)
                    ->get(self::SHOPEE_ORIGIN.self::QR_STATUS_PATH, [
                        'qrcode_id' => $qrcodeId,
                    ]);
            } catch (Throwable) {
                return $this->qrPollResult(true, false, false, 'NEW', 'Đang chờ kết nối tới Shopee...');
            }

            $cookies = $this->mergeSetCookieHeaders($cookies, $statusResp);
            $state['cookies'] = $cookies;
            $remaining = max(15, ((int) $state['expires_at']) - time() + 30);
            Cache::put($cacheKey, $state, now()->addSeconds($remaining));

            $json = $statusResp->json();
            $error = is_array($json) ? (int) ($json['error'] ?? -1) : -1;
            $data = is_array($json['data'] ?? null) ? $json['data'] : [];
            $qrStatus = strtoupper(trim((string) ($data['status'] ?? '')));
            $qrToken = is_string($data['qrcode_token'] ?? null) ? trim($data['qrcode_token']) : '';

            if (! $statusResp->successful() || $error !== 0) {
                if ($error === 90309999 || $statusResp->status() === 403) {
                    Cache::forget($cacheKey);

                    return $this->qrPollResult(false, false, true, 'VERIFICATION_REQUIRED', 'Shopee yêu cầu xác thực lưu lượng khi kiểm tra QR. Vui lòng thử tạo mã QR mới sau ít phút.', '90309999');
                }

                return $this->qrPollResult(true, false, false, 'NEW', 'Đang chờ bạn quét mã QR trên ứng dụng Shopee...');
            }

            if ($qrStatus === 'NEW' || $qrStatus === '') {
                return $this->qrPollResult(true, false, false, 'NEW', 'Đang chờ quét mã QR bằng ứng dụng Shopee trên điện thoại...');
            }

            if ($qrStatus === 'SCANNED') {
                return $this->qrPollResult(true, false, false, 'SCANNED', 'Đã quét mã QR! Vui lòng bấm Xác nhận đăng nhập trên điện thoại Shopee.');
            }

            if ($qrStatus === 'CANCELED' || $qrStatus === 'CANCELLED') {
                Cache::forget($cacheKey);

                return $this->qrPollResult(false, false, true, 'CANCELED', 'Bạn đã hủy đăng nhập trên điện thoại. Bấm Đăng nhập Shopee (Quét QR) để thử lại.', 'qr_canceled');
            }

            if ($qrStatus === 'EXPIRED') {
                Cache::forget($cacheKey);

                return $this->qrPollResult(false, false, true, 'EXPIRED', 'Mã QR đã hết hạn. Bấm Tạo mã QR mới để đăng nhập lại.', 'qr_expired');
            }

            if ($qrStatus !== 'CONFIRMED' || $qrToken === '') {
                return $this->qrPollResult(true, false, false, $qrStatus !== '' ? $qrStatus : 'NEW', 'Đang chờ xác nhận từ ứng dụng Shopee...');
            }

            // Single-use exchange: consume QR session before exchanging token for auth cookies.
            Cache::forget($cacheKey);

            $csrfToken = trim((string) ($cookies['csrftoken'] ?? $state['csrftoken'] ?? ''));
            if ($csrfToken === '') {
                $csrfToken = bin2hex(random_bytes(16));
                $cookies['csrftoken'] = $csrfToken;
            }

            try {
                $loginResp = $this->shopeeAuthHttp($this->formatCookiePairs($cookies), $csrfToken, timeout: 10)
                    ->post(self::SHOPEE_ORIGIN.self::QR_LOGIN_PATH, [
                        'qrcode_token' => $qrToken,
                        'stay_logged_in' => true,
                        'device_sz_fingerprint' => '',
                        'client_identifier' => [
                            'security_device_fingerprint' => '',
                        ],
                        'support_ivs' => true,
                    ]);
            } catch (Throwable) {
                return $this->qrPollResult(false, false, true, 'ERROR', 'Không kết nối được tới shopee.vn khi hoàn tất đăng nhập QR.', 'qr_login_network_error');
            }

            $cookies = $this->mergeSetCookieHeaders($cookies, $loginResp);
            $loginJson = $loginResp->json();
            $loginError = is_array($loginJson) ? (int) ($loginJson['error'] ?? -1) : -1;

            if (! $loginResp->successful() || $loginError !== 0) {
                $errCode = $loginError === 90309999 ? '90309999' : 'qr_login_error_'.$loginError;
                $errMsg = $loginError === 90309999
                    ? 'Shopee yêu cầu xác thực bổ sung khi đăng nhập QR (90309999). Hãy thử quét lại hoặc dùng mục nhập Cookie dự phòng.'
                    : 'Shopee từ chối phiên đăng nhập QR (mã '.$loginError.'). Vui lòng tạo mã QR mới và thử lại.';

                return $this->qrPollResult(false, false, true, 'ERROR', $errMsg, $errCode);
            }

            $hasAuthCookie = isset($cookies['SPC_EC']) || isset($cookies['SPC_ST']) || isset($cookies['SPC_U']);
            if (! $hasAuthCookie) {
                return $this->qrPollResult(
                    false,
                    false,
                    true,
                    'ERROR',
                    'Shopee không trả về Cookie phiên đăng nhập (SPC_EC/SPC_ST). Vui lòng thử quét lại.',
                    'qr_missing_auth_cookies',
                );
            }

            $saved = $this->saveAndVerifyCookie($this->formatCookiePairs($cookies), runDiagnostic: $runDiagnostic, syncLg: true);

            return [
                'ok' => $saved['ok'],
                'completed' => $saved['ok'],
                'terminal' => true,
                'status' => $saved['ok'] ? 'CONFIRMED' : strtoupper($saved['status']),
                'affiliate_id' => $saved['affiliate_id'],
                'user_name' => $saved['user_name'],
                'diagnostic_link' => $saved['diagnostic_link'],
                'error_code' => $saved['error_code'],
                'message' => $saved['ok']
                    ? 'Đăng nhập Shopee thành công và đã tự động lưu mã hóa Cookie (Affiliate ID '.$saved['affiliate_id'].').'
                    : $saved['message'],
            ];
        } finally {
            $lock->release();
        }
    }

    public function cancelQrLogin(string $qrSessionId, int $adminId): void
    {
        $sessionId = trim($qrSessionId);
        if (! preg_match('/^[0-9a-f]{48}$/D', $sessionId)) {
            return;
        }

        $cacheKey = self::QR_SESSION_CACHE_PREFIX.$sessionId;
        $state = Cache::get($cacheKey);
        if (is_array($state) && (int) ($state['admin_id'] ?? 0) === $adminId) {
            Cache::forget($cacheKey);
        }
    }

    /**
     * Single-link helper used by ShopeeAffiliateService fallback chain.
     *
     * @param  array<int, string|null>  $subIds
     */
    public function create(string $productUrl, string $affiliateId, array $subIds, ?AppSetting $settings = null): ?string
    {
        return $this->createWithMeta($productUrl, $affiliateId, $subIds, $settings)['short_link'] ?? null;
    }

    /**
     * Single-link helper returning both the verified short link and the winning endpoint identifier.
     *
     * @param  array<int, string|null>  $subIds
     * @return array{short_link: string, endpoint_used: ?string}|null
     */
    public function createWithMeta(string $productUrl, string $affiliateId, array $subIds, ?AppSetting $settings = null): ?array
    {
        $settings ??= AppSetting::current();
        if (! $this->enabled($settings) || $this->cooldownRemainingSeconds() > 0) {
            return null;
        }

        $result = $this->createShortLinks([$productUrl], $affiliateId, $subIds, allowAutoRefresh: true, bypassCooldown: false, settings: $settings);
        if (! $result['ok']) {
            return null;
        }

        $shortLink = $result['items'][0]['shortLink'] ?? null;
        if (! is_string($shortLink) || $shortLink === '') {
            return null;
        }

        return [
            'short_link' => $shortLink,
            'endpoint_used' => $result['endpoint_used'],
        ];
    }

    /**
     * Generates up to 5 official Shopee VN short links via Shopee Affiliate Portal endpoints
     * using the encrypted Admin-managed Cookie session, with automatic 1-shot CSRF/session refresh
     * on transient verification/CSRF errors and fail-closed independent redirect verification.
     *
     * @param  array<int, string>  $productUrls
     * @param  array<int, string|null>  $subIds
     * @return array{
     *     ok: bool,
     *     status: string,
     *     affiliate_id: string,
     *     endpoint_used: ?string,
     *     needs_refresh: bool,
     *     error_code: ?string,
     *     error: ?string,
     *     items: list<array{
     *         originalLink: string,
     *         shortLink: ?string,
     *         longLink: ?string,
     *         failCode: int,
     *         error: ?string
     *     }>
     * }
     */
    public function createShortLinks(
        array $productUrls,
        string $affiliateId,
        array $subIds = [],
        bool $allowAutoRefresh = true,
        bool $bypassCooldown = false,
        ?AppSetting $settings = null,
    ): array {
        $settings ??= AppSetting::current();
        $affiliateId = trim($affiliateId);

        if (! preg_match(self::AFFILIATE_ID_PATTERN, $affiliateId)) {
            return $this->batchFailure('invalid_input', $affiliateId, 'invalid_affiliate_id', 'Affiliate ID không hợp lệ.');
        }

        if (count($subIds) > 5) {
            return $this->batchFailure('invalid_input', $affiliateId, 'invalid_sub_id', 'Sub ID chỉ hỗ trợ tối đa 5 vị trí (sub1 đến sub5).');
        }

        $slots = array_pad(
            array_map(static fn (mixed $slot): string => trim((string) ($slot ?? '')), array_values($subIds)),
            5,
            '',
        );

        foreach ($slots as $slot) {
            if (! preg_match(self::SUB_SLOT_PATTERN, $slot)) {
                return $this->batchFailure('invalid_input', $affiliateId, 'invalid_sub_id', 'Sub ID chỉ được gồm chữ không dấu, số và dấu gạch dưới (_), tối đa 50 ký tự.');
            }
        }

        $cleanUrls = array_values(array_slice(array_filter(array_map('trim', $productUrls)), 0, self::MAX_BATCH_URLS));
        if ($cleanUrls === []) {
            return $this->batchFailure('invalid_input', $affiliateId, 'empty_urls', 'Cần ít nhất 1 URL sản phẩm Shopee VN.');
        }

        foreach ($cleanUrls as $url) {
            if (! preg_match(self::PRODUCT_URL_PATTERN, $url)) {
                return $this->batchFailure('invalid_input', $affiliateId, 'invalid_product_url', 'URL sản phẩm phải ở dạng chuẩn https://shopee.vn/product/shop_id/item_id.');
            }
        }

        $cookieHeader = $settings->decryptedShopeePortalCookie();
        if ($cookieHeader === '') {
            return $this->batchFailure('unconfigured', $affiliateId, 'unconfigured', 'Chưa cấu hình Cookie Shopee Affiliate trong trang quản trị.', needsRefresh: true);
        }

        $meta = $settings->shopeePortalCookieMeta();
        if ($meta['affiliate_id'] !== null && $meta['affiliate_id'] !== $affiliateId) {
            return $this->batchFailure(
                'account_mismatch',
                $affiliateId,
                'account_mismatch',
                "Cookie đang lưu thuộc Affiliate ID {$meta['affiliate_id']}, không khớp {$affiliateId}.",
                needsRefresh: true,
            );
        }

        if (! $bypassCooldown) {
            if ($this->rateLimitCooldownRemainingSeconds() > 0) {
                return $this->batchFailure('rate_limited', $affiliateId, 'rate_limited', 'Shopee đang tạm giới hạn tần suất (429). Bấm Làm mới hoặc chờ vài chục giây.', needsRefresh: true);
            }
            if ($this->verificationCooldownRemainingSeconds() > 0) {
                return $this->batchFailure('verification_required', $affiliateId, 'verification_required', 'Shopee vừa yêu cầu xác thực phiên. Bấm Làm mới trong trang quản trị để thử lại.', needsRefresh: true);
            }
        }

        $seedStrategy = $this->inferStrategyFromEndpoint($meta['endpoint_used'] ?? null);
        $attempt = $this->executeBatchShortlinkCalls($cleanUrls, $affiliateId, $slots, $cookieHeader, $seedStrategy);

        // Fast 1-hop CSRF recovery on csrf_invalid; full session refresh (without slow LG reload) only on 90309999/verification.
        if (! $attempt['ok'] && $allowAutoRefresh) {
            if ($attempt['error_code'] === 'csrf_invalid') {
                Cache::forget(self::CSRF_CACHE_KEY);
                $this->resolveCsrfToken($cookieHeader);
                $attempt = $this->executeBatchShortlinkCalls($cleanUrls, $affiliateId, $slots, $cookieHeader, $seedStrategy);
            } elseif (in_array($attempt['error_code'], ['verification_required', '90309999'], true)) {
                $refreshed = $this->refreshSession(runDiagnostic: false, syncLg: false);
                if ($refreshed['ok']) {
                    $freshSettings = AppSetting::current(fresh: true);
                    $freshCookie = $freshSettings->decryptedShopeePortalCookie();
                    $attempt = $this->executeBatchShortlinkCalls($cleanUrls, $affiliateId, $slots, $freshCookie, $seedStrategy);
                }
            }
        }

        if ($attempt['ok']) {
            $metaChanged = ($meta['status'] ?? null) !== 'ready'
                || ($meta['endpoint_used'] ?? null) !== $attempt['endpoint_used']
                || ($meta['last_error_code'] ?? null) !== null;

            // Avoid locking/writing app_settings on every hot-path conversion when status & endpoint are unchanged.
            if ($metaChanged || Cache::add(self::META_TOUCH_CACHE_KEY, 1, 60)) {
                $settings->updateShopeePortalCookieMeta([
                    'status' => 'ready',
                    'endpoint_used' => $attempt['endpoint_used'],
                    'last_error_code' => null,
                    'last_error_message' => null,
                    'last_success_at' => now()->toIso8601String(),
                    'last_checked_at' => now()->toIso8601String(),
                ]);
            }

            return $attempt;
        }

        $status = $attempt['status'];
        if ($status === 'verification_required') {
            Cache::put(self::VERIFICATION_COOLDOWN_KEY, time() + 60, 65);
        } elseif ($status === 'rate_limited') {
            $retryAfter = max(15, min(300, (int) ($attempt['retry_after'] ?? 60)));
            Cache::put(self::RATE_LIMIT_COOLDOWN_KEY, time() + $retryAfter, $retryAfter + 5);
        }

        $settings->updateShopeePortalCookieMeta([
            'status' => in_array($status, ['cookie_expired', 'verification_required', 'rate_limited', 'account_mismatch', 'error'], true)
                ? $status
                : 'error',
            'last_error_code' => $attempt['error_code'],
            'last_error_message' => $attempt['error'],
            'last_checked_at' => now()->toIso8601String(),
        ]);

        Log::warning('Shopee portal cookie short-link unavailable', [
            'status' => $status,
            'error_code' => $attempt['error_code'],
        ]);

        unset($attempt['retry_after']);

        return $attempt;
    }

    /**
     * @param  list<string>  $cleanUrls
     * @param  list<string>  $slots
     * @return array{
     *     ok: bool,
     *     status: string,
     *     affiliate_id: string,
     *     endpoint_used: ?string,
     *     needs_refresh: bool,
     *     error_code: ?string,
     *     error: ?string,
     *     retry_after?: int,
     *     items: list<array{originalLink: string, shortLink: ?string, longLink: ?string, failCode: int, error: ?string}>
     * }
     */
    private function executeBatchShortlinkCalls(
        array $cleanUrls,
        string $affiliateId,
        array $slots,
        string $cookieHeader,
        ?string $seedStrategy = null,
    ): array {
        $defaultOrder = [
            'v3_conversion_raw',
            'v3_conversion_an_redir',
            'v1_gen_by_item',
            'v1_gen_by_custom',
        ];
        if ($this->lgBridgeAvailable()) {
            $defaultOrder[] = 'lg_chromium';
        }
        $defaultOrder[] = 'gql_direct';

        // Jump straight to the cached winning strategy (24h TTL) or persisted endpoint_used to skip dead probe hops.
        $cachedPreferred = Cache::get(self::PREFERRED_STRATEGY_CACHE_KEY);
        $preferred = is_string($cachedPreferred) && in_array($cachedPreferred, $defaultOrder, true)
            ? $cachedPreferred
            : ($seedStrategy !== null && in_array($seedStrategy, $defaultOrder, true) ? $seedStrategy : null);
        $order = $preferred !== null
            ? array_values(array_unique([$preferred, ...$defaultOrder]))
            : $defaultOrder;

        $csrfToken = null;
        $getCsrf = function () use (&$csrfToken, $cookieHeader): string {
            return $csrfToken ??= $this->resolveCsrfToken($cookieHeader);
        };

        $nonSapErrors = [];
        $skipStrategies = [];
        $firstResult = null;
        $lastResult = null;

        foreach ($order as $strategy) {
            if (isset($skipStrategies[$strategy])) {
                continue;
            }

            $result = match ($strategy) {
                'v3_conversion_raw' => $this->tryV3LinkConversion($cleanUrls, $affiliateId, $slots, $cookieHeader, $getCsrf(), useAnRedir: false),
                'v3_conversion_an_redir' => $this->tryV3LinkConversion($cleanUrls, $affiliateId, $slots, $cookieHeader, $getCsrf(), useAnRedir: true),
                'v1_gen_by_item' => $this->tryV1GenByItem($cleanUrls, $affiliateId, $slots, $cookieHeader),
                'v1_gen_by_custom' => $this->tryV1GenByCustom($cleanUrls, $affiliateId, $slots, $cookieHeader, $getCsrf()),
                'lg_chromium' => $this->tryLgChromiumBatchCustomLink($cleanUrls, $affiliateId, $slots, $cookieHeader),
                'gql_direct' => $this->tryGqlBatchCustomLink($cleanUrls, $affiliateId, $slots, $cookieHeader, $getCsrf()),
                default => null,
            };

            if ($result === null) {
                if ($strategy === $preferred) {
                    Cache::forget(self::PREFERRED_STRATEGY_CACHE_KEY);
                }

                continue;
            }

            if ($result['ok']) {
                Cache::put(self::PREFERRED_STRATEGY_CACHE_KEY, $strategy, now()->addHours(24));

                return $result;
            }

            if ($strategy === $preferred) {
                Cache::forget(self::PREFERRED_STRATEGY_CACHE_KEY);
            }

            $firstResult ??= $result;
            $lastResult = $result;

            if (in_array($result['status'], ['cookie_expired', 'rate_limited'], true) || $result['error_code'] === 'csrf_invalid') {
                return $result;
            }

            if ($strategy === 'lg_chromium' && $result['status'] === 'verification_required') {
                return $result;
            }

            if (in_array($strategy, ['v3_conversion_raw', 'v3_conversion_an_redir', 'v1_gen_by_item', 'v1_gen_by_custom'], true)) {
                $nonSapErrors[$strategy] = $result;
                // Skip retrying the other v3_conversion variant when SGW already returned verification_required.
                if ($strategy === 'v3_conversion_raw' && $result['status'] === 'verification_required') {
                    $skipStrategies['v3_conversion_an_redir'] = true;
                }
            }

            if ($strategy === 'gql_direct' && $result['status'] === 'verification_required') {
                $nonSapSummary = $this->summarizeNonSapErrors($nonSapErrors);
                if ($nonSapSummary !== '') {
                    $result['error'] = ($result['error'] ?? '')." [Chi tiết non-SAP: {$nonSapSummary}]";
                }

                return $result;
            }
        }

        if ($firstResult !== null && $firstResult['error_code'] !== null) {
            return $firstResult;
        }

        return $lastResult ?? $this->batchFailure('error', $affiliateId, 'shortlink_unavailable', 'Không tạo được short link từ Shopee Portal.', needsRefresh: true);
    }

    /**
     * @param  list<string>  $cleanUrls
     * @param  list<string>  $slots
     * @return array<string, mixed>
     */
    private function tryV3LinkConversion(
        array $cleanUrls,
        string $affiliateId,
        array $slots,
        string $cookieHeader,
        string $csrfToken,
        bool $useAnRedir = false,
    ): array {
        $items = [];
        $allVerified = true;

        foreach ($cleanUrls as $productUrl) {
            $candidateLink = $useAnRedir
                ? $this->buildAnRedirLongLink($productUrl, $affiliateId)
                : $productUrl;

            try {
                $response = $this->portalHttp($cookieHeader, $csrfToken, timeout: 5)
                    ->post(self::PORTAL_ORIGIN.self::CONVERSION_PATH, [
                        'link' => $candidateLink,
                        'sub_ids' => $slots,
                        'sub_client_channel' => 'website',
                    ]);
            } catch (Throwable) {
                return $this->batchFailure('error', $affiliateId, 'network_error', 'Không kết nối được tới Shopee /api/v3/link/conversion.', needsRefresh: true);
            }

            $freshCsrf = $this->extractCsrfToken($response);
            if ($freshCsrf !== null) {
                $csrfToken = $freshCsrf;
                Cache::put(self::CSRF_CACHE_KEY, $freshCsrf, now()->addMinutes(60));
            }

            $issue = $this->classifyShopeeResponseError($response);
            if ($issue !== null) {
                return [
                    ...$this->batchFailure($issue['status'], $affiliateId, $issue['error_code'], $issue['message'], needsRefresh: true),
                    ...(isset($issue['retry_after']) ? ['retry_after' => $issue['retry_after']] : []),
                ];
            }

            $data = $response->json('data');
            $shortLink = is_array($data) && is_string($data['link'] ?? null) ? trim($data['link']) : '';
            $longLink = is_array($data) && is_string($data['long_link'] ?? null) ? trim($data['long_link']) : null;

            $verified = $shortLink !== ''
                ? $this->redirectVerifier->verifyOfficialShortLink($shortLink, $productUrl, $affiliateId, $slots)
                : ['ok' => false, 'reason' => 'missing_short_link', 'message' => 'Shopee không trả về link rút gọn.'];

            if (! $verified['ok']) {
                $allVerified = false;
                $items[] = [
                    'originalLink' => $productUrl,
                    'shortLink' => null,
                    'longLink' => $longLink,
                    'failCode' => 1,
                    'error' => $verified['message'] ?? 'Không xác minh được chuyển hướng link rút gọn.',
                ];

                continue;
            }

            $items[] = [
                'originalLink' => $productUrl,
                'shortLink' => $shortLink,
                'longLink' => $longLink,
                'failCode' => 0,
                'error' => null,
            ];
        }

        if (! $allVerified) {
            return [
                'ok' => false,
                'status' => 'error',
                'affiliate_id' => $affiliateId,
                'endpoint_used' => self::CONVERSION_PATH,
                'needs_refresh' => true,
                'error_code' => 'unverified_short_link',
                'error' => $items[0]['error'] ?? 'Link trả về từ Shopee không khớp xác minh redirect.',
                'items' => $items,
            ];
        }

        return [
            'ok' => true,
            'status' => 'ready',
            'affiliate_id' => $affiliateId,
            'endpoint_used' => self::CONVERSION_PATH,
            'needs_refresh' => false,
            'error_code' => null,
            'error' => null,
            'items' => $items,
        ];
    }

    /**
     * Non-SAP Shopee v1 product link generator (`/api/v1/link/gen_by_item`), matching Shopee bundle 5870.
     *
     * @param  list<string>  $cleanUrls
     * @param  list<string>  $slots
     * @return array<string, mixed>
     */
    private function tryV1GenByItem(
        array $cleanUrls,
        string $affiliateId,
        array $slots,
        string $cookieHeader,
    ): array {
        $items = [];
        $allVerified = true;

        foreach ($cleanUrls as $productUrl) {
            if (preg_match('~^https://shopee\.vn/product/([0-9]+)/([0-9]+)$~D', $productUrl, $matches) !== 1) {
                return $this->batchFailure('invalid_input', $affiliateId, 'invalid_product_url', 'URL sản phẩm không hợp lệ.');
            }

            try {
                $response = $this->portalHttp($cookieHeader, timeout: 5)
                    ->post(self::PORTAL_ORIGIN.self::LEGACY_ITEM_PATH, [
                        'shop_id' => (int) $matches[1],
                        'item_id' => (int) $matches[2],
                        'link_source' => 4,
                        'advanced' => [
                            'sub_id1' => $slots[0],
                            'sub_id2' => $slots[1],
                            'sub_id3' => $slots[2],
                            'sub_id4' => $slots[3],
                            'sub_id5' => $slots[4],
                        ],
                    ]);
            } catch (Throwable) {
                return $this->batchFailure('error', $affiliateId, 'network_error', 'Không kết nối được tới Shopee /api/v1/link/gen_by_item.', needsRefresh: true);
            }

            $issue = $this->classifyShopeeResponseError($response);
            if ($issue !== null) {
                return [
                    ...$this->batchFailure($issue['status'], $affiliateId, $issue['error_code'], $issue['message'], needsRefresh: true),
                    ...(isset($issue['retry_after']) ? ['retry_after' => $issue['retry_after']] : []),
                ];
            }

            $data = $response->json('data');
            $shortLink = is_array($data)
                ? trim((string) ($data['short_link'] ?? $data['link'] ?? $data['shortLink'] ?? ''))
                : '';
            $longLink = is_array($data) && is_string($data['long_link'] ?? $data['longLink'] ?? null)
                ? trim((string) ($data['long_link'] ?? $data['longLink']))
                : null;

            $verified = $shortLink !== ''
                ? $this->redirectVerifier->verifyOfficialShortLink($shortLink, $productUrl, $affiliateId, $slots)
                : ['ok' => false, 'reason' => 'missing_short_link', 'message' => 'Shopee v1/gen_by_item không trả về short_link.'];

            if (! $verified['ok']) {
                $allVerified = false;
                $items[] = [
                    'originalLink' => $productUrl,
                    'shortLink' => null,
                    'longLink' => $longLink,
                    'failCode' => 1,
                    'error' => $verified['message'] ?? 'Không xác minh được chuyển hướng link rút gọn.',
                ];

                continue;
            }

            $items[] = [
                'originalLink' => $productUrl,
                'shortLink' => $shortLink,
                'longLink' => $longLink,
                'failCode' => 0,
                'error' => null,
            ];
        }

        if (! $allVerified) {
            return [
                'ok' => false,
                'status' => 'error',
                'affiliate_id' => $affiliateId,
                'endpoint_used' => self::LEGACY_ITEM_PATH,
                'needs_refresh' => true,
                'error_code' => 'unverified_short_link',
                'error' => $items[0]['error'] ?? 'Link trả về từ Shopee v1/gen_by_item không khớp xác minh redirect.',
                'items' => $items,
            ];
        }

        return [
            'ok' => true,
            'status' => 'ready',
            'affiliate_id' => $affiliateId,
            'endpoint_used' => self::LEGACY_ITEM_PATH,
            'needs_refresh' => false,
            'error_code' => null,
            'error' => null,
            'items' => $items,
        ];
    }

    /**
     * @param  list<string>  $cleanUrls
     * @param  list<string>  $slots
     * @return array<string, mixed>
     */
    private function tryV1GenByCustom(
        array $cleanUrls,
        string $affiliateId,
        array $slots,
        string $cookieHeader,
        string $csrfToken,
    ): array {
        $items = [];
        $allVerified = true;

        foreach ($cleanUrls as $productUrl) {
            try {
                $response = $this->portalHttp($cookieHeader, $csrfToken, timeout: 5)
                    ->post(self::PORTAL_ORIGIN.self::LEGACY_CUSTOM_PATH, [
                        'original_link' => $productUrl,
                        'advanced' => [
                            'sub_id1' => $slots[0],
                            'sub_id2' => $slots[1],
                            'sub_id3' => $slots[2],
                            'sub_id4' => $slots[3],
                            'sub_id5' => $slots[4],
                        ],
                        'sub_id1' => $slots[0],
                        'sub_id2' => $slots[1],
                        'sub_id3' => $slots[2],
                        'sub_id4' => $slots[3],
                        'sub_id5' => $slots[4],
                    ]);
            } catch (Throwable) {
                return $this->batchFailure('error', $affiliateId, 'network_error', 'Không kết nối được tới Shopee /api/v1/link/gen_by_custom.', needsRefresh: true);
            }

            $issue = $this->classifyShopeeResponseError($response);
            if ($issue !== null) {
                return [
                    ...$this->batchFailure($issue['status'], $affiliateId, $issue['error_code'], $issue['message'], needsRefresh: true),
                    ...(isset($issue['retry_after']) ? ['retry_after' => $issue['retry_after']] : []),
                ];
            }

            $data = $response->json('data');
            $shortLink = is_array($data)
                ? trim((string) ($data['short_link'] ?? $data['link'] ?? $data['shortLink'] ?? ''))
                : '';
            $longLink = is_array($data) && is_string($data['long_link'] ?? $data['longLink'] ?? null)
                ? trim((string) ($data['long_link'] ?? $data['longLink']))
                : null;

            $verified = $shortLink !== ''
                ? $this->redirectVerifier->verifyOfficialShortLink($shortLink, $productUrl, $affiliateId, $slots)
                : ['ok' => false, 'reason' => 'missing_short_link', 'message' => 'Shopee v1 không trả về short_link.'];

            if (! $verified['ok']) {
                $allVerified = false;
                $items[] = [
                    'originalLink' => $productUrl,
                    'shortLink' => null,
                    'longLink' => $longLink,
                    'failCode' => 1,
                    'error' => $verified['message'] ?? 'Không xác minh được chuyển hướng link rút gọn.',
                ];

                continue;
            }

            $items[] = [
                'originalLink' => $productUrl,
                'shortLink' => $shortLink,
                'longLink' => $longLink,
                'failCode' => 0,
                'error' => null,
            ];
        }

        if (! $allVerified) {
            return [
                'ok' => false,
                'status' => 'error',
                'affiliate_id' => $affiliateId,
                'endpoint_used' => self::LEGACY_CUSTOM_PATH,
                'needs_refresh' => true,
                'error_code' => 'unverified_short_link',
                'error' => $items[0]['error'] ?? 'Link trả về từ Shopee v1 không khớp xác minh redirect.',
                'items' => $items,
            ];
        }

        return [
            'ok' => true,
            'status' => 'ready',
            'affiliate_id' => $affiliateId,
            'endpoint_used' => self::LEGACY_CUSTOM_PATH,
            'needs_refresh' => false,
            'error_code' => null,
            'error' => null,
            'items' => $items,
        ];
    }

    /**
     * Delegates `batchCustomLink` execution to the loopback LG Chromium worker (`127.0.0.1:8767`)
     * so Shopee's official browser `sz-sdk` (`window.__fu_hook`) signs the request natively.
     *
     * @param  list<string>  $cleanUrls
     * @param  list<string>  $slots
     * @return array<string, mixed>|null
     */
    private function tryLgChromiumBatchCustomLink(
        array $cleanUrls,
        string $affiliateId,
        array $slots,
        string $cookieHeader,
    ): ?array {
        $token = $this->lgBridgeToken();
        if ($token === '') {
            return null;
        }

        $response = null;
        for ($attempt = 0; $attempt < 4; $attempt++) {
            try {
                $response = Http::acceptJson()
                    ->withToken($token)
                    ->withoutRedirecting()
                    ->connectTimeout(2)
                    ->timeout(25)
                    ->post(self::LG_PORTAL_BASE_URL.'/v1/portal-short-links', [
                        'affiliate_id' => $affiliateId,
                        'product_urls' => $cleanUrls,
                        'sub_ids' => $slots,
                        'cookie_header' => $cookieHeader,
                    ]);
            } catch (Throwable) {
                return null;
            }

            if ($response->status() === 503 && in_array((string) $response->json('status'), ['busy', 'connecting'], true) && $attempt < 3) {
                usleep(400_000);

                continue;
            }

            break;
        }

        if ($response === null) {
            return null;
        }

        $data = $response->json();
        if (! is_array($data)) {
            return null;
        }

        $csrf = is_string($data['csrf_token'] ?? null) ? trim($data['csrf_token']) : '';
        if ($csrf !== '') {
            Cache::put(self::CSRF_CACHE_KEY, $csrf, now()->addMinutes(60));
        }

        $rotatedCookies = is_string($data['cookie_header'] ?? null) ? trim($data['cookie_header']) : '';
        if ($rotatedCookies !== '') {
            $this->persistRotatedCookies($rotatedCookies);
        }

        if (! $response->successful() || ($data['ok'] ?? false) !== true) {
            $status = is_string($data['status'] ?? null) ? trim($data['status']) : 'error';
            if (in_array($status, ['busy', 'connecting'], true)) {
                return null;
            }

            return $this->batchFailure(
                in_array($status, ['cookie_expired', 'verification_required', 'rate_limited', 'error'], true) ? $status : 'error',
                $affiliateId,
                is_string($data['error_code'] ?? null) && $data['error_code'] !== '' ? $data['error_code'] : 'lg_portal_failed',
                is_string($data['error'] ?? null) && $data['error'] !== '' ? $data['error'] : 'Phiên Chromium LG không tạo được short link.',
                needsRefresh: true,
            );
        }

        $rows = is_array($data['items'] ?? null) ? $data['items'] : [];
        if (count($rows) !== count($cleanUrls)) {
            return $this->batchFailure('error', $affiliateId, 'invalid_lg_response', 'Phản hồi short link từ Chromium LG không đầy đủ.', needsRefresh: true);
        }

        $items = [];
        $allVerified = true;
        foreach ($cleanUrls as $index => $productUrl) {
            $row = is_array($rows[$index] ?? null) ? $rows[$index] : [];
            $shortLink = is_string($row['shortLink'] ?? null) ? trim($row['shortLink']) : '';
            $longLink = is_string($row['longLink'] ?? null) ? trim($row['longLink']) : null;
            $failCode = is_numeric($row['failCode'] ?? null) ? (int) $row['failCode'] : 0;

            $verified = ($failCode === 0 && $shortLink !== '')
                ? $this->redirectVerifier->verifyOfficialShortLink($shortLink, $productUrl, $affiliateId, $slots)
                : ['ok' => false, 'reason' => 'missing_short_link', 'message' => (string) ($row['error'] ?? 'Chromium LG không trả về shortLink hợp lệ.')];

            if (! $verified['ok']) {
                $allVerified = false;
                $items[] = [
                    'originalLink' => $productUrl,
                    'shortLink' => null,
                    'longLink' => $longLink,
                    'failCode' => $failCode !== 0 ? $failCode : 1,
                    'error' => $verified['message'] ?? 'Không xác minh được chuyển hướng link rút gọn.',
                ];

                continue;
            }

            $items[] = [
                'originalLink' => $productUrl,
                'shortLink' => $shortLink,
                'longLink' => $longLink,
                'failCode' => 0,
                'error' => null,
            ];
        }

        $endpointUsed = is_string($data['endpoint_used'] ?? null) && trim($data['endpoint_used']) !== ''
            ? trim($data['endpoint_used'])
            : 'lg_chromium:'.self::GQL_BATCH_CUSTOM_PATH;

        if (! $allVerified) {
            return [
                'ok' => false,
                'status' => 'error',
                'affiliate_id' => $affiliateId,
                'endpoint_used' => $endpointUsed,
                'needs_refresh' => true,
                'error_code' => 'unverified_short_link',
                'error' => $items[0]['error'] ?? 'Một hoặc nhiều link từ Chromium LG không vượt qua xác minh 3xx.',
                'items' => $items,
            ];
        }

        return [
            'ok' => true,
            'status' => 'ready',
            'affiliate_id' => $affiliateId,
            'endpoint_used' => $endpointUsed,
            'needs_refresh' => false,
            'error_code' => null,
            'error' => null,
            'items' => $items,
        ];
    }

    /**
     * @param  list<string>  $cleanUrls
     * @param  list<string>  $slots
     * @return array<string, mixed>
     */
    private function tryGqlBatchCustomLink(
        array $cleanUrls,
        string $affiliateId,
        array $slots,
        string $cookieHeader,
        string $csrfToken,
    ): array {
        $advancedLinkParams = [
            'subId1' => $slots[0],
            'subId2' => $slots[1],
            'subId3' => $slots[2],
            'subId4' => $slots[3],
            'subId5' => $slots[4],
        ];

        $linkParams = array_map(
            static fn (string $url): array => [
                'originalLink' => $url,
                'advancedLinkParams' => $advancedLinkParams,
            ],
            $cleanUrls,
        );

        try {
            $response = $this->portalHttp($cookieHeader, $csrfToken, timeout: 8)
                ->withHeaders([
                    'x-sz-sdk-version' => self::SZ_SDK_VERSION,
                    'af-ac-enc-dat' => bin2hex(random_bytes(8)),
                ])
                ->post(self::PORTAL_ORIGIN.self::GQL_BATCH_CUSTOM_PATH, [
                    'operationName' => 'batchGetCustomLink',
                    'query' => self::GQL_BATCH_CUSTOM_LINK_QUERY,
                    'variables' => [
                        'linkParams' => $linkParams,
                        'sourceCaller' => 'CUSTOM_LINK_CALLER',
                    ],
                ]);
        } catch (Throwable) {
            return $this->batchFailure('error', $affiliateId, 'network_error', 'Không kết nối được tới Shopee GraphQL batchCustomLink.', needsRefresh: true);
        }

        $issue = $this->classifyShopeeResponseError($response, isGraphQl: true);
        if ($issue !== null) {
            return [
                ...$this->batchFailure($issue['status'], $affiliateId, $issue['error_code'], $issue['message'], needsRefresh: true),
                ...(isset($issue['retry_after']) ? ['retry_after' => $issue['retry_after']] : []),
            ];
        }

        $rows = $response->json('data.batchCustomLink');
        if (! is_array($rows) || count($rows) !== count($cleanUrls)) {
            return $this->batchFailure('error', $affiliateId, 'invalid_gql_response', 'Phản hồi batchCustomLink từ Shopee không đầy đủ.', needsRefresh: true);
        }

        $items = [];
        $allVerified = true;

        foreach ($cleanUrls as $index => $productUrl) {
            $row = is_array($rows[$index] ?? null) ? $rows[$index] : [];
            $failCode = is_numeric($row['failCode'] ?? null) ? (int) $row['failCode'] : 0;
            $shortLink = is_string($row['shortLink'] ?? null) ? trim($row['shortLink']) : '';
            $longLink = is_string($row['longLink'] ?? null) ? trim($row['longLink']) : null;

            if ($failCode !== 0 || $shortLink === '') {
                $allVerified = false;
                $items[] = [
                    'originalLink' => $productUrl,
                    'shortLink' => null,
                    'longLink' => $longLink,
                    'failCode' => $failCode !== 0 ? $failCode : 1,
                    'error' => $failCode === 2 ? 'URL không hợp lệ trên Shopee.' : "Shopee batchCustomLink failCode={$failCode}.",
                ];

                continue;
            }

            $verified = $this->redirectVerifier->verifyOfficialShortLink($shortLink, $productUrl, $affiliateId, $slots);
            if (! $verified['ok']) {
                $allVerified = false;
                $items[] = [
                    'originalLink' => $productUrl,
                    'shortLink' => null,
                    'longLink' => $longLink,
                    'failCode' => 1,
                    'error' => $verified['message'] ?? 'Không xác minh được chuyển hướng link rút gọn.',
                ];

                continue;
            }

            $items[] = [
                'originalLink' => $productUrl,
                'shortLink' => $shortLink,
                'longLink' => $longLink,
                'failCode' => 0,
                'error' => null,
            ];
        }

        if (! $allVerified) {
            return [
                'ok' => false,
                'status' => 'error',
                'affiliate_id' => $affiliateId,
                'endpoint_used' => self::GQL_BATCH_CUSTOM_PATH,
                'needs_refresh' => true,
                'error_code' => 'unverified_short_link',
                'error' => $items[0]['error'] ?? 'Một hoặc nhiều link không vượt qua xác minh redirect.',
                'items' => $items,
            ];
        }

        return [
            'ok' => true,
            'status' => 'ready',
            'affiliate_id' => $affiliateId,
            'endpoint_used' => self::GQL_BATCH_CUSTOM_PATH,
            'needs_refresh' => false,
            'error_code' => null,
            'error' => null,
            'items' => $items,
        ];
    }

    private function resolveCsrfToken(string $cookieHeader): string
    {
        $cached = Cache::get(self::CSRF_CACHE_KEY);
        if (is_string($cached) && trim($cached) !== '') {
            return trim($cached);
        }

        try {
            $resp = $this->portalHttp($cookieHeader, timeout: 4)
                ->get(self::PORTAL_ORIGIN.self::CONFIG_PATH);
            $headerToken = $this->extractCsrfToken($resp);
            if ($headerToken !== null) {
                Cache::put(self::CSRF_CACHE_KEY, $headerToken, now()->addMinutes(60));

                return $headerToken;
            }
        } catch (Throwable) {
            // Fall through to csrftoken cookie if present.
        }

        $pairs = $this->parseHeaderToMap($cookieHeader);

        return trim((string) ($pairs['csrftoken'] ?? ''));
    }

    private function inferStrategyFromEndpoint(?string $endpointUsed): ?string
    {
        if (! is_string($endpointUsed) || trim($endpointUsed) === '') {
            return null;
        }

        return match (true) {
            $endpointUsed === self::LEGACY_ITEM_PATH => 'v1_gen_by_item',
            $endpointUsed === self::LEGACY_CUSTOM_PATH => 'v1_gen_by_custom',
            $endpointUsed === self::CONVERSION_PATH => 'v3_conversion_raw',
            str_starts_with($endpointUsed, 'lg_chromium:') => 'lg_chromium',
            default => null,
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function fastHttpOptions(): array
    {
        $options = [
            'force_ip_resolve' => 'v4',
        ];
        if (defined('CURL_HTTP_VERSION_2_0')) {
            $options['version'] = '2.0';
        }
        if (defined('CURLOPT_TCP_KEEPALIVE')) {
            $options['curl'] = [CURLOPT_TCP_KEEPALIVE => 1];
        }

        return $options;
    }

    private function portalHttp(string $cookieHeader, ?string $csrfToken = null, int $timeout = 8): PendingRequest
    {
        $headers = [
            'Accept' => 'application/json, text/plain, */*',
            'Accept-Language' => 'vi-VN,vi;q=0.9,en-US;q=0.8,en;q=0.7',
            'Affiliate-Program-Type' => '1',
            'Cookie' => $cookieHeader,
            'Origin' => self::PORTAL_ORIGIN,
            'Referer' => self::PORTAL_ORIGIN.'/offer/custom_link',
            'Sec-Ch-Ua' => '"Chromium";v="140", "Not=A?Brand";v="24", "Google Chrome";v="140"',
            'Sec-Ch-Ua-Mobile' => '?0',
            'Sec-Ch-Ua-Platform' => '"Windows"',
            'Sec-Fetch-Dest' => 'empty',
            'Sec-Fetch-Mode' => 'cors',
            'Sec-Fetch-Site' => 'same-origin',
            'User-Agent' => self::USER_AGENT,
        ];

        if ($csrfToken !== null && trim($csrfToken) !== '') {
            $headers['CSRF-token'] = trim($csrfToken);
        }

        return Http::connectTimeout(2)
            ->timeout($timeout)
            ->withoutRedirecting()
            ->withOptions($this->fastHttpOptions())
            ->withHeaders($headers);
    }

    private function shopeeAuthHttp(string $cookieHeader = '', ?string $csrfToken = null, int $timeout = 8): PendingRequest
    {
        $headers = [
            'Accept' => 'application/json',
            'Accept-Language' => 'vi-VN,vi;q=0.9,en-US;q=0.8,en;q=0.7',
            'Origin' => self::SHOPEE_ORIGIN,
            'Referer' => self::SHOPEE_ORIGIN.'/buyer/login?next='.rawurlencode(self::PORTAL_ORIGIN.'/offer/custom_link'),
            'Sec-Ch-Ua' => '"Chromium";v="140", "Not=A?Brand";v="24", "Google Chrome";v="140"',
            'Sec-Ch-Ua-Mobile' => '?0',
            'Sec-Ch-Ua-Platform' => '"Windows"',
            'Sec-Fetch-Dest' => 'empty',
            'Sec-Fetch-Mode' => 'cors',
            'Sec-Fetch-Site' => 'same-origin',
            'User-Agent' => self::USER_AGENT,
            'X-Api-Source' => 'pc',
            'X-Requested-With' => 'XMLHttpRequest',
            'X-Shopee-Language' => 'vi',
        ];

        if ($cookieHeader !== '') {
            $headers['Cookie'] = $cookieHeader;
        }

        if ($csrfToken !== null && trim($csrfToken) !== '') {
            $headers['X-CSRFToken'] = trim($csrfToken);
        }

        return Http::connectTimeout(2)
            ->timeout($timeout)
            ->withoutRedirecting()
            ->withOptions($this->fastHttpOptions())
            ->withHeaders($headers);
    }

    private function lgBridgeAvailable(): bool
    {
        return $this->lgBridgeToken() !== '';
    }

    private function lgBridgeToken(): string
    {
        return $this->redirectVerifier->localLgConsoleToken();
    }

    /**
     * Verifies or syncs the portal cookie session inside the local LG Chromium worker (`127.0.0.1:8767`).
     *
     * @return array{ok: bool, affiliate_id: ?string, user_name: ?string, csrf_token: ?string, cookie_header: string}|null
     */
    private function requestLgPortalSession(string $cookieHeader, ?string $expectedAffiliateId, bool $forceReload): ?array
    {
        $token = $this->lgBridgeToken();
        if ($token === '') {
            return null;
        }

        $response = null;
        for ($attempt = 0; $attempt < 3; $attempt++) {
            try {
                $response = Http::acceptJson()
                    ->withToken($token)
                    ->withoutRedirecting()
                    ->connectTimeout(2)
                    ->timeout(25)
                    ->post(self::LG_PORTAL_BASE_URL.'/v1/portal-session', [
                        'cookie_header' => $cookieHeader,
                        'expected_affiliate_id' => $expectedAffiliateId ?? '',
                        'force_reload' => $forceReload,
                    ]);
            } catch (Throwable) {
                return null;
            }

            if ($response->status() === 503 && in_array((string) $response->json('status'), ['busy', 'connecting'], true) && $attempt < 2) {
                usleep(400_000);

                continue;
            }

            break;
        }

        if ($response === null || ! $response->successful()) {
            return null;
        }

        $data = $response->json();
        if (! is_array($data) || ($data['ok'] ?? false) !== true) {
            return null;
        }

        $affiliateId = is_string($data['affiliate_id'] ?? null) && preg_match(self::AFFILIATE_ID_PATTERN, trim($data['affiliate_id'])) === 1
            ? trim($data['affiliate_id'])
            : null;
        $userName = is_string($data['user_name'] ?? null) && trim($data['user_name']) !== ''
            ? mb_substr(trim($data['user_name']), 0, 120)
            : null;
        $csrf = is_string($data['csrf_token'] ?? null) && trim($data['csrf_token']) !== ''
            ? trim($data['csrf_token'])
            : null;
        $returnedCookie = is_string($data['cookie_header'] ?? null) ? trim($data['cookie_header']) : '';

        return [
            'ok' => $affiliateId !== null,
            'affiliate_id' => $affiliateId,
            'user_name' => $userName,
            'csrf_token' => $csrf,
            'cookie_header' => $returnedCookie,
        ];
    }

    private function buildAnRedirLongLink(string $productUrl, string $affiliateId): string
    {
        return 'https://s.shopee.vn/an_redir?'.http_build_query([
            'origin_link' => $productUrl,
            'affiliate_id' => $affiliateId,
        ], '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * @param  array<string, array<string, mixed>>  $results
     */
    private function summarizeNonSapErrors(array $results): string
    {
        $parts = [];
        foreach ($results as $label => $result) {
            $code = is_string($result['error_code'] ?? null) ? trim($result['error_code']) : '';
            if ($code !== '' && ! in_array($code, ['90309999', 'http_403_verification', 'verification_required'], true)) {
                $parts[] = "{$label}:{$code}";
            }
        }

        return implode(', ', $parts);
    }

    /**
     * @param  array<string, string>  $pairs
     * @return array<string, string>
     */
    private function mergeCookieHeaderString(array $pairs, string $rawHeader): array
    {
        $incoming = $this->parseHeaderToMap($rawHeader);
        foreach ($incoming as $name => $value) {
            $pairs[$name] = $value;
        }

        return $pairs;
    }

    private function persistRotatedCookies(string $rotatedHeader): void
    {
        $settings = AppSetting::current(fresh: true);
        $currentHeader = $settings->decryptedShopeePortalCookie();
        if ($currentHeader === '') {
            return;
        }

        $merged = $this->mergeCookieHeaderString($this->parseHeaderToMap($currentHeader), $rotatedHeader);
        $formatted = $this->formatCookiePairs($merged);
        if ($formatted !== '' && $formatted !== $currentHeader && strlen($formatted) <= self::MAX_COOKIE_HEADER_BYTES) {
            $settings->saveShopeePortalCookie($formatted, [
                'cookie_names' => array_keys($merged),
            ]);
        }
    }

    /**
     * @return array{
     *     ok: bool,
     *     completed: bool,
     *     terminal: bool,
     *     status: string,
     *     affiliate_id: null,
     *     user_name: null,
     *     diagnostic_link: null,
     *     error_code: ?string,
     *     message: string
     * }
     */
    private function qrPollResult(
        bool $ok,
        bool $completed,
        bool $terminal,
        string $status,
        string $message,
        ?string $errorCode = null,
    ): array {
        return [
            'ok' => $ok,
            'completed' => $completed,
            'terminal' => $terminal,
            'status' => $status,
            'affiliate_id' => null,
            'user_name' => null,
            'diagnostic_link' => null,
            'error_code' => $errorCode,
            'message' => $message,
        ];
    }

    /**
     * Classifies Shopee Portal HTTP / JSON errors into actionable states:
     * cookie_expired, verification_required, rate_limited, csrf_invalid, or error.
     *
     * @return array{status: string, error_code: string, message: string, retry_after?: int}|null
     */
    private function classifyShopeeResponseError(Response $response, bool $isGraphQl = false): ?array
    {
        $status = $response->status();
        $location = strtolower((string) $response->header('Location'));

        if ($status >= 300 && $status < 400) {
            if (str_contains($location, '/verify/traffic') || str_contains($location, '/verify/captcha')) {
                return [
                    'status' => 'verification_required',
                    'error_code' => 'verification_required',
                    'message' => 'Shopee chuyển hướng sang trang xác thực (/verify/traffic). Hãy bấm Làm mới để khởi tạo lại CSRF/phiên.',
                ];
            }

            if (str_contains($location, '/buyer/login') || str_contains($location, 'accounts.google.com')) {
                return [
                    'status' => 'cookie_expired',
                    'error_code' => 'cookie_expired',
                    'message' => 'Cookie Shopee Affiliate đã hết hạn (chuyển hướng đăng nhập). Vui lòng dán Cookie mới.',
                ];
            }
        }

        if ($status === 429) {
            $retryAfter = max(15, min(300, (int) ($response->header('Retry-After') ?: 60)));

            return [
                'status' => 'rate_limited',
                'error_code' => 'rate_limited',
                'message' => "Shopee giới hạn tần suất (HTTP 429). Tạm giãn nhịp {$retryAfter}s hoặc bấm Làm mới.",
                'retry_after' => $retryAfter,
            ];
        }

        $json = $response->json();
        $body = is_array($json) ? $json : [];

        // Shopee SGW anti-bot / verification challenge payload (both verbose and compact indexed forms).
        $sgwError = $body['error'] ?? $body['3'] ?? null;
        $actionType = $body['action_type'] ?? $body['0'] ?? null;
        $redirectToError = $body['redirect_to_error_page'] ?? $body['9'] ?? false;
        if ((int) $sgwError === 90309999 || ((int) $actionType === 2 && $redirectToError === true) || $status === 403) {
            $trackingId = is_string($body['tracking_id'] ?? $body['1'] ?? null)
                ? trim((string) ($body['tracking_id'] ?? $body['1']))
                : '';
            $suffix = $trackingId !== '' ? " (tracking_id: {$trackingId})" : '';

            return [
                'status' => 'verification_required',
                'error_code' => (int) $sgwError === 90309999 ? '90309999' : 'http_403_verification',
                'message' => "Shopee yêu cầu xác thực lưu lượng{$suffix}. Nếu không xác thực sẽ báo lỗi tạm thời — bấm Làm mới để thử lại.",
            ];
        }

        if ($status === 401) {
            return [
                'status' => 'cookie_expired',
                'error_code' => 'cookie_expired',
                'message' => 'Cookie Shopee Affiliate bị từ chối (HTTP 401). Vui lòng cập nhật Cookie mới.',
            ];
        }

        // Portal REST business codes (verified from Shopee live bundle: 30001 = no login, 30002 = cookie incorrect).
        if (array_key_exists('code', $body)) {
            $code = (int) $body['code'];
            $msg = trim((string) ($body['msg'] ?? $body['message'] ?? ''));
            $lower = strtolower($msg);

            if (in_array($code, [30001, 30002], true) || str_contains($lower, 'no login') || str_contains($lower, 'cookie incorrect')) {
                return [
                    'status' => 'cookie_expired',
                    'error_code' => (string) $code,
                    'message' => 'Phiên Cookie Shopee đã hết hạn hoặc không hợp lệ (mã '.$code.($msg !== '' ? ": {$msg}" : '').'). Vui lòng dán Cookie mới.',
                ];
            }

            if (str_contains($lower, 'csrf')) {
                return [
                    'status' => 'verification_required',
                    'error_code' => 'csrf_invalid',
                    'message' => 'CSRF token đã hết hiệu lực. Bấm Làm mới để cấp lại token mới.',
                ];
            }

            if ($code !== 0) {
                return [
                    'status' => 'error',
                    'error_code' => 'shopee_code_'.$code,
                    'message' => $msg !== '' ? "Shopee trả về lỗi ({$code}): {$msg}" : "Shopee trả về mã lỗi {$code}.",
                ];
            }
        }

        if ($isGraphQl && ! empty($body['errors']) && is_array($body['errors'])) {
            $first = is_array($body['errors'][0] ?? null) ? $body['errors'][0] : [];
            $errMsg = trim((string) ($first['message'] ?? 'Shopee GraphQL error.'));
            $extCode = (string) ($first['extensions']['code'] ?? '');
            $haystack = strtolower($extCode.' '.$errMsg);

            if (in_array($extCode, ['30001', '30002'], true) || str_contains($haystack, 'no login') || str_contains($haystack, 'unauthorized')) {
                return [
                    'status' => 'cookie_expired',
                    'error_code' => $extCode !== '' ? $extCode : 'cookie_expired',
                    'message' => 'Cookie Shopee Affiliate đã hết hạn trên GraphQL. Vui lòng cập nhật Cookie mới.',
                ];
            }

            if (str_contains($haystack, 'csrf')) {
                return [
                    'status' => 'verification_required',
                    'error_code' => 'csrf_invalid',
                    'message' => 'CSRF token không hợp lệ trên GraphQL. Bấm Làm mới để thử lại.',
                ];
            }

            return [
                'status' => 'error',
                'error_code' => $extCode !== '' ? $extCode : 'graphql_error',
                'message' => $errMsg,
            ];
        }

        if ($response->failed() || ! is_array($json)) {
            return [
                'status' => 'error',
                'error_code' => 'http_'.$status,
                'message' => "Shopee Affiliate trả về phản hồi không hợp lệ (HTTP {$status}).",
            ];
        }

        return null;
    }

    /**
     * @param  list<string>  $cookieNames
     * @return array{
     *     ok: false,
     *     status: string,
     *     affiliate_id: null,
     *     user_name: null,
     *     cookie_names: list<string>,
     *     diagnostic_link: null,
     *     error_code: string,
     *     message: string
     * }
     */
    private function recordSessionFailure(
        AppSetting $settings,
        string $status,
        string $errorCode,
        string $message,
        array $cookieNames,
        ?int $retryAfter = null,
    ): array {
        if ($status === 'rate_limited') {
            $wait = max(15, min(300, (int) ($retryAfter ?: 60)));
            Cache::put(self::RATE_LIMIT_COOLDOWN_KEY, time() + $wait, $wait + 5);
        } elseif ($status === 'verification_required') {
            Cache::put(self::VERIFICATION_COOLDOWN_KEY, time() + 60, 65);
        }

        $settings->updateShopeePortalCookieMeta([
            'status' => $status,
            'cookie_names' => $cookieNames,
            'last_error_code' => $errorCode,
            'last_error_message' => $message,
            'last_checked_at' => now()->toIso8601String(),
        ]);

        return [
            'ok' => false,
            'status' => $status,
            'affiliate_id' => null,
            'user_name' => null,
            'cookie_names' => $cookieNames,
            'diagnostic_link' => null,
            'error_code' => $errorCode,
            'message' => $message,
        ];
    }

    /**
     * @return array{
     *     ok: false,
     *     status: string,
     *     affiliate_id: string,
     *     endpoint_used: null,
     *     needs_refresh: bool,
     *     error_code: string,
     *     error: string,
     *     items: list<never>
     * }
     */
    private function batchFailure(
        string $status,
        string $affiliateId,
        string $errorCode,
        string $error,
        bool $needsRefresh = false,
    ): array {
        return [
            'ok' => false,
            'status' => $status,
            'affiliate_id' => $affiliateId,
            'endpoint_used' => null,
            'needs_refresh' => $needsRefresh,
            'error_code' => $errorCode,
            'error' => $error,
            'items' => [],
        ];
    }

    private function extractCsrfToken(Response $response): ?string
    {
        $header = trim((string) $response->header('csrf-token'));
        if ($header !== '') {
            return $header;
        }

        $bodyToken = $response->json('data.csrf_token');

        return is_string($bodyToken) && trim($bodyToken) !== '' ? trim($bodyToken) : null;
    }

    /**
     * @param  array<string, mixed>  $statusData
     * @param  array<string, mixed>  $profileData
     */
    private function extractAffiliateId(array $statusData, array $profileData): ?string
    {
        foreach ([$statusData['affiliate_id'] ?? null, $statusData['affiliateId'] ?? null, $profileData['affiliate_id'] ?? null, $profileData['affiliateId'] ?? null] as $candidate) {
            if (is_int($candidate) || is_string($candidate)) {
                $id = trim((string) $candidate);
                if (preg_match(self::AFFILIATE_ID_PATTERN, $id) === 1) {
                    return $id;
                }
            }
        }

        return null;
    }

    /**
     * @param  list<mixed>  $candidates
     */
    private function firstNonEmptyString(array $candidates): ?string
    {
        foreach ($candidates as $candidate) {
            if (is_string($candidate) && trim($candidate) !== '') {
                return mb_substr(trim($candidate), 0, 120);
            }
        }

        return null;
    }

    /**
     * @param  array<string, string>  $pairs
     * @return array<string, string>
     */
    private function mergeSetCookieHeaders(array $pairs, Response $response): array
    {
        $rawHeaders = $response->headers();
        $setCookies = [];
        foreach ($rawHeaders as $headerName => $values) {
            if (strtolower((string) $headerName) === 'set-cookie') {
                foreach ((array) $values as $line) {
                    if (is_string($line) && trim($line) !== '') {
                        $setCookies[] = $line;
                    }
                }
            }
        }

        foreach ($setCookies as $setCookie) {
            $firstSegment = trim(explode(';', $setCookie, 2)[0]);
            if (! str_contains($firstSegment, '=')) {
                continue;
            }
            [$name, $value] = explode('=', $firstSegment, 2);
            $name = trim($name);
            $value = trim($value);
            if ($value === '' || strtolower($value) === 'deleted') {
                continue;
            }
            $this->appendValidatedCookiePair($pairs, $name, $value);
        }

        return $pairs;
    }

    /**
     * @param  array<string, string>  $pairs
     */
    private function parseCookieHeaderPairs(array &$pairs, string $segment): void
    {
        foreach (explode(';', $segment) as $part) {
            $part = trim($part);
            if ($part === '' || ! str_contains($part, '=')) {
                continue;
            }
            [$name, $value] = explode('=', $part, 2);
            $this->appendValidatedCookiePair($pairs, $name, $value);
        }
    }

    /**
     * @param  array<string, string>  $pairs
     */
    private function appendValidatedCookiePair(array &$pairs, string $rawName, string $rawValue): void
    {
        $name = trim($rawName);
        $value = trim(str_replace(["\r", "\n", "\0"], '', $rawValue));

        if ($name === '' || $value === '' || in_array(strtolower($name), self::COOKIE_ATTRIBUTE_NAMES, true)) {
            return;
        }

        if (preg_match('/^[A-Za-z0-9!#$%&\'*+\-.^_`|~]{1,128}$/D', $name) !== 1) {
            return;
        }

        if (str_contains($value, ';')) {
            return;
        }

        $pairs[$name] = $value;
    }

    /**
     * @return array<string, string>
     */
    private function parseHeaderToMap(string $cookieHeader): array
    {
        $pairs = [];
        $this->parseCookieHeaderPairs($pairs, $cookieHeader);

        return $pairs;
    }

    /**
     * @param  array<string, string>  $pairs
     */
    private function formatCookiePairs(array $pairs): string
    {
        $segments = [];
        foreach ($pairs as $name => $value) {
            $segments[] = "{$name}={$value}";
        }

        return implode('; ', $segments);
    }

    /**
     * Resolves an arbitrary Shopee product URL or short URL into canonical https://shopee.vn/product/shop_id/item_id.
     *
     * @throws ShopeeLinkException
     */
    public function canonicalizeVnProductUrl(string $rawUrl): string
    {
        $extracted = $this->affiliateService->extractUrl($rawUrl);
        $resolved = $this->affiliateService->resolveUrl($extracted);

        if ($resolved['country'] !== 'vn') {
            throw new ShopeeLinkException('Chỉ hỗ trợ tạo short link cho sản phẩm Shopee Việt Nam (shopee.vn).', 'UNSUPPORTED_COUNTRY');
        }

        return $resolved['clean_landing_url'];
    }
}
