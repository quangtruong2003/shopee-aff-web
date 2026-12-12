@vite('resources/js/admin-passkeys.js')

<form data-admin-passkey="login"
    data-options-url="{{ route('filament.admin.passkeys.login-options') }}"
    action="{{ route('filament.admin.passkeys.login') }}" method="post" class="space-y-3 text-center">
    @csrf
    <x-filament::button type="submit" color="gray" class="w-full">
        Đăng nhập bằng passkey
    </x-filament::button>
    <p role="status" data-passkey-status class="text-sm"></p>
</form>
