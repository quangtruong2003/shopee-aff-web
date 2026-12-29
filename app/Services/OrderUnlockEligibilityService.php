<?php

namespace App\Services;

use App\Models\CashbackOrder;
use App\Support\VietnamBanks;

class OrderUnlockEligibilityService
{
    /**
     * Single source of truth for whether a CashbackOrder line is financially eligible
     * to unlock (or top-up unlock) remaining cashback from Pending -> Available.
     *
     * @return array{eligible: bool, reason: ?string, remaining_vnd: int}
     */
    public function evaluate(CashbackOrder $order): array
    {
        if ($order->user_id === null) {
            return ['eligible' => false, 'reason' => 'unassigned_owner', 'remaining_vnd' => 0];
        }

        if ((bool) $order->attribution_review) {
            return ['eligible' => false, 'reason' => 'attribution_review_pending', 'remaining_vnd' => 0];
        }

        $effective = self::effectiveStatus(
            (string) ($order->shopee_status ?? ''),
            $order->shopee_item_status,
        );

        if ($effective === 'cancelled') {
            return ['eligible' => false, 'reason' => 'fraud_or_invalid', 'remaining_vnd' => 0];
        }

        if ($effective !== 'completed') {
            $orderDetail = self::classifyStatusDetail($order->shopee_status);
            $itemDetail = self::classifyStatusDetail($order->shopee_item_status);
            $reason = ($orderDetail === 'completed' && $itemDetail === 'pending')
                ? 'item_not_completed'
                : 'order_not_completed';

            return ['eligible' => false, 'reason' => $reason, 'remaining_vnd' => 0];
        }

        if ($order->commission_certainty !== CashbackOrder::CERTAINTY_CONFIRMED) {
            $reason = filled($order->commission_certainty_reason)
                ? (string) $order->commission_certainty_reason
                : match ($order->commission_certainty) {
                    CashbackOrder::CERTAINTY_ESTIMATED => 'estimated_only',
                    CashbackOrder::CERTAINTY_CONFLICTING => 'component_mismatch',
                    default => 'commission_unconfirmed',
                };

            return ['eligible' => false, 'reason' => $reason, 'remaining_vnd' => 0];
        }

        $payoutStatus = (string) $order->payout_status;
        $cashback = (int) $order->cashback_amount_vnd;
        $unlocked = (int) $order->unlocked_amount_vnd;
        $remaining = $cashback - $unlocked;

        if ($payoutStatus === CashbackOrder::PAYOUT_CANCELLED || $payoutStatus === CashbackOrder::PAYOUT_CLAWBACK) {
            return ['eligible' => false, 'reason' => 'fraud_or_invalid', 'remaining_vnd' => 0];
        }

        if ($payoutStatus === CashbackOrder::PAYOUT_PENDING) {
            return ['eligible' => false, 'reason' => 'order_not_completed', 'remaining_vnd' => 0];
        }

        if ($payoutStatus === CashbackOrder::PAYOUT_UNLOCKED && $remaining <= 0) {
            return ['eligible' => false, 'reason' => 'already_unlocked', 'remaining_vnd' => 0];
        }

        if ($payoutStatus !== CashbackOrder::PAYOUT_READY && $payoutStatus !== CashbackOrder::PAYOUT_UNLOCKED) {
            return ['eligible' => false, 'reason' => 'invalid_payout_status', 'remaining_vnd' => 0];
        }

        if ($remaining <= 0) {
            return ['eligible' => false, 'reason' => 'zero_remaining', 'remaining_vnd' => 0];
        }

        return [
            'eligible' => true,
            'reason' => null,
            'remaining_vnd' => $remaining,
        ];
    }

    /**
     * Computes effective canonical lifecycle status across fraud, item, and order signals:
     * - Fraud/invalid/cancelled item OR order -> 'cancelled'
     * - Explicit non-completed item (pending/unpaid/paid/processing/incomplete/unverified) -> 'pending'
     *   (NEVER unlock a pending item inside a completed order!)
     * - Completed order (with no pending/cancelled item) -> 'completed'
     * - Otherwise -> 'pending'
     */
    public static function effectiveStatus(
        string $orderStatus,
        ?string $itemStatus = null,
        ?string $fraudStatus = null,
    ): string {
        if (self::isFraudRejected(null, $fraudStatus)) {
            return 'cancelled';
        }

        $itemDetail = self::classifyStatusDetail($itemStatus);
        if ($itemDetail === 'cancelled') {
            return 'cancelled';
        }

        $orderDetail = self::classifyStatusDetail($orderStatus);
        if ($orderDetail === 'cancelled') {
            return 'cancelled';
        }

        if ($itemStatus !== null && trim($itemStatus) !== '' && $itemDetail === 'pending') {
            return 'pending';
        }

        return $orderDetail === 'completed' ? 'completed' : 'pending';
    }

    /**
     * Classifies a single status text into: 'cancelled' | 'pending' | 'completed' | 'unknown'.
     * Negated non-cancellation labels (e.g. "Chưa hủy", "Không hoàn tiền") return 'unknown'
     * so they never falsely cancel or override a completed order status.
     */
    public static function classifyStatusDetail(?string $raw): string
    {
        $trimmed = trim((string) ($raw ?? ''));
        if ($trimmed === '') {
            return 'unknown';
        }

        $norm = self::normalizeStatusText($trimmed);
        if ($norm === '') {
            return 'unknown';
        }

        $cancelledKeywords = [
            'cancel', 'da huy', 'huy', 'invalid', 'khong hop le',
            'reject', 'tu choi', 'return', 'tra hang', 'refund',
            'hoan tien', 'failed', 'that bai', 'void', 'fraud', 'gian lan',
        ];
        foreach ($cancelledKeywords as $kw) {
            if (self::matchesStatusKeyword($norm, $kw)) {
                return 'cancelled';
            }
        }

        $pendingKeywords = [
            'unpaid', 'chua thanh toan', 'cho thanh toan',
            'paid', 'da thanh toan',
            'chua hoan thanh', 'khong hoan thanh', 'incomplete', 'unverified',
            'pending', 'processing', 'dang cho', 'dang xu ly', 'cho xac nhan', 'cho duyet',
        ];
        foreach ($pendingKeywords as $kw) {
            if (self::matchesStatusKeyword($norm, $kw)) {
                return 'pending';
            }
        }

        $completedKeywords = [
            'complet', 'hoan thanh', 'da hoan thanh', 'validat',
            'verif', 'da xac nhan', 'hop le', 'approved',
        ];
        foreach ($completedKeywords as $kw) {
            if (self::matchesStatusKeyword($norm, $kw)) {
                return 'completed';
            }
        }

        return 'unknown';
    }

    public static function isFraudRejected(mixed $isFraud, mixed $fraudStatus): bool
    {
        if ($isFraud === true || $isFraud === 1 || $isFraud === '1') {
            return true;
        }

        if ($fraudStatus === 3 || $fraudStatus === '3') {
            return true;
        }

        if (! is_string($fraudStatus) && ! is_int($fraudStatus)) {
            return false;
        }

        $trimmed = trim((string) $fraudStatus);
        if ($trimmed === '') {
            return false;
        }

        $fraudNorm = self::normalizeStatusText($trimmed);
        $safeFraudValues = [
            'unverified', 'verified', 'normal', 'clean', 'none', 'no',
            'non_fraud', 'non fraud', 'not_fraud', 'not fraud', 'no_fraud', 'no fraud',
            'khong gian lan', 'chua gian lan', 'khong co gian lan',
            '0', '1', '2', 'false',
        ];

        if (in_array($fraudNorm, $safeFraudValues, true)) {
            return false;
        }

        foreach (['fraud', 'gian lan', 'invalid', 'khong hop le', 'reject', 'tu choi'] as $kw) {
            if (self::matchesStatusKeyword($fraudNorm, $kw)) {
                return true;
            }
        }

        return false;
    }

    public static function isFraudVerifiedClean(mixed $isFraud, mixed $fraudStatus, ?int $fraudCompleteTime = null): bool
    {
        if (self::isFraudRejected($isFraud, $fraudStatus)) {
            return false;
        }

        if ($fraudStatus === 2 || $fraudStatus === '2') {
            return true;
        }

        if (is_string($fraudStatus) && trim($fraudStatus) !== '') {
            $norm = self::normalizeStatusText($fraudStatus);
            if (in_array($norm, [
                'verified', 'clean', 'normal',
                'non_fraud', 'non fraud', 'not_fraud', 'not fraud', 'no_fraud', 'no fraud',
                'khong gian lan', 'khong co gian lan', 'khong co dau hieu gian lan', 'khong phai gian lan',
            ], true)) {
                return true;
            }
        }

        if ($fraudCompleteTime !== null && $fraudCompleteTime > 0 && ($fraudStatus === null || $fraudStatus === '')) {
            return true;
        }

        return false;
    }

    public static function isFraudPending(mixed $fraudStatus, ?int $fraudCompleteTime = null): bool
    {
        if (is_int($fraudStatus) || (is_string($fraudStatus) && ctype_digit(trim($fraudStatus)))) {
            $num = (int) trim((string) $fraudStatus);
            if ($num === 0 || $num === 1) {
                return true;
            }
            if ($num === 2 || $num === 3) {
                return false;
            }
        }

        if (is_string($fraudStatus) && trim($fraudStatus) !== '') {
            $norm = self::normalizeStatusText($fraudStatus);
            if (in_array($norm, ['unverified', 'pending', 'checking', 'cho kiem tra', 'chua xac minh', 'chua xac nhan'], true)) {
                return true;
            }
        }

        if ($fraudCompleteTime !== null && $fraudCompleteTime === 0 && ! self::isFraudVerifiedClean(null, $fraudStatus, null)) {
            return true;
        }

        return false;
    }

    private static function normalizeStatusText(string $raw): string
    {
        $stripped = preg_replace('/^\xEF\xBB\xBF/', '', $raw) ?? $raw;
        $ascii = VietnamBanks::stripVietnameseDiacritics($stripped);
        $lower = strtolower($ascii);
        $clean = preg_replace('/[^a-z0-9_]+/', ' ', $lower) ?? '';

        return trim(preg_replace('/\s+/', ' ', $clean) ?? '');
    }

    private static function matchesStatusKeyword(string $norm, string $keyword): bool
    {
        $offset = 0;
        while (($position = strpos($norm, $keyword, $offset)) !== false) {
            if (! CashbackOrder::isStatusKeywordNegated($norm, $position)) {
                return true;
            }
            $offset = $position + strlen($keyword);
        }

        return false;
    }
}
