@extends('layouts.app')

@section('title', 'Tài khoản & Liên kết — ' . ($appSetting->brand_name ?? config('app.name')))

@section('content')
    <div class="account-screen account-screen--profile space-y-6">
        {{-- Identity Banner --}}
        <section class="account-identity fintech-card p-4 sm:p-5 flex flex-col sm:flex-row sm:items-center justify-between gap-4">
            <div class="flex items-center gap-4 min-w-0">
                <div class="w-14 h-14 rounded-2xl bg-slate-900 text-white text-xl font-bold flex items-center justify-center uppercase shrink-0">
                    {{ mb_substr($user->name ?: 'U', 0, 1) }}
                </div>
                <div class="min-w-0 space-y-1">
                    <div class="flex flex-wrap items-center gap-2">
                        <h1 class="account-page-title text-xl font-bold text-slate-900 truncate">{{ $user->name }}</h1>
                        <span class="inline-flex items-center rounded-full bg-[#ECFDF5] border border-[#A7F3D0] px-2.5 py-0.5 text-xs font-bold text-[#065F46]">
                            Mức hoàn {{ $effectiveCashbackRate }}%
                        </span>
                        @if ($user->is_admin)
                            <span class="inline-flex items-center rounded-full bg-[#FFF2EF] border border-[#FFD4CA] px-2.5 py-0.5 text-xs font-bold text-[#D73D1F]">
                                Quản trị viên
                            </span>
                        @endif
                    </div>

                    <div class="flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-slate-600">
                        <span>{{ $user->email ?: 'Chưa gắn email (tài khoản Telegram)' }}</span>
                        <span aria-hidden="true">·</span>
                        <span class="inline-flex items-center gap-1.5">
                            Mã theo dõi:
                            <code class="font-mono font-bold text-slate-900">{{ $user->trackingCode() }}</code>
                            <button
                                type="button"
                                class="account-copy-trigger min-h-11 px-2 text-[#EE4D2D] hover:underline font-semibold"
                                data-copy-text="{{ $user->trackingCode() }}"
                                data-copy-toast="Đã sao chép mã theo dõi {{ $user->trackingCode() }}"
                            >
                                Sao chép
                            </button>
                        </span>
                    </div>
                </div>
            </div>

            <form method="POST" action="{{ route('logout') }}" class="shrink-0">
                @csrf
                <button type="submit" class="btn btn-secondary btn-sm w-full sm:w-auto">
                    Đăng xuất
                </button>
            </form>
        </section>

        <div class="grid grid-cols-1 lg:grid-cols-12 gap-6 items-start">
            {{-- Left Column: VietQR Bank Info + Connected Providers --}}
            <div class="account-profile-column lg:col-span-6 space-y-5">
                {{-- VietQR Bank Form --}}
                <section class="account-profile-section fintech-card p-4 sm:p-5 space-y-4">
                    <div>
                        <h2 class="text-base font-bold text-slate-900">Tài khoản ngân hàng VietQR</h2>
                        <p class="mt-0.5 text-xs text-slate-500">
                            Thông tin này được tự động điền sẵn mỗi khi bạn tạo lệnh rút tiền.
                        </p>
                    </div>

                    <form method="POST" action="{{ route('profile.bank.update') }}" class="space-y-4">
                        @csrf
                        @method('PUT')

                        <x-bank-selector
                            :banks="$banks"
                            name="bank_code"
                            id="profile_bank_code"
                            label="Ngân hàng nhận tiền"
                            :selected="old('bank_code', $user->bank_code)"
                            :error="$errors->first('bank_code')"
                            :required="true"
                        />

                        <div class="space-y-1.5">
                            <label for="profile_bank_account_number" class="block text-sm font-semibold text-slate-800">
                                Số tài khoản <span class="text-[#EE4D2D]">*</span>
                            </label>
                            <input
                                id="profile_bank_account_number"
                                name="bank_account_number"
                                type="text"
                                autocomplete="off"
                                value="{{ old('bank_account_number', $user->bank_account_number) }}"
                                placeholder="Ví dụ: 0123456789"
                                aria-invalid="{{ $errors->has('bank_account_number') ? 'true' : 'false' }}"
                                @if ($errors->has('bank_account_number')) aria-describedby="profile_bank_account_number_error" @endif
                                class="field-input font-mono"
                                required
                            />
                            @error('bank_account_number')
                                <p id="profile_bank_account_number_error" class="account-form-error text-xs font-medium text-[#DC2626]" role="alert">{{ $message }}</p>
                            @enderror
                        </div>

                        <div class="space-y-1.5">
                            <label for="profile_bank_account_name" class="block text-sm font-semibold text-slate-800">
                                Tên chủ tài khoản (IN HOA không dấu) <span class="text-[#EE4D2D]">*</span>
                            </label>
                            <input
                                id="profile_bank_account_name"
                                name="bank_account_name"
                                type="text"
                                data-ascii-uppercase
                                autocomplete="off"
                                value="{{ old('bank_account_name', $user->bank_account_name) }}"
                                placeholder="VD: NGUYEN VAN AN"
                                aria-invalid="{{ $errors->has('bank_account_name') ? 'true' : 'false' }}"
                                @if ($errors->has('bank_account_name')) aria-describedby="profile_bank_account_name_error" @endif
                                class="field-input uppercase tracking-wide font-semibold"
                                required
                            />
                            <p class="text-xs text-slate-500">Tự động chuyển sang chữ IN HOA không dấu chuẩn NAPAS.</p>
                            @error('bank_account_name')
                                <p id="profile_bank_account_name_error" class="account-form-error text-xs font-medium text-[#DC2626]" role="alert">{{ $message }}</p>
                            @enderror
                        </div>

                        <button type="submit" class="btn btn-primary w-full sm:w-auto">
                            Lưu thông tin ngân hàng
                        </button>
                    </form>
                </section>

                {{-- Connected Accounts: Telegram Bot & Google --}}
                <section class="account-profile-section fintech-card p-4 sm:p-5 space-y-4">
                    <div>
                        <h2 class="text-base font-bold text-slate-900">Liên kết Bot Telegram &amp; Đăng nhập nhanh</h2>
                        <p class="mt-0.5 text-xs text-slate-500">
                            Dùng chung 1 ví duy nhất trên cả Website và Bot Telegram, nhận thông báo ngay khi có đơn hàng mới.
                        </p>
                    </div>

                    {{-- Telegram Link Row --}}
                    <div class="account-integration rounded-xl border border-slate-200 bg-slate-50/70 p-4 space-y-3">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <div class="flex items-center gap-2.5">
                                <span class="w-9 h-9 rounded-xl bg-[#0284C7] text-white flex items-center justify-center shrink-0">
                                    <svg class="w-5 h-5" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true">
                                        <path d="M11.944 0A12 12 0 0 0 0 12a12 12 0 0 0 12 12 12 12 0 0 0 12-12A12 12 0 0 0 12 0h-.056zm4.962 7.224c.1-.002.321.023.465.14a.506.506 0 0 1 .171.325c.016.093.036.306.02.472-.18 1.898-.962 6.502-1.36 8.627-.168.9-.499 1.201-.82 1.23-.696.065-1.225-.46-1.9-.902-1.056-.693-1.653-1.124-2.678-1.8-1.185-.78-.417-1.21.258-1.91.177-.184 3.247-2.977 3.307-3.23.007-.032.014-.15-.056-.212s-.174-.041-.249-.024c-.106.024-1.793 1.14-5.061 3.345-.48.33-.913.49-1.302.48-.428-.008-1.252-.241-1.865-.44-.752-.245-1.349-.374-1.297-.789.027-.216.325-.437.893-.663 3.498-1.524 5.83-2.529 6.998-3.014 3.332-1.386 4.025-1.627 4.476-1.635z"/>
                                    </svg>
                                </span>
                                <div>
                                    <p class="text-sm font-bold text-slate-900">Bot Telegram</p>
                                    @if ($user->telegram_id)
                                        <p class="text-xs text-[#059669] font-semibold">
                                            Đã liên kết {{ $user->telegram_username ? '@' . $user->telegram_username : 'ID #' . $user->telegram_id }}
                                        </p>
                                    @else
                                        <p class="text-xs text-slate-500">Chưa liên kết với Bot Telegram</p>
                                    @endif
                                </div>
                            </div>

                            @if ($user->telegram_id)
                                <span class="inline-flex items-center rounded-full bg-[#ECFDF5] border border-[#A7F3D0] px-2.5 py-1 text-xs font-semibold text-[#065F46]">
                                    Đã kết nối
                                </span>
                            @elseif ($telegramBotUsername)
                                <form method="POST" action="{{ route('profile.telegram.link') }}">
                                    @csrf
                                    <button type="submit" class="btn btn-secondary btn-sm">
                                        Tạo link kết nối Bot
                                    </button>
                                </form>
                            @else
                                <span class="text-xs text-slate-400">Chưa cấu hình Bot</span>
                            @endif
                        </div>

                        @if ($telegramLinkUrl)
                                <div class="account-notice account-notice--info rounded-xl border border-[#BAE6FD] bg-[#F0F9FF] p-3.5 space-y-2.5" role="status">
                                <p class="text-xs text-[#075985] leading-relaxed">
                                    Liên kết có hiệu lực trong <strong>10 phút</strong> (đến {{ $telegramLinkExpiresAt }}). Bấm nút dưới đây rồi nhấn <strong>Start</strong> trong Telegram:
                                </p>
                                <div class="flex flex-wrap gap-2">
                                    <a
                                        href="{{ $telegramLinkUrl }}"
                                        target="_blank"
                                        rel="noopener noreferrer"
                                        class="btn btn-primary btn-sm"
                                    >
                                        Mở Bot Telegram để liên kết
                                    </a>
                                    <button
                                        type="button"
                                        data-copy-text="{{ $telegramLinkUrl }}"
                                        data-copy-toast="Đã sao chép link kết nối Telegram!"
                                        class="btn btn-secondary btn-sm"
                                    >
                                        <span data-copy-label>Sao chép link</span>
                                    </button>
                                </div>
                            </div>
                        @endif
                    </div>

                    {{-- Google Link Row (auto-hidden when Google env keys unset) --}}
                    @if ($googleEnabled || $user->google_id)
                        <div class="account-integration rounded-xl border border-slate-200 bg-slate-50/70 p-4 flex flex-wrap items-center justify-between gap-3">
                            <div class="flex items-center gap-2.5">
                                <span class="w-9 h-9 rounded-xl bg-white border border-slate-200 flex items-center justify-center shrink-0">
                                    <svg class="w-5 h-5" viewBox="0 0 24 24" aria-hidden="true">
                                        <path fill="#4285F4" d="M23.49 12.27c0-.79-.07-1.54-.2-2.27H12v4.51h6.47c-.29 1.48-1.14 2.73-2.4 3.58v3h3.86c2.26-2.09 3.56-5.17 3.56-8.82z"/>
                                        <path fill="#34A853" d="M12 24c3.24 0 5.95-1.08 7.93-2.91l-3.86-3c-1.08.72-2.45 1.16-4.07 1.16-3.13 0-5.78-2.11-6.73-4.96H1.29v3.09C3.26 21.3 7.31 24 12 24z"/>
                                        <path fill="#FBBC05" d="M5.27 14.29c-.25-.72-.38-1.49-.38-2.29s.14-1.57.38-2.29V6.62H1.29C.47 8.24 0 10.06 0 12s.47 3.76 1.29 5.38l3.98-3.09z"/>
                                        <path fill="#EA4335" d="M12 4.75c1.77 0 3.35.61 4.6 1.8l3.42-3.42C17.95 1.19 15.24 0 12 0 7.31 0 3.26 2.7 1.29 6.62l3.98 3.09c.95-2.85 3.6-4.96 6.73-4.96z"/>
                                    </svg>
                                </span>
                                <div>
                                    <p class="text-sm font-bold text-slate-900">Google</p>
                                    <p class="text-xs {{ $user->google_id ? 'text-[#059669] font-semibold' : 'text-slate-500' }}">
                                        {{ $user->google_id ? 'Đã liên kết tài khoản Google' : 'Liên kết để đăng nhập 1 chạm' }}
                                    </p>
                                </div>
                            </div>

                            @if ($user->google_id)
                                <span class="inline-flex items-center rounded-full bg-[#ECFDF5] border border-[#A7F3D0] px-2.5 py-1 text-xs font-semibold text-[#065F46]">
                                    Đã kết nối
                                </span>
                            @elseif ($googleEnabled)
                                <a href="{{ route('auth.google.redirect') }}" class="btn btn-secondary btn-sm">
                                    Liên kết Google
                                </a>
                            @endif
                        </div>
                    @endif
                </section>
            </div>

            {{-- Right Column: Account Info & Email/Password Setup --}}
            <div class="account-profile-column lg:col-span-6">
                <section class="account-profile-section fintech-card p-4 sm:p-5 space-y-4">
                    <div>
                        <h2 class="text-base font-bold text-slate-900">Thông tin tài khoản &amp; Mật khẩu</h2>
                        <p class="mt-0.5 text-xs text-slate-500">
                            Cập nhật tên hiển thị, email đăng nhập và mật khẩu bảo vệ tài khoản của bạn.
                        </p>
                    </div>

                    @if (! $hasPassword || ! $user->email)
                        <div class="account-notice account-notice--info rounded-xl border border-[#BAE6FD] bg-[#F0F9FF] p-3.5 text-xs text-[#075985] leading-relaxed" role="status">
                            <strong>Thiết lập đăng nhập bằng Email &amp; Mật khẩu:</strong> Bạn đang dùng tài khoản tạo nhanh qua Telegram/Google. Bạn có thể thêm email và đặt mật khẩu mới ngay bên dưới mà không cần mật khẩu cũ.
                        </div>
                    @endif

                    <form method="POST" action="{{ route('profile.account.update') }}" class="space-y-4">
                        @csrf
                        @method('PUT')

                        <div class="space-y-1.5">
                            <label for="account_name" class="block text-sm font-semibold text-slate-800">
                                Tên hiển thị <span class="text-[#EE4D2D]">*</span>
                            </label>
                            <input
                                id="account_name"
                                name="name"
                                type="text"
                                value="{{ old('name', $user->name) }}"
                                aria-invalid="{{ $errors->has('name') ? 'true' : 'false' }}"
                                @if ($errors->has('name')) aria-describedby="account_name_error" @endif
                                class="field-input"
                                required
                            />
                            @error('name')
                                <p id="account_name_error" class="account-form-error text-xs font-medium text-[#DC2626]" role="alert">{{ $message }}</p>
                            @enderror
                        </div>

                        <div class="space-y-1.5">
                            <label for="account_email" class="block text-sm font-semibold text-slate-800">
                                Địa chỉ Email
                            </label>
                            <input
                                id="account_email"
                                name="email"
                                type="email"
                                value="{{ old('email', $user->email) }}"
                                placeholder="ban@example.com"
                                aria-invalid="{{ $errors->has('email') ? 'true' : 'false' }}"
                                @if ($errors->has('email')) aria-describedby="account_email_error" @endif
                                class="field-input"
                            />
                            @error('email')
                                <p id="account_email_error" class="account-form-error text-xs font-medium text-[#DC2626]" role="alert">{{ $message }}</p>
                            @enderror
                        </div>

                        <div class="border-t border-slate-200 pt-4 space-y-4">
                            <p class="text-xs font-bold uppercase tracking-wider text-slate-500">
                                {{ $hasPassword ? 'Đổi mật khẩu (bỏ trống nếu không đổi)' : 'Thiết lập mật khẩu đăng nhập Web' }}
                            </p>

                            @if ($hasPassword)
                                <div class="space-y-1.5">
                                    <label for="current_password" class="block text-sm font-semibold text-slate-800">
                                        Mật khẩu hiện tại
                                    </label>
                                    <input
                                        id="current_password"
                                        name="current_password"
                                        type="password"
                                        autocomplete="current-password"
                                        aria-invalid="{{ $errors->has('current_password') ? 'true' : 'false' }}"
                                        @if ($errors->has('current_password')) aria-describedby="current_password_error" @endif
                                        class="field-input"
                                    />
                                    @error('current_password')
                                        <p id="current_password_error" class="account-form-error text-xs font-medium text-[#DC2626]" role="alert">{{ $message }}</p>
                                    @enderror
                                </div>
                            @endif

                            <div class="space-y-1.5">
                                <label for="new_password" class="block text-sm font-semibold text-slate-800">
                                    {{ $hasPassword ? 'Mật khẩu mới' : 'Mật khẩu' }}
                                </label>
                                <input
                                    id="new_password"
                                    name="password"
                                    type="password"
                                    autocomplete="new-password"
                                    placeholder="Tối thiểu 8 ký tự"
                                    aria-invalid="{{ $errors->has('password') ? 'true' : 'false' }}"
                                    @if ($errors->has('password')) aria-describedby="new_password_error" @endif
                                    class="field-input"
                                />
                                @error('password')
                                    <p id="new_password_error" class="account-form-error text-xs font-medium text-[#DC2626]" role="alert">{{ $message }}</p>
                                @enderror
                            </div>

                            <div class="space-y-1.5">
                                <label for="new_password_confirmation" class="block text-sm font-semibold text-slate-800">
                                    Xác nhận mật khẩu
                                </label>
                                <input
                                    id="new_password_confirmation"
                                    name="password_confirmation"
                                    type="password"
                                    autocomplete="new-password"
                                    placeholder="Nhập lại mật khẩu mới"
                                    class="field-input"
                                />
                            </div>
                        </div>

                        <button type="submit" class="btn btn-primary w-full sm:w-auto">
                            Cập nhật tài khoản
                        </button>
                    </form>
                </section>
            </div>
        </div>
    </div>
@endsection
