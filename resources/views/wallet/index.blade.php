@extends('layouts.app')
@section('title', 'Ví tiền | ' . ($appSetting->brand_name ?: config('app.name')))
@section('content')
<div class="account-screen sp-account-page finance-wallet" data-wallet-root data-user-id="{{ $user->id }}" data-status-url="{{ route('wallet.status') }}">
    <header class="order-page-heading"><div><h1 class="page-title">Ví tiền</h1><p class="page-description mt-2">Quản lý số dư, giao dịch và rút tiền về ngân hàng.</p></div><button type="button" class="btn btn-ghost" data-wallet-refresh><x-ui-icon name="refresh" /> Làm mới</button></header>
    <div data-wallet-recovery hidden class="account-notice" data-tone="warning" role="status"><span data-wallet-recovery-text>Chưa xác định được kết quả gửi lệnh. Kiểm tra yêu cầu trước khi tạo lệnh khác.</span><button type="button" class="btn btn-secondary" data-wallet-check>Kiểm tra trạng thái</button></div>
    <section data-ajax-container="wallet" data-sync-url="true" aria-label="Ví và hoạt động"><div data-ajax-content>@include('wallet._content')</div></section>
    @php
        $showVipAction = $appSetting->isVipEnabled() && $appSetting->isVipWalletConversionEnabled();
        $showRefAction = $appSetting->isReferralEnabled();
        $showGrowthAction = $appSetting->isMissionsEnabled() || $appSetting->isPromoCodesEnabled();
        $showShareAction = $appSetting->isShareCardsEnabled();
    @endphp
    @if($showVipAction || $showRefAction || $showGrowthAction || $showShareAction)
        <section class="sp-panel-card growth-wallet-strip" aria-labelledby="wallet-growth-heading">
            <div class="growth-wallet-strip-head">
                <div>
                    <h2 id="wallet-growth-heading" class="section-title">Tối ưu số dư &amp; Tăng hoàn tiền</h2>
                    <p class="field-hint mt-1">Quy đổi số dư ví sang gói VIP, nhập mã ưu đãi hoặc mời bạn bè nhận hoa hồng cộng tác viên.</p>
                </div>
            </div>
            <div class="growth-wallet-strip-actions">
                @if($showVipAction)
                    <a class="btn btn-primary btn-sm" href="{{ route('vip.index') }}">
                        <x-ui-icon name="crown" /> Đổi số dư nâng cấp VIP
                        @if($appSetting->effectiveVipWalletDiscountPercent() > 0)
                            (-{{ $appSetting->effectiveVipWalletDiscountPercent() }}%)
                        @endif
                    </a>
                @endif
                @if($showRefAction)
                    <a class="btn btn-secondary btn-sm" href="{{ route('referrals.index') }}">
                        <x-ui-icon name="users" /> Mời bạn nhận hoa hồng
                    </a>
                @endif
                @if($showGrowthAction)
                    <a class="btn btn-secondary btn-sm" href="{{ route('growth.index') }}">
                        <x-ui-icon name="gift" /> Nhập mã ưu đãi
                    </a>
                @endif
                @if($showShareAction)
                    <button type="button" class="btn btn-secondary btn-sm"
                        data-share-card-trigger
                        data-share-kind="wallet"
                        data-share-badge="Chứng thực hoàn tiền Shopee"
                        data-share-title="Mua Shopee hoàn tiền thật về tài khoản ngân hàng"
                        data-share-highlight="{{ (int) $user->available_balance > 0 ? 'Số dư khả dụng: ' . number_format((int) $user->available_balance, 0, ',', '.') . 'đ' : 'Đổi link trước khi mua để nhận hoàn tiền' }}"
                        data-share-subtitle="Quét QR tham gia cùng {{ $user->name }} tại {{ $appSetting->brand_name ?: config('app.name') }}"
                        data-share-to="/">
                        <x-ui-icon name="sparkles" /> Tạo thẻ chia sẻ
                    </button>
                @endif
            </div>
        </section>
    @endif
    <dialog class="order-detail-panel wallet-panel" data-wallet-detail-dialog aria-labelledby="wallet-detail-title"><header class="order-panel-head"><h2 id="wallet-detail-title" data-wallet-detail-title>Chi tiết giao dịch</h2><button type="button" class="btn btn-ghost btn-icon" data-wallet-detail-close aria-label="Đóng"><x-ui-icon name="close" /></button></header><div data-wallet-detail-body></div></dialog>
</div>
@endsection
