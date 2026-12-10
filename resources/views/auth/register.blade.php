@extends('layouts.app')

@section('title', 'Đăng ký tài khoản — ' . config('app.name', 'Shopee Hoàn Tiền'))

@section('content')
    <div class="account-screen account-screen--auth max-w-md mx-auto py-4 sm:py-8">
        <div class="account-auth-panel fintech-card p-5 sm:p-7 space-y-6">
            <div class="space-y-3">
                <x-brand-logo size="md" :show-text="false" />
                <div class="space-y-1">
                    <h1 class="account-page-title text-2xl font-bold tracking-tight text-slate-900">Tạo tài khoản miễn phí</h1>
                    <p class="account-page-intro text-sm text-slate-600">
                        Bắt đầu tích lũy hoàn tiền cho mọi đơn Shopee và rút tiền về ngân hàng VietQR.
                    </p>
                </div>
            </div>

            <form method="POST" action="{{ route('register.store') }}" class="account-form space-y-4">
                @csrf

                <div class="space-y-1.5">
                    <label for="register_name" class="block text-sm font-semibold text-slate-800">
                        Họ tên / Tên hiển thị
                    </label>
                    <input
                        id="register_name"
                        name="name"
                        type="text"
                        autocomplete="name"
                        value="{{ old('name') }}"
                        placeholder="Ví dụ: Nguyễn Văn An"
                        aria-invalid="{{ $errors->has('name') ? 'true' : 'false' }}"
                        @if ($errors->has('name')) aria-describedby="register_name_error" @endif
                        class="field-input"
                        required
                    />
                    @error('name')
                        <p id="register_name_error" class="account-form-error text-xs font-medium text-[#DC2626]" role="alert">{{ $message }}</p>
                    @enderror
                </div>

                <div class="space-y-1.5">
                    <label for="register_email" class="block text-sm font-semibold text-slate-800">
                        Email
                    </label>
                    <input
                        id="register_email"
                        name="email"
                        type="email"
                        autocomplete="email"
                        value="{{ old('email') }}"
                        placeholder="ban@example.com"
                        aria-invalid="{{ $errors->has('email') ? 'true' : 'false' }}"
                        @if ($errors->has('email')) aria-describedby="register_email_error" @endif
                        class="field-input"
                        required
                    />
                    @error('email')
                        <p id="register_email_error" class="account-form-error text-xs font-medium text-[#DC2626]" role="alert">{{ $message }}</p>
                    @enderror
                </div>

                <div class="space-y-1.5">
                    <label for="register_password" class="block text-sm font-semibold text-slate-800">
                        Mật khẩu
                    </label>
                    <input
                        id="register_password"
                        name="password"
                        type="password"
                        autocomplete="new-password"
                        placeholder="Tối thiểu 8 ký tự"
                        aria-invalid="{{ $errors->has('password') ? 'true' : 'false' }}"
                        @if ($errors->has('password')) aria-describedby="register_password_error" @endif
                        class="field-input"
                        required
                    />
                    @error('password')
                        <p id="register_password_error" class="account-form-error text-xs font-medium text-[#DC2626]" role="alert">{{ $message }}</p>
                    @enderror
                </div>

                <div class="space-y-1.5">
                    <label for="register_password_confirmation" class="block text-sm font-semibold text-slate-800">
                        Xác nhận mật khẩu
                    </label>
                    <input
                        id="register_password_confirmation"
                        name="password_confirmation"
                        type="password"
                        autocomplete="new-password"
                        placeholder="Nhập lại mật khẩu"
                        class="field-input"
                        required
                    />
                </div>

                <button type="submit" class="btn btn-primary w-full">
                    Đăng ký tài khoản
                </button>
            </form>

            @if ($googleEnabled || $telegramWidgetEnabled)
                <div class="relative">
                    <div class="absolute inset-0 flex items-center" aria-hidden="true">
                        <div class="w-full border-t border-slate-200"></div>
                    </div>
                    <div class="relative flex justify-center text-xs">
                        <span class="account-auth-divider-label bg-white px-3 text-slate-500 font-medium">Hoặc tiếp tục nhanh</span>
                    </div>
                </div>

                <div class="space-y-3">
                    @if ($googleEnabled)
                        <a href="{{ route('auth.google.redirect') }}" class="btn btn-secondary w-full">
                            <svg class="w-5 h-5" viewBox="0 0 24 24" aria-hidden="true">
                                <path fill="#4285F4" d="M23.49 12.27c0-.79-.07-1.54-.2-2.27H12v4.51h6.47c-.29 1.48-1.14 2.73-2.4 3.58v3h3.86c2.26-2.09 3.56-5.17 3.56-8.82z"/>
                                <path fill="#34A853" d="M12 24c3.24 0 5.95-1.08 7.93-2.91l-3.86-3c-1.08.72-2.45 1.16-4.07 1.16-3.13 0-5.78-2.11-6.73-4.96H1.29v3.09C3.26 21.3 7.31 24 12 24z"/>
                                <path fill="#FBBC05" d="M5.27 14.29c-.25-.72-.38-1.49-.38-2.29s.14-1.57.38-2.29V6.62H1.29C.47 8.24 0 10.06 0 12s.47 3.76 1.29 5.38l3.98-3.09z"/>
                                <path fill="#EA4335" d="M12 4.75c1.77 0 3.35.61 4.6 1.8l3.42-3.42C17.95 1.19 15.24 0 12 0 7.31 0 3.26 2.7 1.29 6.62l3.98 3.09c.95-2.85 3.6-4.96 6.73-4.96z"/>
                            </svg>
                            <span>Đăng ký nhanh với Google</span>
                        </a>
                    @endif

                    @if ($telegramWidgetEnabled && $telegramBotUsername)
                        <div class="flex justify-center pt-1" data-telegram-widget>
                            <script
                                async
                                src="https://telegram.org/js/telegram-widget.js?22"
                                data-telegram-login="{{ $telegramBotUsername }}"
                                data-size="large"
                                data-radius="10"
                                data-auth-url="{{ route('auth.telegram.callback') }}"
                                data-request-access="write"
                            ></script>
                        </div>
                    @endif
                </div>
            @endif

            <p class="text-center text-sm text-slate-600 pt-1">
                Đã có tài khoản?
                <a href="{{ route('login') }}" class="font-semibold text-[#EE4D2D] hover:text-[#D73D1F]">
                    Đăng nhập ngay
                </a>
            </p>
        </div>
    </div>
@endsection
