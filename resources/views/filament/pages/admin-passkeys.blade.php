<x-filament-panels::page>
    @vite('resources/js/admin-passkeys.js')

    <x-filament::section>
        <x-slot name="heading">Phương thức đăng nhập</x-slot>
        <x-slot name="description">Quản lý bảo mật riêng cho tài khoản quản trị này.</x-slot>
        <div class="admin-security-overview">
            <div class="admin-security-row">
                <div>
                    <strong>Passkey</strong>
                    <p class="admin-security-muted">Xác minh bằng sinh trắc học hoặc khóa bảo mật. {{ $passkeys->count() }} khóa đã đăng ký.</p>
                </div>
                <span class="admin-security-badge" data-active="{{ $passkeysEnabled ? 'true' : 'false' }}">{{ $passkeysEnabled ? 'Đang bật' : 'Chưa bật' }}</span>
            </div>
            @if ($passkeys->isNotEmpty())
                <form data-admin-passkey="status" action="{{ route('filament.admin.passkeys.status') }}" method="post" class="admin-security-form">
                    @csrf
                    <input type="hidden" name="enabled" value="{{ $passkeysDisabled ? '1' : '0' }}">
                    <label class="block space-y-2">
                        <span>Mật khẩu quản trị hiện tại</span>
                        <x-filament::input.wrapper>
                            <x-filament::input type="password" name="confirmation_password" autocomplete="current-password" required />
                        </x-filament::input.wrapper>
                    </label>
                    <x-filament::button type="submit" :color="$passkeysEnabled ? 'gray' : 'primary'" :disabled="$passkeysEnabled && ! $passkeySession">{{ $passkeysEnabled ? 'Tắt passkey' : 'Bật passkey' }}</x-filament::button>
                    @if ($passkeysEnabled)
                        <p class="admin-security-muted">Để tắt, hãy xác minh bằng passkey trong vòng 5 phút và nhập mật khẩu. Bạn vẫn có thể đăng nhập bằng mật khẩu.</p>
                    @endif
                    <p role="status" aria-live="polite" data-passkey-status class="admin-security-status"></p>
                </form>
            @else
                <div>
                    <x-filament::button tag="a" href="#register-passkey">Bật passkey</x-filament::button>
                    <p class="admin-security-muted">Đăng ký passkey đầu tiên để bật. Bạn có thể bỏ qua và tiếp tục dùng mật khẩu.</p>
                </div>
            @endif
            <div class="admin-security-row admin-security-divider">
                <div>
                    <strong>Mật khẩu</strong>
                    <p class="admin-security-muted">Luôn có thể đăng nhập bằng mật khẩu, kể cả khi đã bật passkey.</p>
                </div>
                <span class="admin-security-badge" data-active="true">Khả dụng</span>
            </div>
            <div class="admin-security-row admin-security-divider">
                <div>
                    <strong>Cloudflare Access</strong>
                    <p class="admin-security-muted">Lớp bảo vệ trước khi truy cập admin, được quản lý tại Cloudflare Zero Trust.</p>
                </div>
                <span class="admin-security-badge" data-active="{{ $accessEnabled === true ? 'true' : 'false' }}">{{ $accessEnabled === true ? 'Đang bật' : ($accessEnabled === false ? 'Đang tắt' : 'Chưa xác minh') }}</span>
            </div>
            @if ($accessManageable && $accessEnabled !== null)
                <form data-admin-passkey="access" action="{{ route('filament.admin.passkeys.cloudflare-access') }}" method="post" class="admin-security-form">
                    @csrf
                    <input type="hidden" name="enabled" value="{{ $accessEnabled ? '0' : '1' }}">
                    <label class="block space-y-2">
                        <span>Mật khẩu quản trị hiện tại</span>
                        <x-filament::input.wrapper>
                            <x-filament::input type="password" name="confirmation_password" autocomplete="current-password" required />
                        </x-filament::input.wrapper>
                    </label>
                    <x-filament::button type="submit" :color="$accessEnabled ? 'gray' : 'primary'" :disabled="! $passkeySession || ! $passkeysEnabled">{{ $accessEnabled ? 'Tắt Cloudflare Access' : 'Bật Cloudflare Access' }}</x-filament::button>
                    <p class="admin-security-muted">Yêu cầu phiên passkey trong vòng 5 phút. Thay đổi này áp dụng cho toàn bộ khu vực quản trị.</p>
                    <p role="status" aria-live="polite" data-passkey-status class="admin-security-status"></p>
                </form>
            @else
                <p class="admin-security-muted">{{ $accessManageable ? 'Không thể xác minh trạng thái từ Cloudflare. Không thực hiện thay đổi.' : 'Chưa cấu hình quyền API quản lý Access cho tài khoản này.' }}</p>
            @endif
            <div>
                <x-filament::button tag="a" href="https://one.dash.cloudflare.com/" target="_blank" rel="noopener noreferrer" color="gray">Mở Cloudflare Zero Trust</x-filament::button>
            </div>
        </div>
    </x-filament::section>

    <x-filament::section>
        <x-slot name="heading">Thêm passkey</x-slot>
        <x-slot name="description">Dùng Windows Hello, Face ID, Touch ID, trình quản lý passkey của Chrome hoặc Android, hoặc khóa bảo mật. Trình duyệt sẽ mở hộp thoại xác thực của thiết bị.</x-slot>

        <form id="register-passkey" data-admin-passkey="register"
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
            <p role="status" aria-live="polite" data-passkey-status class="admin-security-status"></p>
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
                            <p class="admin-security-muted">Ngày tạo {{ $passkey->created_at?->timezone('Asia/Ho_Chi_Minh')->format('d/m/Y') }} · Dùng lần cuối {{ $passkey->last_used_at?->timezone('Asia/Ho_Chi_Minh')->format('H:i d/m/Y') ?? 'Chưa sử dụng' }}</p>
                            <label class="block space-y-2">
                                <span>Mật khẩu quản trị hiện tại</span>
                                <x-filament::input.wrapper>
                                    <x-filament::input type="password" name="confirmation_password" autocomplete="current-password" required />
                                </x-filament::input.wrapper>
                            </label>
                            <div class="flex flex-wrap gap-3">
                                <x-filament::button type="submit" color="gray">Đổi tên</x-filament::button>
                                <x-filament::button type="submit" color="danger" data-revoke :disabled="$passkeysEnabled && $passkeys->count() <= 1">Thu hồi</x-filament::button>
                            </div>
                            @if ($passkeysEnabled && $passkeys->count() <= 1)
                                <p class="admin-security-muted">Tắt passkey trước khi thu hồi khóa cuối cùng. Bạn vẫn có thể đăng nhập bằng mật khẩu.</p>
                            @endif
                            <p role="status" aria-live="polite" data-passkey-status class="admin-security-status"></p>
                        </form>
                    </li>
                @endforeach
            </ul>
        </x-filament::section>
    @endif
</x-filament-panels::page>
