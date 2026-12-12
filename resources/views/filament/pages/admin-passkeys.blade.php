<x-filament-panels::page>
    @vite('resources/js/admin-passkeys.js')

    @if ($passkeys->isNotEmpty() && ! $passkeySession)
        <p class="text-sm">Phiên mật khẩu và mã xác thực chỉ dùng để quản lý passkey. Hãy đăng xuất rồi chọn đăng nhập bằng passkey để mở trang quản trị.</p>
    @endif

    <x-filament::section>
        <x-slot name="heading">Thêm passkey</x-slot>
        <x-slot name="description">Dùng Windows Hello, Touch ID hoặc khóa bảo mật. Nên đăng ký thêm một passkey trên thiết bị dự phòng.</x-slot>

        <form data-admin-passkey="register"
            data-options-url="{{ route('filament.admin.passkeys.registration-options') }}"
            action="{{ route('filament.admin.passkeys.register') }}" method="post" class="space-y-4">
            @csrf
            <label class="block space-y-2">
                <span>Tên passkey</span>
                <x-filament::input.wrapper>
                    <x-filament::input name="name" maxlength="80" required placeholder="Ví dụ Windows Hello trên laptop" />
                </x-filament::input.wrapper>
            </label>
            <label class="block space-y-2">
                <span>Mật khẩu quản trị hiện tại</span>
                <x-filament::input.wrapper>
                    <x-filament::input type="password" name="confirmation_password" autocomplete="current-password" required />
                </x-filament::input.wrapper>
            </label>
            <x-filament::button type="submit">Đăng ký passkey</x-filament::button>
            <p role="status" data-passkey-status class="text-sm"></p>
        </form>
    </x-filament::section>

    @if ($passkeys->isNotEmpty())
        <x-filament::section>
            <x-slot name="heading">Passkey đã đăng ký</x-slot>
            <ul class="space-y-6">
                @foreach ($passkeys as $passkey)
                    <li>
                        <form data-admin-passkey="manage"
                            data-revoke-url="{{ route('filament.admin.passkeys.revoke', $passkey->id) }}"
                            action="{{ route('filament.admin.passkeys.rename', $passkey->id) }}" method="post" class="space-y-3">
                            @csrf
                            <label class="block space-y-2">
                                <span>Tên passkey</span>
                                <x-filament::input.wrapper>
                                    <x-filament::input name="name" :value="$passkey->name" maxlength="80" required />
                                </x-filament::input.wrapper>
                            </label>
                            <p class="text-sm">Dùng lần cuối {{ $passkey->last_used_at?->timezone('Asia/Ho_Chi_Minh')->format('H:i d/m/Y') ?? 'Chưa sử dụng' }}</p>
                            <label class="block space-y-2">
                                <span>Mật khẩu quản trị hiện tại</span>
                                <x-filament::input.wrapper>
                                    <x-filament::input type="password" name="confirmation_password" autocomplete="current-password" required />
                                </x-filament::input.wrapper>
                            </label>
                            <div class="flex flex-wrap gap-3">
                                <x-filament::button type="submit" color="gray">Đổi tên</x-filament::button>
                                <x-filament::button type="submit" color="danger" data-revoke :disabled="$passkeys->count() <= 1">Thu hồi</x-filament::button>
                            </div>
                            <p role="status" data-passkey-status class="text-sm"></p>
                        </form>
                    </li>
                @endforeach
            </ul>
        </x-filament::section>
    @endif
</x-filament-panels::page>
