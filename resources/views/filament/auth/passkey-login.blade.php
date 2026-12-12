<div class="admin-login-step">
    @vite('resources/js/admin-passkeys.js')

    @if ($stage === 'identifier')
        <p class="admin-security-muted">Đăng nhập bằng tài khoản quản trị của bạn để tiếp tục.</p>
    @elseif ($stage === 'passkey' && ! $challenging)
        <div class="admin-security-account">
            <span class="admin-security-muted">Tài khoản quản trị</span>
            <strong>{{ $selectedEmail }}</strong>
        </div>
        <form data-admin-passkey="login"
            data-options-url="{{ route('filament.admin.passkeys.login-options') }}"
            action="{{ route('filament.admin.passkeys.login') }}" method="post" class="admin-security-form">
            @csrf
            <p class="admin-security-muted">Xác minh danh tính bằng vân tay, khuôn mặt hoặc khóa bảo mật của bạn.</p>
            <x-filament::button type="submit" class="w-full">
                Đăng nhập bằng passkey
            </x-filament::button>
            <p role="status" aria-live="polite" data-passkey-status class="admin-security-status"></p>
        </form>
        <x-filament::button type="button" color="gray" class="w-full" wire:click="usePassword" wire:loading.attr="disabled">Thử cách khác (mật khẩu)</x-filament::button>
    @endif
    @if ($stage !== 'identifier')
        <x-filament::button type="button" color="gray" class="w-full" wire:click="startOver" wire:loading.attr="disabled">Đổi tài khoản</x-filament::button>
    @endif
</div>
