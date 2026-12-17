<?php

namespace App\Services;

use App\Models\AppSetting;

class MarginGuardrailService
{
    /**
     * Computes deterministic integer-VND order payouts enforcing the Admin-configured
     * minimum platform margin ceiling (`min_platform_margin_percent`), buyer boost cap,
     * per-order bonus cap, and per-order referral cap.
     *
     * Never uses floating-point arithmetic on balances; all percentages truncate downward
     * via exact integer division (`intdiv`) so total payouts never exceed the margin ceiling.
     *
     * @return array{
     *     net_commission_vnd: int,
     *     min_platform_margin_percent: int,
     *     platform_cap_vnd: int,
     *     raw_base_cashback_vnd: int,
     *     base_cashback_vnd: int,
     *     raw_buyer_boost_vnd: int,
     *     buyer_boost_vnd: int,
     *     raw_referral_commission_vnd: int,
     *     referral_commission_vnd: int,
     *     total_payout_vnd: int,
     *     platform_net_profit_vnd: int,
     *     actual_margin_percent: float,
     *     margin_guardrail_applied: bool
     * }
     */
    public function calculateOrderPayouts(
        int $netCommissionVnd,
        int $baseCashbackRatePercent,
        int $requestedBuyerBoostPercent = 0,
        int $requestedBuyerFixedBonusVnd = 0,
        int $requestedReferrerRatePercent = 0,
        ?AppSetting $settings = null,
    ): array {
        $cfg = $settings ?? AppSetting::current();
        $minMarginPercent = $cfg->effectiveMinPlatformMarginPercent();
        $maxBuyerBoostPercent = $cfg->effectiveMaxBuyerBoostPercent();
        $maxOrderBonusVnd = $cfg->effectiveMaxOrderBonusVnd();
        $maxReferralOrderVnd = $cfg->effectiveReferralMaxCommissionPerOrderVnd();

        $net = max(0, $netCommissionVnd);
        $baseRate = max(0, min(100, $baseCashbackRatePercent));
        $reqBoostPct = max(0, min(100, $requestedBuyerBoostPercent));
        $reqFixedBonus = max(0, $requestedBuyerFixedBonusVnd);
        $reqRefPct = max(0, min(100, $requestedReferrerRatePercent));

        $platformCapVnd = $net > 0 ? intdiv($net * (100 - $minMarginPercent), 100) : 0;

        $rawBaseCashbackVnd = $net > 0 ? intdiv($net * $baseRate, 100) : 0;
        $baseCashbackVnd = min($rawBaseCashbackVnd, $platformCapVnd);

        $remainingAfterBase = max(0, $platformCapVnd - $baseCashbackVnd);

        $rawBuyerBoostPctVnd = $net > 0 ? intdiv($net * $reqBoostPct, 100) : 0;
        $rawBuyerBoostVnd = $rawBuyerBoostPctVnd + $reqFixedBonus;

        $clampedBoostPct = min($reqBoostPct, $maxBuyerBoostPercent);
        $cappedBuyerBoostPctVnd = $net > 0 ? intdiv($net * $clampedBoostPct, 100) : 0;
        $candidateBuyerBoostVnd = $cappedBuyerBoostPctVnd + $reqFixedBonus;

        if ($maxOrderBonusVnd > 0) {
            $candidateBuyerBoostVnd = min($candidateBuyerBoostVnd, $maxOrderBonusVnd);
        }

        $buyerBoostVnd = min($candidateBuyerBoostVnd, $remainingAfterBase);

        $remainingForReferral = max(0, $remainingAfterBase - $buyerBoostVnd);

        $rawReferralCommissionVnd = $net > 0 ? intdiv($net * $reqRefPct, 100) : 0;
        $candidateReferralVnd = $maxReferralOrderVnd > 0
            ? min($rawReferralCommissionVnd, $maxReferralOrderVnd)
            : $rawReferralCommissionVnd;
        $referralCommissionVnd = min($candidateReferralVnd, $remainingForReferral);

        $totalPayoutVnd = $baseCashbackVnd + $buyerBoostVnd + $referralCommissionVnd;
        $platformNetProfitVnd = $net - $totalPayoutVnd;
        $actualMarginPercent = $net > 0
            ? round(($platformNetProfitVnd * 100) / $net, 2)
            : 100.0;

        $marginGuardrailApplied = $baseCashbackVnd < $rawBaseCashbackVnd
            || $buyerBoostVnd < $rawBuyerBoostVnd
            || $referralCommissionVnd < $rawReferralCommissionVnd;

        return [
            'net_commission_vnd' => $net,
            'min_platform_margin_percent' => $minMarginPercent,
            'platform_cap_vnd' => $platformCapVnd,
            'raw_base_cashback_vnd' => $rawBaseCashbackVnd,
            'base_cashback_vnd' => $baseCashbackVnd,
            'raw_buyer_boost_vnd' => $rawBuyerBoostVnd,
            'buyer_boost_vnd' => $buyerBoostVnd,
            'raw_referral_commission_vnd' => $rawReferralCommissionVnd,
            'referral_commission_vnd' => $referralCommissionVnd,
            'total_payout_vnd' => $totalPayoutVnd,
            'platform_net_profit_vnd' => $platformNetProfitVnd,
            'actual_margin_percent' => $actualMarginPercent,
            'margin_guardrail_applied' => $marginGuardrailApplied,
        ];
    }
}
