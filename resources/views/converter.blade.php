@extends('layouts.app')

@section('title', ($appSetting->brand_name ?: config('app.name')) . ' | Đổi link Shopee')
@section('description', $appSetting->brand_slogan ?: 'Tạo link Shopee, theo dõi hoàn tiền và rút về tài khoản ngân hàng.')

@section('content')
    @php
        $user = auth()->user();
        $isAdmin = (bool) $user?->is_admin;
        $serverResult = session('result');
        $cashback = (int) $effectiveCashbackRate;
    @endphp

    <div class="sp-converter-page sp-converter-page--home">
        <header class="sp-conv-hero">
            <div class="sp-conv-hero-copy">
                <h1 class="page-title">{{ $appSetting->effectiveHomeHeroTitle() }}</h1>
                <p class="sp-conv-subtitle">{{ $appSetting->effectiveHomeHeroSubtitle() }}</p>
            </div>
        </header>

        <section class="sp-conv-card" aria-label="Công cụ đổi link">
            <div class="converter-surface">
                <form id="convertForm" method="POST" action="{{ route('converter.convert') }}"
                    data-ajax-form
                    @if ($isAdmin) data-cashback-rate="{{ $cashback }}" @endif
                    data-shopee-hosts="{{ implode(',', array_column(config('shopee.countries', []), 'storefront')) }}"
                    data-preview-url="{{ route('converter.preview') }}"
                    data-recent-links-url="{{ $user ? route('converter.recent') : '' }}" class="commerce-form sp-conv-form">
                    @csrf
                    <div class="sp-input-block">
                        <label for="shopeeInput" class="sr-only">Link sản phẩm</label>
                        <div class="sp-input-action-row">
                            <div class="sp-input-shell">
                                <input id="shopeeInput" name="input" type="text" value="{{ old('input', is_string(request()->query('product')) && preg_match('~^https://shopee\.vn/product/[0-9]{1,20}/[0-9]{1,20}$~D', request()->query('product')) ? request()->query('product') : '') }}" maxlength="2048" required
                                    spellcheck="false" autocapitalize="off" autocomplete="off" inputmode="url"
                                    @if($errors->has('input')) aria-invalid="true" aria-errormessage="errorText" @endif
                                    placeholder="Dán link sản phẩm Shopee..."
                                    class="sp-shopee-textarea">
                                <button type="button" id="pasteBtn" class="sp-paste-btn" data-slot="button" hidden>
                                    <x-ui-icon name="clipboard" /> Dán
                                </button>
                                <button type="button" id="clearBtn" class="sp-clear-input" aria-label="Xóa link đã nhập" hidden><x-ui-icon name="close" /></button>
                            </div>
                            <button type="submit" id="submitBtn" class="btn btn-primary sp-conv-submit" data-slot="button">
                                <span data-submit-label>Tạo link hoàn tiền</span>
                                <x-ui-icon name="arrow" />
                            </button>
                        </div>

                        <div id="converterLinkPicker" class="converter-link-picker" hidden aria-live="polite"></div>
                    </div>

                    @if ($isAdmin || ! $affiliateIdLocked)
                        <details class="converter-admin">
                            <summary><span>Tùy chọn nâng cao</span><x-ui-icon name="chevron" /></summary>
                            @if (! $affiliateIdLocked)
                                <div class="form-field"><label for="affiliateId">Shopee Affiliate ID</label><input id="affiliateId" name="affiliate_id" type="text" inputmode="numeric" maxlength="32" value="{{ old('affiliate_id') }}" placeholder="Ví dụ: 17312345678" class="field-input"></div>
                            @endif
                            @if ($isAdmin)
                            <p id="subPreviewVal" class="field-hint">(mặc định hệ thống)</p>
                            <div class="converter-sub-fields">
                                @foreach (['User/KOL', 'Campaign', 'Source', 'Ref', 'Custom'] as $index => $label)
                                    <label class="form-field" for="sub{{ $index + 1 }}">
                                        {{ $label }}
                                        <input id="sub{{ $index + 1 }}" name="sub_ids[{{ $index }}]" type="text" maxlength="64"
                                            value="{{ old('sub_ids.'.$index) }}" placeholder="{{ $defaultSubIds[$index] ?: $label }}" class="field-input">
                                    </label>
                                @endforeach
                            </div>
                            @endif
                        </details>
                    @endif

                    @guest
                        <p class="converter-account-note">
                            <a class="text-link" href="{{ route('login') }}" data-converter-login>Đăng nhập</a> để ghi nhận tiền hoàn vào ví của bạn.
                        </p>
                    @endguest
                </form>

                <p id="converter-status" class="sr-only" role="status"></p>
                <x-shimmer-card id="converterShimmer" :hidden="true" :show-history="(bool) $dataApiConfigured" :show-commission="$isAdmin" />
                <div id="errorBox" role="alert" class="converter-error {{ $errors->any() ? '' : 'hidden' }}">
                    <x-ui-icon name="alert" /><span id="errorText">{{ $errors->first() }}</span>
                </div>
                @include('partials.converter-result')
            </div>
        </section>

        @include('partials.converter-trust-strip')

        @auth
            <section class="converter-member" aria-label="Hoạt động của bạn">
                <section class="sp-panel-card member-links" data-ajax-container="recent-links" aria-labelledby="recent-links-heading">
                    <div class="sp-panel-head">
                        <h2 class="section-title" id="recent-links-heading">
                            Link gần đây
                        </h2>
                        <button type="button" data-ajax-retry="{{ route('converter.recent') }}" data-ajax-target="recent-links" class="btn btn-ghost btn-sm"><x-ui-icon name="refresh" /> Làm mới</button>
                    </div>
                    <div data-ajax-stage>
                        <div data-ajax-content>@include('partials.recent-links', ['recentLinks' => $recentLinks, 'isAdmin' => $isAdmin])</div>
                        <x-shimmer-rows variant="compact" :rows="5" data-ajax-skeleton hidden />
                    </div>
                </section>
            </section>
        @else
            @include('partials.converter-guide-sections', ['converterSettings' => $appSetting])
        @endauth
    </div>
@endsection
