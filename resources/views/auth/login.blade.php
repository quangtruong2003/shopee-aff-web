@extends('layouts.app')

@section('title', 'Đăng nhập — ' . config('app.name', 'Shopee Hoàn Tiền'))

@section('content')
    <div class="account-screen account-screen--auth max-w-md mx-auto py-4 sm:py-8">
        <div class="account-auth-panel fintech-card p-5 sm:p-7 space-y-6">
            <div class="space-y-3">
                <x-brand-logo size="md" :show-text="false" />
                <div class="space-y-1">
                    <h1 class="account-page-title text-2xl font-bold tracking-tight text-slate-900">Đăng nhập</h1>
                    <p class="account-page-intro text-sm text-slate-600">
                        Theo dõi đơn hàng Shopee và rút tiền hoàn về ngân hàng của bạn.
                    </p>
                </div>
            </div>

            <form method="POST" action="{{ route('login.store') }}" class="account-form space-y-4">
                @csrf

                <div class="space-y-1.5">
                    <label for="login_email" class="block text-sm font-semibold text-slate-800">
                        Email
                    </label>
                    <input
                        id="login_email"
                        name="email"
                        type="email"
                        autocomplete="email"
                        value="{{ old('email') }}"
                        placeholder="ban@example.com"
                        aria-invalid="{{ $errors->has('email') ? 'true' : 'false' }}"
                        @if ($errors->has('email')) aria-describedby="login_email_error" @endif
                        class="field-input"
                        required
                    />
                    @error('email')
                        <p id="login_email_error" class="account-form-error text-xs font-medium text-[#DC2626]" role="alert">{{ $message }}</p>
                    @enderror
                </div>

                <div class="space-y-1.5">
                    <label for="login_password" class="block text-sm font-semibold text-slate-800">
                        Mật khẩu
                    </label>
                    <input
                        id="login_password"
                        name="password"
                        type="password"
                        autocomplete="current-password"
                        placeholder="Nhập mật khẩu"
                        aria-invalid="{{ $errors->has('password') ? 'true' : 'false' }}"
                        @if ($errors->has('password')) aria-describedby="login_password_error" @endif
                        class="field-input"
                        required
                    />
                    @error('password')
                        <p id="login_password_error" class="account-form-error text-xs font-medium text-[#DC2626]" role="alert">{{ $message }}</p>
                    @enderror
                </div>

                <label class="flex items-center gap-2.5 text-sm text-slate-600 cursor-pointer select-none">
                    <input
                        type="checkbox"
                        name="remember"
                        value="1"
                        @checked(old('remember', false))
                        class="w-4 h-4 rounded border-slate-300 text-[#EE4D2D] focus:ring-[#EE4D2D]"
                    />
                    <span>Ghi nhớ đăng nhập trên thiết bị này</span>
                </label>

                <button type="submit" class="btn btn-primary w-full">
                    Đăng nhập
                </button>
            </form>

            @if ($googleEnabled || $telegramWidgetEnabled)
                <div class="relative">
                    <div class="absolute inset-0 flex items-center" aria-hidden="true">
                        <div class="w-full border-t border-slate-200"></div>
                    </div>
                    <div class="relative flex justify-center text-xs">
                        <span class="account-auth-divider-label bg-white px-3 text-slate-500 font-medium">Hoặc đăng nhập nhanh</span>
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
                            <span>Tiếp tục với Google</span>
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
                Chưa có tài khoản?
                <a href="{{ route('register') }}" class="font-semibold text-[#EE4D2D] hover:text-[#D73D1F]">
                    Đăng ký miễn phí
                </a>
            </p>
        </div>
    </div>
@endsection
