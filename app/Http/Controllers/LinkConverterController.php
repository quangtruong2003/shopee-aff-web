<?php

namespace App\Http\Controllers;

use App\Exceptions\ShopeeLinkException;
use App\Models\AffiliateAccount;
use App\Models\AppSetting;
use App\Models\ConvertedLink;
use App\Models\User;
use App\Services\SeoConversionTracker;
use App\Services\SeoProductCandidates;
use App\Services\ShopeeAffiliateService;
use App\Services\ShopeeProductMetadataService;
use App\Services\ShopeeProductOfferService;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class LinkConverterController extends Controller
{
    public function index(Request $request): View
    {
        $settings = AppSetting::current();
        $user = $request->user();
        $activeAccount = AffiliateAccount::active();
        $configuredFallback = $settings->effectiveShopeeFallbackAffiliateId();
        $affiliateIdLocked = $activeAccount !== null || $configuredFallback !== null;

        $affiliateService = app(ShopeeAffiliateService::class);
        $prefillProduct = $this->normalizePrefill($request->query('product'), $affiliateService);
        $defaultChannel = $affiliateService->configuredTrackingChannel($activeAccount?->default_sub3)
            ?? $affiliateService->configuredTrackingChannel($settings->effectiveDefaultSub3Source());
        $defaultSubIds = [
            $activeAccount?->default_sub1 ?? '',
            $activeAccount?->default_sub2 ?? $settings->effectiveDefaultSub2Campaign(),
            $defaultChannel ?? 'messenger / threads / ...',
            '',
            '',
        ];

        return view('converter', [
            'appSetting' => $settings,
            'affiliateIdLocked' => $affiliateIdLocked,
            'defaultSubIds' => $defaultSubIds,
            'effectiveCashbackRate' => $user ? $user->effectiveCashbackRate($settings) : (int) $settings->default_cashback_rate,
            'recentLinks' => $user ? $this->latestLinks($user) : collect(),
            'dataApiConfigured' => $settings->isShopeeDataApiConfigured(),
            'prefillProduct' => $prefillProduct,
        ]);
    }

    public function recentLinks(Request $request): View
    {
        return view('partials.recent-links', [
            'recentLinks' => $this->latestLinks($request->user()),
            'isAdmin' => (bool) $request->user()->is_admin,
        ]);
    }

    public function convert(Request $request, ShopeeAffiliateService $service): JsonResponse|RedirectResponse
    {
        $validated = $request->validate([
            'input' => ['required', 'string', 'max:2048'],
            'affiliate_id' => ['nullable', 'string', 'max:32'],
            'sub_ids' => ['nullable', 'array', 'max:5'],
            'sub_ids.*' => ['nullable', 'string', 'max:50'],
        ], [
            'input.required' => 'Vui lòng dán link sản phẩm.',
            'input.max' => 'Nội dung dán quá dài (tối đa 2048 ký tự).',
        ]);

        $user = $request->user();
        $isAdmin = (bool) ($user?->is_admin ?? false);
        $fallbackAffiliateId = $isAdmin ? ($validated['affiliate_id'] ?? null) : null;

        // Only authenticated administrators may override attribution fields.
        $rawSubs = is_array($validated['sub_ids'] ?? null) ? $validated['sub_ids'] : null;
        $hasCustomSubIds = $rawSubs !== null && collect($rawSubs)->contains(fn ($v) => trim((string) ($v ?? '')) !== '');

        try {
            // Guests and members always receive server-generated tracking identifiers.
            if (! $isAdmin || ! $hasCustomSubIds) {
                $result = $service->convertForUser(
                    input: $validated['input'],
                    user: $user,
                    source: ConvertedLink::SOURCE_WEB,
                    fallbackAffiliateId: $fallbackAffiliateId,
                );
            } else {
                // Admin supplied custom sub_ids: honor them while still locking active AffiliateAccount.
                $resolvedAccount = $service->resolveActiveAffiliateAccount($fallbackAffiliateId);
                $activeAccount = $resolvedAccount['account'];
                $affiliateId = $resolvedAccount['affiliate_id'];
                $settings = AppSetting::current();
                $channelSource = $service->configuredTrackingChannel($rawSubs[2] ?? '')
                    ?? $service->configuredTrackingChannel($activeAccount?->default_sub3)
                    ?? $settings->effectiveDefaultSub3Source();

                $subIds = [
                    $rawSubs[0] ?? $activeAccount?->default_sub1 ?? '',
                    $rawSubs[1] ?? $activeAccount?->default_sub2 ?? '',
                    $service->resolveTrackingChannel($channelSource),
                    $rawSubs[3] ?? '',
                    $rawSubs[4] ?? '',
                ];

                $built = $service->convert($validated['input'], $affiliateId, $subIds);
                $rateSnapshot = $user !== null
                    ? $user->effectiveCashbackRate($settings)
                    : (int) $settings->default_cashback_rate;

                $slugName = app(ShopeeProductMetadataService::class)->extractNameFromSlugUrl($service->extractUrl($validated['input']));
                $metadata = app(ShopeeProductMetadataService::class)->resolveMetadata(
                    country: $built['country'],
                    shopId: $built['shop_id'],
                    itemId: $built['item_id'],
                    slugName: $slugName,
                    rawInput: $validated['input'],
                    userCashbackRate: $rateSnapshot,
                    cachedAccountOfferOnly: true,
                );

                $finalAffiliateLink = $built['affiliate_link'];
                $isShortAffiliateLink = false;
                $useDirectAnRedir = false;
                $shortlinkProvider = AppSetting::SHORTLINK_PROVIDER_INTERNAL_GO;
                if ($built['country'] === 'vn') {
                    $shortOutcome = $service->resolveShortlinkOutcome($built['clean_landing_url'], $affiliateId, $subIds, $settings);
                    $shortlinkProvider = $shortOutcome['strategy'];
                    if ($shortOutcome['short_link'] !== null) {
                        $finalAffiliateLink = $shortOutcome['short_link'];
                        $isShortAffiliateLink = true;
                    } elseif ($shortOutcome['strategy'] === AppSetting::SHORTLINK_PROVIDER_DIRECT_AN_REDIR) {
                        $useDirectAnRedir = true;
                    }
                }

                $convertedLink = ConvertedLink::create([
                    'user_id' => $user?->id,
                    'affiliate_account_id' => $activeAccount?->id,
                    'affiliate_id' => $built['affiliate_id'],
                    'country' => $built['country'],
                    'shop_id' => $built['shop_id'],
                    'item_id' => $built['item_id'],
                    'product_name' => $metadata['product_name'],
                    'product_image' => $metadata['product_image'],
                    'product_price_vnd' => $metadata['product_price_vnd'],
                    'product_rating' => $metadata['product_rating'],
                    'product_sales' => $metadata['product_sales'],
                    'shop_name' => $metadata['shop_name'],
                    'category_name' => $metadata['category_name'] ?? null,
                    'estimated_commission_rate' => $metadata['estimated_commission_rate'],
                    'is_xtra' => (bool) ($metadata['is_xtra'] ?? false),
                    'raw_input' => $built['clean_landing_url'],
                    'clean_landing_url' => $built['clean_landing_url'],
                    'affiliate_link' => $finalAffiliateLink,
                    'shortlink_provider' => $shortlinkProvider,
                    'sub_id' => $built['sub_id'] !== '' ? $built['sub_id'] : null,
                    'source' => ConvertedLink::SOURCE_WEB,
                    'cashback_rate_snapshot' => $rateSnapshot,
                    'was_short_link' => $built['was_short_link'],
                ]);

                if ($useDirectAnRedir) {
                    $convertedLink->update(['short_code' => null]);
                    $convertedLink->refresh();
                }

                $result = [
                    ...$built,
                    ...$metadata,
                    'affiliate_link' => $finalAffiliateLink,
                    'short_code' => $convertedLink->short_code,
                    'short_link' => $convertedLink->shortUrl(),
                    'share_link' => $convertedLink->shareUrl(),
                    'is_short_affiliate_link' => $isShortAffiliateLink,
                    'source' => ConvertedLink::SOURCE_WEB,
                    'cashback_rate_snapshot' => $rateSnapshot,
                    'converted_link_id' => $convertedLink->id,
                ];
            }
        } catch (ShopeeLinkException $e) {
            if ($request->expectsJson()) {
                return response()->json([
                    'ok' => false,
                    'code' => $e->errorCode,
                    'error' => $e->getMessage(),
                ], 422);
            }

            return back()->withErrors(['input' => $e->getMessage()])->withInput();
        }

        if (! empty($result['converted_link_id'])) {
            $linkId = (int) $result['converted_link_id'];
            app(SeoConversionTracker::class)->capture($request, 'affiliate_link_created', $linkId, $linkId);
        }

        app(SeoProductCandidates::class)->capture($request, $result, $result);

        // Build response payload; keep internal payout rate (%) and commission breakdown confidential to admins.
        $publicResult = $this->publicResult($result, $isAdmin);

        if ($request->expectsJson()) {
            return response()->json(['ok' => true, ...$publicResult]);
        }

        return redirect()
            ->route('converter.index')
            ->with('result', $publicResult)
            ->withInput();
    }

    public function preview(Request $request, ShopeeAffiliateService $service): JsonResponse
    {
        $validated = $request->validate([
            'input' => ['required', 'string', 'max:2048'],
            'affiliate_id' => ['nullable', 'string', 'max:32'],
        ], [
            'input.required' => 'Vui lòng dán link sản phẩm.',
            'input.max' => 'Nội dung dán quá dài (tối đa 2048 ký tự).',
        ]);

        $user = $request->user();
        $isAdmin = (bool) ($user?->is_admin ?? false);

        try {
            $result = $service->previewForUser(
                input: $validated['input'],
                user: $user,
                fallbackAffiliateId: $isAdmin ? ($validated['affiliate_id'] ?? null) : null,
            );
        } catch (ShopeeLinkException $e) {
            return response()->json([
                'ok' => false,
                'code' => $e->errorCode,
                'error' => $e->getMessage(),
            ], 422);
        }

        return response()->json([
            'ok' => true,
            ...$this->publicResult($result, (bool) ($user?->is_admin ?? false)),
        ]);
    }

    public function compare(Request $request, ShopeeProductOfferService $offers): JsonResponse
    {
        $data = $request->validate([
            'shop_id' => ['required', 'string', 'regex:/^[1-9][0-9]{0,19}$/D'],
            'item_id' => ['required', 'string', 'regex:/^[1-9][0-9]{0,19}$/D'],
            'page' => ['sometimes', 'integer', 'between:1,10'],
        ]);
        $settings = AppSetting::current();
        $rate = $request->user()?->effectiveCashbackRate($settings) ?? (int) $settings->default_cashback_rate;
        $result = $offers->compare($settings, $data['shop_id'], $data['item_id'], $rate, (int) ($data['page'] ?? 1));

        return $result === null
            ? response()->json(['ok' => false], 503)->header('Cache-Control', 'private, no-store')
            : response()->json($result)->header('Cache-Control', 'private, no-store');
    }

    /**
     * @param  array<string, mixed>  $result
     * @return array<string, mixed>
     */
    private function publicResult(array $result, bool $isAdmin): array
    {
        $affiliateLink = $result['affiliate_link'] ?? null;
        $publicResult = [
            'country' => $result['country'],
            'shop_id' => $result['shop_id'],
            'item_id' => $result['item_id'],
            'product_name' => $result['product_name'] ?? null,
            'product_image' => $result['product_image'] ?? null,
            'product_price_vnd' => $result['product_price_vnd'] ?? null,
            'product_rating' => $result['product_rating'] ?? null,
            'product_sales' => $result['product_sales'] ?? null,
            'shop_name' => $result['shop_name'] ?? null,
            'category_name' => $result['category_name'] ?? null,
            'is_xtra' => (bool) ($result['is_xtra'] ?? false),
            'data_warning' => $result['data_warning'] ?? null,
            'estimated_cashback_vnd' => $result['estimated_cashback_vnd'] ?? null,
            'metadata_source' => $result['metadata_source'] ?? 'id_only',
            'clean_landing_url' => $result['clean_landing_url'],
            'affiliate_id' => $result['affiliate_id'],
            'affiliate_link' => $affiliateLink,
            'short_link' => $result['short_link'] ?? null,
            'share_link' => $result['share_link'] ?? $affiliateLink,
            'is_short_affiliate_link' => (bool) ($result['is_short_affiliate_link'] ?? false),
            'was_short_link' => (bool) ($result['was_short_link'] ?? false),
            'converted_link_id' => $result['converted_link_id'] ?? null,
        ];

        if ($isAdmin) {
            $publicResult['cashback_rate_percent'] = (int) ($result['cashback_rate_snapshot'] ?? AppSetting::current()->default_cashback_rate);
            $publicResult['estimated_commission_rate'] = $result['estimated_commission_rate'] ?? null;
            $publicResult['estimated_commission_vnd'] = $result['estimated_commission_vnd'] ?? null;
            $publicResult['estimated_retained_vnd'] = isset($result['estimated_commission_vnd'], $result['estimated_cashback_vnd'])
                ? $result['estimated_commission_vnd'] - $result['estimated_cashback_vnd'] : null;
            $publicResult['seller_rate_percent'] = $result['seller_rate_percent'] ?? null;
            $publicResult['shopee_rate_percent'] = $result['shopee_rate_percent'] ?? null;
            $publicResult['seller_com_vnd'] = $result['seller_com_vnd'] ?? null;
            $publicResult['shopee_com_vnd'] = $result['shopee_com_vnd'] ?? null;
            $publicResult['is_capped'] = (bool) ($result['is_capped'] ?? false);
            $publicResult['data_source'] = $result['data_source'] ?? null;
            $publicResult['sub_id'] = $result['sub_id'] ?? '';
        }

        return $publicResult;
    }

    private function normalizePrefill(mixed $product, ShopeeAffiliateService $service): string
    {
        if (! is_string($product) || trim($product) === '') {
            return '';
        }

        try {
            $parsed = $service->parseCleanProductUrl($service->extractUrl($product));
        } catch (ShopeeLinkException) {
            return '';
        }

        return $parsed['clean_landing_url'] ?? '';
    }

    /** @return Collection<int, ConvertedLink> */
    private function latestLinks(User $user): Collection
    {
        return $user->convertedLinks()
            ->latest('id')
            ->limit(AppSetting::current()->effectiveRecentLinksLimit())
            ->get(['id', 'item_id', 'product_image', 'product_name', 'is_xtra', 'sub_id', 'affiliate_link', 'short_code', 'created_at']);
    }
}
