@extends('layouts.app')

@section('title', ($appSetting->brand_name ?: config('app.name')) . ' | Đổi link Shopee')
@section('description', $appSetting->brand_slogan ?: 'Tạo link Shopee, theo dõi hoàn tiền và rút về tài khoản ngân hàng.')

@section('content')
    @php
        $user = auth()->user();
        $isAdmin = (bool) $user?->is_admin;
        $serverResult = session('result');
        $cashback = (int) $effectiveCashbackRate;
        $firstMin = number_format((int) $appSetting->first_withdrawal_min_vnd, 0, ',', '.').'đ';
        $nextMin = number_format((int) $appSetting->subsequent_withdrawal_min_vnd, 0, ',', '.').'đ';
    @endphp

    <div class="sp-converter-page">
        {{-- Page heading and secondary actions --}}
        <header class="sp-conv-hero">
            <div class="sp-conv-hero-copy">
                <h1 class="page-title">Đổi link Shopee</h1>
                <p class="sp-conv-subtitle">Dán link sản phẩm, mua sắm và nhận hoàn tiền.</p>
            </div>

        </header>

        {{-- Converter and product result --}}
        <section class="sp-conv-card" aria-label="Công cụ đổi link">
            <div class="converter-surface">
                <form id="convertForm" method="POST" action="{{ route('converter.convert') }}"
                    data-ajax-form
                    @if ($isAdmin) data-cashback-rate="{{ $cashback }}" @endif
                    data-shopee-hosts="{{ implode(',', array_column(config('shopee.countries', []), 'storefront')) }}"
                    data-recent-links-url="{{ $user ? route('converter.recent') : '' }}" class="commerce-form sp-conv-form">
                    @csrf
                    <div class="sp-input-block">
                        <div class="converter-field-head">
                            <label for="shopeeInput" class="sp-input-label">
                                <x-ui-icon name="link" /> Link sản phẩm
                            </label>
                            <div class="sp-input-tools">
                                <button type="button" id="pasteBtn" class="sp-tool-btn" data-slot="button" hidden>
                                    <x-ui-icon name="clipboard" /> Dán link
                                </button>
                            </div>
                        </div>

                        <div class="sp-input-action-row">
                            <div class="sp-input-shell">
                                <textarea id="shopeeInput" name="input" rows="1" maxlength="2048" required
                                    spellcheck="false" autocapitalize="off" autocomplete="off" inputmode="url"
                                    aria-describedby="converter-hint" @if($errors->has('input')) aria-invalid="true" aria-errormessage="errorText" @endif
                                    placeholder="Dán link sản phẩm Shopee tại đây…"
                                    class="sp-shopee-textarea">{{ old('input') }}</textarea>
                                <button type="button" id="clearBtn" class="sp-clear-input" aria-label="Xóa link đã nhập" hidden><x-ui-icon name="close" /></button>
                            </div>
                            <button type="submit" id="submitBtn" class="btn btn-primary sp-conv-submit" data-slot="button">
                                <span data-submit-label>Tạo link hoàn tiền</span>
                                <x-ui-icon name="arrow" />
                            </button>
                        </div>

                        <div id="converterLinkPicker" class="converter-link-picker" hidden aria-live="polite"></div>
                        <div class="sp-hint-row">
                            <p id="converter-hint" class="field-hint">Hỗ trợ link sản phẩm và link chia sẻ từ ứng dụng Shopee.</p>
                        </div>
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
                            <x-ui-icon name="info" />
                            <span><a class="text-link" href="{{ route('login') }}">Đăng nhập</a> trước khi tạo link để đơn đủ điều kiện được ghi nhận vào ví.</span>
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
        @endauth

        @guest
        <section class="how-to" id="how-to" aria-labelledby="how-to-heading">
            <div class="section-heading">
                <div><h2 class="section-title" id="how-to-heading">3 bước nhận hoàn tiền Shopee</h2><a href="#how-to" data-cashback-guide class="text-link text-sm">Cách nhận hoàn tiền</a></div>
                @guest <a class="text-link btn btn-ghost btn-sm" href="{{ route('register') }}">Tạo tài khoản <x-ui-icon name="arrow" /></a> @endguest
            </div>
            <ol class="how-to-steps">
                @foreach ([
                    ['Dán link sản phẩm', 'Sao chép đường dẫn từ nút Chia sẻ trên Shopee và dán vào ô tạo link.', 'clipboard'],
                    ['Mua qua link vừa tạo', 'Bấm Mở Shopee và đặt đơn trong cùng phiên. Bạn vẫn dùng được mã giảm giá đủ điều kiện.', 'external'],
                    ['Nhận tiền vào ví', "Sau khi Shopee đối soát, bạn có thể rút về ngân hàng từ {$firstMin} lần đầu và {$nextMin} các lần sau.", 'wallet'],
                ] as [$step, $description, $stepIcon])
                    <li class="sp-step-card">
                        <div class="sp-step-head">
                            <span class="step-index" aria-hidden="true">{{ $loop->iteration }}</span>

                        </div>
                        <div><h3>{{ $step }}</h3><p>{{ $description }}</p></div>
                    </li>
                @endforeach
            </ol>
        </section>
        @else
            <a href="#how-to" data-cashback-guide class="converter-guide-link text-link">Cách nhận hoàn tiền <x-ui-icon name="arrow" /></a>
        @endguest
        @guest
            @if ($telegramBotUsername)
                <section class="sp-panel-card telegram-row">
                    <div class="sp-telegram-copy">

                        <div>
                            <h2 class="section-title">Đổi link &amp; săn deal trên Telegram</h2>
                            <p>Gửi link Shopee cho bot để nhận ảnh sản phẩm, lịch sử giá và thông báo hoàn tiền tự động.</p>
                        </div>
                    </div>
                    <a href="https://t.me/{{ $telegramBotUsername }}" target="_blank" rel="noopener noreferrer" class="btn btn-secondary">
                        <span>Mở Bot {{ '@'.$telegramBotUsername }}</span><x-ui-icon name="external" />
                    </a>
                </section>
            @endif

            <section class="sp-panel-card cashback-faq" aria-labelledby="faq-heading">
                <div class="sp-faq-head">

                    <h2 class="section-title" id="faq-heading">Câu hỏi thường gặp</h2>
                </div>
                <div class="sp-faq-list">
                    @foreach ([
                        ['Khi nào cần đăng nhập?', 'Hãy đăng nhập trước khi tạo link để link mang mã theo dõi của bạn. Link tạo khi chưa đăng nhập không tự ghi nhận tiền vào ví.'],
                        ['Tôi còn dùng được voucher Shopee không?', 'Có. Bạn vẫn chọn được voucher, ưu đãi vận chuyển và Shopee Xu đủ điều kiện trong phiên đặt hàng.'],
                        ['Khi nào đơn xuất hiện?', 'Đơn xuất hiện sau khi hệ thống nhận báo cáo từ Shopee. Mục Đơn hàng hiển thị thời điểm cập nhật đối soát gần nhất.'],
                        ['Có thể rút từ bao nhiêu?', "Mốc rút lần đầu là {$firstMin}. Sau lần rút thành công đầu tiên, mốc là {$nextMin}. Bạn thấy phí và số tiền thực nhận trước khi xác nhận."],
                        ['Vì sao đơn có thể không được hoàn?', 'Shopee xét nguồn nhấp cuối cùng. Mở link vừa tạo rồi đặt đơn trong cùng phiên và tránh bấm qua livestream, video hoặc link giới thiệu khác trước khi thanh toán.'],
                    ] as [$question, $answer])
                        <details class="faq-item">
                            <summary>{{ $question }} <x-ui-icon name="chevron" class="faq-chevron" /></summary>
                            <p>{{ $answer }}</p>
                        </details>
                    @endforeach
                </div>
            </section>
        @endguest
    </div>
@endsection
