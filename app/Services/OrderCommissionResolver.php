<?php

namespace App\Services;

use App\Models\CashbackOrder;
use App\Models\CashbackOrderEvent;
use App\Support\VietnamBanks;

class OrderCommissionResolver
{
    private const MICRO_SCALE = 100000.0;

    private const ROUNDING_TOLERANCE_VND = 1.0;

    /**
     * Resolves an item payload returned by the LG Browser Worker (`/v1/conversions`).
     * Supports both the v2 structured worker contract (`commission_certainty`, `shopee_commission_vnd`,
     * `xtra_commission_vnd`, etc.) and raw Shopee REST v3 / GraphQL objects in `$item['raw']`.
     *
     * @param  array<string, mixed>  $item
     * @return array{
     *   shopee_commission_vnd: ?int,
     *   xtra_commission_vnd: ?int,
     *   gross_commission_vnd: ?int,
     *   mcn_fee_vnd: int,
     *   has_mcn_fee: bool,
     *   net_commission_float: float,
     *   net_commission_vnd: int,
     *   has_net_commission: bool,
     *   commission_unit: string,
     *   commission_scope: string,
     *   commission_source: string,
     *   commission_certainty: string,
     *   commission_certainty_reason: ?string,
     *   commission_confirmed_zero: bool,
     *   effective_status: string,
     *   shopee_status: string,
     *   shopee_item_status: ?string,
     *   fraud_status: ?string,
     *   invalid_reason: ?string,
     *   shop_id: ?string,
     *   item_image_url: ?string,
     *   item_image_source: ?string
     * }
     */
    public function resolveLgWorkerItem(array $item, string $mode = 'rest_v3'): array
    {
        $raw = is_array($item['raw'] ?? null) ? $item['raw'] : null;

        // If raw contains a Shopee REST v3 payload, parse it directly as ground truth so legacy
        // workers (missing Xtra or misreading display_item_status) are automatically healed.
        if ($raw !== null && $this->looksLikeRestV3Raw($raw)) {
            $rawResolved = $this->resolveRestV3Raw(
                is_array($raw['conversion'] ?? null) ? $raw['conversion'] : [],
                is_array($raw['order'] ?? null) ? $raw['order'] : [],
                is_array($raw['item'] ?? null) ? $raw['item'] : $raw,
            );

            // Preserve explicit worker downgrade (never upgrade an explicit worker non-confirmed signal).
            $workerCertainty = $this->normalizeCertainty($item['commission_certainty'] ?? null);
            if (
                $workerCertainty !== null
                && $workerCertainty !== CashbackOrder::CERTAINTY_CONFIRMED
                && $rawResolved['commission_certainty'] === CashbackOrder::CERTAINTY_CONFIRMED
                && $rawResolved['effective_status'] !== 'cancelled'
            ) {
                $rawResolved['commission_certainty'] = $workerCertainty;
                $rawResolved['commission_certainty_reason'] = $this->cleanReason($item['commission_certainty_reason'] ?? null)
                    ?? $rawResolved['commission_certainty_reason'];
            }

            if ($rawResolved['item_image_url'] === null && is_string($item['item_image_url'] ?? null)) {
                $img = OrderImageResolver::sanitizeUrl($item['item_image_url']);
                if ($img !== null) {
                    $rawResolved['item_image_url'] = $img;
                    $rawResolved['item_image_source'] = CashbackOrder::IMAGE_SOURCE_REPORT;
                }
            }

            if ($rawResolved['shop_id'] === null) {
                $rawResolved['shop_id'] = OrderImageResolver::normalizeShopId($item['shop_id'] ?? null);
            }

            return $rawResolved;
        }

        // If raw contains a Shopee GraphQL payload without v2 worker breakdown, parse raw GraphQL directly.
        if (
            $raw !== null
            && ! array_key_exists('commission_certainty', $item)
            && $this->looksLikeGraphQlRaw($raw)
        ) {
            return $this->resolveStoredGraphQlRaw($raw, $mode === 'graphql' ? 'lg_worker_graphql' : 'lg_worker_rest_v3');
        }

        $source = is_string($item['commission_source'] ?? null) && trim($item['commission_source']) !== ''
            ? mb_substr(trim($item['commission_source']), 0, 32)
            : ($mode === 'graphql' ? 'lg_worker_graphql' : 'lg_worker_rest_v3');

        $orderStatus = $this->formatGranularStatus((string) ($item['status'] ?? $item['status_code'] ?? 'Pending'));
        $itemStatus = filled($item['item_status'] ?? null)
            ? $this->formatGranularStatus((string) $item['item_status'])
            : null;
        $fraudStatus = filled($item['fraud_status'] ?? null)
            ? mb_substr(trim((string) $item['fraud_status']), 0, 64)
            : null;
        $invalidReason = filled($item['invalid_reason'] ?? null)
            ? mb_substr(trim((string) $item['invalid_reason']), 0, 255)
            : null;

        $shopeePart = $this->numericOrNull($item['shopee_commission_vnd'] ?? null);
        $xtraPart = $this->numericOrNull($item['xtra_commission_vnd'] ?? null);
        $explicitTotal = array_key_exists('gross_commission_vnd', $item)
            ? $this->numericOrNull($item['gross_commission_vnd'])
            : null;
        $genericComm = $explicitTotal === null && array_key_exists('commission', $item)
            ? $this->numericOrNull($item['commission'])
            : null;
        $explicitNet = array_key_exists('net_commission_vnd', $item)
            ? $this->numericOrNull($item['net_commission_vnd'])
            : (array_key_exists('net_commission', $item) ? $this->numericOrNull($item['net_commission']) : null);
        $explicitMcn = array_key_exists('mcn_fee_vnd', $item)
            ? $this->numericOrNull($item['mcn_fee_vnd'])
            : (array_key_exists('mcn_fee', $item) ? $this->numericOrNull($item['mcn_fee']) : null);

        $scope = is_string($item['commission_scope'] ?? null) && in_array($item['commission_scope'], ['item', 'order_allocated', 'checkout_allocated', 'ambiguous'], true)
            ? $item['commission_scope']
            : 'item';
        $unit = is_string($item['commission_unit'] ?? null) && in_array($item['commission_unit'], ['vnd', 'micro_1e5', 'unknown'], true)
            ? $item['commission_unit']
            : ($mode === 'graphql' ? 'vnd' : 'micro_1e5');

        $workerCertainty = $this->normalizeCertainty($item['commission_certainty'] ?? null);
        $workerReason = $this->cleanReason($item['commission_certainty_reason'] ?? null);
        $confirmedZeroFlag = (bool) ($item['commission_confirmed_zero'] ?? false);

        // Require explicit confirmation evidence from LG Worker (either commission_certainty='confirmed'
        // or verified clean fraud_status) — never infer confirmation merely from status='Completed' or positive value.
        $hasConfirmationEvidence = $workerCertainty === CashbackOrder::CERTAINTY_CONFIRMED
            || OrderUnlockEligibilityService::isFraudVerifiedClean(null, $fraudStatus, null);

        $imageUrl = OrderImageResolver::sanitizeUrl(is_string($item['item_image_url'] ?? null) ? $item['item_image_url'] : null);
        if ($imageUrl === null && $raw !== null) {
            $imageUrl = OrderImageResolver::extractFromRawRow($raw)['url'];
        }

        return $this->composeResolution(
            source: $source,
            unit: $unit,
            scope: $scope,
            orderStatus: $orderStatus,
            itemStatus: $itemStatus,
            fraudStatus: $fraudStatus,
            invalidReason: $invalidReason,
            shopeePart: $shopeePart,
            xtraPart: $xtraPart,
            explicitTotal: $explicitTotal,
            genericComm: $genericComm,
            explicitNet: $explicitNet,
            explicitMcn: $explicitMcn,
            mcnIsItemLevel: true,
            upstreamCertainty: $workerCertainty,
            upstreamReason: $workerReason,
            hasConfirmationEvidence: $hasConfirmationEvidence,
            unverifiedReason: 'unverified_source_payload',
            explicitConfirmedZero: $confirmedZeroFlag,
            shopId: OrderImageResolver::normalizeShopId($item['shop_id'] ?? null),
            imageUrl: $imageUrl,
        );
    }

    /**
     * Resolves a verified live Shopee REST v3 `/api/v3/report/list` record (`{ conversion, order, item }`).
     * Follows verified production field mapping (#8):
     * - Money values are `10^5` micro-units (both integers and digit strings).
     * - `item.item_commission` is Shopee platform commission ONLY; `item.capped_brand_commission` is Seller/Xtra.
     * - `conversion.capped_commission` is Shopee post-cap ONLY — NEVER truncates Xtra.
     * - `item.affiliate_item_status`, `order.display_order_status`, `conversion.conversion_status`,
     *   `item.is_fraud`, `item.fraud_status`, `item.fraud_reason`, `order.fraud_complete_time` govern validity.
     * - `conversion.checkout_status = "Waiting for payment"` is affiliate invoice status, NOT buyer unpaid.
     *
     * @param  array<string, mixed>  $conversion
     * @param  array<string, mixed>  $order
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>
     */
    public function resolveRestV3Raw(array $conversion, array $order, array $item): array
    {
        $convStatusRaw = $conversion['conversion_status'] ?? null;
        $orderStatusRaw = $order['display_order_status'] ?? $convStatusRaw ?? $order['order_status'] ?? 'Pending';
        $itemStatusRaw = $item['affiliate_item_status'] ?? $item['item_status'] ?? null;

        $orderStatus = $this->normalizePortalStatus($orderStatusRaw, 'Pending');
        $convStatus = $convStatusRaw !== null ? $this->normalizePortalStatus($convStatusRaw, $orderStatus) : $orderStatus;

        // If conversion_status is Cancelled/Invalid while order lacks display_order_status, respect conversion_status.
        if (in_array(OrderUnlockEligibilityService::classifyStatusDetail($convStatus), ['cancelled'], true)) {
            $orderStatus = $convStatus;
        }

        $itemStatus = $itemStatusRaw !== null && $itemStatusRaw !== ''
            ? $this->normalizePortalStatus($itemStatusRaw, '')
            : null;
        if ($itemStatus === '') {
            $itemStatus = null;
        }

        $isFraud = $item['is_fraud'] ?? $order['is_fraud'] ?? $conversion['is_fraud'] ?? null;
        $fraudStatusRaw = $item['fraud_status'] ?? $order['fraud_status'] ?? $conversion['fraud_status'] ?? null;
        $fraudCompleteTime = is_numeric($order['fraud_complete_time'] ?? null)
            ? (int) $order['fraud_complete_time']
            : (is_numeric($conversion['fraud_complete_time'] ?? null) ? (int) $conversion['fraud_complete_time'] : null);

        $fraudRejected = OrderUnlockEligibilityService::isFraudRejected($isFraud, $fraudStatusRaw);
        $fraudVerified = OrderUnlockEligibilityService::isFraudVerifiedClean($isFraud, $fraudStatusRaw, $fraudCompleteTime);
        $fraudPending = OrderUnlockEligibilityService::isFraudPending($fraudStatusRaw, $fraudCompleteTime);

        $fraudStatusLabel = $this->formatFraudStatusLabel($isFraud, $fraudStatusRaw);
        $invalidReason = $this->firstNonEmptyString([
            $item['fraud_reason'] ?? null,
            $item['item_notes'] ?? null,
            $item['invalid_reason'] ?? null,
            $order['fraud_reason'] ?? null,
            $order['invalid_reason'] ?? null,
            $conversion['invalid_reason'] ?? null,
        ], 255);

        if ($fraudRejected) {
            if ($orderStatus === 'Completed' || $orderStatus === 'Pending') {
                $orderStatus = 'Invalid';
            }
            if ($itemStatus === null || $itemStatus === 'Completed') {
                $itemStatus = 'Invalid';
            }
        }

        // Count all items inside conversion (if available) to handle Shopee cap & order-level allocation accurately.
        $convItems = $this->extractConversionItems($conversion);
        $hasNestedConvItems = $convItems !== [];
        $itemCount = max(1, count($convItems));

        // Item-level Shopee & Xtra portions (micro_1e5 -> VND float)
        $itemShopeePreCap = $this->parsePortalMoney(
            $item['item_shopee_commission_capped']
                ?? $item['item_shopee_commission']
                ?? $item['item_commission']
                ?? null,
            'rest_v3',
        );
        $itemXtra = $this->parsePortalMoney(
            $item['capped_brand_commission']
                ?? $item['item_seller_commission']
                ?? $item['seller_commission']
                ?? null,
            'rest_v3',
        );
        $itemExplicitTotal = $this->parsePortalMoney(
            $item['item_total_commission'] ?? $item['itemTotalCommission'] ?? null,
            'rest_v3',
        );
        $itemExplicitNet = $this->parsePortalMoney(
            $item['item_net_commission'] ?? $item['itemNetCommission'] ?? null,
            'rest_v3',
        );
        $itemExplicitMcn = $this->parsePortalMoney(
            $item['item_mcn_fee'] ?? $item['mcn_management_fee'] ?? $item['mcn_fee'] ?? null,
            'rest_v3',
        );

        // Conversion-level figures (Shopee post-cap ONLY, Xtra total, combined total, net, MCN fee split)
        $convShopeeGross = $this->parsePortalMoney($conversion['gross_commission'] ?? null, 'rest_v3');
        $convShopeeCapped = $this->parsePortalMoney($conversion['capped_commission'] ?? null, 'rest_v3');
        $convBrandTotal = $this->parsePortalMoney(
            $conversion['total_brand_commission'] ?? $conversion['eligible_seller_commission'] ?? null,
            'rest_v3',
        );
        $convCombinedTotal = $this->parsePortalMoney($conversion['estimated_total_commission'] ?? null, 'rest_v3');
        $convNetExplicit = $this->parsePortalMoney(
            $conversion['affiliate_net_commission']
                ?? $conversion['net_commission']
                ?? $conversion['estimated_total_commission_with_mcn']
                ?? null,
            'rest_v3',
        );

        $convMcnShopee = $this->parsePortalMoney($conversion['mcn_management_fee_commission'] ?? null, 'rest_v3');
        $convMcnSeller = $this->parsePortalMoney($conversion['mcn_management_fee_seller_commission'] ?? null, 'rest_v3');
        $convMcnExplicit = null;
        if ($convMcnShopee !== null || $convMcnSeller !== null) {
            $convMcnExplicit = max(0.0, ($convMcnShopee ?? 0.0) + ($convMcnSeller ?? 0.0));
        } elseif (array_key_exists('mcn_management_fee', $conversion) || array_key_exists('mcn_fee', $conversion)) {
            $convMcnExplicit = $this->parsePortalMoney($conversion['mcn_management_fee'] ?? $conversion['mcn_fee'] ?? null, 'rest_v3');
        }

        $scope = 'item';
        $shopeePostCap = $itemShopeePreCap;
        $xtraFinal = $itemXtra;
        $explicitTotal = $itemExplicitTotal;
        $explicitNet = $itemExplicitNet;
        $explicitMcn = $itemExplicitMcn;
        $mcnIsItemLevel = $itemExplicitMcn !== null;

        $hasItemLevelCommission = $shopeePostCap !== null || $xtraFinal !== null || $explicitTotal !== null || $explicitNet !== null;
        $rawItemGrossEst = $this->estimateComponentGross($shopeePostCap, $xtraFinal, $explicitTotal);

        // Distinguish a true single-item conversion from a compact multi-item raw row whose sibling items
        // were omitted from `conversion.orders` (e.g. a 0đ freebie line inside a 19,803đ conversion).
        $isSingleItemConv = $hasNestedConvItems
            ? $itemCount === 1
            : (! $hasItemLevelCommission
                || ($convShopeeGross !== null && $itemShopeePreCap !== null && abs($convShopeeGross - $itemShopeePreCap) <= self::ROUNDING_TOLERANCE_VND && ($convBrandTotal === null || $itemXtra === null || abs($convBrandTotal - $itemXtra) <= self::ROUNDING_TOLERANCE_VND))
                || ($convCombinedTotal !== null && $rawItemGrossEst !== null && abs($convCombinedTotal - $rawItemGrossEst) <= self::ROUNDING_TOLERANCE_VND)
                || ($convShopeeCapped !== null && $itemShopeePreCap !== null && abs($convShopeeCapped - $itemShopeePreCap) <= self::ROUNDING_TOLERANCE_VND && ($convBrandTotal === null || $itemXtra === null || abs($convBrandTotal - $itemXtra) <= self::ROUNDING_TOLERANCE_VND)));

        // Apply Shopee-only conversion cap strictly to the Shopee component (NEVER cut Xtra!).
        if ($shopeePostCap !== null && $convShopeeCapped !== null && $shopeePostCap > 0.0) {
            $sumConvShopee = 0.0;
            $allHaveItemShopee = $hasNestedConvItems;
            foreach ($convItems as $ci) {
                $v = $this->parsePortalMoney(
                    $ci['item_shopee_commission_capped'] ?? $ci['item_shopee_commission'] ?? $ci['item_commission'] ?? null,
                    'rest_v3',
                );
                if ($v === null) {
                    $allHaveItemShopee = false;
                } else {
                    $sumConvShopee += max(0.0, $v);
                }
            }

            if ($isSingleItemConv && $shopeePostCap > $convShopeeCapped + 0.01) {
                $shopeePostCap = max(0.0, $convShopeeCapped);
            } elseif ($allHaveItemShopee && $sumConvShopee > $convShopeeCapped + 0.01) {
                $shopeePostCap = max(0.0, $shopeePostCap * ($convShopeeCapped / $sumConvShopee));
            }
        }

        // If item-level commission fields are completely absent, check whether safe single-item allocation applies.
        if (! $hasItemLevelCommission) {
            if ($isSingleItemConv) {
                $scope = 'order_allocated';
                $shopeePostCap = $convShopeeCapped;
                $xtraFinal = $convBrandTotal;
                $explicitTotal = $convCombinedTotal;
                $explicitNet = $convNetExplicit;
                $explicitMcn = $convMcnExplicit;
                $mcnIsItemLevel = true;
            } else {
                // Multi-item conversion with NO item-level commission breakdown -> never evenly split!
                $scope = 'ambiguous';
            }
        } else {
            // Allocate conversion-level MCN fee when item-level MCN is absent.
            if ($explicitMcn === null && $explicitNet === null) {
                $itemGrossEst = $this->estimateComponentGross($shopeePostCap, $xtraFinal, $explicitTotal);
                if ($isSingleItemConv) {
                    $explicitMcn = $convMcnExplicit ?? 0.0;
                    if ($convNetExplicit !== null) {
                        $explicitNet = $convNetExplicit;
                    }
                    $mcnIsItemLevel = true;
                } elseif ($convMcnExplicit !== null && $convMcnExplicit > 0.0) {
                    $allItemsGross = $this->sumConversionItemGrosses($convItems, $convShopeeCapped);
                    if ($allItemsGross['all_known'] && $allItemsGross['sum'] > 0.0 && $itemGrossEst !== null) {
                        $explicitMcn = $convMcnExplicit * ($itemGrossEst / $allItemsGross['sum']);
                        $mcnIsItemLevel = false;
                    } else {
                        // Cannot safely allocate order-level MCN fee across items with missing gross.
                        $scope = 'ambiguous';
                    }
                } elseif ($convMcnExplicit !== null) {
                    $explicitMcn = 0.0;
                    $mcnIsItemLevel = true;
                }
            }

            // Cross-check single-item conversion explicit net when present (handles any extra conversion-level fee cleanly).
            if ($isSingleItemConv && $explicitNet === null && $convNetExplicit !== null) {
                $explicitNet = $convNetExplicit;
            }
        }

        // Confirmation evidence for REST v3 (#8):
        // Requires completed affiliate status (conversion_status=2, display_order_status=2, affiliate_item_status=2),
        // verified clean fraud check (fraud_status=2/VERIFIED or fraud_complete_time>0) and NOT fraudPending,
        // and reconciled commission/net data (NOT checkout_status!).
        $hasReconciledSignal = $convNetExplicit !== null
            || $itemExplicitNet !== null
            || ($shopeePostCap !== null && $xtraFinal !== null)
            || $explicitTotal !== null;

        $hasConfirmationEvidence = ! $fraudPending && $fraudVerified && $hasReconciledSignal;
        $unverifiedReason = $fraudPending ? 'estimated_only' : 'estimated_only';

        $confirmedZero = $hasConfirmationEvidence
            && $scope !== 'ambiguous'
            && (($shopeePostCap !== null && $shopeePostCap == 0.0 && ($xtraFinal === null || $xtraFinal == 0.0))
                || ($explicitNet !== null && $explicitNet == 0.0 && ($explicitTotal === null || $explicitTotal == 0.0)));

        $rawExtracted = OrderImageResolver::extractFromRawRow(['item' => $item, 'order' => $order]);

        return $this->composeResolution(
            source: 'lg_worker_rest_v3',
            unit: 'micro_1e5',
            scope: $scope,
            orderStatus: $orderStatus,
            itemStatus: $itemStatus,
            fraudStatus: $fraudStatusLabel,
            invalidReason: $invalidReason,
            shopeePart: $shopeePostCap,
            xtraPart: $xtraFinal,
            explicitTotal: $explicitTotal,
            genericComm: null,
            explicitNet: $explicitNet,
            explicitMcn: $explicitMcn,
            mcnIsItemLevel: $mcnIsItemLevel,
            upstreamCertainty: null,
            upstreamReason: null,
            hasConfirmationEvidence: $hasConfirmationEvidence,
            unverifiedReason: $unverifiedReason,
            explicitConfirmedZero: $confirmedZero,
            shopId: $rawExtracted['shop_id'],
            imageUrl: $rawExtracted['url'],
        );
    }

    /**
     * Resolves a Shopee Open API GraphQL `conversionReport` item node.
     * Fixes Bug 3: NEVER truncates total/Xtra via `min($total, $shopeeCommissionCapped)`.
     *
     * @param  array<string, mixed>  $node
     * @param  array<string, mixed>  $order
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>
     */
    public function resolveOpenApiItem(
        array $node,
        array $order,
        array $item,
        int $totalEntries,
        float $itemsGrossSum,
        bool $allEntriesHaveGross,
        bool $hasItemNet,
        ?float $nodeGross,
        ?float $nodeShopeeCapped,
        ?float $nodeSeller,
        ?float $nodeNet,
        ?float $nodeMcnFee,
        ?float $nodeMcnRate,
        string $source = CashbackOrderEvent::SOURCE_SHOPEE_OPEN_API,
    ): array {
        $convStatus = $this->formatGranularStatus((string) ($node['conversionStatus'] ?? 'Pending'));
        $orderStatus = $this->formatGranularStatus((string) ($order['orderStatus'] ?? $convStatus ?: 'Pending'));
        if (OrderUnlockEligibilityService::classifyStatusDetail($convStatus) === 'cancelled') {
            $orderStatus = $convStatus;
        }
        $itemStatus = filled($item['itemStatus'] ?? null)
            ? $this->formatGranularStatus((string) $item['itemStatus'])
            : null;
        $fraudStatus = filled($item['fraudStatus'] ?? null)
            ? mb_substr(trim((string) $item['fraudStatus']), 0, 64)
            : null;

        $itemNotes = filled($item['itemNotes'] ?? null) ? trim((string) $item['itemNotes']) : null;
        $invalidReason = $itemNotes;
        if ($invalidReason === null && OrderUnlockEligibilityService::isFraudRejected(null, $fraudStatus)) {
            $invalidReason = $fraudStatus;
        }

        $itemTotal = $this->numericOrNull($item['itemTotalCommission'] ?? null);
        $itemShopee = $this->numericOrNull($item['itemShopeeCommissionCapped'] ?? null);
        $itemSeller = $this->numericOrNull($item['itemSellerCommission'] ?? null);
        $itemNet = $this->numericOrNull($item['itemNetCommission'] ?? null);

        $scope = 'item';
        $shopeePart = $itemShopee;
        $xtraPart = $itemSeller;
        $explicitTotal = $itemTotal;
        $explicitNet = $itemNet;
        $explicitMcn = null;
        $mcnIsItemLevel = false;

        $hasItemGross = $itemTotal !== null || $itemShopee !== null || $itemSeller !== null || $itemNet !== null;

        if (! $hasItemGross) {
            if ($totalEntries === 1 && ($nodeGross !== null || $nodeShopeeCapped !== null || $nodeSeller !== null || $nodeNet !== null)) {
                $scope = 'order_allocated';
                $shopeePart = $nodeShopeeCapped;
                $xtraPart = $nodeSeller;
                $explicitTotal = $nodeGross;
                $explicitNet = $nodeNet;
            } elseif ($totalEntries > 1 && ($nodeGross !== null || $nodeNet !== null)) {
                $scope = 'ambiguous';
            }
        }

        $estimatedGross = $this->estimateComponentGross($shopeePart, $xtraPart, $explicitTotal);

        // Node-level net allocation (only when item-level net absent across all items and basis is unambiguous)
        if ($explicitNet === null && ! $hasItemNet && $nodeNet !== null && $scope !== 'ambiguous') {
            if ($totalEntries === 1) {
                $explicitNet = max(0.0, $nodeNet);
            } elseif ($allEntriesHaveGross && $itemsGrossSum > 0.0 && $estimatedGross !== null && $estimatedGross > 0.0) {
                $explicitNet = max(0.0, $nodeNet * ($estimatedGross / $itemsGrossSum));
            }
        }

        // Node-level MCN fee allocation (when explicit net is not provided)
        if ($explicitNet === null && $scope !== 'ambiguous') {
            if ($nodeMcnRate !== null && $nodeMcnRate > 0.0 && $estimatedGross !== null) {
                $rateDecimal = $nodeMcnRate > 1.0 ? $nodeMcnRate / 100.0 : $nodeMcnRate;
                $explicitMcn = max(0.0, $estimatedGross * $rateDecimal);
            } elseif ($nodeMcnFee !== null && $nodeMcnFee > 0.0) {
                if ($totalEntries === 1) {
                    $explicitMcn = max(0.0, $nodeMcnFee);
                } elseif ($allEntriesHaveGross && $itemsGrossSum > 0.0 && $estimatedGross !== null) {
                    $explicitMcn = max(0.0, $nodeMcnFee * ($estimatedGross / $itemsGrossSum));
                } else {
                    $scope = 'ambiguous';
                }
            } elseif ($nodeMcnFee !== null) {
                $explicitMcn = 0.0;
            }
        } elseif ($explicitNet !== null && $estimatedGross !== null) {
            // When explicit net is supplied, derive item MCN fee cleanly without double-deducting.
            $explicitMcn = max(0.0, $estimatedGross - $explicitNet);
        }

        // In Shopee Open API GraphQL, fraudStatus = 'VERIFIED' confirms the order line passed fraud validation.
        $fraudPending = OrderUnlockEligibilityService::isFraudPending($fraudStatus, null);
        $fraudVerified = OrderUnlockEligibilityService::isFraudVerifiedClean(null, $fraudStatus, null);
        $hasConfirmationEvidence = ! $fraudPending && $fraudVerified;

        $confirmedZero = $hasConfirmationEvidence
            && $scope !== 'ambiguous'
            && (($explicitNet !== null && $explicitNet == 0.0)
                || ($explicitTotal !== null && $explicitTotal == 0.0 && ($xtraPart === null || $xtraPart == 0.0))
                || ($shopeePart !== null && $shopeePart == 0.0 && $xtraPart !== null && $xtraPart == 0.0));

        $rawExtracted = OrderImageResolver::extractFromRawRow(['item' => $item, 'order' => $order]);

        return $this->composeResolution(
            source: $source,
            unit: 'vnd',
            scope: $scope,
            orderStatus: $orderStatus,
            itemStatus: $itemStatus,
            fraudStatus: $fraudStatus,
            invalidReason: $invalidReason,
            shopeePart: $shopeePart,
            xtraPart: $xtraPart,
            explicitTotal: $explicitTotal,
            genericComm: null,
            explicitNet: $explicitNet,
            explicitMcn: $explicitMcn,
            mcnIsItemLevel: $mcnIsItemLevel,
            upstreamCertainty: null,
            upstreamReason: null,
            hasConfirmationEvidence: $hasConfirmationEvidence,
            unverifiedReason: 'estimated_only',
            explicitConfirmedZero: $confirmedZero,
            shopId: $rawExtracted['shop_id'] ?? OrderImageResolver::normalizeShopId($item['shopId'] ?? null),
            imageUrl: $rawExtracted['url'],
        );
    }

    /**
     * Computes node-level gross commission for Shopee Open API without Bug 3's Shopee-cap truncation.
     *
     * @param  array<string, mixed>  $node
     * @return array{gross: ?float, shopee: ?float, seller: ?float}
     */
    public function resolveOpenApiNodeComponents(array $node): array
    {
        $total = $this->numericOrNull($node['totalCommission'] ?? null);
        $shopee = $this->numericOrNull($node['shopeeCommissionCapped'] ?? null);
        $seller = $this->numericOrNull($node['sellerCommission'] ?? null);

        $gross = $this->estimateComponentGross($shopee, $seller, $total);

        return [
            'gross' => $gross,
            'shopee' => $shopee !== null ? max(0.0, $shopee) : null,
            'seller' => $seller !== null ? max(0.0, $seller) : null,
        ];
    }

    /**
     * Computes item-level gross commission for Shopee Open API without Bug 3's Shopee-cap truncation.
     *
     * @param  array<string, mixed>  $item
     */
    public function resolveOpenApiItemGross(array $item): ?float
    {
        return $this->estimateComponentGross(
            $this->numericOrNull($item['itemShopeeCommissionCapped'] ?? null),
            $this->numericOrNull($item['itemSellerCommission'] ?? null),
            $this->numericOrNull($item['itemTotalCommission'] ?? null),
        );
    }

    /**
     * Resolves an AddLiveTag `conversions.php?source=shopee&type=items` item payload.
     *
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>
     */
    public function resolveAddLiveTagItem(array $item): array
    {
        $rawStatus = trim((string) ($item['status_code'] ?? $item['status'] ?? 'pending'));
        $orderStatus = $this->formatGranularStatus($rawStatus);
        $itemStatus = filled($item['item_status'] ?? null)
            ? $this->formatGranularStatus((string) $item['item_status'])
            : null;
        $fraudStatus = filled($item['fraud_status'] ?? null)
            ? mb_substr(trim((string) $item['fraud_status']), 0, 64)
            : null;
        $invalidReason = filled($item['invalid_reason'] ?? null)
            ? mb_substr(trim((string) $item['invalid_reason']), 0, 255)
            : null;

        $shopeePart = $this->numericOrNull(
            $item['shopee_commission']
                ?? $item['shopee_commission_vnd']
                ?? $item['item_shopee_commission_capped']
                ?? $item['item_shopee_commission']
                ?? null,
        );
        $xtraPart = $this->numericOrNull(
            $item['xtra_commission']
                ?? $item['xtra_commission_vnd']
                ?? $item['seller_commission']
                ?? $item['item_seller_commission']
                ?? $item['brand_commission']
                ?? $item['capped_brand_commission']
                ?? null,
        );
        $explicitTotal = $this->numericOrNull(
            $item['item_total_commission']
                ?? $item['total_commission']
                ?? $item['gross_commission']
                ?? null,
        );
        $genericComm = $this->numericOrNull($item['commission'] ?? null);
        $explicitNet = $this->numericOrNull($item['net_commission'] ?? null);
        $explicitMcn = $this->numericOrNull($item['mcn_fee'] ?? $item['mcn_management_fee'] ?? null);

        $upstreamCertainty = $this->normalizeCertainty($item['commission_certainty'] ?? null);
        $isEstimatedFlag = ! empty($item['is_estimated']) || $upstreamCertainty === CashbackOrder::CERTAINTY_ESTIMATED;
        $fraudPending = OrderUnlockEligibilityService::isFraudPending($fraudStatus, null);

        $hasConfirmationEvidence = ! $isEstimatedFlag
            && ! $fraudPending
            && ($upstreamCertainty === null || $upstreamCertainty === CashbackOrder::CERTAINTY_CONFIRMED);

        $confirmedZero = $hasConfirmationEvidence
            && (($explicitNet !== null && $explicitNet == 0.0)
                || ($explicitNet === null && $explicitTotal !== null && $explicitTotal == 0.0)
                || ($explicitNet === null && $explicitTotal === null && $genericComm !== null && $genericComm == 0.0 && ($xtraPart === null || $xtraPart == 0.0)));

        $rawExtracted = OrderImageResolver::extractFromRawRow($item);

        return $this->composeResolution(
            source: CashbackOrderEvent::SOURCE_ADDLIVETAG_API,
            unit: 'vnd',
            scope: 'item',
            orderStatus: $orderStatus,
            itemStatus: $itemStatus,
            fraudStatus: $fraudStatus,
            invalidReason: $invalidReason,
            shopeePart: $shopeePart,
            xtraPart: $xtraPart,
            explicitTotal: $explicitTotal,
            genericComm: $genericComm,
            explicitNet: $explicitNet,
            explicitMcn: $explicitMcn,
            mcnIsItemLevel: true,
            upstreamCertainty: $isEstimatedFlag ? CashbackOrder::CERTAINTY_ESTIMATED : $upstreamCertainty,
            upstreamReason: $isEstimatedFlag ? 'estimated_only' : $this->cleanReason($item['commission_certainty_reason'] ?? null),
            hasConfirmationEvidence: $hasConfirmationEvidence,
            unverifiedReason: 'estimated_only',
            explicitConfirmedZero: $confirmedZero,
            shopId: $rawExtracted['shop_id'],
            imageUrl: $rawExtracted['url'],
        );
    }

    /**
     * Resolves a parsed CSV/XLSX row using the same unified commission & certainty rules.
     *
     * @param  array{
     *   order_status: string,
     *   item_status: ?string,
     *   fraud_status: ?string,
     *   invalid_reason: ?string,
     *   shopee_commission: ?float,
     *   xtra_commission: ?float,
     *   gross_commission: ?float,
     *   generic_commission: ?float,
     *   net_commission: ?float,
     *   mcn_fee: ?float,
     *   is_estimated_only: bool,
     *   shop_id: ?string,
     *   item_image_url: ?string
     * }  $fields
     * @return array<string, mixed>
     */
    public function resolveSpreadsheetRow(array $fields, string $source): array
    {
        $orderStatus = trim((string) ($fields['order_status'] ?? ''));
        $itemStatus = isset($fields['item_status']) && trim((string) $fields['item_status']) !== ''
            ? trim((string) $fields['item_status'])
            : null;
        $fraudStatus = isset($fields['fraud_status']) && trim((string) $fields['fraud_status']) !== ''
            ? trim((string) $fields['fraud_status'])
            : null;
        $invalidReason = isset($fields['invalid_reason']) && trim((string) $fields['invalid_reason']) !== ''
            ? mb_substr(trim((string) $fields['invalid_reason']), 0, 255)
            : null;

        $isEstimatedOnly = (bool) ($fields['is_estimated_only'] ?? false);
        $fraudPending = OrderUnlockEligibilityService::isFraudPending($fraudStatus, null);
        $hasConfirmationEvidence = ! $isEstimatedOnly && ! $fraudPending;

        $shopeePart = $fields['shopee_commission'] ?? null;
        $xtraPart = $fields['xtra_commission'] ?? null;
        $explicitTotal = $fields['gross_commission'] ?? null;
        $genericComm = $fields['generic_commission'] ?? null;
        $explicitNet = $fields['net_commission'] ?? null;
        $explicitMcn = $fields['mcn_fee'] ?? null;

        $confirmedZero = $hasConfirmationEvidence
            && (($explicitNet !== null && $explicitNet == 0.0)
                || ($explicitNet === null && $explicitTotal !== null && $explicitTotal == 0.0 && ($xtraPart === null || $xtraPart == 0.0))
                || ($explicitNet === null && $genericComm !== null && $genericComm == 0.0 && ($xtraPart === null || $xtraPart == 0.0))
                || ($explicitNet === null && $shopeePart !== null && $shopeePart == 0.0 && $xtraPart !== null && $xtraPart == 0.0));

        return $this->composeResolution(
            source: $source,
            unit: 'vnd',
            scope: 'item',
            orderStatus: $orderStatus,
            itemStatus: $itemStatus,
            fraudStatus: $fraudStatus,
            invalidReason: $invalidReason,
            shopeePart: $shopeePart,
            xtraPart: $xtraPart,
            explicitTotal: $explicitTotal,
            genericComm: $genericComm,
            explicitNet: $explicitNet,
            explicitMcn: $explicitMcn,
            mcnIsItemLevel: true,
            upstreamCertainty: $isEstimatedOnly ? CashbackOrder::CERTAINTY_ESTIMATED : null,
            upstreamReason: $isEstimatedOnly ? 'estimated_only' : null,
            hasConfirmationEvidence: $hasConfirmationEvidence,
            unverifiedReason: 'estimated_only',
            explicitConfirmedZero: $confirmedZero,
            shopId: OrderImageResolver::normalizeShopId($fields['shop_id'] ?? null),
            imageUrl: OrderImageResolver::sanitizeUrl($fields['item_image_url'] ?? null),
        );
    }

    /**
     * Re-evaluates a stored CashbackOrder's `raw_row_json` offline (zero network calls).
     * Returns null when `raw_row_json` is empty or lacks sufficient structure to re-derive commission.
     *
     * @return array<string, mixed>|null
     */
    public function resolveFromStoredOrder(CashbackOrder $order): ?array
    {
        $raw = $order->raw_row_json;
        if (! is_array($raw) || $raw === []) {
            return null;
        }

        if ($this->looksLikeRestV3Raw($raw)) {
            return $this->resolveRestV3Raw(
                is_array($raw['conversion'] ?? null) ? $raw['conversion'] : [],
                is_array($raw['order'] ?? null) ? $raw['order'] : [],
                is_array($raw['item'] ?? null) ? $raw['item'] : $raw,
            );
        }

        if ($this->looksLikeGraphQlRaw($raw)) {
            $source = $order->sync_source === CashbackOrderEvent::SOURCE_LG_WORKER
                ? 'lg_worker_graphql'
                : CashbackOrderEvent::SOURCE_SHOPEE_OPEN_API;

            return $this->resolveStoredGraphQlRaw($raw, $source);
        }

        if (
            array_key_exists('commission_certainty', $raw)
            || array_key_exists('shopee_commission_vnd', $raw)
            || array_key_exists('xtra_commission_vnd', $raw)
        ) {
            return $this->resolveLgWorkerItem($raw, 'rest_v3');
        }

        if (
            (array_key_exists('order_sn', $raw) || array_key_exists('status_code', $raw))
            && (array_key_exists('commission', $raw) || array_key_exists('net_commission', $raw) || array_key_exists('xtra_commission', $raw) || array_key_exists('seller_commission', $raw))
        ) {
            return $this->resolveAddLiveTagItem($raw);
        }

        return null;
    }

    /**
     * Core unified math & certainty composer shared by every source.
     *
     * @return array<string, mixed>
     */
    private function composeResolution(
        string $source,
        string $unit,
        string $scope,
        string $orderStatus,
        ?string $itemStatus,
        ?string $fraudStatus,
        ?string $invalidReason,
        ?float $shopeePart,
        ?float $xtraPart,
        ?float $explicitTotal,
        ?float $genericComm,
        ?float $explicitNet,
        ?float $explicitMcn,
        bool $mcnIsItemLevel,
        ?string $upstreamCertainty,
        ?string $upstreamReason,
        bool $hasConfirmationEvidence,
        string $unverifiedReason,
        bool $explicitConfirmedZero,
        ?string $shopId,
        ?string $imageUrl,
    ): array {
        $effectiveStatus = OrderUnlockEligibilityService::effectiveStatus($orderStatus, $itemStatus, $fraudStatus);

        $shopeeClean = $shopeePart !== null ? max(0.0, $shopeePart) : null;
        $xtraClean = $xtraPart !== null ? max(0.0, $xtraPart) : null;
        $explicitTotalClean = $explicitTotal !== null ? max(0.0, $explicitTotal) : null;
        $genericClean = $genericComm !== null ? max(0.0, $genericComm) : null;
        $explicitNetClean = $explicitNet !== null ? max(0.0, $explicitNet) : null;
        $explicitMcnClean = $explicitMcn !== null ? max(0.0, $explicitMcn) : null;

        $mathConflict = false;
        $grossFloat = null;

        // 1. Resolve gross total without ever double-counting Xtra or truncating Xtra by Shopee's cap.
        if ($shopeeClean !== null && $xtraClean !== null) {
            $componentSum = $shopeeClean + $xtraClean;

            if ($explicitTotalClean !== null) {
                if (abs($explicitTotalClean - $componentSum) <= self::ROUNDING_TOLERANCE_VND) {
                    $grossFloat = $explicitTotalClean;
                } elseif ($xtraClean > 0.0 && abs($explicitTotalClean - $shopeeClean) <= self::ROUNDING_TOLERANCE_VND) {
                    $grossFloat = $componentSum;
                } else {
                    $mathConflict = true;
                    $grossFloat = $componentSum;
                }
            } elseif ($genericClean !== null) {
                if (abs($genericClean - $componentSum) <= self::ROUNDING_TOLERANCE_VND) {
                    $grossFloat = $genericClean;
                } elseif ($xtraClean > 0.0 && abs($genericClean - $shopeeClean) <= self::ROUNDING_TOLERANCE_VND) {
                    // Classic LG Worker repro: generic item_commission = 8,000 (Shopee only) while Xtra = 11,873 -> 19,873!
                    $grossFloat = $componentSum;
                } else {
                    $mathConflict = true;
                    $grossFloat = $componentSum;
                }
            } else {
                $grossFloat = $componentSum;
            }
        } elseif ($xtraClean !== null && $shopeeClean === null) {
            // Only Xtra component + optional generic/explicit total
            if ($explicitTotalClean !== null) {
                if ($explicitTotalClean + self::ROUNDING_TOLERANCE_VND < $xtraClean) {
                    $mathConflict = true;
                    $grossFloat = $xtraClean;
                } else {
                    $grossFloat = $explicitTotalClean;
                }
            } elseif ($genericClean !== null) {
                if ($genericClean + self::ROUNDING_TOLERANCE_VND < $xtraClean) {
                    // Generic field is smaller than Xtra (e.g. generic=8,000 Shopee while Xtra=11,873) -> sum!
                    $shopeeClean = $genericClean;
                    $grossFloat = $genericClean + $xtraClean;
                } elseif (abs($genericClean - $xtraClean) <= self::ROUNDING_TOLERANCE_VND) {
                    $grossFloat = $genericClean;
                } else {
                    $grossFloat = $genericClean;
                }
            } else {
                $grossFloat = $xtraClean;
            }
        } elseif ($shopeeClean !== null && $xtraClean === null) {
            if ($explicitTotalClean !== null) {
                // Never clamp explicitTotal down to Shopee-only cap (Bug 3 fix).
                $grossFloat = $explicitTotalClean;
            } elseif ($genericClean !== null) {
                $grossFloat = max($genericClean, $shopeeClean);
            } else {
                $grossFloat = $shopeeClean;
            }
        } else {
            $grossFloat = $explicitTotalClean ?? $genericClean;
        }

        // 2. Resolve net commission & MCN fee (deduct MCN fee at most ONCE; prefer explicit inclusive net).
        $hasMcnFee = $explicitMcnClean !== null;
        $mcnFloat = $explicitMcnClean ?? 0.0;
        $netFloat = null;

        if ($explicitNetClean !== null) {
            if ($grossFloat !== null && $explicitNetClean > $grossFloat + self::ROUNDING_TOLERANCE_VND) {
                $mathConflict = true;
            } elseif (
                $mcnIsItemLevel
                && $explicitMcnClean !== null
                && $explicitMcnClean > 0.0
                && $grossFloat !== null
                && abs(($grossFloat - $explicitMcnClean) - $explicitNetClean) > self::ROUNDING_TOLERANCE_VND
            ) {
                $mathConflict = true;
            }

            $netFloat = $explicitNetClean;
            if ($grossFloat === null) {
                $grossFloat = $mcnFloat > 0.0 ? $netFloat + $mcnFloat : $netFloat;
            } elseif (! $hasMcnFee && $grossFloat >= $netFloat) {
                $mcnFloat = max(0.0, $grossFloat - $netFloat);
                $hasMcnFee = true;
            }
        } elseif ($grossFloat !== null) {
            $netFloat = max(0.0, $grossFloat - $mcnFloat);
        }

        $hasMissingCommission = $grossFloat === null && $netFloat === null;

        // 3. Determine certainty and machine reason code.
        $certainty = CashbackOrder::CERTAINTY_UNCONFIRMED;
        $reason = null;
        $confirmedZero = false;

        if ($effectiveStatus === 'cancelled') {
            $certainty = CashbackOrder::CERTAINTY_CONFIRMED;
            $reason = null;
            $grossFloat = 0.0;
            $netFloat = 0.0;
            $mcnFloat = 0.0;
            $shopeeClean = $shopeeClean !== null ? 0.0 : null;
            $xtraClean = $xtraClean !== null ? 0.0 : null;
        } elseif ($effectiveStatus !== 'completed') {
            $certainty = CashbackOrder::CERTAINTY_ESTIMATED;
            $orderDetail = OrderUnlockEligibilityService::classifyStatusDetail($orderStatus);
            $itemDetail = OrderUnlockEligibilityService::classifyStatusDetail($itemStatus);
            $reason = ($orderDetail === 'completed' && $itemDetail === 'pending')
                ? 'item_not_completed'
                : 'order_not_completed';
        } elseif ($mathConflict) {
            $certainty = CashbackOrder::CERTAINTY_CONFLICTING;
            $reason = 'component_mismatch';
        } elseif ($scope === 'ambiguous') {
            $certainty = CashbackOrder::CERTAINTY_UNCONFIRMED;
            $reason = 'order_level_unallocatable';
        } elseif ($hasMissingCommission && ! $explicitConfirmedZero) {
            $certainty = CashbackOrder::CERTAINTY_UNCONFIRMED;
            $reason = 'missing_commission';
        } elseif ($upstreamCertainty !== null && $upstreamCertainty !== CashbackOrder::CERTAINTY_CONFIRMED) {
            $certainty = $upstreamCertainty;
            $reason = $upstreamReason ?? match ($upstreamCertainty) {
                CashbackOrder::CERTAINTY_CONFLICTING => 'component_mismatch',
                CashbackOrder::CERTAINTY_ESTIMATED => 'estimated_only',
                default => 'commission_unconfirmed',
            };
        } elseif (! $hasConfirmationEvidence) {
            $certainty = CashbackOrder::CERTAINTY_UNCONFIRMED;
            $reason = $upstreamReason ?? $unverifiedReason;
        } else {
            $certainty = CashbackOrder::CERTAINTY_CONFIRMED;
            $reason = null;
            $confirmedZero = $explicitConfirmedZero || (($netFloat ?? 0.0) <= 0.0 && ! $hasMissingCommission);
        }

        $safeNetFloat = $netFloat !== null ? max(0.0, $netFloat) : 0.0;
        $safeGrossVnd = $grossFloat !== null ? (int) round(max(0.0, $grossFloat)) : null;

        return [
            'shopee_commission_vnd' => $shopeeClean !== null ? (int) round($shopeeClean) : null,
            'xtra_commission_vnd' => $xtraClean !== null ? (int) round($xtraClean) : null,
            'gross_commission_vnd' => $safeGrossVnd,
            'mcn_fee_vnd' => (int) round(max(0.0, $mcnFloat)),
            'has_mcn_fee' => $hasMcnFee,
            'net_commission_float' => $safeNetFloat,
            'net_commission_vnd' => (int) floor(round($safeNetFloat, 6)),
            'has_net_commission' => ! $hasMissingCommission || $confirmedZero,
            'commission_unit' => $unit,
            'commission_scope' => $scope,
            'commission_source' => mb_substr($source, 0, 32),
            'commission_certainty' => $certainty,
            'commission_certainty_reason' => $reason,
            'commission_confirmed_zero' => $confirmedZero,
            'effective_status' => $effectiveStatus,
            'shopee_status' => mb_substr($orderStatus !== '' ? $orderStatus : 'Pending', 0, 64),
            'shopee_item_status' => $itemStatus !== null ? mb_substr($itemStatus, 0, 64) : null,
            'fraud_status' => $fraudStatus !== null ? mb_substr($fraudStatus, 0, 64) : null,
            'invalid_reason' => $invalidReason,
            'shop_id' => $shopId,
            'item_image_url' => $imageUrl,
            'item_image_source' => $imageUrl !== null ? CashbackOrder::IMAGE_SOURCE_REPORT : null,
        ];
    }

    /**
     * @param  array<string, mixed>  $raw
     */
    private function looksLikeRestV3Raw(array $raw): bool
    {
        $conv = is_array($raw['conversion'] ?? null) ? $raw['conversion'] : [];
        $item = is_array($raw['item'] ?? null) ? $raw['item'] : $raw;
        $order = is_array($raw['order'] ?? null) ? $raw['order'] : [];

        return array_key_exists('capped_brand_commission', $item)
            || array_key_exists('affiliate_item_status', $item)
            || array_key_exists('item_commission', $item)
            || array_key_exists('capped_commission', $conv)
            || array_key_exists('total_brand_commission', $conv)
            || array_key_exists('affiliate_net_commission', $conv)
            || array_key_exists('conversion_status', $conv)
            || array_key_exists('display_order_status', $order);
    }

    /**
     * @param  array<string, mixed>  $raw
     */
    private function looksLikeGraphQlRaw(array $raw): bool
    {
        $item = is_array($raw['item'] ?? null) ? $raw['item'] : $raw;
        $order = is_array($raw['order'] ?? null) ? $raw['order'] : [];

        return array_key_exists('itemTotalCommission', $item)
            || array_key_exists('itemShopeeCommissionCapped', $item)
            || array_key_exists('itemSellerCommission', $item)
            || array_key_exists('itemNetCommission', $item)
            || array_key_exists('orderStatus', $order);
    }

    /**
     * @param  array<string, mixed>  $raw
     * @return array<string, mixed>
     */
    private function resolveStoredGraphQlRaw(array $raw, string $source): array
    {
        $node = is_array($raw['conversion'] ?? null) ? $raw['conversion'] : $raw;
        $order = is_array($raw['order'] ?? null) ? $raw['order'] : [];
        $item = is_array($raw['item'] ?? null) ? $raw['item'] : $raw;

        $orderItems = is_array($order['items'] ?? null) && $order['items'] !== []
            ? array_values(array_filter($order['items'], 'is_array'))
            : [$item];
        $totalEntries = max(1, count($orderItems));
        $itemsGrossSum = 0.0;
        $allEntriesHaveGross = true;
        $hasItemNet = false;

        foreach ($orderItems as $entryItem) {
            $g = $this->resolveOpenApiItemGross($entryItem);
            if ($g === null) {
                $allEntriesHaveGross = false;
            } else {
                $itemsGrossSum += $g;
            }
            if ($this->numericOrNull($entryItem['itemNetCommission'] ?? null) !== null) {
                $hasItemNet = true;
            }
        }

        $nodeComp = $this->resolveOpenApiNodeComponents($node);

        return $this->resolveOpenApiItem(
            node: $node,
            order: $order,
            item: $item,
            totalEntries: $totalEntries,
            itemsGrossSum: $itemsGrossSum,
            allEntriesHaveGross: $allEntriesHaveGross,
            hasItemNet: $hasItemNet,
            nodeGross: $nodeComp['gross'],
            nodeShopeeCapped: $nodeComp['shopee'],
            nodeSeller: $nodeComp['seller'],
            nodeNet: $this->numericOrNull($node['netCommission'] ?? null),
            nodeMcnFee: $this->numericOrNull($node['mcnManagementFee'] ?? null),
            nodeMcnRate: $this->numericOrNull($node['mcnManagementFeeRate'] ?? null),
            source: $source,
        );
    }

    /**
     * @param  array<string, mixed>  $conversion
     * @return list<array<string, mixed>>
     */
    private function extractConversionItems(array $conversion): array
    {
        $items = [];
        $orders = is_array($conversion['orders'] ?? null) ? $conversion['orders'] : [];
        foreach ($orders as $ord) {
            if (! is_array($ord)) {
                continue;
            }
            $ordItems = is_array($ord['items'] ?? null) ? $ord['items'] : [];
            foreach ($ordItems as $it) {
                if (is_array($it)) {
                    $items[] = $it;
                }
            }
        }

        return $items;
    }

    /**
     * @param  list<array<string, mixed>>  $convItems
     * @return array{all_known: bool, sum: float}
     */
    private function sumConversionItemGrosses(array $convItems, ?float $convShopeeCapped): array
    {
        if ($convItems === []) {
            return ['all_known' => false, 'sum' => 0.0];
        }

        $rawShopees = [];
        $xtras = [];
        $explicitTotals = [];
        $allShopeeKnown = true;
        $sumShopee = 0.0;

        foreach ($convItems as $idx => $ci) {
            $s = $this->parsePortalMoney(
                $ci['item_shopee_commission_capped'] ?? $ci['item_shopee_commission'] ?? $ci['item_commission'] ?? null,
                'rest_v3',
            );
            $x = $this->parsePortalMoney(
                $ci['capped_brand_commission'] ?? $ci['item_seller_commission'] ?? $ci['seller_commission'] ?? null,
                'rest_v3',
            );
            $t = $this->parsePortalMoney($ci['item_total_commission'] ?? $ci['itemTotalCommission'] ?? null, 'rest_v3');

            $rawShopees[$idx] = $s;
            $xtras[$idx] = $x;
            $explicitTotals[$idx] = $t;

            if ($s === null) {
                $allShopeeKnown = false;
            } else {
                $sumShopee += max(0.0, $s);
            }
        }

        $totalGross = 0.0;
        foreach ($convItems as $idx => $_) {
            $s = $rawShopees[$idx];
            if ($s !== null && $convShopeeCapped !== null && $allShopeeKnown && $sumShopee > $convShopeeCapped + 0.01 && $s > 0.0) {
                $s = $s * ($convShopeeCapped / $sumShopee);
            }

            $g = $this->estimateComponentGross($s, $xtras[$idx], $explicitTotals[$idx]);
            if ($g === null) {
                return ['all_known' => false, 'sum' => 0.0];
            }
            $totalGross += $g;
        }

        return ['all_known' => true, 'sum' => $totalGross];
    }

    private function estimateComponentGross(?float $shopee, ?float $xtra, ?float $explicitTotal): ?float
    {
        if ($shopee !== null && $xtra !== null) {
            $sum = max(0.0, $shopee) + max(0.0, $xtra);
            if ($explicitTotal !== null && abs($explicitTotal - $sum) <= self::ROUNDING_TOLERANCE_VND) {
                return max(0.0, $explicitTotal);
            }

            return $sum;
        }

        if ($explicitTotal !== null) {
            return max(0.0, $explicitTotal);
        }

        if ($shopee !== null || $xtra !== null) {
            return max(0.0, ($shopee ?? 0.0) + ($xtra ?? 0.0));
        }

        return null;
    }

    public function parsePortalMoney(mixed $raw, string $mode = 'rest_v3'): ?float
    {
        if ($raw === null || $raw === '') {
            return null;
        }

        if (is_string($raw)) {
            $trimmed = trim($raw);
            if ($trimmed === '' || $trimmed === '-' || $trimmed === '--') {
                return null;
            }
            if (! is_numeric($trimmed)) {
                return null;
            }
            $num = (float) $trimmed;
            if (str_contains($trimmed, '.')) {
                return $num;
            }

            return $mode === 'rest_v3' ? ($num / self::MICRO_SCALE) : $num;
        }

        if (is_int($raw)) {
            return $mode === 'rest_v3' ? ($raw / self::MICRO_SCALE) : (float) $raw;
        }

        if (is_float($raw) && is_finite($raw)) {
            return $raw;
        }

        return null;
    }

    private function normalizePortalStatus(mixed $raw, string $fallback = 'Pending'): string
    {
        if ($raw === null || $raw === '') {
            return $fallback;
        }

        if (is_int($raw) || (is_string($raw) && ctype_digit(trim($raw)))) {
            return match ((int) trim((string) $raw)) {
                2 => 'Completed',
                3 => 'Cancelled',
                4 => 'Unpaid',
                5 => 'Invalid',
                default => 'Pending',
            };
        }

        $str = trim((string) $raw);
        if ($str === '') {
            return $fallback;
        }

        return $this->formatGranularStatus($str);
    }

    private function formatGranularStatus(string $raw): string
    {
        $trimmed = trim($raw);
        if ($trimmed === '') {
            return 'Pending';
        }

        return match (CashbackOrder::normalizeShopeeStatusCode($trimmed)) {
            'unpaid' => 'Unpaid',
            'paid' => 'Paid',
            'pending' => 'Pending',
            'completed' => 'Completed',
            'cancelled' => 'Cancelled',
            'invalid' => 'Invalid',
            default => mb_substr($trimmed, 0, 64),
        };
    }

    private function formatFraudStatusLabel(mixed $isFraud, mixed $fraudStatusRaw): ?string
    {
        if (OrderUnlockEligibilityService::isFraudRejected($isFraud, $fraudStatusRaw)) {
            return 'FRAUD';
        }

        if ($fraudStatusRaw === 2 || $fraudStatusRaw === '2') {
            return 'VERIFIED';
        }

        if ($fraudStatusRaw === 0 || $fraudStatusRaw === '0' || $fraudStatusRaw === 1 || $fraudStatusRaw === '1') {
            return 'UNVERIFIED';
        }

        if (is_string($fraudStatusRaw) && trim($fraudStatusRaw) !== '') {
            return mb_substr(trim($fraudStatusRaw), 0, 64);
        }

        return null;
    }

    private function normalizeCertainty(mixed $raw): ?string
    {
        if (! is_string($raw)) {
            return null;
        }

        $val = strtolower(trim($raw));

        return in_array($val, [
            CashbackOrder::CERTAINTY_ESTIMATED,
            CashbackOrder::CERTAINTY_UNCONFIRMED,
            CashbackOrder::CERTAINTY_CONFIRMED,
            CashbackOrder::CERTAINTY_CONFLICTING,
        ], true) ? $val : null;
    }

    private function cleanReason(mixed $raw): ?string
    {
        if (! is_string($raw)) {
            return null;
        }

        $trimmed = trim($raw);

        return $trimmed !== '' ? mb_substr($trimmed, 0, 64) : null;
    }

    private function numericOrNull(mixed $raw): ?float
    {
        if ($raw === null || $raw === '' || is_bool($raw)) {
            return null;
        }

        if (is_int($raw) || is_float($raw)) {
            return is_finite((float) $raw) ? (float) $raw : null;
        }

        if (is_string($raw)) {
            $trimmed = trim($raw);
            if ($trimmed === '' || $trimmed === '-' || $trimmed === '--') {
                return null;
            }
            if (is_numeric($trimmed)) {
                return (float) $trimmed;
            }
        }

        return null;
    }

    /**
     * @param  list<mixed>  $values
     */
    private function firstNonEmptyString(array $values, int $maxLength): ?string
    {
        foreach ($values as $value) {
            if (is_string($value)) {
                $trimmed = trim($value);
                if ($trimmed !== '' && $trimmed !== '-') {
                    return mb_substr($trimmed, 0, $maxLength);
                }
            }
        }

        return null;
    }

    /**
     * Checks whether a normalized CSV/XLSX header represents an estimated-only commission column.
     */
    public static function isEstimatedHeader(string $rawHeader): bool
    {
        $stripped = preg_replace('/^\xEF\xBB\xBF/', '', $rawHeader) ?? $rawHeader;
        $ascii = VietnamBanks::stripVietnameseDiacritics($stripped);
        $norm = trim((string) preg_replace('/\s+/', ' ', (string) preg_replace('/[^a-z0-9_]+/', ' ', strtolower($ascii))));

        return str_contains($norm, 'estimated') || str_contains($norm, 'uoc tinh');
    }
}
