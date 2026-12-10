@props([
    'type' => 'order',
    'status' => 'pending',
    'label' => null,
])

@php
    $normalized = strtolower((string) $status);

    $map = match ($type) {
        'withdrawal' => [
            'pending' => ['text' => 'Đang chờ duyệt', 'bg' => 'bg-[#FFFBEB]', 'ink' => 'text-[#92400E]', 'border' => 'border-[#FDE68A]', 'dot' => 'bg-[#D97706]'],
            'paid' => ['text' => 'Đã chuyển khoản', 'bg' => 'bg-[#ECFDF5]', 'ink' => 'text-[#065F46]', 'border' => 'border-[#A7F3D0]', 'dot' => 'bg-[#059669]'],
            'rejected' => ['text' => 'Từ chối · Đã hoàn ví', 'bg' => 'bg-[#FEF2F2]', 'ink' => 'text-[#991B1B]', 'border' => 'border-[#FECACA]', 'dot' => 'bg-[#DC2626]'],
        ],
        'transaction' => [
            'pending_add' => ['text' => 'Cộng chờ duyệt', 'bg' => 'bg-[#FFFBEB]', 'ink' => 'text-[#92400E]', 'border' => 'border-[#FDE68A]', 'dot' => 'bg-[#D97706]'],
            'pending_adjust' => ['text' => 'Điều chỉnh đối soát', 'bg' => 'bg-[#F0F9FF]', 'ink' => 'text-[#075985]', 'border' => 'border-[#BAE6FD]', 'dot' => 'bg-[#0284C7]'],
            'unlock_to_available' => ['text' => 'Mở khóa khả dụng', 'bg' => 'bg-[#ECFDF5]', 'ink' => 'text-[#065F46]', 'border' => 'border-[#A7F3D0]', 'dot' => 'bg-[#059669]'],
            'clawback_deduct' => ['text' => 'Thu hồi hoa hồng', 'bg' => 'bg-[#FEF2F2]', 'ink' => 'text-[#991B1B]', 'border' => 'border-[#FECACA]', 'dot' => 'bg-[#DC2626]'],
            'withdrawal_hold' => ['text' => 'Tạm giữ lệnh rút', 'bg' => 'bg-slate-100', 'ink' => 'text-slate-700', 'border' => 'border-slate-200', 'dot' => 'bg-slate-500'],
            'withdrawal_refund' => ['text' => 'Hoàn tiền lệnh rút', 'bg' => 'bg-[#ECFDF5]', 'ink' => 'text-[#065F46]', 'border' => 'border-[#A7F3D0]', 'dot' => 'bg-[#059669]'],
            'admin_adjust' => ['text' => 'Điều chỉnh hệ thống', 'bg' => 'bg-[#F0F9FF]', 'ink' => 'text-[#075985]', 'border' => 'border-[#BAE6FD]', 'dot' => 'bg-[#0284C7]'],
        ],
        default => [
            // 4-color order progress palette: Amber (pending), Sky (ready), Emerald (unlocked), Rose/Slate (cancelled/clawback)
            'pending' => ['text' => 'Chờ đối soát', 'bg' => 'bg-[#FFFBEB]', 'ink' => 'text-[#92400E]', 'border' => 'border-[#FDE68A]', 'dot' => 'bg-[#D97706]'],
            'ready' => ['text' => 'Chờ chốt kỳ', 'bg' => 'bg-[#F0F9FF]', 'ink' => 'text-[#075985]', 'border' => 'border-[#BAE6FD]', 'dot' => 'bg-[#0284C7]'],
            'unlocked' => ['text' => 'Đã cộng vào ví', 'bg' => 'bg-[#ECFDF5]', 'ink' => 'text-[#065F46]', 'border' => 'border-[#A7F3D0]', 'dot' => 'bg-[#059669]'],
            'cancelled' => ['text' => 'Đơn đã hủy', 'bg' => 'bg-slate-100', 'ink' => 'text-slate-600', 'border' => 'border-slate-200', 'dot' => 'bg-slate-400'],
            'clawback' => ['text' => 'Thu hồi hoa hồng', 'bg' => 'bg-[#FEF2F2]', 'ink' => 'text-[#991B1B]', 'border' => 'border-[#FECACA]', 'dot' => 'bg-[#DC2626]'],
        ],
    };

    $style = $map[$normalized] ?? [
        'text' => $label ?: ucfirst($normalized),
        'bg' => 'bg-slate-100',
        'ink' => 'text-slate-700',
        'border' => 'border-slate-200',
        'dot' => 'bg-slate-400',
    ];
    $displayLabel = $label ?: $style['text'];
@endphp

<span {{ $attributes->merge(['class' => "account-status account-status--{$type} account-status--{$normalized} inline-flex items-center gap-1.5 rounded-full border px-2.5 py-1 text-xs font-semibold whitespace-nowrap {$style['bg']} {$style['ink']} {$style['border']}"]) }}>
    <span class="account-status-dot w-1.5 h-1.5 rounded-full {{ $style['dot'] }} shrink-0" aria-hidden="true"></span>
    <span>{{ $displayLabel }}</span>
</span>
