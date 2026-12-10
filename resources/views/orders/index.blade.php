@extends('layouts.app')

@section('title', 'Đơn hàng hoàn tiền — ' . ($appSetting->brand_name ?? config('app.name')))

@section('content')
    @php
        $tabs = [
            ['key' => 'all', 'label' => 'Tất cả'],
            ['key' => 'pending', 'label' => 'Chờ đối soát'],
            ['key' => 'ready', 'label' => 'Chờ chốt kỳ'],
            ['key' => 'unlocked', 'label' => 'Đã cộng ví'],
            ['key' => 'cancelled', 'label' => 'Đã hủy'],
            ['key' => 'clawback', 'label' => 'Thu hồi'],
        ];
    @endphp

    <div class="account-screen account-screen--orders space-y-5">
        {{-- Page Header --}}
        <div class="account-page-header flex flex-col sm:flex-row sm:items-end justify-between gap-3">
            <div>
                <h1 class="account-page-title text-2xl font-bold tracking-tight text-slate-900">Đơn hàng hoàn tiền</h1>
                <p class="account-page-intro mt-1 text-sm text-slate-600">
                    Theo dõi trạng thái đối soát từng sản phẩm Shopee bạn đã đặt qua link hoàn tiền.
                </p>
            </div>

            <div class="flex flex-wrap items-center gap-2">
                <button
                    type="button"
                    data-copy-text="{{ $trackingCode }}"
                    data-copy-toast="Đã sao chép mã theo dõi {{ $trackingCode }} — gửi cho CSKH khi báo thiếu đơn."
                    data-copy-done="Đã sao chép {{ $trackingCode }}"
                    class="btn btn-secondary btn-sm"
                >
                    <svg class="w-4 h-4 text-slate-600" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M15.75 17.25v3.375c0 .621-.504 1.125-1.125 1.125h-9.75a1.125 1.125 0 01-1.125-1.125V7.875c0-.621.504-1.125 1.125-1.125H6.75a9.06 9.06 0 011.5.124m7.5 10.376h3.375c.621 0 1.125-.504 1.125-1.125V11.25c0-4.46-3.243-8.161-7.5-8.876a9.06 9.06 0 00-1.5-.124H9.375c-.621 0-1.125.504-1.125 1.125v3.5m7.5 10.375H9.375a1.125 1.125 0 01-1.125-1.125v-9.25m12 6.625v-1.875a3.375 3.375 0 00-3.375-3.375h-1.5a1.125 1.125 0 01-1.125-1.125v-1.5a3.375 3.375 0 00-3.375-3.375H9.75" />
                    </svg>
                    <span data-copy-label>Copy mã {{ $trackingCode }}</span>
                </button>

                @if ($supportUrl)
                    <a
                        href="{{ $supportUrl }}"
                        target="_blank"
                        rel="noopener noreferrer"
                        class="btn btn-primary btn-sm"
                    >
                        Hỗ trợ / Báo thiếu đơn
                    </a>
                @endif
            </div>
        </div>

        {{-- Reconciliation Timestamp Banner --}}
        <div class="account-reconciliation rounded-xl border border-slate-200 bg-white px-4 py-3 flex flex-wrap items-center justify-between gap-2 text-xs sm:text-sm">
            <div class="flex items-center gap-2 text-slate-700">
                <span class="w-2 h-2 rounded-full bg-[#059669] shrink-0" aria-hidden="true"></span>
                @if ($lastReconciledAt)
                    <span>
                        Cập nhật đối soát lúc <strong class="font-semibold text-slate-900">{{ $lastReconciledAt->format('H:i · d/m/Y') }}</strong>
                        <span class="text-slate-500">({{ $lastReconciledAt->diffForHumans() }})</span>
                    </span>
                @else
                    <span>Cập nhật đối soát lúc <strong class="font-semibold text-slate-900">Đang chờ đợt nhập báo cáo Shopee tiếp theo</strong></span>
                @endif
            </div>
            <span class="text-xs text-slate-500">
                Mã định danh của bạn: <code class="font-mono font-semibold text-slate-800">{{ $trackingCode }}</code>
            </span>
        </div>

        {{-- AJAX Filterable Orders Section --}}
        <div class="space-y-4" data-ajax-container="orders" data-sync-url="true">
            {{-- Filter Pills --}}
            <div data-ajax-tabs class="account-order-filters flex items-center gap-2 overflow-x-auto no-scrollbar pb-1" role="navigation" aria-label="Lọc trạng thái đơn hàng">
                @foreach ($tabs as $tab)
                    @php($isActive = $activeStatus === $tab['key'])
                    <a
                        href="{{ route('orders.index', $tab['key'] === 'all' ? [] : ['status' => $tab['key']]) }}"
                        data-ajax-link
                        data-ajax-target="orders"
                        data-active="{{ $isActive ? 'true' : 'false' }}"
                        @if ($isActive) aria-current="page" @endif
                        class="inline-flex items-center gap-1.5 min-h-[40px] px-3.5 rounded-full text-xs sm:text-sm font-semibold border whitespace-nowrap transition-colors
                            data-[active=true]:bg-[#0F172A] data-[active=true]:text-white data-[active=true]:border-[#0F172A]
                            data-[active=false]:bg-white data-[active=false]:text-slate-600 data-[active=false]:border-slate-200 hover:border-slate-300 hover:text-slate-900"
                    >
                        <span>{{ $tab['label'] }}</span>
                        <span class="px-1.5 py-0.5 rounded-full text-[11px] font-bold num-tabular bg-black/10">
                            {{ $counts[$tab['key']] ?? 0 }}
                        </span>
                    </a>
                @endforeach
            </div>

            <div data-ajax-stage>
                <div data-ajax-content>
                    @include('orders._list')
                </div>
                <x-shimmer-rows :rows="3" data-ajax-skeleton hidden />
            </div>
        </div>
    </div>
@endsection
