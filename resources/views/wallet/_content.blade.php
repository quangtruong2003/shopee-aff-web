<div class="wallet-workspace finance-workspace" data-wallet-content data-wallet-balance="{{ $user->available_balance }}">
    <x-wallet-summary :user="$user" :eligibility="$eligibility" :held="$held" :settings="$appSetting" :order-summary="$orderSummary ?? null" />
    @if($receipt)
        @php
            $receiptTone = match($receipt->status) { 'paid' => 'success', 'pending' => 'warning', default => 'danger' };
        @endphp
        <section class="wallet-receipt" data-tone="{{ $receiptTone }}"><div role="status"><h2>{{ $receipt->status === 'pending' ? 'Đã gửi yêu cầu rút tiền' : $receipt->statusLabel() }}</h2><p class="field-hint num-tabular">Mã {{ $receipt->transfer_code }} · {{ number_format($receipt->amount_vnd,0,',','.') }}đ · {{ $receipt->statusLabel() }}</p><p class="field-hint num-tabular">{{ $receipt->status === 'paid' ? 'Đã chuyển khoản' : ($receipt->status === 'pending' ? 'Dự kiến nhận' : 'Số tiền sau phí của lệnh') }}: {{ number_format($receipt->net_amount_vnd,0,',','.') }}đ</p></div><button type="button" class="btn btn-secondary" data-wallet-detail="{{ route('wallet.withdrawal',$receipt->id) }}">Xem lệnh rút</button></section>
    @endif
    <section class="wallet-activity" aria-labelledby="wallet-history-heading">
        <h2 id="wallet-history-heading" class="section-title">Hoạt động ví</h2>
        <nav data-ajax-tabs class="stone-tabs order-tabs" aria-label="Lọc hoạt động ví">
            @foreach(['ledger'=>'Giao dịch','withdrawals'=>'Lịch sử rút tiền'] as $tab=>$label)<a href="{{ route('wallet.index',array_filter(['tab'=>$tab,'range'=>$filters['range'],'from'=>$filters['from'],'to'=>$filters['to']])) }}" data-ajax-link data-ajax-target="wallet" data-active="{{ $activeTab === $tab ? 'true':'false' }}" @if($activeTab === $tab) aria-current="page" @endif>{{ $label }}</a>@endforeach
        </nav>
        <x-wallet-filters :filters="$filters" :types="$availableTypes ?? null" />
        @php($resultTotal = ($activeTab === 'ledger' ? $transactions : $withdrawals)->total())
        <div class="order-list-meta"><span>{{ number_format($resultTotal,0,',','.') }} kết quả</span><div class="inline-actions">@if($filters['q'] || $filters['range'] !== 'all' || $filters['type'] !== 'all' || $filters['bucket'] !== 'all' || $filters['status'] !== 'all')<a href="{{ route('wallet.index',['tab'=>$activeTab]) }}" data-ajax-link data-ajax-target="wallet" class="text-link">Xóa bộ lọc</a>@endif @if($resultTotal > 0)<a href="{{ route('wallet.export',array_filter($filters,fn($v)=>$v!==null&&$v!=='')) }}" class="btn btn-ghost" data-no-progress>Xuất CSV <x-ui-icon name="external" /></a>@endif</div></div>
        <div data-ajax-stage><div data-wallet-results>@include('wallet._history')</div><x-wallet-loading variant="ledger" data-ajax-skeleton data-skeleton-variant="ledger" hidden /><x-wallet-loading variant="withdrawals" data-ajax-skeleton data-skeleton-variant="withdrawals" hidden /></div>
    </section>
</div>
