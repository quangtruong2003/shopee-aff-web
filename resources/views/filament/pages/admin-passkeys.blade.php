<x-filament-panels::page>
    <div class="admin-security-settings admin-security-cockpit">
        <x-filament::section class="admin-security-primary">
            <div class="admin-security-panel-heading admin-security-feature-heading">
                <div class="admin-security-feature-title">
                    <span class="admin-security-icon"><x-filament::icon icon="heroicon-o-key" /></span>
                    <h2>Passkey</h2>
                    <span class="admin-security-badge" data-active="{{ $passkeysEnabled ? 'true' : 'false' }}">
                        {{ $passkeysEnabled ? 'Đang bật' : ($passkeys->isEmpty() ? 'Chưa thiết lập' : 'Đang tắt') }}
                    </span>
                </div>
                <p class="admin-security-muted">Đăng nhập bằng vân tay, khuôn mặt, PIN thiết bị hoặc khóa bảo mật.</p>
            </div>

            @if ($passkeys->isEmpty())
                <div class="admin-security-empty">
                    <div class="admin-security-task-copy">
                        <h3>Tạo passkey đầu tiên</h3>
                        <p class="admin-security-muted">Xác nhận mật khẩu, sau đó chọn nơi lưu passkey trong hộp thoại của thiết bị.</p>
                    </div>
                    <x-filament::button type="button" icon="heroicon-o-plus" data-passkey-open="add-passkey" aria-haspopup="dialog">
                        Thêm passkey
                    </x-filament::button>
                </div>
            @else
                <div class="admin-security-row admin-security-list-heading">
                    <h3>Passkey đã đăng ký <span class="admin-security-count">{{ $passkeys->count() }}</span></h3>
                    <x-filament::button type="button" icon="heroicon-o-plus" data-passkey-open="add-passkey" aria-haspopup="dialog">
                        Thêm passkey
                    </x-filament::button>
                </div>

                @php($lastActivePasskey = $passkeysEnabled && $passkeys->count() === 1)

                <ul class="admin-security-keys" role="list">
                    @foreach ($passkeys as $passkey)
                        @php($currentPasskey = $currentPasskeyId === $passkey->id)
                        <li class="admin-security-key">
                            <div class="admin-security-identity">
                                <span class="admin-security-key-icon"><x-filament::icon icon="heroicon-o-key" /></span>
                                <div>
                                    <h4>{{ $passkey->name }}</h4>
                                    @if ($currentPasskey)
                                        <span class="admin-security-session-label">Dùng cho phiên này</span>
                                    @endif
                                    <dl class="admin-security-key-dates">
                                        <div>
                                            <dt>Ngày tạo</dt>
                                            <dd>{{ $passkey->created_at?->timezone('Asia/Ho_Chi_Minh')->format('d/m/Y') }}</dd>
                                        </div>
                                        <div>
                                            <dt>Dùng gần nhất</dt>
                                            <dd>{{ $passkey->last_used_at?->timezone('Asia/Ho_Chi_Minh')->format('H:i d/m/Y') ?? 'Chưa sử dụng' }}</dd>
                                        </div>
                                    </dl>
                                </div>
                            </div>
                            <div class="admin-security-actions">
                                <x-filament::button type="button" color="gray" outlined
                                    icon="heroicon-o-pencil" data-passkey-open="rename-passkey-{{ $passkey->id }}" aria-haspopup="dialog">
                                    Đổi tên
                                </x-filament::button>
                                <x-filament::button type="button" color="danger" outlined
                                    icon="heroicon-o-trash" data-passkey-open="delete-passkey-{{ $passkey->id }}" aria-haspopup="dialog"
                                    :disabled="$lastActivePasskey">
                                    Xóa
                                </x-filament::button>
                            </div>
                            @include('filament.pages.partials.admin-passkey-dialog', [
                                'id' => 'rename-passkey-'.$passkey->id,
                                'title' => 'Đổi tên passkey',
                                'mode' => 'rename',
                                'action' => route('filament.admin.passkeys.rename', $passkey->id),
                                'submitLabel' => 'Lưu tên mới',
                                'name' => $passkey->name,
                            ])
                            @unless ($lastActivePasskey)
                                @include('filament.pages.partials.admin-passkey-dialog', [
                                    'id' => 'delete-passkey-'.$passkey->id,
                                    'title' => 'Xóa passkey',
                                    'description' => 'Passkey “'.$passkey->name.'” sẽ mất quyền đăng nhập. Các phiên dùng khóa này sẽ kết thúc.'
                                        .($currentPasskey ? ' Bạn sẽ được đưa về trang đăng nhập.' : ''),
                                    'mode' => 'revoke',
                                    'action' => route('filament.admin.passkeys.revoke', $passkey->id),
                                    'submitLabel' => 'Xóa passkey',
                                    'danger' => true,
                                    'hardRedirect' => $currentPasskey,
                                ])
                            @endunless
                        </li>
                    @endforeach
                </ul>

                @if ($lastActivePasskey)
                    <p class="admin-security-guide">
                        Đây là passkey đang bật cuối cùng. Hãy thêm một passkey dự phòng hoặc tắt đăng nhập bằng passkey trước khi xóa.
                    </p>
                @endif

                <div class="admin-security-policy space-y-3">
                    <div class="admin-security-row">
                        <div>
                            <h3>Đăng nhập bằng passkey</h3>
                            <p class="admin-security-muted">
                                {{ $passkeysEnabled ? 'Sau khi nhập email, chọn “Đăng nhập bằng passkey” để mở xác minh trên thiết bị.' : 'Các passkey đã lưu đang tắt. Dùng mật khẩu hoặc bật lại passkey.' }}
                            </p>
                        </div>
                        @if (! $passkeysEnabled || $recentPasskey)
                            <x-filament::button type="button" color="gray" outlined data-passkey-open="passkey-policy" aria-haspopup="dialog">
                                {{ $passkeysEnabled ? 'Tắt passkey' : 'Bật passkey' }}
                            </x-filament::button>
                        @else
                            <form action="{{ route('filament.admin.auth.logout') }}" method="post">
                                @csrf
                                <x-filament::button type="submit" color="gray" outlined>Đăng xuất để xác minh lại</x-filament::button>
                            </form>
                        @endif
                    </div>
                    @if ($passkeysEnabled && ! $recentPasskey)
                        <p class="admin-security-muted">Để tắt passkey, đăng xuất và xác minh lại bằng passkey trong vòng 5 phút trước khi thay đổi.</p>
                    @endif
                </div>
            @endif
        </x-filament::section>

        <div class="admin-security-secondary">
            <x-filament::section class="admin-security-access" heading="Cloudflare Access" icon="heroicon-o-shield-check">
                <div class="admin-security-form">
                    <div class="admin-security-access-summary">
                        <span class="admin-security-badge" data-active="{{ $accessEnabled === true ? 'true' : 'false' }}">
                            {{ $accessEnabled === true ? 'Đang bật' : ($accessEnabled === false ? 'Đang tắt' : 'Chưa xác minh') }}
                        </span>
                        <p class="admin-security-muted">Xác minh quyền truy cập trước khi vào toàn bộ khu vực quản trị.</p>
                    </div>
                    @if ($accessManageable && $accessEnabled !== null && (! $recentPasskey || ! $passkeysEnabled))
                        <p class="admin-security-muted">Xác minh bằng passkey trong vòng 5 phút trước khi thay đổi Cloudflare Access.</p>
                    @endif
                    <div class="admin-security-actions">
                        @if ($accessManageable && $accessEnabled !== null && $recentPasskey && $passkeysEnabled)
                            <x-filament::button type="button" color="gray" outlined data-passkey-open="access-policy" aria-haspopup="dialog">
                                {{ $accessEnabled ? 'Tắt Cloudflare Access' : 'Bật Cloudflare Access' }}
                            </x-filament::button>
                        @endif
                        <x-filament::button tag="a" href="https://one.dash.cloudflare.com/" target="_blank"
                            rel="noopener noreferrer" color="gray" outlined icon="heroicon-o-arrow-top-right-on-square">
                            Mở Cloudflare Zero Trust
                        </x-filament::button>
                    </div>
                </div>
            </x-filament::section>

            <x-filament::section class="admin-security-password" heading="Mật khẩu" icon="heroicon-o-lock-closed">
                <p class="admin-security-muted">Nhập mật khẩu sau bước email. Nếu đang xác minh bằng passkey, chọn “Thử cách khác” để quay lại.</p>
            </x-filament::section>
        </div>
    </div>

    @include('filament.pages.partials.admin-passkey-dialog', [
        'id' => 'add-passkey',
        'title' => 'Thêm passkey',
        'description' => 'Đặt tên để dễ nhận ra passkey. Sau khi xác nhận mật khẩu, thiết bị sẽ hỏi nơi lưu khóa.',
        'mode' => 'register',
        'optionsUrl' => route('filament.admin.passkeys.registration-options'),
        'action' => route('filament.admin.passkeys.register'),
        'submitLabel' => 'Tạo passkey',
        'name' => '',
    ])

    @if ($passkeys->isNotEmpty() && (! $passkeysEnabled || $recentPasskey))
        @include('filament.pages.partials.admin-passkey-dialog', [
            'id' => 'passkey-policy',
            'title' => $passkeysEnabled ? 'Tắt đăng nhập bằng passkey' : 'Bật đăng nhập bằng passkey',
            'description' => $passkeysEnabled
                ? 'Các passkey đã lưu sẽ tạm ngừng hoạt động. Các phiên dùng passkey sẽ kết thúc, kể cả phiên này.'
                : 'Các passkey đã lưu có thể sử dụng lại. Sau bước email, chọn “Đăng nhập bằng passkey” để xác minh.',
            'mode' => 'status',
            'action' => route('filament.admin.passkeys.status'),
            'submitLabel' => $passkeysEnabled ? 'Tắt passkey' : 'Bật passkey',
            'enabled' => ! $passkeysEnabled,
            'danger' => $passkeysEnabled,
            'hardRedirect' => $passkeysEnabled,
        ])
    @endif

    @if ($accessManageable && $accessEnabled !== null && $recentPasskey && $passkeysEnabled)
        @include('filament.pages.partials.admin-passkey-dialog', [
            'id' => 'access-policy',
            'title' => $accessEnabled ? 'Tắt Cloudflare Access' : 'Bật Cloudflare Access',
            'description' => 'Thay đổi này áp dụng cho toàn bộ khu vực quản trị.',
            'mode' => 'access',
            'action' => route('filament.admin.passkeys.cloudflare-access'),
            'submitLabel' => $accessEnabled ? 'Tắt Cloudflare Access' : 'Bật Cloudflare Access',
            'enabled' => ! $accessEnabled,
            'danger' => $accessEnabled,
        ])
    @endif
</x-filament-panels::page>
