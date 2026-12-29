@props(['type' => 'order', 'status' => 'pending', 'label' => null])

@php
    $normalized = strtolower((string) $status);
    $map = match ($type) {
        'withdrawal' => [
            'pending' => ['Đang chờ duyệt', 'warning'],
            'paid' => ['Đã chuyển khoản', 'success'],
            'rejected' => ['Từ chối · Đã hoàn ví', 'danger'],
        ],
        'transaction' => [
            'pending_add' => ['Cộng chờ duyệt', 'warning'],
            'pending_adjust' => ['Điều chỉnh đối soát', 'neutral'],
            'unlock_to_available' => ['Mở khóa khả dụng', 'success'],
            'clawback_deduct' => ['Thu hồi hoa hồng', 'danger'],
            'withdrawal_hold' => ['Tạm giữ lệnh rút', 'neutral'],
            'withdrawal_refund' => ['Hoàn tiền lệnh rút', 'success'],
            'admin_adjust' => ['Điều chỉnh hệ thống', 'neutral'],
            'referral_pending_add' => ['Hoa hồng giới thiệu chờ duyệt', 'warning'],
            'referral_pending_adjust' => ['Điều chỉnh HH giới thiệu', 'neutral'],
            'referral_unlock_to_available' => ['Nhận HH giới thiệu khả dụng', 'success'],
            'referral_clawback_deduct' => ['Thu hồi HH giới thiệu', 'danger'],
            'promo_bonus_credit' => ['Thưởng ưu đãi / nhiệm vụ', 'success'],
            'promo_bonus_reverse' => ['Thu hồi thưởng ưu đãi', 'danger'],
            'wallet_credit_spend' => ['Quy đổi gói VIP từ ví', 'neutral'],
        ],
        'referral' => [
            'registered' => ['Đã đăng ký', 'neutral'],
            'qualified' => ['Đủ điều kiện', 'success'],
            'flagged' => ['Chờ kiểm duyệt', 'warning'],
            'rejected_fraud' => ['Không hợp lệ', 'danger'],
        ],
        'commission' => [
            'pending' => ['Chờ duyệt', 'warning'],
            'holding' => ['Đang tạm giữ', 'warning'],
            'available' => ['Khả dụng', 'success'],
            'reversed' => ['Đã thu hồi', 'danger'],
        ],
        'vip' => [
            'pending_payment' => ['Chờ xác nhận CK', 'warning'],
            'active' => ['Đang hoạt động', 'success'],
            'expired' => ['Đã hết hạn', 'neutral'],
            'cancelled' => ['Đã hủy', 'neutral'],
            'rejected' => ['Từ chối', 'danger'],
        ],
        'ticket' => [
            'active' => ['Khả dụng', 'success'],
            'used' => ['Đã dùng', 'neutral'],
            'expired' => ['Hết hạn', 'neutral'],
            'revoked' => ['Đã thu hồi', 'danger'],
        ],
        default => [
            'pending' => ['Dự kiến', 'warning'],
            'ready' => ['Chờ xác nhận hoa hồng', 'neutral'],
            'unlocked' => ['Đã cộng vào ví', 'success'],
            'cancelled' => ['Đơn đã hủy', 'neutral'],
            'clawback' => ['Thu hồi hoa hồng', 'danger'],
        ],
    };
    [$text, $tone] = $map[$normalized] ?? [ucfirst($normalized), 'neutral'];
@endphp

<span {{ $attributes->class('record-status') }} data-tone="{{ $tone }}">
    <span class="record-status-dot" aria-hidden="true"></span>
    <span>{{ $label ?: $text }}</span>
</span>
