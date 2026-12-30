<?php

namespace App\Services;

use App\Exceptions\ShopeeLinkException;
use App\Models\AppSetting;
use App\Models\ConvertedLink;
use App\Models\User;

class ManualShortlinkService
{
    public const CUSTOM_LINK_URL = 'https://affiliate.shopee.vn/offer/custom_link';

    public function __construct(
        private readonly ShopeeAffiliateService $affiliateService,
        private readonly ShopeeBrowserShortlinkClient $shortlinkClient,
        private readonly ShopeeProductMetadataService $metadataService,
    ) {}

    /**
     * Resolves and prepares a canonical Shopee VN product URL, server-locked affiliate ID,
     * exact 5 positional Sub IDs, fallback an_redir link, and portal helper metadata
     * for human-in-the-loop Custom Link creation.
     *
     * @param  array<int|string, string|null>  $subIds
     * @return array{
     *     country: string,
     *     shop_id: string,
     *     item_id: string,
     *     clean_landing_url: string,
     *     affiliate_account_id: ?int,
     *     affiliate_id: string,
     *     sub_ids: list<string>,
     *     sub_id: string,
     *     fallback_affiliate_link: string,
     *     product_name: ?string,
     *     was_short_link: bool,
     *     custom_link_url: string
     * }
     *
     * @throws ShopeeLinkException
     */
    public function prepare(string $rawInput, array $subIds = [], ?User $actor = null): array
    {
        $canonical = $this->prepareCanonical($rawInput, $subIds);
        $settings = AppSetting::current();
        $rateSnapshot = $actor !== null
            ? $actor->effectiveCashbackRate($settings)
            : (int) $settings->default_cashback_rate;

        $metadata = $this->metadataService->resolveMetadata(
            country: $canonical['country'],
            shopId: $canonical['shop_id'],
            itemId: $canonical['item_id'],
            slugName: $canonical['product_slug_name'],
            rawInput: $rawInput,
            userCashbackRate: $rateSnapshot,
            cachedAccountOfferOnly: true,
        );

        return [
            'country' => $canonical['country'],
            'shop_id' => $canonical['shop_id'],
            'item_id' => $canonical['item_id'],
            'clean_landing_url' => $canonical['clean_landing_url'],
            'affiliate_account_id' => $canonical['affiliate_account_id'],
            'affiliate_id' => $canonical['affiliate_id'],
            'sub_ids' => $canonical['sub_ids'],
            'sub_id' => $canonical['sub_id'],
            'fallback_affiliate_link' => $canonical['fallback_affiliate_link'],
            'product_name' => $metadata['product_name'],
            'was_short_link' => $canonical['was_short_link'],
            'custom_link_url' => self::CUSTOM_LINK_URL,
        ];
    }

    /**
     * Extracts exact canonical fields and 5 positional Sub IDs for an existing VN ConvertedLink
     * so an admin can manually create and verify an official short link on Shopee Affiliate Portal.
     *
     * @return array{
     *     record_id: int,
     *     country: string,
     *     shop_id: string,
     *     item_id: string,
     *     clean_landing_url: string,
     *     affiliate_id: string,
     *     sub_ids: list<string>,
     *     sub_id: string,
     *     product_name: ?string,
     *     current_affiliate_link: string,
     *     short_code: ?string,
     *     short_url: ?string,
     *     has_external_short_link: bool,
     *     custom_link_url: string
     * }
     *
     * @throws ShopeeLinkException
     */
    public function prepareForRecord(ConvertedLink $record): array
    {
        if (strtolower(trim((string) $record->country)) !== 'vn') {
            throw new ShopeeLinkException(
                'Chỉ hỗ trợ gắn link rút gọn thủ công cho bản ghi Shopee Việt Nam (VN).',
                'UNSUPPORTED_COUNTRY'
            );
        }

        $parsed = $this->affiliateService->parseCleanProductUrl(trim((string) $record->clean_landing_url));
        if ($parsed === null || $parsed['country'] !== 'vn') {
            throw new ShopeeLinkException(
                'Bản ghi không có link sản phẩm Shopee VN hợp lệ.',
                'NOT_PRODUCT_URL'
            );
        }

        $affiliateId = $this->affiliateService->validateAffiliateId($record->affiliate_id);
        $subIds = $this->normalizeSubIds($this->extractRecordSubIds($record));
        $formattedSubId = $this->affiliateService->formatSubId($subIds);

        return [
            'record_id' => $record->id,
            'country' => 'vn',
            'shop_id' => (string) ($record->shop_id ?: $parsed['shop_id']),
            'item_id' => (string) ($record->item_id ?: $parsed['item_id']),
            'clean_landing_url' => $parsed['clean_landing_url'],
            'affiliate_id' => $affiliateId,
            'sub_ids' => $subIds,
            'sub_id' => $formattedSubId,
            'product_name' => $record->product_name,
            'current_affiliate_link' => (string) $record->affiliate_link,
            'short_code' => $record->short_code,
            'short_url' => $record->shortUrl(),
            'has_external_short_link' => $record->hasExternalShortLink(),
            'custom_link_url' => self::CUSTOM_LINK_URL,
        ];
    }

    /**
     * Verifies a pasted official Shopee short link against an existing VN ConvertedLink
     * and updates only `affiliate_link` on success (preserving short_code, affiliate_id, sub_id, attribution_code).
     *
     * @return array{
     *     ok: bool,
     *     reason: ?string,
     *     message: ?string,
     *     record: ?ConvertedLink,
     *     short_link: ?string,
     *     internal_short_url: ?string
     * }
     */
    public function assignToRecord(ConvertedLink $record, string $pastedShortLink): array
    {
        if (! $record->exists) {
            return $this->operationFailure('record_not_found', 'Không tìm thấy bản ghi link cần cập nhật.');
        }

        if (strtolower(trim((string) $record->country)) !== 'vn') {
            return $this->operationFailure(
                'unsupported_country',
                'Chỉ hỗ trợ gắn link rút gọn thủ công cho bản ghi Shopee Việt Nam (VN).',
            );
        }

        $verifiedShortLink = trim($pastedShortLink);
        $subIds = $this->extractRecordSubIds($record);
        $verification = $this->shortlinkClient->verifyOfficialShortLink(
            $verifiedShortLink,
            trim((string) $record->clean_landing_url),
            trim((string) $record->affiliate_id),
            $subIds,
        );

        if (! $verification['ok']) {
            return $this->operationFailure(
                $verification['reason'] ?? 'verification_failed',
                $verification['message'] ?? 'Không xác minh được link rút gọn chính thức của Shopee.',
            );
        }

        $record->affiliate_link = $verifiedShortLink;
        $record->shortlink_provider = ConvertedLink::SHORTLINK_PROVIDER_MANUAL;
        $record->save();

        $fresh = $record->fresh();

        return [
            'ok' => true,
            'reason' => null,
            'message' => null,
            'record' => $fresh,
            'short_link' => $verifiedShortLink,
            'internal_short_url' => $fresh?->shortUrl(),
        ];
    }

    /**
     * Prepares canonical VN product payload, verifies the pasted official Shopee short link,
     * and persists a new ConvertedLink ONLY when verification passes (fail-closed).
     *
     * @param  array<int|string, string|null>  $subIds
     * @return array{
     *     ok: bool,
     *     reason: ?string,
     *     message: ?string,
     *     record: ?ConvertedLink,
     *     short_link: ?string,
     *     internal_short_url: ?string
     * }
     */
    public function createVerifiedLink(
        string $rawInput,
        array $subIds,
        string $pastedShortLink,
        ?User $actor = null,
        ?string $fallbackProductName = null,
    ): array {
        try {
            $canonical = $this->prepareCanonical($rawInput, $subIds);
        } catch (ShopeeLinkException $e) {
            return $this->operationFailure(strtolower($e->errorCode), $e->getMessage());
        }

        $verifiedShortLink = trim($pastedShortLink);
        $verification = $this->shortlinkClient->verifyOfficialShortLink(
            $verifiedShortLink,
            $canonical['clean_landing_url'],
            $canonical['affiliate_id'],
            $canonical['sub_ids'],
        );

        if (! $verification['ok']) {
            return $this->operationFailure(
                $verification['reason'] ?? 'verification_failed',
                $verification['message'] ?? 'Không xác minh được link rút gọn chính thức của Shopee.',
            );
        }

        $settings = AppSetting::current();
        $rateSnapshot = $actor !== null
            ? $actor->effectiveCashbackRate($settings)
            : (int) $settings->default_cashback_rate;

        $metadata = $this->metadataService->resolveMetadata(
            country: $canonical['country'],
            shopId: $canonical['shop_id'],
            itemId: $canonical['item_id'],
            slugName: $canonical['product_slug_name'],
            rawInput: $rawInput,
            userCashbackRate: $rateSnapshot,
            cachedAccountOfferOnly: true,
        );

        $productName = $metadata['product_name'];
        if (($productName === null || trim($productName) === '') && $fallbackProductName !== null) {
            $trimmedFallback = trim($fallbackProductName);
            if ($trimmedFallback !== '') {
                $productName = mb_substr($trimmedFallback, 0, 500);
            }
        }

        $convertedLink = ConvertedLink::create([
            'user_id' => $actor?->id,
            'affiliate_account_id' => $canonical['affiliate_account_id'],
            'affiliate_id' => $canonical['affiliate_id'],
            'country' => $canonical['country'],
            'shop_id' => $canonical['shop_id'],
            'item_id' => $canonical['item_id'],
            'product_name' => $productName,
            'product_image' => $metadata['product_image'],
            'product_price_vnd' => $metadata['product_price_vnd'],
            'product_rating' => $metadata['product_rating'],
            'product_sales' => $metadata['product_sales'],
            'shop_name' => $metadata['shop_name'],
            'category_name' => $metadata['category_name'] ?? null,
            'estimated_commission_rate' => $metadata['estimated_commission_rate'],
            'is_xtra' => (bool) ($metadata['is_xtra'] ?? false),
            'raw_input' => $canonical['clean_landing_url'],
            'clean_landing_url' => $canonical['clean_landing_url'],
            'affiliate_link' => $verifiedShortLink,
            'shortlink_provider' => ConvertedLink::SHORTLINK_PROVIDER_MANUAL,
            'sub_id' => $canonical['sub_id'] !== '' ? $canonical['sub_id'] : null,
            'source' => ConvertedLink::SOURCE_WEB,
            'cashback_rate_snapshot' => $rateSnapshot,
            'was_short_link' => $canonical['was_short_link'],
        ]);

        $fresh = $convertedLink->fresh();

        return [
            'ok' => true,
            'reason' => null,
            'message' => null,
            'record' => $fresh,
            'short_link' => $verifiedShortLink,
            'internal_short_url' => $fresh?->shortUrl(),
        ];
    }

    /**
     * Resolves active affiliate account, validates 5 positional Sub IDs, resolves and cleans
     * a Shopee VN product URL, and builds the canonical fallback an_redir link.
     *
     * @param  array<int|string, string|null>  $subIds
     * @return array{
     *     country: string,
     *     shop_id: string,
     *     item_id: string,
     *     clean_landing_url: string,
     *     product_slug_name: ?string,
     *     was_short_link: bool,
     *     affiliate_account_id: ?int,
     *     affiliate_id: string,
     *     sub_ids: list<string>,
     *     sub_id: string,
     *     fallback_affiliate_link: string
     * }
     *
     * @throws ShopeeLinkException
     */
    private function prepareCanonical(string $rawInput, array $subIds): array
    {
        $resolvedAccount = $this->affiliateService->resolveActiveAffiliateAccount();
        $slots = $this->normalizeSubIds($subIds);
        $slots[2] = $this->affiliateService->resolveTrackingChannel($slots[2]);

        $extractedUrl = $this->affiliateService->extractUrl($rawInput);
        $resolved = $this->affiliateService->resolveUrl($extractedUrl);

        if ($resolved['country'] !== 'vn') {
            throw new ShopeeLinkException(
                'Quy trình tạo link rút gọn thủ công trên Shopee Affiliate Portal chỉ hỗ trợ sản phẩm Shopee Việt Nam (shopee.vn).',
                'UNSUPPORTED_COUNTRY'
            );
        }

        $built = $this->affiliateService->buildAffiliateLink(
            $resolved['clean_landing_url'],
            $resolvedAccount['affiliate_id'],
            $slots,
        );

        return [
            'country' => $resolved['country'],
            'shop_id' => $resolved['shop_id'],
            'item_id' => $resolved['item_id'],
            'clean_landing_url' => $resolved['clean_landing_url'],
            'product_slug_name' => $resolved['product_slug_name'] ?? null,
            'was_short_link' => $resolved['was_short_link'],
            'affiliate_account_id' => $resolvedAccount['account']?->id,
            'affiliate_id' => $resolvedAccount['affiliate_id'],
            'sub_ids' => $slots,
            'sub_id' => $built['sub_id'],
            'fallback_affiliate_link' => $built['affiliate_link'],
        ];
    }

    /**
     * Normalizes up to 5 positional Sub IDs into an exact 5-element string list,
     * preserving empty interior slots, trimming whitespace, and rejecting `-` or invalid chars.
     *
     * @param  array<int|string, string|null>  $subIds
     * @return list<string>
     *
     * @throws ShopeeLinkException
     */
    private function normalizeSubIds(array $subIds): array
    {
        if (count($subIds) > 5) {
            throw new ShopeeLinkException('sub_id chỉ hỗ trợ tối đa 5 vị trí (sub1 đến sub5).', 'INVALID_SUB_ID');
        }

        $keys = array_keys($subIds);
        $namedKeys = ['sub1', 'sub2', 'sub3', 'sub4', 'sub5'];
        $hasNamedKeys = $keys !== [] && array_diff($keys, $namedKeys) === [];

        if ($hasNamedKeys) {
            $rawSlots = [
                $subIds['sub1'] ?? '',
                $subIds['sub2'] ?? '',
                $subIds['sub3'] ?? '',
                $subIds['sub4'] ?? '',
                $subIds['sub5'] ?? '',
            ];
        } else {
            $rawSlots = array_pad(array_values($subIds), 5, '');
        }

        $slots = [];
        foreach ($rawSlots as $index => $raw) {
            $val = trim((string) ($raw ?? ''));
            $slotNumber = $index + 1;

            if (str_contains($val, '-')) {
                throw new ShopeeLinkException("sub{$slotNumber} không được chứa dấu \"-\" bên trong.", 'INVALID_SUB_ID');
            }

            if (strlen($val) > 50) {
                throw new ShopeeLinkException("sub{$slotNumber} tối đa 50 ký tự.", 'INVALID_SUB_ID');
            }

            $slots[] = $val;
        }

        $this->affiliateService->formatSubId($slots);

        return $slots;
    }

    /**
     * @return list<string>
     */
    private function extractRecordSubIds(ConvertedLink $record): array
    {
        $parsed = ShopeeAffiliateService::parseSubIds($record->sub_id);

        return [
            $parsed['sub1'] ?? '',
            $parsed['sub2'] ?? '',
            $parsed['sub3'] ?? '',
            $parsed['sub4'] ?? '',
            $parsed['sub5'] ?? '',
        ];
    }

    /**
     * @return array{
     *     ok: bool,
     *     reason: ?string,
     *     message: ?string,
     *     record: ?ConvertedLink,
     *     short_link: ?string,
     *     internal_short_url: ?string
     * }
     */
    private function operationFailure(string $reason, string $message): array
    {
        return [
            'ok' => false,
            'reason' => $reason,
            'message' => $message,
            'record' => null,
            'short_link' => null,
            'internal_short_url' => null,
        ];
    }
}
