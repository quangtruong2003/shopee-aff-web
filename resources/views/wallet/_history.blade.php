@if ($activeTab === 'withdrawals')
    @if ($withdrawals->isEmpty())
        <x-empty-state
            icon="wallet"
            title="Chưa có lịch sử rút tiền"
            description="Khi số dư Khả dụng đạt hạn mức tối thiểu, bạn có thể tạo lệnh rút về ngân hàng ngay bên cạnh."
        />
    @else
        <div class="account-history-list space-y-3">
            @foreach ($withdrawals as $w)
                <article class="account-history-item rounded-xl border border-slate-200/90 bg-slate-50/40 p-4 space-y-2.5">
                    <div class="flex flex-wrap items-start justify-between gap-2">
                        <div class="space-y-0.5">
                            <div class="flex items-center gap-2">
                                <code class="font-mono text-xs font-bold text-slate-900 bg-white border border-slate-200 px-2 py-0.5 rounded-md">
                                    {{ $w->transfer_code }}
                                </code>
                                <span class="text-xs text-slate-500">
                                    {{ $w->created_at?->format('d/m/Y H:i') }}
                                </span>
                            </div>
                            <p class="text-xs text-slate-600">
                                {{ $w->bankName() }} · <span class="font-mono font-semibold text-slate-800">{{ $w->bank_account_number }}</span> · {{ $w->bank_account_name }}
                            </p>
                        </div>

                        <x-status-badge type="withdrawal" :status="$w->status" />
                    </div>

                    <div class="flex flex-wrap items-center justify-between gap-2 pt-2 border-t border-slate-200/70 text-xs">
                        <span class="text-slate-500 num-tabular">
                            Rút {{ number_format((int) $w->amount_vnd, 0, ',', '.') }}đ
                            @if ((int) $w->fee_vnd > 0)
                                · Phí {{ number_format((int) $w->fee_vnd, 0, ',', '.') }}đ
                            @endif
                        </span>
                        <span class="text-sm font-bold text-slate-900 num-tabular">
                            Thực nhận: {{ number_format((int) $w->net_amount_vnd, 0, ',', '.') }}đ
                        </span>
                    </div>

                    @if ($w->admin_note)
                        <p class="rounded-lg bg-white border border-slate-200 px-3 py-2 text-xs text-slate-700">
                            <strong class="font-semibold">Ghi chú từ Admin:</strong> {{ $w->admin_note }}
                        </p>
                    @endif
                </article>
            @endforeach
        </div>

        @if ($withdrawals->hasPages())
            <div data-ajax-pagination class="pt-3">
                {{ $withdrawals->links() }}
            </div>
        @endif
    @endif
@else
    @if ($transactions->isEmpty())
        <x-empty-state
            icon="wallet"
            title="Sổ cái ví chưa có giao dịch"
            description="Mọi khoản cộng hoàn tiền, mở khóa khả dụng hoặc rút tiền sẽ được lưu vết bất biến tại đây."
        />
    @else
        <div class="account-history-list space-y-2.5">
            @foreach ($transactions as $tx)
                @php($isPositive = (int) $tx->amount_vnd > 0)
                <article class="account-ledger-item rounded-xl border border-slate-200/90 bg-white p-3.5 sm:p-4 flex items-start justify-between gap-3">
                    <div class="min-w-0 space-y-1.5">
                        <div class="flex flex-wrap items-center gap-2">
                            <x-status-badge type="transaction" :status="$tx->type" :label="$tx->typeLabel()" />
                            <span class="text-[11px] font-semibold uppercase tracking-wide px-2 py-0.5 rounded bg-slate-100 text-slate-600">
                                {{ $tx->balance_bucket === 'available' ? 'Ví Khả dụng' : 'Ví Chờ duyệt' }}
                            </span>
                        </div>
                        @if ($tx->note)
                            <p class="text-xs sm:text-sm text-slate-700 leading-snug">{{ $tx->note }}</p>
                        @endif
                        <p class="text-[11px] text-slate-400">
                            {{ $tx->created_at?->format('d/m/Y H:i') }}
                        </p>
                    </div>

                    <div class="text-right shrink-0 space-y-1">
                        <p class="text-sm sm:text-base font-bold num-tabular {{ $isPositive ? 'text-[#059669]' : 'text-[#DC2626]' }}">
                            {{ $isPositive ? '+' : '' }}{{ number_format((int) $tx->amount_vnd, 0, ',', '.') }}đ
                        </p>
                        <p class="text-[11px] text-slate-500 num-tabular">
                            Còn {{ number_format((int) $tx->balance_after, 0, ',', '.') }}đ
                        </p>
                    </div>
                </article>
            @endforeach
        </div>

        @if ($transactions->hasPages())
            <div data-ajax-pagination class="pt-3">
                {{ $transactions->links() }}
            </div>
        @endif
    @endif
@endif
