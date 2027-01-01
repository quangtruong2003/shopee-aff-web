<div class="admin-login-step" data-admin-login-step>
    @if ($stage === 'identifier')
        <div class="admin-login-stage">
            <p class="admin-login-stage-title" data-admin-login-stage>Nhập email</p>
            <p class="admin-security-muted">Tiếp tục bằng mật khẩu hoặc passkey.</p>
        </div>
    @else
        <div class="admin-login-stage">
            <p class="admin-login-stage-title" data-admin-login-stage>{{ $challenging ? 'Xác minh bổ sung' : 'Xác minh đăng nhập' }}</p>
        </div>
        <div class="admin-security-account">
            <x-filament::icon icon="heroicon-o-user-circle" class="admin-security-account-icon" />
            <div class="admin-login-account-copy">
                <span class="admin-security-muted">Email quản trị</span>
                <strong>{{ $selectedEmail }}</strong>
            </div>
            <button type="button" class="admin-security-link" data-passkey-exit
                wire:click="startOver" wire:loading.attr="disabled">Đổi tài khoản</button>
        </div>
    @endif

    @if ($stage === 'passkey' && ! $challenging)
        <form data-admin-passkey="login"
            data-options-url="{{ route('filament.admin.passkeys.login-options') }}"
            action="{{ route('filament.admin.passkeys.login') }}" method="post" class="admin-security-form">
            @csrf
            <div class="admin-login-verification">
                <span class="admin-security-icon">
                    <x-filament::icon icon="heroicon-o-key" />
                </span>
                <h2>Xác minh bằng passkey</h2>
                <p class="admin-security-muted">Dùng vân tay, khuôn mặt, PIN thiết bị hoặc khóa bảo mật khi hộp xác minh xuất hiện.</p>
            </div>
            <p role="status" aria-live="polite" data-passkey-status class="admin-security-status">Đang chuẩn bị xác minh…</p>
            <div data-passkey-retry hidden>
                <x-filament::button type="submit" class="w-full admin-btn-inline">
                    <span class="admin-btn-inline__label">Thử lại</span>
                    <span class="admin-btn-inline__spinner" aria-hidden="true"></span>
                </x-filament::button>
            </div>
            <x-filament::button type="button" color="gray" outlined data-passkey-exit
                wire:click="usePassword" wire:loading.attr="disabled">Thử cách khác</x-filament::button>
        </form>
    @elseif ($stage === 'password' && ! $challenging)
        @if ($passkeyUnavailable)
            <p role="status" class="admin-security-muted">Trình duyệt này chưa hỗ trợ passkey. Hãy nhập mật khẩu để tiếp tục.</p>
        @else
            <div class="admin-passkey-alt">
                <x-filament::button type="button" color="gray" outlined icon="heroicon-o-key"
                    wire:click="usePasskeyLogin" wire:loading.attr="disabled">
                    Đăng nhập bằng passkey
                </x-filament::button>
                <p class="admin-login-alternative">Hoặc dùng mật khẩu</p>
            </div>
        @endif
    @endif
</div>
