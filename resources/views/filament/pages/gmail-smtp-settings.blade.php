<x-filament-panels::page>
    <style>
        #gmail-smtp-page .gsm-stack {
            display: flex;
            flex-direction: column;
            gap: 1rem;
        }
        #gmail-smtp-page .gsm-status-card {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            justify-content: space-between;
            gap: 0.75rem;
            padding: 0.875rem 1rem;
            border-radius: 0.75rem;
            border: 1px solid #d4d4d8;
            background: #fafafa;
        }
        .dark #gmail-smtp-page .gsm-status-card {
            border-color: rgba(255, 255, 255, 0.16);
            background: rgba(255, 255, 255, 0.04);
        }
        #gmail-smtp-page .gsm-meta {
            font-size: 0.875rem;
            line-height: 1.45;
            color: #52525b;
            margin: 0;
        }
        .dark #gmail-smtp-page .gsm-meta {
            color: #a1a1aa;
        }
        #gmail-smtp-page .gsm-sender {
            font-size: 0.95rem;
            font-weight: 600;
            color: #18181b;
            margin: 0.25rem 0 0;
        }
        .dark #gmail-smtp-page .gsm-sender {
            color: #f4f4f5;
        }
        #gmail-smtp-page .gsm-alert {
            padding: 0.75rem 1rem;
            border-radius: 0.625rem;
            font-size: 0.875rem;
            font-weight: 500;
            line-height: 1.45;
            margin: 0;
        }
        #gmail-smtp-page .gsm-alert--ok {
            background: #ecfdf5;
            border: 1px solid #a7f3d0;
            color: #065f46;
        }
        .dark #gmail-smtp-page .gsm-alert--ok {
            background: rgba(16, 185, 129, 0.14);
            border-color: rgba(16, 185, 129, 0.35);
            color: #6ee7b7;
        }
        #gmail-smtp-page .gsm-alert--warn {
            background: #fffbeb;
            border: 1px solid #fcd34d;
            color: #92400e;
        }
        .dark #gmail-smtp-page .gsm-alert--warn {
            background: rgba(245, 158, 11, 0.14);
            border-color: rgba(245, 158, 11, 0.38);
            color: #fcd34d;
        }
        #gmail-smtp-page .gsm-alert--err {
            background: #fef2f2;
            border: 1px solid #fecaca;
            color: #991b1b;
        }
        .dark #gmail-smtp-page .gsm-alert--err {
            background: rgba(239, 68, 68, 0.14);
            border-color: rgba(239, 68, 68, 0.35);
            color: #fca5a5;
        }
        #gmail-smtp-page .gsm-field {
            display: flex;
            flex-direction: column;
            gap: 0.375rem;
        }
        #gmail-smtp-page .gsm-label {
            font-size: 0.875rem;
            font-weight: 600;
            color: #18181b;
        }
        .dark #gmail-smtp-page .gsm-label {
            color: #f4f4f5;
        }
        #gmail-smtp-page .gsm-help {
            font-size: 0.8125rem;
            line-height: 1.45;
            color: #52525b;
            margin: 0;
        }
        .dark #gmail-smtp-page .gsm-help {
            color: #a1a1aa;
        }
        #gmail-smtp-page .gsm-footer {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            justify-content: space-between;
            gap: 0.75rem;
            padding-top: 0.25rem;
        }
        #gmail-smtp-page .gsm-link {
            font-size: 0.875rem;
            font-weight: 500;
            color: #c2410c;
            text-decoration: underline;
            text-underline-offset: 2px;
        }
        .dark #gmail-smtp-page .gsm-link {
            color: #fb923c;
        }
    </style>

    <div id="gmail-smtp-page">
        <x-filament::section heading="Gmail SMTP" description="Cấu hình email xác thực và thông báo. Chỉ lưu sau khi Gmail chấp nhận email kiểm tra gửi đến chính địa chỉ gửi.">
            <div class="gsm-stack">
                <div class="gsm-status-card">
                    <div>
                        @if($smtp)
                            <x-filament::badge color="success">Đã cấu hình</x-filament::badge>
                            <p class="gsm-sender">Địa chỉ gửi: {{ $smtp['email'] }}</p>
                            <p class="gsm-meta">
                                SMTP chấp nhận lần cuối: {{ $smtp['accepted_at_formatted'] ?? $smtp['accepted_at'] }} (giờ Việt Nam). Không đồng nghĩa email đã đến hộp thư.
                            </p>
                        @else
                            <x-filament::badge color="warning">Chưa cấu hình</x-filament::badge>
                            <p class="gsm-meta" style="margin-top: 0.35rem;">Chưa có tài khoản Gmail SMTP hoạt động. Email xác minh sẽ tạm thời chưa thể gửi qua Gmail.</p>
                        @endif
                    </div>
                    <div class="gsm-meta">smtp.gmail.com · 465 · TLS</div>
                </div>

                @if(session('smtp_success'))
                    <p role="status" class="gsm-alert gsm-alert--ok">{{ session('smtp_success') }}</p>
                @endif
                @if(session('smtp_error'))
                    <p role="alert" class="gsm-alert gsm-alert--err">{{ session('smtp_error') }}</p>
                @endif

                <form
                    method="POST"
                    action="{{ route('filament.admin.gmail-smtp.store') }}"
                    class="gsm-stack"
                    x-data="{ submitting: false }"
                    x-on:submit="if (submitting) { $event.preventDefault(); return; } submitting = true;"
                >
                    @csrf

                    <div class="gsm-field">
                        <label for="smtp-email" class="gsm-label">Địa chỉ Gmail gửi</label>
                        <x-filament::input.wrapper>
                            <x-filament::input id="smtp-email" name="email" type="email" :value="$smtp['email'] ?? ''" maxlength="254" autocomplete="email" required />
                        </x-filament::input.wrapper>
                    </div>

                    <div class="gsm-field">
                        <label for="smtp-password" class="gsm-label">App Password</label>
                        <x-filament::input.wrapper>
                            <x-filament::input id="smtp-password" name="password" type="password" autocomplete="new-password" maxlength="32" required />
                        </x-filament::input.wrapper>
                        <p class="gsm-help">16 ký tự từ Google App Passwords. Không nhập mật khẩu đăng nhập Google. Không hiển thị lại mật khẩu đã lưu.</p>
                    </div>

                    @if($hasStepUpProof)
                        <p role="status" class="gsm-alert gsm-alert--ok">
                            Đã xác thực quản trị gần đây (Passkey hoặc bước xác minh mật khẩu) — không cần nhập lại mật khẩu.
                        </p>
                    @elseif($hasPassword)
                        <div class="gsm-field">
                            <label for="smtp-admin-password" class="gsm-label">Mật khẩu quản trị hiện tại</label>
                            <x-filament::input.wrapper>
                                <x-filament::input id="smtp-admin-password" name="confirmation_password" type="password" autocomplete="current-password" maxlength="4096" required />
                            </x-filament::input.wrapper>
                            <p class="gsm-help">Bắt buộc xác minh lại mật khẩu quản trị khi lưu hoặc xoay vòng thông tin SMTP.</p>
                        </div>
                    @else
                        <p role="alert" class="gsm-alert gsm-alert--warn">
                            Tài khoản quản trị dùng Passkey cần phiên xác thực Passkey mới trong vòng 5 phút trước khi lưu cấu hình SMTP. Vui lòng <a href="{{ $loginUrl }}" class="gsm-link">xác thực lại bằng Passkey</a>.
                        </p>
                    @endif

                    <div class="gsm-footer">
                        <x-filament::button type="submit" :disabled="!$hasStepUpProof && !$hasPassword" x-bind:disabled="submitting">
                            <span x-show="!submitting">Gửi email kiểm tra và lưu</span>
                            <span x-show="submitting" x-cloak>Đang kiểm tra kết nối SMTP...</span>
                        </x-filament::button>
                        <a href="https://myaccount.google.com/apppasswords" target="_blank" rel="noopener noreferrer" class="gsm-link">Tạo App Password tại Google</a>
                    </div>
                </form>
            </div>
        </x-filament::section>
    </div>
</x-filament-panels::page>
