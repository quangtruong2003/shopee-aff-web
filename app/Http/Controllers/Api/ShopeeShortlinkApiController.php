<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\ShopeeLinkException;
use App\Http\Controllers\Controller;
use App\Models\AppSetting;
use App\Services\ShopeeAffiliateService;
use App\Services\ShopeePortalShortlinkClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ShopeeShortlinkApiController extends Controller
{
    public function __construct(
        private readonly ShopeePortalShortlinkClient $portalClient,
        private readonly ShopeeAffiliateService $affiliateService,
    ) {}

    /**
     * Shopee-compatible Custom Short Link API endpoint.
     * Supports both Shopee native `batchCustomLink` (`linkParams` / `variables.linkParams`)
     * and REST batch (`urls` / `url` / `originUrl` + `sub_ids` / `sub1..sub5`).
     */
    public function generate(Request $request): JsonResponse
    {
        if (! $this->hasValidBearerToken($request)) {
            return response()->json([
                'ok' => false,
                'error_code' => 'unauthorized',
                'error' => 'Bearer token không hợp lệ hoặc chưa được tạo trong trang quản trị.',
                'data' => null,
            ], 401);
        }

        try {
            $resolvedAccount = $this->affiliateService->resolveActiveAffiliateAccount();
        } catch (ShopeeLinkException $e) {
            return response()->json([
                'ok' => false,
                'error_code' => strtolower($e->errorCode),
                'error' => $e->getMessage(),
                'data' => null,
            ], 422);
        }

        $affiliateId = $resolvedAccount['affiliate_id'];
        $parsed = $this->extractRequestEntries($request);
        if ($parsed['error'] !== null) {
            return response()->json([
                'ok' => false,
                'error_code' => 'invalid_request',
                'error' => $parsed['error'],
                'data' => null,
            ], 422);
        }

        $entries = $parsed['entries'];
        if (count($entries) > ShopeePortalShortlinkClient::MAX_BATCH_URLS) {
            return response()->json([
                'ok' => false,
                'error_code' => 'exceed_links_limit',
                'error' => 'Mỗi yêu cầu chỉ hỗ trợ tối đa '.ShopeePortalShortlinkClient::MAX_BATCH_URLS.' URL.',
                'data' => null,
            ], 422);
        }

        // Group identical sub_ids into batch calls while preserving exact input order.
        $batchCustomLink = [];
        $endpointUsed = null;
        $needsRefresh = false;
        $lastErrorCode = null;
        $lastError = null;
        $httpStatus = 200;

        foreach ($entries as $entry) {
            try {
                $canonicalUrl = $this->portalClient->canonicalizeVnProductUrl($entry['original_link']);
            } catch (ShopeeLinkException $e) {
                $batchCustomLink[] = [
                    'originalLink' => $entry['original_link'],
                    'shortLink' => null,
                    'longLink' => null,
                    'failCode' => 2,
                    'error' => $e->getMessage(),
                ];
                $lastErrorCode ??= 'invalid_link';
                $lastError ??= $e->getMessage();

                continue;
            }

            $result = $this->portalClient->createShortLinks(
                [$canonicalUrl],
                $affiliateId,
                $entry['sub_ids'],
                allowAutoRefresh: true,
            );

            $endpointUsed ??= $result['endpoint_used'];

            if (! $result['ok']) {
                $needsRefresh = $needsRefresh || $result['needs_refresh'];
                $lastErrorCode = $result['error_code'];
                $lastError = $result['error'];

                if (in_array($result['status'], ['cookie_expired', 'verification_required', 'account_mismatch', 'unconfigured'], true)) {
                    $httpStatus = 503;
                    break;
                }
                if ($result['status'] === 'rate_limited') {
                    $httpStatus = 429;
                    break;
                }

                $item = $result['items'][0] ?? [
                    'originalLink' => $canonicalUrl,
                    'shortLink' => null,
                    'longLink' => null,
                    'failCode' => 1,
                    'error' => $result['error'],
                ];
                $batchCustomLink[] = $item;

                continue;
            }

            $batchCustomLink[] = $result['items'][0];
        }

        if ($httpStatus !== 200) {
            return response()->json([
                'ok' => false,
                'affiliate_id' => $affiliateId,
                'endpoint_used' => $endpointUsed,
                'needs_refresh' => $needsRefresh,
                'error_code' => $lastErrorCode,
                'error' => $lastError,
                'data' => [
                    'batchCustomLink' => $batchCustomLink,
                ],
            ], $httpStatus);
        }

        $allOk = $batchCustomLink !== [] && collect($batchCustomLink)->every(
            static fn (array $row): bool => (int) ($row['failCode'] ?? 1) === 0 && is_string($row['shortLink'] ?? null) && $row['shortLink'] !== ''
        );

        return response()->json([
            'ok' => $allOk,
            'affiliate_id' => $affiliateId,
            'endpoint_used' => $endpointUsed,
            'needs_refresh' => $needsRefresh,
            'error_code' => $allOk ? null : ($lastErrorCode ?? 'partial_failure'),
            'error' => $allOk ? null : ($lastError ?? 'Không tạo được đầy đủ link rút gọn.'),
            'data' => [
                'batchCustomLink' => $batchCustomLink,
            ],
        ], $allOk ? 200 : 422);
    }

    /**
     * Triggers a Cookie session + CSRF refresh and clears transient Shopee verification lockouts.
     */
    public function refresh(Request $request): JsonResponse
    {
        if (! $this->hasValidBearerToken($request)) {
            return response()->json([
                'ok' => false,
                'error_code' => 'unauthorized',
                'error' => 'Bearer token không hợp lệ hoặc chưa được tạo trong trang quản trị.',
            ], 401);
        }

        $runDiagnostic = $request->boolean('diagnostic', false);
        $result = $this->portalClient->refreshSession(runDiagnostic: $runDiagnostic, syncLg: true);

        return response()->json([
            'ok' => $result['ok'],
            'status' => $result['status'],
            'affiliate_id' => $result['affiliate_id'],
            'user_name' => $result['user_name'],
            'diagnostic_link' => $result['diagnostic_link'],
            'error_code' => $result['error_code'],
            'message' => $result['message'],
        ], $result['ok'] ? 200 : 503);
    }

    private function hasValidBearerToken(Request $request): bool
    {
        $configured = AppSetting::current()->decryptedShopeePortalApiToken();
        $provided = trim((string) ($request->bearerToken() ?? ''));

        if (strlen($configured) < 32 || $provided === '') {
            return false;
        }

        return hash_equals($configured, $provided);
    }

    /**
     * @return array{
     *     entries: list<array{original_link: string, sub_ids: list<string>}>,
     *     error: ?string
     * }
     */
    private function extractRequestEntries(Request $request): array
    {
        $payload = $request->all();
        $linkParams = $payload['linkParams'] ?? ($payload['variables']['linkParams'] ?? null);

        if (is_array($linkParams) && $linkParams !== []) {
            $entries = [];
            foreach ($linkParams as $item) {
                if (! is_array($item)) {
                    return ['entries' => [], 'error' => 'Mỗi phần tử trong linkParams phải là object.'];
                }
                $link = trim((string) ($item['originalLink'] ?? $item['original_link'] ?? $item['url'] ?? ''));
                if ($link === '') {
                    return ['entries' => [], 'error' => 'Thiếu originalLink trong linkParams.'];
                }
                $adv = is_array($item['advancedLinkParams'] ?? null) ? $item['advancedLinkParams'] : [];
                $subIds = [
                    trim((string) ($adv['subId1'] ?? $adv['sub_id1'] ?? '')),
                    trim((string) ($adv['subId2'] ?? $adv['sub_id2'] ?? '')),
                    trim((string) ($adv['subId3'] ?? $adv['sub_id3'] ?? '')),
                    trim((string) ($adv['subId4'] ?? $adv['sub_id4'] ?? '')),
                    trim((string) ($adv['subId5'] ?? $adv['sub_id5'] ?? '')),
                ];
                $entries[] = [
                    'original_link' => $link,
                    'sub_ids' => $subIds,
                ];
            }

            return ['entries' => $entries, 'error' => null];
        }

        $urls = [];
        if (is_array($payload['urls'] ?? null)) {
            foreach ($payload['urls'] as $u) {
                if (is_scalar($u) && trim((string) $u) !== '') {
                    $urls[] = trim((string) $u);
                }
            }
        } else {
            $single = trim((string) ($payload['url'] ?? $payload['originUrl'] ?? $payload['originalLink'] ?? $payload['product_url'] ?? ''));
            if ($single !== '') {
                $urls[] = $single;
            }
        }

        if ($urls === []) {
            return ['entries' => [], 'error' => 'Vui lòng truyền linkParams hoặc urls/url sản phẩm Shopee VN.'];
        }

        $rawSubs = is_array($payload['sub_ids'] ?? null)
            ? array_values($payload['sub_ids'])
            : [
                $payload['sub1'] ?? $payload['sub_id1'] ?? '',
                $payload['sub2'] ?? $payload['sub_id2'] ?? '',
                $payload['sub3'] ?? $payload['sub_id3'] ?? '',
                $payload['sub4'] ?? $payload['sub_id4'] ?? '',
                $payload['sub5'] ?? $payload['sub_id5'] ?? '',
            ];

        if (count($rawSubs) > 5) {
            return ['entries' => [], 'error' => 'sub_ids chỉ hỗ trợ tối đa 5 vị trí.'];
        }

        $slots = array_pad(
            array_map(static fn (mixed $v): string => is_scalar($v) ? trim((string) $v) : '', $rawSubs),
            5,
            '',
        );

        $entries = array_map(
            static fn (string $u): array => ['original_link' => $u, 'sub_ids' => $slots],
            $urls,
        );

        return ['entries' => $entries, 'error' => null];
    }
}
