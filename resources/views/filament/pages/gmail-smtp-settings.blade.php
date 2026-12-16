<x-filament-panels::page>
    @php
        $blockedForExpiredPasskey = ! $hasStepUpProof && ! $hasPassword;
    @endphp

    <div id="gmail-smtp-page">
        <x-filament::section
            heading="Gmail SMTP"
            description="Cấu hình email xác thực và thông báo. Chỉ lưu sau khi Gmail chấp nhận email kiểm tra gửi đến chính địa chỉ gửi."
        >
            <div class="space-y-5">
                <div class="space-y-2 rounded-xl border border-gray-200 bg-gray-50 p-4 dark:border-white/10 dark:bg-white/5">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        @if ($smtp)
                            <x-filament::badge color="success">Đã cấu hình</x-filament::badge>
                        @else
                            <x-filament::badge color="warning">Chưa cấu hình</x-filament::badge>
                        @endif
                        <span class="inline-flex items-center rounded-md bg-gray-100 px-2.5 py-1 font-mono text-xs text-gray-600 dark:bg-white/10 dark:text-gray-300">
                            smtp.gmail.com · 465 · TLS
                        </span>
                    </div>

                    @if ($smtp)
                        <p class="text-sm text-gray-900 dark:text-gray-100">
                            Địa chỉ gửi: <strong class="font-medium">{{ $smtp['email'] }}</strong>
                        </p>
                        <p class="text-xs text-gray-500 dark:text-gray-400">
                            SMTP chấp nhận lần cuối: {{ $smtp['accepted_at_formatted'] ?? $smtp['accepted_at'] }} (giờ Việt Nam). Không đồng nghĩa email đã đến hộp thư.
                        </p>
                    @else
                        <p class="text-sm text-gray-600 dark:text-gray-400">
                            Chưa có tài khoản Gmail SMTP hoạt động. Nhập địa chỉ Gmail và App Password 16 ký tự bên dưới để gửi email kiểm tra và kích hoạt.
                        </p>
                    @endif
                </div>

                @if (session('smtp_success'))
                    <div role="status" class="rounded-lg border border-success-500/30 bg-success-50 px-4 py-3 text-sm text-success-700 dark:bg-success-500/10 dark:text-success-400">
                        {{ session('smtp_success') }}
                    </div>
                @endif

                @if (session('smtp_error'))
                    <div role="alert" class="rounded-lg border border-danger-500/30 bg-danger-50 px-4 py-3 text-sm text-danger-700 dark:bg-danger-500/10 dark:text-danger-400">
                        {{ session('smtp_error') }}
                    </div>
                @endif

                <form
                    method="POST"
                    action="{{ route('filament.admin.gmail-smtp.store') }}"
                    class="space-y-5"
                    x-data="{ submitting: false, blocked: {{ $blockedForExpiredPasskey ? 'true' : 'false' }} }"
                    x-on:submit="if (submitting || blocked) { $event.preventDefault(); return; } submitting = true;"
                >
                    @csrf

                    <div class="space-y-1.5">
                        <label for="smtp-email" class="block text-sm font-medium text-gray-900 dark:text-gray-100">
                            Địa chỉ Gmail gửi
                        </label>
                        <x-filament::input.wrapper>
                            <x-filament::input
                                id="smtp-email"
                                name="email"
                                type="email"
                                :value="$smtp['email'] ?? ''"
                                placeholder="example@gmail.com"
                                maxlength="254"
                                autocomplete="email"
                                required
                            />
                        </x-filament::input.wrapper>
                    </div>

                    <div class="space-y-1.5">
                        <label for="smtp-password" class="block text-sm font-medium text-gray-900 dark:text-gray-100">
                            App Password
                        </label>
                        <x-filament::input.wrapper>
                            <x-filament::input
                                id="smtp-password"
                                name="password"
                                type="password"
                                placeholder="xxxx xxxx xxxx xxxx"
                                autocomplete="new-password"
                                maxlength="32"
                                required
                            />
                        </x-filament::input.wrapper>
                        <p class="text-xs leading-relaxed text-gray-500 dark:text-gray-400">
                            16 ký tự từ Google App Passwords (có thể nhập kèm dấu cách). Không nhập mật khẩu đăng nhập Google. Không hiển thị lại mật khẩu đã lưu.
                        </p>
                    </div>

                    @if ($hasStepUpProof)
                        <div role="status" class="rounded-lg border border-success-500/30 bg-success-50 px-4 py-3 text-sm text-success-700 dark:bg-success-500/10 dark:text-success-400">
                            Đã xác thực quản trị gần đây (Passkey hoặc bước xác minh mật khẩu) — không cần nhập lại mật khẩu.
                        </div>
                    @elseif ($hasPassword)
                        <div class="space-y-1.5">
                            <label for="smtp-admin-password" class="block text-sm font-medium text-gray-900 dark:text-gray-100">
                                Mật khẩu quản trị hiện tại
                            </label>
                            <x-filament::input.wrapper>
                                <x-filament::input
                                    id="smtp-admin-password"
                                    name="confirmation_password"
                                    type="password"
                                    autocomplete="current-password"
                                    maxlength="4096"
                                    required
                                />
                            </x-filament::input.wrapper>
                            <p class="text-xs leading-relaxed text-gray-500 dark:text-gray-400">
                                Bắt buộc xác minh lại mật khẩu quản trị khi lưu hoặc xoay vòng thông tin SMTP.
                            </p>
                        </div>
                    @else
                        <div role="alert" class="rounded-lg border border-warning-500/30 bg-warning-50 px-4 py-3 text-sm text-warning-800 dark:bg-warning-500/10 dark:text-warning-300">
                            Tài khoản quản trị dùng Passkey cần phiên xác thực Passkey mới trong vòng 5 phút trước khi lưu cấu hình SMTP. Vui lòng
                            <a href="{{ $loginUrl }}" class="font-medium underline underline-offset-4">xác thực lại bằng Passkey</a>.
                        </div>
                    @endif

                    <div class="flex flex-wrap items-center justify-between gap-4 pt-2">
                        <x-filament::button
                            type="submit"
                            icon="heroicon-o-paper-airplane"
                            :disabled="$blockedForExpiredPasskey"
                            x-bind:disabled="submitting || blocked"
                        >
                            <span x-show="!submitting">Gửi email kiểm tra và lưu</span>
                            <span x-show="submitting" x-cloak>Đang kiểm tra kết nối SMTP...</span>
                        </x-filament::button>

                        <a
                            href="https://myaccount.google.com/apppasswords"
                            target="_blank"
                            rel="noopener noreferrer"
                            class="inline-flex items-center gap-1 text-sm font-medium text-primary-600 underline underline-offset-4 transition hover:text-primary-500 dark:text-primary-400 dark:hover:text-primary-300"
                        >
                            Tạo App Password tại Google ↗
                        </a>
                    </div>
                </form>
            </div>
        </x-filament::section>
    </div>
</x-filament-panels::page>
