@extends('layouts.app')

@section('title', ($appSetting->brand_name ?: config('seo.site_name', 'Mua Sắm Hoàn Tiền')) . ' | Đổi link mua sắm')
@section('description', $appSetting->brand_slogan ?: 'Tạo link mua sắm, theo dõi hoàn tiền và rút về tài khoản ngân hàng.')

@section('content')
    @php
        $user = auth()->user();
        $isAdmin = (bool) $user?->is_admin;
        $serverResult = session('result');
        $cashback = (int) $effectiveCashbackRate;
    @endphp

    <div class="sp-converter-page sp-converter-page--home">
        <section class="sp-conv-card" aria-label="Công cụ đổi link">
            <div class="converter-surface">
                @include('partials.converter-hero', ['converterSettings' => $appSetting, 'isShell' => false])

                <form id="convertForm" method="POST" action="{{ route('converter.convert') }}"
                    data-ajax-form
                    @if ($isAdmin) data-cashback-rate="{{ $cashback }}" @endif
                    data-shopee-hosts="{{ implode(',', array_column(config('shopee.countries', []), 'storefront')) }}"
                    data-preview-url="{{ route('converter.preview') }}"
                    data-recent-links-url="{{ $user ? route('converter.recent') : '' }}" class="commerce-form sp-conv-form">
                    @csrf
                    <div class="sp-input-block">
                        <label for="shopeeInput" class="sp-input-label">Link sản phẩm</label>
                        <div class="sp-input-action-row">
                            <div class="sp-input-shell">
                                <x-ui-icon name="link" />
                                <input id="shopeeInput" name="input" type="text" value="{{ old('input', $prefillProduct ?? '') }}" maxlength="2048" required
                                    spellcheck="false" autocapitalize="off" autocomplete="off" inputmode="url"
                                    @guest aria-describedby="converter-login-note" @endguest
                                    @if($errors->has('input')) aria-invalid="true" aria-errormessage="errorText" @endif
                                    placeholder="Dán link tại đây"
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

                        <div id="errorBox" role="alert" class="converter-error {{ $errors->any() ? '' : 'hidden' }}">
                            <x-ui-icon name="alert" /><span id="errorText">{{ $errors->first() }}</span>
                        </div>
                        <div id="converterLinkPicker" class="converter-link-picker" hidden aria-live="polite"></div>
                    </div>

                    @if ($isAdmin)
                        <details class="converter-admin">
                            <summary><span>Tùy chọn nâng cao</span><x-ui-icon name="chevron" /></summary>
                            @if (! $affiliateIdLocked)
                                <div class="form-field"><label for="affiliateId">Affiliate ID</label><input id="affiliateId" name="affiliate_id" type="text" inputmode="numeric" maxlength="32" value="{{ old('affiliate_id') }}" placeholder="Ví dụ: 17312345678" class="field-input"></div>
                            @endif
                            <p id="subPreviewVal" class="field-hint">(mặc định hệ thống)</p>
                            <div class="converter-sub-fields">
                                @foreach (['User/KOL', 'Campaign', 'Source', 'Ref', 'Custom'] as $index => $label)
                                    <label class="form-field" for="sub{{ $index + 1 }}">
                                        {{ $label }}
                                        <input id="sub{{ $index + 1 }}" name="sub_ids[{{ $index }}]" type="text" maxlength="50"
                                            value="{{ old('sub_ids.'.$index) }}" placeholder="{{ $defaultSubIds[$index] ?: $label }}" class="field-input">
                                    </label>
                                @endforeach
                            </div>
                        </details>
                    @endif

                    @guest
                        <p class="converter-account-note" id="converter-login-note">
                            <x-ui-icon name="wallet" />
                            <span><a class="text-link" href="{{ route('login') }}" data-converter-login>Đăng nhập</a> trước khi tạo link để nhận hoàn tiền.</span>
                        </p>
                    @endguest
                </form>
            </div>

            <p id="converter-status" class="sr-only" role="status"></p>
            <x-shimmer-card id="converterShimmer" :hidden="true" :show-history="(bool) $dataApiConfigured" :show-commission="$isAdmin" />
            @include('partials.converter-result')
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
