@extends('layouts.app')

@section('title', 'Tài khoản | ' . ($appSetting->brand_name ?? config('app.name')))

@section('content')
    @php
        $hasBank = $user->hasBankInfo();
        $savedBankLabel = $hasBank && isset($banks[$user->bank_code]['short_name'])
            ? $banks[$user->bank_code]['short_name'].' ('.$user->bank_code.')'
            : $user->bank_code;
        $maskedAccount = $hasBank
            ? (strlen((string) $user->bank_account_number) > 4
                ? str_repeat('•', max(4, strlen((string) $user->bank_account_number) - 4)).substr((string) $user->bank_account_number, -4)
                : $user->bank_account_number)
            : null;
    @endphp

    <div class="account-screen sp-account-page">
        {{-- Shopee Account Center Member Header --}}
        <header class="sp-acct-hero sp-acct-hero--profile">
            <div class="sp-profile-banner-id">
                <span class="sp-profile-avatar" aria-hidden="true">{{ mb_strtoupper(mb_substr($user->name, 0, 1)) }}</span>
                <div class="sp-profile-banner-meta">
                    <div class="sp-profile-title-row">
                        <h1 class="page-title">{{ $user->name }}</h1>
                        @if ($user->is_admin)
                            <span class="sp-role-pill">Quản trị viên</span>
                        @endif
                    </div>
                    <p class="sp-acct-subtitle">{{ $user->email ?: 'Tài khoản liên kết chưa gắn email' }}</p>
                    <div class="sp-profile-badges">
                        @if ($user->is_admin)
                            <span class="sp-rate-chip num-tabular">
                                <x-ui-icon name="spark" /> Admin · Hoàn <strong>{{ $effectiveCashbackRate }}%</strong> hoa hồng
                            </span>
                        @else
                            <span class="sp-rate-chip">
                                <x-ui-icon name="spark" /> Thành viên hoàn tiền Shopee
                            </span>
                        @endif
                        <button type="button" class="sp-hero-pill sp-hero-pill--sm" data-copy-text="{{ $user->trackingCode() }}"
                            data-copy-toast="Đã sao chép mã theo dõi {{ $user->trackingCode() }}." data-copy-done="Đã sao chép">
                            <x-ui-icon name="copy" /><span data-copy-label>Mã {{ $user->trackingCode() }}</span>
                        </button>
                    </div>
                </div>
            </div>

            <form method="POST" action="{{ route('logout') }}" class="sp-logout-form">
                @csrf
                <button type="submit" class="sp-hero-pill sp-hero-pill--ghost">
                    <x-ui-icon name="logout" /> Đăng xuất
                </button>
            </form>
        </header>

        <div class="profile-workspace">
            {{-- Shopee Left Buyer-Center Sidebar --}}
            <aside class="profile-sidebar">
                <div class="sp-side-card">
                    <p class="sp-side-card-title">Tài khoản của tôi</p>
                    <nav class="profile-nav" aria-label="Cài đặt tài khoản">
                        <a href="#profile-account"><x-ui-icon name="account" /> <span>Thông tin đăng nhập</span></a>
                        <a href="#profile-bank"><x-ui-icon name="bank" /> <span>Ngân hàng VietQR</span></a>
                        <a href="#profile-connections"><x-ui-icon name="link" /> <span>Tài khoản liên kết</span></a>
                    </nav>
                </div>

                <div class="sp-side-card sp-checklist-card" aria-label="Trạng thái thiết lập tài khoản">
                    <p class="sp-side-card-title">Mức độ sẵn sàng</p>
                    <ul class="sp-checklist">
                        <li class="{{ ($user->email && $hasPassword) ? 'is-ready' : '' }}">
                            <span class="sp-check-dot" aria-hidden="true">{{ ($user->email && $hasPassword) ? '✓' : '•' }}</span>
                            <span>Email &amp; mật khẩu</span>
                        </li>
                        <li class="{{ $hasBank ? 'is-ready' : '' }}">
                            <span class="sp-check-dot" aria-hidden="true">{{ $hasBank ? '✓' : '•' }}</span>
                            <span>Ngân hàng VietQR</span>
                        </li>
                        <li class="{{ $user->telegram_id ? 'is-ready' : '' }}">
                            <span class="sp-check-dot" aria-hidden="true">{{ $user->telegram_id ? '✓' : '•' }}</span>
                            <span>Bot Telegram</span>
                        </li>
                    </ul>
                </div>
            </aside>

            {{-- Right Settings Cards --}}
            <div class="profile-sections">
                <section id="profile-account" class="sp-card-panel account-section" aria-labelledby="profile-account-heading">
                    <header class="sp-card-panel-head">
                        <div>
                            <h2 id="profile-account-heading" class="section-title"><x-ui-icon name="account" /> Thông tin đăng nhập</h2>
                            <p class="sp-panel-desc">Cập nhật tên hiển thị, email và mật khẩu tài khoản.</p>
                        </div>
                    </header>

                    @if (! $hasPassword || ! $user->email)
                        <div class="account-notice account-notice--shopee" role="status">
                            <x-ui-icon name="info" />
                            <p><strong>Thiết lập đăng nhập bằng Email và mật khẩu</strong><br>Bạn có thể bổ sung thông tin đăng nhập cho tài khoản liên kết.</p>
                        </div>
                    @endif

                    <form method="POST" action="{{ route('profile.account.update') }}" class="commerce-form">
                        @csrf
                        @method('PUT')
                        <div class="sp-form-grid-2">
                            <div class="form-field">
                                <label for="account_name">Tên hiển thị</label>
                                <input id="account_name" name="name" type="text" autocomplete="name" value="{{ old('name', $user->name) }}"
                                    aria-invalid="{{ $errors->has('name') ? 'true' : 'false' }}"
                                    @error('name') aria-describedby="account_name_error" @enderror class="field-input" required />
                                @error('name') <p id="account_name_error" class="account-form-error" role="alert">{{ $message }}</p> @enderror
                            </div>
                            <div class="form-field">
                                <label for="account_email">Địa chỉ email</label>
                                <input id="account_email" name="email" type="email" autocomplete="email" value="{{ old('email', $user->email) }}"
                                    aria-invalid="{{ $errors->has('email') ? 'true' : 'false' }}"
                                    @error('email') aria-describedby="account_email_error" @enderror class="field-input" />
                                @error('email') <p id="account_email_error" class="account-form-error" role="alert">{{ $message }}</p> @enderror
                            </div>
                        </div>

                        <fieldset class="password-fields">
                            <legend>{{ $hasPassword ? 'Đổi mật khẩu' : 'Thiết lập mật khẩu' }}</legend>
                            @if ($hasPassword)
                                <p class="field-hint">Để trống các ô mật khẩu nếu bạn chỉ cập nhật thông tin cá nhân.</p>
                                <div class="form-field">
                                    <label for="current_password">Mật khẩu hiện tại</label>
                                    <input id="current_password" name="current_password" type="password" autocomplete="current-password"
                                        aria-invalid="{{ $errors->has('current_password') ? 'true' : 'false' }}"
                                        @error('current_password') aria-describedby="current_password_error" @enderror class="field-input" />
                                    @error('current_password') <p id="current_password_error" class="account-form-error" role="alert">{{ $message }}</p> @enderror
                                </div>
                            @endif
                            <div class="sp-form-grid-2">
                                <div class="form-field">
                                    <label for="new_password">{{ $hasPassword ? 'Mật khẩu mới' : 'Mật khẩu' }}</label>
                                    <input id="new_password" name="password" type="password" autocomplete="new-password"
                                        placeholder="Tối thiểu 8 ký tự" aria-invalid="{{ $errors->has('password') ? 'true' : 'false' }}"
                                        @error('password') aria-describedby="new_password_error" @enderror class="field-input" />
                                    @error('password') <p id="new_password_error" class="account-form-error" role="alert">{{ $message }}</p> @enderror
                                </div>
                                <div class="form-field">
                                    <label for="new_password_confirmation">Xác nhận mật khẩu</label>
                                    <input id="new_password_confirmation" name="password_confirmation" type="password"
                                        autocomplete="new-password" class="field-input" />
                                </div>
                            </div>
                        </fieldset>

                        <button type="submit" class="btn btn-primary form-submit">Cập nhật tài khoản</button>
                    </form>
                </section>

                <section id="profile-bank" class="sp-card-panel account-section" aria-labelledby="profile-bank-heading">
                    <header class="sp-card-panel-head">
                        <div>
                            <h2 id="profile-bank-heading" class="section-title"><x-ui-icon name="bank" /> Tài khoản ngân hàng VietQR</h2>
                            <p class="sp-panel-desc">Dùng để điền sẵn thông tin khi bạn tạo lệnh rút tiền hoàn.</p>
                        </div>
                        @if ($hasBank)
                            <span class="sp-saved-pill"><x-ui-icon name="check" /> Đã lưu</span>
                        @endif
                    </header>

                    @if ($hasBank)
                        <div class="sp-bank-preview-card" aria-label="Thông tin ngân hàng đang lưu">
                            <span class="bank-logo-box bank-logo-box--lg" style="--bank-brand: {{ \App\Support\VietnamBanks::brandColor((string) $user->bank_code) }};" aria-hidden="true">
                                <img src="{{ \App\Support\VietnamBanks::logoUrl((string) $user->bank_code) }}" alt="" class="bank-logo-img" loading="lazy" decoding="async"
                                    onerror="this.hidden=true;this.nextElementSibling.hidden=false;">
                                <span class="bank-logo-fallback" hidden>{{ mb_substr((string) $user->bank_code, 0, 4) }}</span>
                            </span>
                            <div class="sp-bank-preview-info">
                                <div class="sp-bank-preview-top">
                                    <span class="sp-bank-preview-name">{{ $savedBankLabel }}</span>
                                    <span class="sp-vietqr-tag">VietQR</span>
                                </div>
                                <p class="sp-bank-preview-number num-tabular">{{ $maskedAccount }}</p>
                                <p class="sp-bank-preview-holder">{{ $user->bank_account_name }}</p>
                            </div>
                        </div>
                    @endif

                    <form method="POST" action="{{ route('profile.bank.update') }}" class="commerce-form">
                        @csrf
                        @method('PUT')
                        <x-bank-selector :banks="$banks" name="bank_code" id="profile_bank_code" label="Ngân hàng nhận tiền"
                            :selected="old('bank_code', $user->bank_code)" :error="$errors->first('bank_code')" :required="true" />

                        <div class="sp-form-grid-2">
                            <div class="form-field">
                                <label for="profile_bank_account_number">Số tài khoản</label>
                                <input id="profile_bank_account_number" name="bank_account_number" type="text" autocomplete="off"
                                    value="{{ old('bank_account_number', $user->bank_account_number) }}" placeholder="Ví dụ: 0123456789"
                                    aria-invalid="{{ $errors->has('bank_account_number') ? 'true' : 'false' }}"
                                    @error('bank_account_number') aria-describedby="profile_bank_account_number_error" @enderror
                                    class="field-input num-tabular" required />
                                @error('bank_account_number') <p id="profile_bank_account_number_error" class="account-form-error" role="alert">{{ $message }}</p> @enderror
                            </div>

                            <div class="form-field">
                                <label for="profile_bank_account_name">Tên chủ tài khoản</label>
                                <input id="profile_bank_account_name" name="bank_account_name" type="text" data-ascii-uppercase autocomplete="off"
                                    value="{{ old('bank_account_name', $user->bank_account_name) }}" placeholder="NGUYEN VAN AN"
                                    aria-invalid="{{ $errors->has('bank_account_name') ? 'true' : 'false' }}"
                                    @error('bank_account_name') aria-describedby="profile_bank_account_name_error"
                                    @else aria-describedby="profile_bank_account_name_hint" @enderror class="field-input" required />
                                @error('bank_account_name')
                                    <p id="profile_bank_account_name_error" class="account-form-error" role="alert">{{ $message }}</p>
                                @else
                                    <p id="profile_bank_account_name_hint" class="field-hint">Tên được chuyển sang chữ in hoa không dấu.</p>
                                @enderror
                            </div>
                        </div>

                        <button type="submit" class="btn btn-primary form-submit">Lưu thông tin ngân hàng</button>
                    </form>
                </section>

                <section id="profile-connections" class="sp-card-panel account-section" aria-labelledby="profile-connections-heading">
                    <header class="sp-card-panel-head">
                        <div>
                            <h2 id="profile-connections-heading" class="section-title"><x-ui-icon name="link" /> Tài khoản liên kết</h2>
                            <p class="sp-panel-desc">Dùng chung ví hoàn tiền với Bot Telegram và quản lý đăng nhập nhanh.</p>
                        </div>
                    </header>

                    <div class="sp-connections-list">
                        <div class="sp-connection-card">
                            <div class="sp-connection-left">
                                <span class="sp-conn-icon sp-conn-icon--tg" aria-hidden="true"><x-ui-icon name="send" /></span>
                                <div>
                                    <h3>Telegram Bot</h3>
                                    @if ($user->telegram_id)
                                        <p class="text-success">Đã liên kết {{ $user->telegram_username ? '@'.$user->telegram_username : 'ID #'.$user->telegram_id }}</p>
                                    @else
                                        <p>{{ $telegramBotUsername ? 'Chưa liên kết — kết nối để đổi link & nhận thông báo đơn' : 'Chưa cấu hình Bot' }}</p>
                                    @endif
                                </div>
                            </div>
                            @if ($user->telegram_id)
                                <span class="sp-saved-pill"><x-ui-icon name="check" /> Đã kết nối</span>
                            @elseif ($telegramBotUsername)
                                <form method="POST" action="{{ route('profile.telegram.link') }}">
                                    @csrf
                                    <button type="submit" class="btn btn-secondary btn-sm">Tạo link kết nối Bot</button>
                                </form>
                            @endif
                        </div>

                        @if ($telegramLinkUrl)
                            <div class="account-notice account-notice--shopee connection-notice" role="status">
                                <x-ui-icon name="info" />
                                <div>
                                    <p>Liên kết có hiệu lực trong <strong>10 phút</strong> (đến {{ $telegramLinkExpiresAt }}). Mở Telegram rồi bấm Start.</p>
                                    <div class="inline-actions mt-2">
                                        <a href="{{ $telegramLinkUrl }}" target="_blank" rel="noopener noreferrer" class="btn btn-primary btn-sm">
                                            Mở Bot Telegram <x-ui-icon name="external" />
                                        </a>
                                        <button type="button" data-copy-text="{{ $telegramLinkUrl }}"
                                            data-copy-toast="Đã sao chép link kết nối Telegram." class="btn btn-secondary btn-sm">
                                            <x-ui-icon name="copy" /><span data-copy-label>Sao chép link</span>
                                        </button>
                                    </div>
                                </div>
                            </div>
                        @endif

                        @if ($googleEnabled || $user->google_id)
                            <div class="sp-connection-card">
                                <div class="sp-connection-left">
                                    <span class="sp-conn-icon sp-conn-icon--google" aria-hidden="true"><x-ui-icon name="link" /></span>
                                    <div>
                                        <h3>Google</h3>
                                        <p class="{{ $user->google_id ? 'text-success' : '' }}">
                                            {{ $user->google_id ? 'Đã liên kết tài khoản Google' : 'Chưa liên kết — đăng nhập nhanh 1 chạm' }}
                                        </p>
                                    </div>
                                </div>
                                @if ($user->google_id)
                                    <span class="sp-saved-pill"><x-ui-icon name="check" /> Đã kết nối</span>
                                @elseif ($googleEnabled)
                                    <a href="{{ route('auth.google.redirect') }}" class="btn btn-secondary btn-sm">Liên kết Google</a>
                                @endif
                            </div>
                        @endif
                    </div>
                </section>
            </div>
        </div>
    </div>
@endsection
