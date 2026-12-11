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
        ],
        default => [
            'pending' => ['Chờ đối soát', 'warning'],
            'ready' => ['Chờ chốt kỳ', 'neutral'],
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
