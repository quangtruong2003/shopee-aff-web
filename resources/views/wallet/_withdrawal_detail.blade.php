@php
    $money = fn($v) => number_format($v, 0, ',', '.').'đ';
    $stepStage = match ($withdrawal->status) {
        'paid' => 'done',
        'rejected' => 'failed',
        default => 'current',
    };
    $stepIcon = match ($withdrawal->status) {
        'paid' => 'check',
        'rejected' => 'alert',
        default => 'clock',
    };
    $bankLogo = $withdrawal->bank_code ? \App\Support\VietnamBanks::logoUrl($withdrawal->bank_code) : null;
    $bankColor = $withdrawal->bank_code ? \App\Support\VietnamBanks::brandColor($withdrawal->bank_code) : null;
@endphp
<div class="wallet-detail-content order-detail-content" data-detail-heading="Chi tiết yêu cầu rút tiền">
    <div class="order-detail-id"><div><p class="field-hint">Mã lệnh rút</p><strong>{{ $withdrawal->transfer_code }}</strong></div><button type="button" class="btn btn-ghost btn-icon" data-copy-text="{{ $withdrawal->transfer_code }}" aria-label="Sao chép mã lệnh"><x-ui-icon name="copy" data-copy-icon /><x-ui-icon name="check" data-copied-icon /></button></div>
    <div class="wallet-receive"><span class="order-status" data-status="{{ $withdrawal->status==='paid'?'unlocked':($withdrawal->status==='rejected'?'clawback':'pending') }}">{{ $withdrawal->statusLabel() }}</span><strong class="num-tabular">{{ $money($withdrawal->amount_vnd) }}</strong></div>
    <dl class="order-detail-values"><div><dt>Ngân hàng</dt><dd><span class="wallet-account-reveal">@if($bankLogo)<span class="bank-logo-box bank-logo-box--sm" style="--bank-brand: {{ $bankColor }};" aria-hidden="true"><img src="{{ $bankLogo }}" alt="" width="36" height="22" class="bank-logo-img" loading="lazy" decoding="async" data-image-fallback><span class="bank-logo-fallback" data-image-placeholder hidden>{{ mb_substr((string) $withdrawal->bank_code, 0, 4) }}</span></span>@endif<span>{{ $withdrawal->bankName() }}</span></span></dd></div><div><dt>Số tài khoản</dt><dd><span class="wallet-account-reveal"><span data-wallet-masked>{{ \App\Services\WalletHistoryService::mask($withdrawal->bank_account_number) }}</span><span data-wallet-unmasked hidden>{{ $withdrawal->bank_account_number }}</span><button type="button" class="btn btn-ghost btn-sm" data-wallet-reveal aria-expanded="false" aria-label="Hiện số tài khoản">Hiện</button></span></dd></div><div><dt>Chủ tài khoản</dt><dd>{{ $withdrawal->bank_account_name }}</dd></div><div><dt>Phí rút</dt><dd class="num-tabular">{{ $money($withdrawal->fee_vnd) }}</dd></div><div><dt>{{ $withdrawal->status==='paid'?'Đã chuyển khoản':'Số tiền sau phí' }}</dt><dd class="num-tabular">{{ $money($withdrawal->net_amount_vnd) }}</dd></div>@if($withdrawal->status==='rejected')<div><dt>Đã hoàn lại theo sổ ví</dt><dd class="num-tabular">{{ $refund>0?$money($refund):'Chưa có bút toán hoàn lại' }}</dd></div>@endif</dl>
    <ol class="order-timeline">
        <li data-stage="done"><span class="order-timeline-dot"><x-ui-icon name="check" /></span><div><strong>Đã gửi yêu cầu</strong><p class="field-hint">{{ $withdrawal->created_at?->timezone('Asia/Ho_Chi_Minh')->format('H:i · d/m/Y') }}</p></div></li>
        <li data-stage="{{ $stepStage }}" @if($withdrawal->status === 'pending') aria-current="step" @endif><span class="order-timeline-dot"><x-ui-icon :name="$stepIcon" /></span><div><strong>{{ $withdrawal->statusLabel() }}</strong><p class="field-hint">{{ $withdrawal->processed_at?->timezone('Asia/Ho_Chi_Minh')->format('H:i · d/m/Y') ?? 'Chờ quản trị viên xử lý' }}</p></div></li>
        @if($withdrawal->status==='rejected' && $refund>0)<li data-stage="done"><span class="order-timeline-dot"><x-ui-icon name="check" /></span><div><strong>Đã hoàn lại số dư</strong><p class="field-hint">{{ $money($refund) }} theo sổ ví</p></div></li>@endif
    </ol>
    @if($withdrawal->status==='rejected' && $withdrawal->admin_note)<p class="account-notice" data-tone="danger"><x-ui-icon name="alert" /><span>Lý do từ chối: {{ $withdrawal->admin_note }}</span></p>@endif
</div>
