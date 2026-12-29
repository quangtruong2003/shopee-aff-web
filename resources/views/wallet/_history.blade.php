@php
    $ledger = $activeTab === 'ledger';
    $rows = $ledger ? $transactions : $withdrawals;
    $money = fn($v) => number_format($v,0,',','.').'đ';
    $filtered = (bool) ($filters['q'] || $filters['range'] !== 'all' || ($ledger ? ($filters['bucket'] !== 'all' || $filters['type'] !== 'all') : $filters['status'] !== 'all'));
@endphp
@if($rows->isEmpty())
    <div class="sp-empty-card">
        <x-empty-state :illustration="true" icon="wallet" :title="$filtered ? ($ledger ? 'Không có giao dịch phù hợp' : 'Không có lệnh rút phù hợp') : ($ledger ? 'Chưa có giao dịch' : 'Chưa có lịch sử rút tiền')" :description="$filtered ? 'Hãy thử đổi từ khóa, bộ lọc hoặc khoảng thời gian.' : ($ledger ? 'Các bút toán hoàn tiền, điều chỉnh và rút tiền sẽ xuất hiện tại đây.' : 'Bạn có thể yêu cầu rút khi số dư khả dụng đủ điều kiện.')">
            <x-slot:actions>
                @if($filtered)
                    <a href="{{ route('wallet.index', ['tab' => $activeTab]) }}" data-ajax-link data-ajax-target="wallet" class="btn btn-secondary">Xóa bộ lọc</a>
                @elseif($ledger)
                    <a href="{{ route('converter.index') }}" class="btn btn-primary">Tạo link hoàn tiền</a>
                    <a href="{{ route('orders.index') }}" class="btn btn-ghost">Xem đơn hàng</a>
                @else
                    <a href="{{ route('wallet.form') }}" class="btn btn-primary">Rút tiền</a>
                @endif
            </x-slot:actions>
        </x-empty-state>
    </div>
@else
    <div class="finance-table" role="table" aria-label="{{ $ledger?'Giao dịch ví':'Lịch sử rút tiền' }}">
        <div class="finance-table-head" role="row"><span role="columnheader">{{ $ledger?'Giao dịch':'Mã lệnh / Ngân hàng' }}</span><span role="columnheader">{{ $ledger?'Loại số dư':'Trạng thái' }}</span><span role="columnheader">Thời gian</span><span role="columnheader">Số tiền</span><span role="columnheader"><span class="sr-only">Chi tiết</span></span></div>
        @foreach($rows as $entry)
            @php($paired = $ledger && (in_array($entry->operation_id,$pairIds ?? [],true) || in_array((int)$entry->id,$legacyIds ?? [],true)))
            <div class="finance-table-row" role="row">
                <div class="finance-row-main" role="cell"><span class="sr-only mobile-table-label">{{ $ledger ? 'Giao dịch: ' : 'Mã lệnh / Ngân hàng: ' }}</span><strong>{{ $ledger ? $entry->typeLabel() : $entry->transfer_code }}</strong><small>{{ $ledger ? ($references[$entry->id] ?? 'Giao dịch ví') : $entry->bankName().' · '.\App\Services\WalletHistoryService::mask($entry->bank_account_number) }}</small></div>
                <div class="finance-row-kind" role="cell"><span class="sr-only mobile-table-label">{{ $ledger ? 'Loại số dư: ' : 'Trạng thái: ' }}</span>@if($ledger){{ $paired ? 'Chờ duyệt → Khả dụng' : ($entry->balance_bucket==='available'?'Khả dụng':'Chờ duyệt') }}@else<span class="order-status" data-status="{{ $entry->status==='paid'?'unlocked':($entry->status==='rejected'?'clawback':'pending') }}">{{ $entry->statusLabel() }}</span>@endif</div>
                <div class="finance-row-date" role="cell"><span class="sr-only mobile-table-label">Thời gian: </span>{{ $entry->created_at?->timezone('Asia/Ho_Chi_Minh')->format('d/m/Y H:i') ?? 'Chưa rõ' }}</div>
                <div class="finance-row-amount num-tabular" role="cell"><span class="sr-only mobile-table-label">Số tiền: </span><strong class="{{ $ledger ? ($paired?'':($entry->amount_vnd>0?'order-positive':'order-negative')) : '' }}">{{ $ledger && !$paired && $entry->amount_vnd>0 ? '+' : '' }}{{ $money($paired ? abs($entry->amount_vnd) : $entry->amount_vnd) }}</strong><small>{{ $ledger ? ($paired?'Chuyển nội bộ':'Còn '.$money($entry->balance_after)) : ($entry->status==='paid'?'Đã chuyển ':($entry->status==='rejected'?'Bị từ chối · sau phí ':'Dự kiến nhận ')).$money($entry->net_amount_vnd) }}</small></div>
                <div class="finance-row-action" role="cell"><button type="button" class="btn btn-ghost" data-wallet-detail="{{ $ledger ? route('wallet.transaction',$entry->id) : route('wallet.withdrawal',$entry->id) }}" aria-label="Chi tiết {{ $ledger ? $entry->typeLabel() : $entry->transfer_code }}">Chi tiết <x-ui-icon name="arrow" /></button></div>
            </div>
        @endforeach
    </div>
    <div class="order-pagination"><p class="field-hint">{{ $rows->firstItem() }}-{{ $rows->lastItem() }} / {{ $rows->total() }} kết quả</p>@if($rows->hasPages())<div data-ajax-pagination>{{ $rows->onEachSide(1)->links() }}</div>@endif</div>
@endif
