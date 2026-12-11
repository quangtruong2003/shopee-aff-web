@extends('layouts.app')

@section('title', 'Đơn hàng hoàn tiền | ' . ($appSetting->brand_name ?? config('app.name')))

@section('content')
    @php
        $tabs = [
            'all' => 'Tất cả',
            'pending' => 'Chờ đối soát',
            'ready' => 'Chờ chốt kỳ',
            'unlocked' => 'Đã cộng ví',
            'cancelled' => 'Đã hủy',
            'clawback' => 'Thu hồi',
        ];
    @endphp

    <div class="account-screen sp-account-page">
        {{-- Shopee Buyer Center Banner --}}
        <header class="sp-acct-hero sp-acct-hero--orders">
            <div class="sp-acct-hero-copy">
                <h1 class="page-title">Đơn hàng hoàn tiền</h1>
                <p class="sp-acct-subtitle">Theo dõi trạng thái đối soát và tiến độ cộng tiền hoàn của từng đơn Shopee.</p>
            </div>
            <div class="sp-acct-hero-actions">
                <button type="button" class="sp-hero-pill" data-copy-text="{{ $trackingCode }}"
                    data-copy-toast="Đã sao chép mã theo dõi {{ $trackingCode }}." data-copy-done="Đã sao chép">
                    <x-ui-icon name="copy" /><span data-copy-label>Mã theo dõi {{ $trackingCode }}</span>
                </button>
                @if ($supportUrl)
                    <a href="{{ $supportUrl }}" target="_blank" rel="noopener noreferrer" class="sp-hero-pill sp-hero-pill--ghost">
                        <x-ui-icon name="help" /> Báo thiếu đơn
                    </a>
                @endif
            </div>
        </header>

        {{-- Reconciliation + Quick Order Counters --}}
        <div class="sp-reconcile-bar">
            <p class="sp-reconcile-time">
                <x-ui-icon name="clock" />
                <span>
                    @if ($lastReconciledAt)
                        Cập nhật đối soát lúc
                        <time datetime="{{ $lastReconciledAt->toIso8601String() }}">{{ $lastReconciledAt->format('H:i · d/m/Y') }}</time>
                        <span class="sp-muted-note">({{ $lastReconciledAt->diffForHumans() }})</span>
                    @else
                        <span class="sp-muted-note">Đang chờ báo cáo đối soát từ Shopee</span>
                    @endif
                </span>
            </p>
            <div class="sp-order-kpis num-tabular" aria-label="Tóm tắt số lượng đơn">
                <span class="sp-order-kpi">Tổng <strong>{{ $counts['all'] ?? 0 }}</strong></span>
                <span class="sp-order-kpi sp-order-kpi--amber">Chờ duyệt <strong>{{ ($counts['pending'] ?? 0) + ($counts['ready'] ?? 0) }}</strong></span>
                <span class="sp-order-kpi sp-order-kpi--green">Đã cộng ví <strong>{{ $counts['unlocked'] ?? 0 }}</strong></span>
            </div>
        </div>

        {{-- Shopee Purchase History Tabs + Feed --}}
        <section class="sp-orders-board" data-ajax-container="orders" data-sync-url="true" aria-label="Danh sách đơn hàng">
            <div class="sp-tabs-card">
                <nav data-ajax-tabs class="stone-tabs sp-shopee-tabs" aria-label="Lọc trạng thái đơn hàng">
                    @foreach ($tabs as $key => $label)
                        @php($isActive = $activeStatus === $key)
                        <a href="{{ route('orders.index', $key === 'all' ? [] : ['status' => $key]) }}"
                            data-ajax-link data-ajax-target="orders" data-active="{{ $isActive ? 'true' : 'false' }}"
                            @if ($isActive) aria-current="page" @endif>
                            {{ $label }} <span class="sp-tab-count">{{ $counts[$key] ?? 0 }}</span>
                        </a>
                    @endforeach
                </nav>
            </div>

            <div data-ajax-stage class="sp-orders-stage">
                <div data-ajax-content>@include('orders._list')</div>
                <x-shimmer-rows :rows="3" data-ajax-skeleton hidden />
            </div>
        </section>
    </div>
@endsection
