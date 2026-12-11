@if ($activeTab === 'withdrawals')
    @if ($withdrawals->isEmpty())
        <x-empty-state icon="wallet" title="Chưa có lịch sử rút tiền"
            description="Bạn có thể tạo lệnh rút khi số dư khả dụng đạt mức tối thiểu." />
    @else
        <div class="sp-wallet-feed">
            @foreach ($withdrawals as $w)
                <article class="sp-withdraw-item">
                    <header class="sp-withdraw-head">
                        <div class="sp-withdraw-code-wrap">
                            <span class="sp-withdraw-badge">VietQR</span>
                            <h3 class="num-tabular">{{ $w->transfer_code }}</h3>
                            <button type="button" class="sp-mini-copy" data-copy-text="{{ $w->transfer_code }}"
                                data-copy-toast="Đã sao chép mã lệnh {{ $w->transfer_code }}."
                                aria-label="Sao chép mã lệnh {{ $w->transfer_code }}" title="Sao chép mã lệnh">
                                <x-ui-icon name="copy" />
                            </button>
                        </div>
                        <x-status-badge type="withdrawal" :status="$w->status" />
                    </header>

                    <p class="sp-withdraw-bank">
                        <x-ui-icon name="bank" />
                        <span>{{ $w->bankName() }} · <strong class="num-tabular">{{ $w->bank_account_number }}</strong> · {{ $w->bank_account_name }}</span>
                    </p>

                    <dl class="sp-withdraw-metrics">
                        <div>
                            <dt>Số tiền rút</dt>
                            <dd class="num-tabular">{{ number_format((int) $w->amount_vnd, 0, ',', '.') }}đ</dd>
                        </div>
                        @if ((int) $w->fee_vnd > 0)
                            <div>
                                <dt>Phí</dt>
                                <dd class="num-tabular">{{ number_format((int) $w->fee_vnd, 0, ',', '.') }}đ</dd>
                            </div>
                        @endif
                        <div>
                            <dt>Thực nhận</dt>
                            <dd class="num-tabular text-success">{{ number_format((int) $w->net_amount_vnd, 0, ',', '.') }}đ</dd>
                        </div>
                    </dl>

                    <div class="sp-withdraw-foot">
                        @if ($w->created_at)
                            <time class="num-tabular" datetime="{{ $w->created_at->toIso8601String() }}">
                                {{ $w->created_at->format('d/m/Y H:i') }}
                            </time>
                        @endif
                        @if ($w->admin_note)
                            <p class="sp-withdraw-note"><strong>Ghi chú:</strong> {{ $w->admin_note }}</p>
                        @endif
                    </div>
                </article>
            @endforeach
        </div>

        @if ($withdrawals->hasPages())
            <div data-ajax-pagination class="pt-4">{{ $withdrawals->links() }}</div>
        @endif
    @endif
@elseif ($transactions->isEmpty())
    <x-empty-state icon="wallet" title="Chưa có giao dịch"
        description="Các khoản cộng hoàn tiền, điều chỉnh và rút tiền sẽ xuất hiện ở đây." />
@else
    <div class="sp-ledger-feed">
        @foreach ($transactions as $tx)
            @php($isPositive = (int) $tx->amount_vnd > 0)
            <article class="sp-ledger-item">
                <span class="sp-ledger-icon {{ $isPositive ? 'is-in' : 'is-out' }}" aria-hidden="true">
                    {{ $isPositive ? '+' : '−' }}
                </span>
                <div class="sp-ledger-main">
                    <div class="sp-ledger-top">
                        <x-status-badge type="transaction" :status="$tx->type" :label="$tx->typeLabel()" />
                        <span class="sp-bucket-tag">{{ $tx->balance_bucket === 'available' ? 'Ví Khả dụng' : 'Ví Chờ duyệt' }}</span>
                    </div>
                    @if ($tx->note)
                        <p class="sp-ledger-note">{{ $tx->note }}</p>
                    @endif
                    @if ($tx->created_at)
                        <time class="sp-ledger-time num-tabular" datetime="{{ $tx->created_at->toIso8601String() }}">
                            {{ $tx->created_at->format('d/m/Y H:i') }}
                        </time>
                    @endif
                </div>
                <div class="sp-ledger-amount num-tabular">
                    <strong class="{{ $isPositive ? 'text-success' : 'text-destructive' }}">
                        {{ $isPositive ? '+' : '' }}{{ number_format((int) $tx->amount_vnd, 0, ',', '.') }}đ
                    </strong>
                    <p>Còn {{ number_format((int) $tx->balance_after, 0, ',', '.') }}đ</p>
                </div>
            </article>
        @endforeach
    </div>

    @if ($transactions->hasPages())
        <div data-ajax-pagination class="pt-4">{{ $transactions->links() }}</div>
    @endif
@endif
