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

    <section class="converter-hero" aria-labelledby="converter-heading">
        <div class="converter-intro">
            <h1 id="converter-heading">Tạo link hoàn tiền <span>Shopee</span></h1>
            <p>Dán đường dẫn sản phẩm hoặc tin nhắn chia sẻ để tạo link mua hàng.</p>
        </div>

        <div class="converter-surface">
            <form id="convertForm" method="POST" action="{{ route('converter.convert') }}"
                data-ajax-form data-cashback-rate="{{ $cashback }}"
                data-shopee-hosts="{{ implode(',', array_column(config('shopee.countries', []), 'storefront')) }}"
                data-recent-links-url="{{ $user ? route('converter.recent') : '' }}" class="converter-form">
                @csrf
                @if (! $affiliateIdLocked)
                    <div class="converter-affiliate">
                        <label for="affiliateId">Shopee Affiliate ID</label>
                        <input id="affiliateId" name="affiliate_id" type="text" inputmode="numeric"
                            maxlength="32" value="{{ old('affiliate_id') }}" placeholder="Ví dụ: 17312345678" class="field-input">
                    </div>
                @endif
                <div class="converter-field">
                    <div class="converter-field-head">
                        <label for="shopeeInput">Link sản phẩm</label>
                        <button type="button" id="clearBtn" class="clear-input" aria-label="Xóa link đã nhập">Xóa</button>
                    </div>
                    <textarea id="shopeeInput" name="input" rows="2" maxlength="2048" required
                        spellcheck="false" autocapitalize="off" autocomplete="off" inputmode="url"
                        aria-describedby="converter-hint" @if($errors->has('input')) aria-invalid="true" aria-errormessage="errorText" @endif
                        placeholder="https://s.shopee.vn/…" class="field-input">{{ old('input') }}</textarea>
                    <p id="converter-hint">Tự tạo link khi bạn dán một đường dẫn Shopee.</p>
                </div>
                @if ($isAdmin)
                    <details class="converter-admin">
                        <summary><span>Tùy chỉnh Sub ID tracking</span> <span id="subPreviewVal">(mặc định hệ thống)</span></summary>
                        <div class="converter-sub-fields">
                            @foreach (['User/KOL', 'Campaign', 'Source', 'Ref', 'Custom'] as $index => $label)
                                <label for="sub{{ $index + 1 }}">
                                    {{ $label }}
                                    <input id="sub{{ $index + 1 }}" name="sub_ids[{{ $index }}]" type="text" maxlength="64"
                                        value="{{ old('sub_ids.'.$index) }}" placeholder="{{ $defaultSubIds[$index] ?: $label }}" class="field-input">
                                </label>
                            @endforeach
                        </div>
                    </details>
                @endif
                <div class="converter-actions">
                    <button type="submit" id="submitBtn" class="btn btn-primary">
                        <span data-submit-label>Tạo link hoàn tiền</span>
                        <x-ui-icon name="arrow" />
                    </button>
                    <button type="button" id="pasteBtn" class="btn btn-secondary" hidden>
                        <x-ui-icon name="clipboard" /> Dán link
                    </button>
                </div>
                @guest
                    <p class="converter-account-note"><a href="{{ route('login') }}">Đăng nhập</a> trước khi tạo link để đơn đủ điều kiện được ghi nhận vào ví.</p>
                @endguest
            </form>
            <p id="converter-status" class="sr-only" role="status"></p>
            <x-shimmer-card id="converterShimmer" :hidden="true" />
            <div id="errorBox" role="alert" class="converter-error {{ $errors->any() ? '' : 'hidden' }}">
                <span id="errorText">{{ $errors->first() }}</span>
            </div>
            @include('partials.converter-result')
        </div>

        <aside class="cashback-brief" aria-labelledby="cashback-rate-heading">
            <div class="cashback-brief-heading">
                <strong class="cashback-rate num-tabular">{{ $cashback }}<span>%</span></strong>
                <div class="cashback-brief-copy">
                    <p id="cashback-rate-heading">{{ $user ? 'Tỷ lệ hoàn của bạn' : 'Tỷ lệ hoàn mặc định' }}</p>
                    <p class="cashback-rate-note">Tính trên hoa hồng Shopee của đơn đủ điều kiện.</p>
                </div>
            </div>
            <a href="#how-to" data-cashback-guide class="cashback-brief-help">
                <x-ui-icon name="help" /> Cách nhận hoàn tiền <x-ui-icon name="arrow" />
            </a>
        </aside>
    </section>

    @auth
        <section class="converter-member" aria-label="Hoạt động của bạn">
            <section class="member-wallet" aria-labelledby="wallet-summary-heading">
                <h2 id="wallet-summary-heading">Tóm tắt ví hoàn tiền</h2>
                <dl class="member-balances">
                    <div><dt>Khả dụng</dt><dd class="num-tabular">{{ number_format((int) $user->available_balance, 0, ',', '.') }}đ</dd></div>
                    <div><dt>Chờ đối soát</dt><dd class="num-tabular">{{ number_format((int) $user->pending_balance, 0, ',', '.') }}đ</dd></div>
                </dl>
                @if ($eligibility)
                    <div class="member-eligibility">
                        <label for="wallet-progress">{{ $eligibility['is_first_withdrawal'] ? 'Mốc rút lần đầu' : 'Mốc rút tiếp theo' }}</label>
                        <span class="num-tabular">{{ number_format((int) $eligibility['min_amount_vnd'], 0, ',', '.') }}đ</span>
                        <progress id="wallet-progress" max="100" value="{{ $eligibility['progress_percent'] }}"></progress>
                    </div>
                @endif
                <div class="member-wallet-actions">
                    <a href="{{ route('wallet.index') }}" class="btn btn-primary">Mở ví <x-ui-icon name="arrow" /></a>
                    <a href="{{ route('orders.index') }}" class="btn btn-secondary">Xem đơn hàng</a>
                </div>
                <div class="tracking-code">
                    <span>Mã theo dõi <strong class="num-tabular">{{ $user->trackingCode() }}</strong></span>
                    <button type="button" data-copy-text="{{ $user->trackingCode() }}" class="btn btn-ghost btn-sm" aria-label="Sao chép mã theo dõi"><x-ui-icon name="copy" /></button>
                </div>
            </section>
            <section class="member-links" data-ajax-container="recent-links" aria-labelledby="recent-links-heading">
                <div class="section-heading">
                    <h2 id="recent-links-heading">5 link đổi gần nhất</h2>
                    <button type="button" data-ajax-retry="{{ route('converter.recent') }}" data-ajax-target="recent-links" class="btn btn-ghost btn-sm">Làm mới</button>
                </div>
                <div data-ajax-stage>
                    <div data-ajax-content>@include('partials.recent-links', ['recentLinks' => $recentLinks, 'isAdmin' => $isAdmin])</div>
                    <x-shimmer-rows variant="compact" :rows="3" data-ajax-skeleton hidden />
                </div>
            </section>
        </section>
    @endauth

    <section class="how-to" id="how-to" aria-labelledby="how-to-heading">
        <div class="section-heading">
            <h2 id="how-to-heading">3 bước nhận hoàn tiền Shopee</h2>
            @guest <a href="{{ route('register') }}">Tạo tài khoản <x-ui-icon name="arrow" /></a> @endguest
        </div>
        <ol class="how-to-steps">
            @foreach ([
                ['Dán link sản phẩm', 'Sao chép đường dẫn từ nút Chia sẻ trên Shopee và dán vào ô tạo link.'],
                ['Mua qua link vừa tạo', 'Bấm Mở Shopee và đặt đơn trong cùng phiên. Bạn vẫn dùng được mã giảm giá đủ điều kiện.'],
                ['Nhận tiền vào ví', "Sau khi Shopee đối soát, bạn có thể rút về ngân hàng từ {$firstMin} lần đầu và {$nextMin} các lần sau."],
            ] as [$step, $description])
                <li>
                    <span class="step-index" aria-hidden="true">{{ $loop->iteration }}</span>
                    <div><h3>{{ $step }}</h3><p>{{ $description }}</p></div>
                </li>
            @endforeach
        </ol>
    </section>

    @guest
        @if ($telegramBotUsername)
            <section class="telegram-row">
                <div><h2>Đổi link trên Telegram</h2><p>Gửi link Shopee cho bot và nhận thông báo khi đơn được ghi nhận.</p></div>
                <a href="https://t.me/{{ $telegramBotUsername }}" target="_blank" rel="noopener noreferrer" class="btn btn-secondary">
                    <span>Mở Bot {{ '@'.$telegramBotUsername }}</span><x-ui-icon name="external" />
                </a>
            </section>
        @endif

        <section class="cashback-faq" aria-labelledby="faq-heading">
            <h2 id="faq-heading">Câu hỏi thường gặp</h2>
            <div>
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
@endsection
