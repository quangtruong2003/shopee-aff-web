@extends('layouts.app')

@php
    $heading = $isCashback ? 'Check hoàn tiền Shopee' : 'Check giá Shopee';
    $submitRoute = $isCashback ? 'seo.check-cashback.submit' : 'seo.check-price.submit';
    $hasError = (bool) ($lookupError || $errors->has('input'));
@endphp
@section('title', $heading)
@section('description', $isCashback ? 'Kiểm tra tiền hoàn dự kiến của sản phẩm Shopee.' : 'Dán link để kiểm tra giá sản phẩm Shopee.')

@section('content')
<div class="sp-converter-page">
    <nav aria-label="Đường dẫn" class="text-sm text-[var(--muted-foreground)]">
        <ol class="flex flex-wrap items-center gap-x-2 gap-y-1">
            <li><a class="text-link inline-flex min-h-11 items-center" href="{{ route('converter.index') }}">Trang chủ</a></li>
            <li aria-hidden="true">/</li>
            <li><span class="inline-flex min-h-11 items-center text-[var(--foreground)]" aria-current="page">{{ $heading }}</span></li>
        </ol>
    </nav>

    <header class="sp-conv-hero">
        <div class="sp-conv-hero-copy">
            <h1 class="page-title">{{ $heading }}</h1>
            <p class="sp-conv-subtitle">{{ $isCashback ? 'Dán link sản phẩm để xem số tiền hoàn dự kiến trước khi mua.' : 'Dán link sản phẩm để tra cứu giá ghi nhận mới nhất trước khi mua.' }}</p>
        </div>
    </header>

    <section class="sp-conv-card space-y-5" aria-label="{{ $heading }}">
        <form method="POST" action="{{ route($submitRoute) }}" class="commerce-form sp-conv-form" data-lookup-form>
            @csrf
            <label for="lookup-input" class="sp-input-label">Link sản phẩm Shopee</label>
            <div class="sp-input-action-row">
                <div class="sp-input-shell">
                    <input
                        id="lookup-input"
                        name="input"
                        class="sp-url-input"
                        type="text"
                        inputmode="url"
                        maxlength="2048"
                        required
                        autocomplete="off"
                        value="{{ old('input', $input) }}"
                        placeholder="Dán link sản phẩm Shopee (shopee.vn, s.shopee.vn…)"
                        aria-describedby="lookup-hint{{ $hasError ? ' lookup-error' : '' }}"
                        @if($hasError) aria-invalid="true" aria-errormessage="lookup-error" @endif
                    >
                    <button type="button" class="sp-input-icon-btn" data-clear-target="lookup-input" aria-label="Xóa liên kết" hidden><x-ui-icon name="close" /></button>
                    <button type="button" class="sp-paste-btn" data-paste-target="lookup-input" aria-label="Dán từ bộ nhớ tạm" hidden><x-ui-icon name="paste" /><span>Dán</span></button>
                </div>
                <button type="submit" class="btn btn-primary sp-conv-submit" data-submit-pending-label="Đang tra cứu…">{{ $isCashback ? 'Check hoàn tiền' : 'Check giá' }}</button>
            </div>
            <p id="lookup-hint" class="field-hint">Miễn phí, không cần đăng nhập để tra cứu. Thao tác này không tạo link tiếp thị.</p>
            @if ($hasError)
                <p id="lookup-error" role="alert" class="converter-error">{{ $lookupError ?: $errors->first('input') }}</p>
            @endif
        </form>

        @if ($result)
            <section class="lookup-result-card" aria-labelledby="lookup-result">
                <div class="flex items-start gap-3.5">
                    @if(! empty($result['image']))
                        <div class="relative h-[72px] w-[72px] shrink-0 overflow-hidden rounded-lg border border-[var(--border)] bg-[var(--muted)]">
                            <img src="{{ $result['image'] }}" alt="" width="72" height="72" loading="lazy" decoding="async" referrerpolicy="no-referrer" class="h-full w-full object-cover" data-image-fallback>
                            <span data-image-placeholder hidden aria-hidden="true" class="flex h-full w-full items-center justify-center text-[var(--muted-foreground)]"><x-ui-icon name="store" /></span>
                        </div>
                    @endif
                    <div class="min-w-0 flex-1 space-y-1">
                        <h2 class="section-title leading-snug" id="lookup-result">{{ $result['name'] ?: 'Kết quả tra cứu sản phẩm' }}</h2>
                        @if(! empty($result['shop_name']) || ! empty($result['rating']) || ! empty($result['sales']))
                            <p class="flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-[var(--muted-foreground)]">
                                @if(! empty($result['shop_name']))<span>{{ $result['shop_name'] }}</span>@endif
                                @if(! empty($result['rating']))<span class="tabular-nums">★ {{ number_format((float) $result['rating'], 1, ',', '.') }}</span>@endif
                                @if(! empty($result['sales']))<span class="tabular-nums">Đã bán {{ number_format((int) $result['sales'], 0, ',', '.') }}</span>@endif
                            </p>
                        @endif
                    </div>
                </div>

                <dl class="lookup-metrics-grid">
                    <div class="lookup-metric-tile">
                        <dt>Giá ghi nhận</dt>
                        <dd class="num-tabular">{{ $result['price'] !== null ? number_format($result['price'], 0, ',', '.').' đ' : 'Chưa có dữ liệu giá' }}</dd>
                    </div>
                    @if ($isCashback)
                        <div class="lookup-metric-tile is-highlight">
                            <dt>Tiền hoàn dự kiến</dt>
                            <dd class="num-tabular">{{ $result['cashback'] !== null ? number_format($result['cashback'], 0, ',', '.').' đ' : 'Chưa đủ dữ liệu để ước tính' }}</dd>
                        </div>
                    @endif
                </dl>

                @if ($result['warning'])<p class="field-hint">{{ $result['warning'] }}</p>@endif
                <p class="field-hint">Giá và tiền hoàn có thể thay đổi theo phân loại, voucher, điều kiện tài khoản và đối soát đơn hàng.</p>
                <div class="flex flex-wrap gap-2.5">
                    <a class="btn btn-primary" href="{{ route('converter.index', ['product' => $result['url']]) }}">Tạo link hoàn tiền</a>
                    @if($result['history_url'])
                        <a class="btn btn-secondary" href="{{ $result['history_url'] }}" @if($result['name']) data-nav-label="{{ $result['name'] }}" @endif>Xem lịch sử giá sản phẩm</a>
                    @endif
                    <a class="btn btn-secondary" href="{{ route($isCashback ? 'seo.check-price' : 'seo.check-cashback', ['product' => $result['url']]) }}">{{ $isCashback ? 'Check giá' : 'Check hoàn tiền' }}</a>
                    <a class="btn btn-secondary" href="{{ route('vouchers.index') }}">Tìm voucher</a>
                </div>
            </section>
        @endif
    </section>

    <section class="cashback-faq" aria-labelledby="lookup-faq-heading">
        <h2 id="lookup-faq-heading" class="section-title">Câu hỏi thường gặp</h2>
        @if ($isCashback)
            <div class="faq-list">
                <details class="faq-item" open>
                    <summary><span>Cách kiểm tra tiền hoàn Shopee trước khi đặt hàng?</span><x-ui-icon name="chevron" /></summary>
                    <p>Sao chép link của đúng sản phẩm Shopee và dán vào công cụ Check hoàn tiền. Hệ thống ước tính tiền hoàn dự kiến từ dữ liệu ưu đãi hiện có mà không cần đăng nhập.</p>
                </details>
                <details class="faq-item">
                    <summary><span>Tiền hoàn dự kiến có được đảm bảo không?</span><x-ui-icon name="chevron" /></summary>
                    <p>Không. Đơn hàng cần đáp ứng điều kiện của chương trình, được ghi nhận đúng nguồn giới thiệu sau khi bạn đăng nhập tạo link và hoàn tất đối soát từ Shopee.</p>
                </details>
            </div>
            <p class="text-sm text-[var(--muted-foreground)]"><a class="text-link" href="{{ route('seo.cashback-policy') }}">Xem điều kiện hoàn tiền</a> và <a class="text-link" href="{{ route('seo.check-price') }}">kiểm tra giá sản phẩm</a>.</p>
        @else
            <div class="faq-list">
                <details class="faq-item" open>
                    <summary><span>Cách check giá Shopee bằng link sản phẩm?</span><x-ui-icon name="chevron" /></summary>
                    <p>Mở đúng sản phẩm trên Shopee, sao chép đường dẫn chia sẻ hoặc link rút gọn rồi dán vào công cụ Check giá để đối chiếu giá ghi nhận mới nhất trước khi đặt hàng.</p>
                </details>
                <details class="faq-item">
                    <summary><span>Giá hiện tại và lịch sử giá khác nhau thế nào?</span><x-ui-icon name="chevron" /></summary>
                    <p>Giá ghi nhận là mức giá từ nguồn dữ liệu gần nhất, còn lịch sử giá là tập hợp các mốc quan sát theo thời gian giúp so sánh mức giảm và tránh giảm giá ảo.</p>
                </details>
            </div>
            <p class="text-sm text-[var(--muted-foreground)]"><a class="text-link" href="{{ route('seo.price.index') }}">Xem lịch sử giá Shopee</a>, <a class="text-link" href="{{ route('vouchers.index') }}">tìm voucher</a> hoặc <a class="text-link" href="{{ route('seo.check-cashback') }}">check tiền hoàn dự kiến</a>.</p>
        @endif
        <p class="field-hint">Hoàn Tiền Shopee Online là nền tảng độc lập, không phải website chính thức của Shopee.</p>
    </section>
</div>
@endsection
