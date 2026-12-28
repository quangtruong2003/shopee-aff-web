<x-filament-panels::page>
    @php
        $successMessage = $statusSuccess ?? session('smtp_success');
        $errorMessage = $statusError ?? session('smtp_error');
    @endphp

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
                        SMTP chấp nhận lần cuối: {{ $smtp['accepted_at'] }}. Không đồng nghĩa email đã đến hộp thư.
                    </p>
                @else
                    <p class="text-sm text-gray-600 dark:text-gray-400">
                        Nhập địa chỉ Gmail và App Password 16 ký tự bên dưới để gửi email kiểm tra và kích hoạt.
                    </p>
                @endif
            </div>

            @if ($successMessage)
                <div role="status" class="rounded-lg border border-success-500/30 bg-success-50 px-4 py-3 text-sm text-success-700 dark:bg-success-500/10 dark:text-success-400">
                    {{ $successMessage }}
                </div>
            @endif

            @if ($errorMessage)
                <div role="alert" class="rounded-lg border border-danger-500/30 bg-danger-50 px-4 py-3 text-sm text-danger-700 dark:bg-danger-500/10 dark:text-danger-400">
                    {{ $errorMessage }}
                </div>
            @endif

            <form wire:submit="save" class="space-y-5">
                <div class="space-y-1.5">
                    <label for="smtp-email" class="block text-sm font-medium text-gray-900 dark:text-gray-100">
                        Địa chỉ Gmail gửi
                    </label>
                    <x-filament::input.wrapper>
                        <x-filament::input
                            id="smtp-email"
                            name="email"
                            type="email"
                            wire:model="email"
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
                            wire:model="password"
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

                @if ($requiresStepUp)
                    <div class="space-y-1.5">
                        <label for="smtp-confirmation-password" class="block text-sm font-medium text-gray-900 dark:text-gray-100">
                            Mật khẩu quản trị hiện tại
                        </label>
                        <x-filament::input.wrapper>
                            <x-filament::input
                                id="smtp-confirmation-password"
                                name="confirmation_password"
                                type="password"
                                wire:model="confirmation_password"
                                autocomplete="current-password"
                                maxlength="4096"
                                required
                            />
                        </x-filament::input.wrapper>
                        <p class="text-xs leading-relaxed text-gray-500 dark:text-gray-400">
                            Cần xác thực lại mật khẩu quản trị trước khi thay đổi cấu hình gửi email.
                        </p>
                    </div>
                @elseif ($stepUpGraceNotice)
                    <p class="text-xs leading-relaxed text-gray-500 dark:text-gray-400">{{ $stepUpGraceNotice }}</p>
                @endif

                <div class="flex flex-wrap items-center justify-between gap-4 pt-2">
                    <x-filament::button
                        type="submit"
                        icon="heroicon-o-paper-airplane"
                        wire:loading.attr="disabled"
                        wire:target="save"
                    >
                        <span wire:loading.remove wire:target="save">Gửi email kiểm tra và lưu</span>
                        <span wire:loading wire:target="save">Đang gửi email kiểm tra...</span>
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
</x-filament-panels::page>
