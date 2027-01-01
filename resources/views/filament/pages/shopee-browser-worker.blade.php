<x-filament-panels::page>
    <div
        class="admin-worker-page admin-worker-inspector min-w-0"
        x-data="{
            copiedKey: null,
            copyStatus: '',
            copyTimer: null,
            async copyValue(key, value, label) {
                const text = String(value ?? '');
                if (!text) {
                    return;
                }
                let ok = false;
                if (navigator.clipboard && window.isSecureContext) {
                    try {
                        await navigator.clipboard.writeText(text);
                        ok = true;
                    } catch {}
                }
                if (!ok) {
                    const ta = document.createElement('textarea');
                    ta.value = text;
                    ta.setAttribute('readonly', '');
                    ta.style.position = 'fixed';
                    ta.style.opacity = '0';
                    ta.style.pointerEvents = 'none';
                    document.body.appendChild(ta);
                    ta.select();
                    try {
                        ok = document.execCommand('copy');
                    } catch {
                        ok = false;
                    }
                    ta.remove();
                }
                this.copiedKey = ok ? key : null;
                this.copyStatus = ok ? ('Đã sao chép ' + label) : ('Không thể tự sao chép ' + label);
                clearTimeout(this.copyTimer);
                this.copyTimer = setTimeout(() => {
                    this.copiedKey = null;
                }, 2000);
            },
        }"
    >
        <span class="fi-sr-only" role="status" aria-live="polite" x-text="copyStatus"></span>

        {{-- Shopee connection inspector: current session, the next task, then supporting controls. --}}
        @php
            $portal = $this->portalCookieSummary;
            $activeAccount = $this->activeAffiliateAccount;
            $qrPrimary = ! $portal['configured'] || in_array($portal['status'], ['cookie_expired', 'needs_login', 'account_mismatch'], true);
            $portalStatusLabel = match ($portal['status']) {
                'ready' => 'Cookie sẵn sàng',
                'unverified' => 'Cookie chưa xác minh',
                'error' => 'Có lỗi tạm thời',
                'verification_required' => 'Shopee yêu cầu xác thực',
                'rate_limited' => 'Tạm giới hạn tần suất (429)',
                'cookie_expired' => 'Cookie đã hết hạn',
                'needs_login' => 'Phiên cần đăng nhập lại',
                default => $portal['status_label'],
            };
            $portalNextStep = match ($portal['status']) {
                'ready' => 'Phiên đã được xác minh. Chỉ kiểm tra lại khi cần.',
                'cookie_expired' => 'Đăng nhập lại bằng QR. Không quét được thì nhập Cookie mới.',
                'needs_login' => 'Kiểm tra tự động phát hiện phiên hết hạn. Đăng nhập lại bằng QR hoặc Cookie mới.',
                'account_mismatch' => 'Đăng nhập đúng tài khoản Affiliate đang hoạt động.',
                'verification_required' => 'Hoàn tất yêu cầu xác thực của Shopee trước khi thử lại.',
                'rate_limited' => 'Chờ hết thời gian giới hạn trước khi thử lại.',
                'unverified' => 'Làm mới phiên để xác minh Cookie đã lưu.',
                'error' => 'Kiểm tra thông báo lỗi rồi thử làm mới phiên khi cần.',
                default => 'Quét QR và xác nhận trên ứng dụng Shopee.',
            };
            $workerConnectionLabels = [
                'ready' => 'Đã kết nối',
                'display_required' => 'Màn hình LG chưa sẵn sàng',
                'idle' => 'Chưa kết nối',
                'login_required' => 'Chờ đăng nhập Shopee',
                'account_mismatch' => 'Sai tài khoản Affiliate',
                'unsupported_form' => 'Giao diện Shopee chưa tương thích',
                'operator_required' => 'Cần kiểm tra lại phiên Shopee',
                'busy' => 'Đang xử lý',
                'verifying' => 'Đang xác minh link',
                'diagnostic_failed' => 'Không xác minh được link kiểm thử',
                'connecting' => 'Đang kết nối',
                'offline' => 'Chưa kết nối',
                'not_configured' => 'Chưa kết nối',
            ];
            $formatWorkerTime = static fn (?string $iso): string => filled($iso)
                ? \Illuminate\Support\Carbon::parse($iso)->timezone('Asia/Ho_Chi_Minh')->format('d/m/Y H:i:s')
                : 'Chưa ghi nhận';
        @endphp
        <x-filament::section icon="heroicon-o-key" icon-color="primary" class="admin-worker-setup-panel">
            <x-slot name="heading">Phiên Shopee</x-slot>

            <div class="admin-worker-panel-body min-w-0">
                <div class="admin-worker-task-grid">
                    <div class="admin-worker-portal-head admin-worker-task-session" data-worker-primary-task>
                        <div class="admin-worker-badges admin-worker-portal-status">
                            <x-filament::badge :color="$portal['status_color']">{{ $portalStatusLabel }}</x-filament::badge>
                            @if ($portal['cooldown_seconds'] > 0)
                                <x-filament::badge color="warning">Còn {{ $portal['cooldown_seconds'] }} giây</x-filament::badge>
                            @endif
                        </div>

                        @if ($portal['affiliate_id'])
                            <dl class="admin-worker-portal-identity" aria-label="Tài khoản từ Portal Cookie" data-worker-portal-identity>
                                <div>
                                    <dt>Affiliate ID</dt>
                                    <dd><bdi dir="ltr">{{ $portal['affiliate_id'] }}</bdi></dd>
                                </div>
                                @if ($portal['user_name'])
                                    <div>
                                        <dt>Tên</dt>
                                        <dd dir="auto">{{ $portal['user_name'] }}</dd>
                                    </div>
                                @endif
                            </dl>
                        @endif
                        <p class="admin-worker-next-step">{{ $portalNextStep }}</p>

                        <div class="admin-worker-actions admin-worker-session-actions">
                            @if ($qrPrimary)
                                <x-filament::button
                                    type="button"
                                    size="sm"
                                    color="primary"
                                    icon="heroicon-o-qr-code"
                                    aria-label="{{ $portal['configured'] ? 'Quét lại QR để đăng nhập Shopee' : 'Quét mã QR để đăng nhập Shopee' }}"
                                    wire:click="startPortalQrLogin"
                                    wire:loading.attr="disabled"
                                    wire:target="startPortalQrLogin,refreshPortalCookie,savePortalCookie,clearPortalCookie"
                                >
                                    {{ $portal['configured'] ? 'Quét lại QR' : 'Quét mã QR' }}
                                </x-filament::button>
                            @else
                                <x-filament::button
                                    type="button"
                                    size="sm"
                                    color="primary"
                                    icon="heroicon-o-arrow-path"
                                    wire:click="refreshPortalCookie(false)"
                                    wire:loading.attr="disabled"
                                    wire:target="startPortalQrLogin,refreshPortalCookie,savePortalCookie,clearPortalCookie"
                                >
                                    Làm mới phiên
                                </x-filament::button>
                            @endif
                        </div>
                    </div>

                    <div class="admin-worker-intro admin-worker-task-commission" data-worker-commission-task>
                        <h2 class="admin-worker-task-heading">
                            <x-filament::icon icon="heroicon-o-calculator" aria-hidden="true" />
                            Hoa hồng sản phẩm
                        </h2>
                        <div class="admin-worker-actions">
                            <x-filament::button tag="a" size="sm" color="gray" outlined :href="\App\Filament\Pages\ShopeeCommissionCheck::getUrl()" icon="heroicon-o-arrow-right" icon-position="after">
                                Kiểm tra hoa hồng
                            </x-filament::button>
                        </div>
                        <p class="admin-worker-task-description">Xem giá và hoa hồng theo tài khoản, không tạo link.</p>
                    </div>
                </div>

                <dl class="admin-worker-connection-context" aria-label="Trạng thái tài khoản và Worker" data-worker-connection-context>
                    <div>
                        <dt>Tài khoản tạo link</dt>
                        <dd>
                            @if ($activeAccount)
                                <span>{{ $activeAccount->name }}</span>
                                <small class="admin-worker-masked-id">ID ••••{{ substr((string) $activeAccount->affiliate_id, -4) }}</small>
                            @else
                                <x-filament::badge color="warning">Chưa kích hoạt tài khoản Affiliate</x-filament::badge>
                            @endif
                        </dd>
                    </div>
                    <div>
                        <dt>Worker (tùy chọn)</dt>
                        <dd>
                            <x-filament::badge :color="$connectionStatus === 'ready' ? 'success' : 'gray'">{{ $workerConnectionLabels[$connectionStatus] ?? 'Chưa sẵn sàng' }}</x-filament::badge>
                            <small>{{ $this->active() ? 'Đang bật tạo short link' : 'Chưa bật tạo short link' }}</small>
                        </dd>
                    </div>
                </dl>

                @if ($portalQrImageDataUri || ($portalQrStatus !== 'idle' && $portalQrMessage))
                    <div
                        @if ($this->shouldPollPortalQr()) wire:poll.2s.keep-alive="pollPortalQrLogin" @endif
                        class="flex min-w-0 flex-col gap-4 rounded-xl border border-primary-300/70 bg-primary-50/70 p-4 sm:flex-row sm:items-center dark:border-primary-500/40 dark:bg-primary-500/10"
                    >
                        @if ($portalQrImageDataUri)
                            <div class="shrink-0 self-center rounded-xl border border-gray-200 bg-white p-2 shadow-sm dark:border-white/15">
                                <img
                                    src="{{ $portalQrImageDataUri }}"
                                    alt="Mã QR đăng nhập Shopee"
                                    class="h-44 w-44 object-contain"
                                />
                            </div>
                        @endif
                        <div class="min-w-0 flex-1 space-y-2">
                            <div class="flex min-w-0 flex-wrap items-center gap-2">
                                <p class="text-sm font-semibold text-gray-950 dark:text-white">
                                    Đăng nhập Shopee tự động lấy Cookie
                                </p>
                                @php
                                    $qrBadge = match ($portalQrStatus) {
                                        'NEW', 'POLLING' => ['Chờ quét mã QR', 'info'],
                                        'SCANNED' => ['Đã quét — bấm Xác nhận trên app Shopee', 'warning'],
                                        'EXPIRED' => ['Mã QR hết hạn', 'warning'],
                                        'CANCELED' => ['Đã hủy trên điện thoại', 'gray'],
                                        default => ['Chưa hoàn tất', 'danger'],
                                    };
                                @endphp
                                <x-filament::badge :color="$qrBadge[1]">{{ $qrBadge[0] }}</x-filament::badge>
                            </div>
                            <p class="text-sm text-gray-700 dark:text-gray-200">
                                {{ $portalQrMessage }}
                            </p>
                            <p class="text-xs text-gray-500 dark:text-gray-400">
                                Sau khi bấm Xác nhận trên ứng dụng Shopee, hệ thống tự động thu thập Cookie, mã hóa AES-256, xác minh Affiliate ID và chạy kiểm thử tạo short link mà không cần sao chép thủ công.
                            </p>
                            <div class="flex min-w-0 flex-wrap items-center gap-2 pt-1">
                                <x-filament::button
                                    type="button"
                                    size="xs"
                                    color="primary"
                                    icon="heroicon-o-arrow-path"
                                    wire:click="startPortalQrLogin"
                                    wire:loading.attr="disabled"
                                    wire:target="startPortalQrLogin"
                                >
                                    Tạo mã QR mới
                                </x-filament::button>
                                <x-filament::button
                                    type="button"
                                    size="xs"
                                    color="gray"
                                    icon="heroicon-o-x-mark"
                                    wire:click="cancelPortalQrLogin"
                                >
                                    Đóng
                                </x-filament::button>
                            </div>
                        </div>
                    </div>
                @endif

                @if ($portal['last_error_message'])
                    <div class="min-w-0 break-words rounded-xl border {{ $portal['status'] === 'verification_required' || $portal['status'] === 'rate_limited' ? 'border-amber-300/70 bg-amber-50 text-amber-900 dark:border-amber-500/40 dark:bg-amber-500/10 dark:text-amber-200' : 'border-danger-300/70 bg-danger-50 text-danger-900 dark:border-danger-500/40 dark:bg-danger-500/10 dark:text-danger-200' }} p-3 text-sm" role="alert">
                        <div class="font-semibold">
                            @if ($portal['last_error_code'])
                                Mã trạng thái: <code>{{ $portal['last_error_code'] }}</code> —
                            @endif
                            {{ $portal['last_error_message'] }}
                        </div>
                        @if ($portal['status'] === 'verification_required')
                            <p class="mt-1 text-xs opacity-90">
                                Shopee đang yêu cầu xác thực. Hoàn tất yêu cầu xác thực trong Shopee trước khi thử lại. Các nguồn dự phòng đang bật có thể tiếp tục phục vụ tạo link theo thứ tự đã cấu hình; điều đó không xác nhận phiên Portal đã sẵn sàng.
                            </p>
                        @endif
                    </div>
                @endif

                @if ($portalDiagnosticLink)
                    <div class="flex min-w-0 flex-wrap items-center justify-between gap-2 rounded-xl border border-success-300/70 bg-success-50 p-3 text-sm text-success-900 dark:border-success-500/40 dark:bg-success-500/10 dark:text-success-200">
                        <div class="min-w-0 flex-1">
                            <span class="font-semibold">Link kiểm thử đã xác minh 3xx:</span>
                            <a href="{{ $portalDiagnosticLink }}" target="_blank" rel="noopener noreferrer" class="ml-1 break-all underline">{{ $portalDiagnosticLink }}</a>
                        </div>
                        <x-filament::button
                            type="button"
                            size="xs"
                            color="success"
                            icon="heroicon-o-clipboard-document"
                            class="admin-worker-clipboard-action"
                            aria-label="Sao chép link kiểm thử"
                            x-on:click="copyValue('portal-diag', @js($portalDiagnosticLink), 'link kiểm thử')"
                        >
                            <span x-text="copiedKey === 'portal-diag' ? 'Đã chép' : 'Sao chép'">Sao chép</span>
                        </x-filament::button>
                    </div>
                @endif

                @if ($portal['configured'])
                    <div class="admin-worker-secondary-actions">
                        <p class="admin-worker-task-kicker">Tác vụ phiên khác</p>
                        <div class="admin-worker-actions flex min-w-0 flex-wrap items-center gap-2">
                            @if ($qrPrimary)
                                <x-filament::button
                                    type="button"
                                    size="sm"
                                    color="gray"
                                    icon="heroicon-o-arrow-path"
                                    wire:click="refreshPortalCookie(false)"
                                    wire:loading.attr="disabled"
                                    wire:target="startPortalQrLogin,refreshPortalCookie,savePortalCookie,clearPortalCookie"
                                >
                                    Làm mới phiên
                                </x-filament::button>
                            @else
                                <x-filament::button
                                    type="button"
                                    size="sm"
                                    color="gray"
                                    icon="heroicon-o-qr-code"
                                    wire:click="startPortalQrLogin"
                                    wire:loading.attr="disabled"
                                    wire:target="startPortalQrLogin,refreshPortalCookie,savePortalCookie,clearPortalCookie"
                                >
                                    {{ $portal['configured'] ? 'Đăng nhập lại (Quét QR)' : 'Đăng nhập Shopee (Quét QR)' }}
                                </x-filament::button>
                            @endif
                        <x-filament::button
                            type="button"
                            size="sm"
                            color="gray"
                            icon="heroicon-o-beaker"
                            wire:click="refreshPortalCookie(true)"
                            wire:loading.attr="disabled"
                            wire:target="startPortalQrLogin,refreshPortalCookie,savePortalCookie,clearPortalCookie"
                        >
                            Làm mới &amp; Tạo link thử
                        </x-filament::button>
                        <x-filament::button
                            type="button"
                            size="sm"
                            color="danger"
                            icon="heroicon-o-trash"
                            wire:click="clearPortalCookie"
                            wire:confirm="Xóa Cookie Shopee Affiliate đang lưu mã hóa?"
                            wire:loading.attr="disabled"
                            wire:target="startPortalQrLogin,refreshPortalCookie,savePortalCookie,clearPortalCookie"
                        >
                            Xóa Cookie
                        </x-filament::button>
                        </div>
                    </div>
                @endif

                {{-- Historical session facts and the manual fallback are distinct native disclosures. --}}
                <div class="admin-worker-session-details min-w-0 space-y-2">
                    <details class="admin-worker-disclosure min-w-0 rounded-xl border border-gray-200 bg-white p-3 dark:border-white/10 dark:bg-gray-900" data-worker-session-details>
                        <summary class="admin-worker-disclosure__summary">
                            <h3 class="admin-worker-summary-heading">Phiên Cookie Shopee Affiliate<x-filament::icon icon="heroicon-o-chevron-down" class="admin-worker-chevron" aria-hidden="true" /></h3>
                        </summary>
                        <div class="admin-worker-disclosure__body">
                            <p class="text-xs text-gray-500 dark:text-gray-400">Cập nhật: {{ $formatWorkerTime($portal['last_refreshed_at'] ?? $portal['updated_at']) }}</p>

                    <dl class="admin-worker-timestamps grid min-w-0 gap-2 sm:grid-cols-3">
                        <div class="admin-worker-timestamp-item min-w-0 rounded-lg bg-gray-50 px-3 py-2 text-xs dark:bg-white/5">
                            <dt class="text-gray-500 dark:text-gray-400">Kiểm tra gần nhất</dt>
                            <dd class="mt-0.5 font-medium text-gray-950 dark:text-white">{{ $formatWorkerTime($portal['last_checked_at']) }}</dd>
                        </div>
                        <div class="admin-worker-timestamp-item min-w-0 rounded-lg bg-gray-50 px-3 py-2 text-xs dark:bg-white/5">
                            <dt class="text-gray-500 dark:text-gray-400">Làm mới gần nhất</dt>
                            <dd class="mt-0.5 font-medium text-gray-950 dark:text-white">{{ $formatWorkerTime($portal['last_refreshed_at']) }}</dd>
                        </div>
                        <div class="admin-worker-timestamp-item min-w-0 rounded-lg bg-gray-50 px-3 py-2 text-xs dark:bg-white/5">
                            <dt class="text-gray-500 dark:text-gray-400">Tạo link thành công</dt>
                            <dd class="mt-0.5 font-medium text-gray-950 dark:text-white">{{ $formatWorkerTime($portal['last_success_at']) }}</dd>
                        </div>
                    </dl>

                    @if (count($portal['cookie_names']) > 0)
                        <div class="admin-worker-cookie-list min-w-0 break-words rounded-lg bg-gray-50 px-3 py-2 text-xs text-gray-600 dark:bg-white/5 dark:text-gray-300">
                            <span class="font-medium">Cookie đang lưu (đã mã hóa):</span>
                            <span class="ml-1 break-all font-mono">{{ implode(', ', array_slice($portal['cookie_names'], 0, 12)) }}@if (count($portal['cookie_names']) > 12) (+{{ count($portal['cookie_names']) - 12 }})@endif</span>
                        </div>
                    @endif

                        </div>
                    </details>

                    <details class="admin-worker-disclosure min-w-0 rounded-xl border border-gray-200 bg-white p-3 dark:border-white/10 dark:bg-gray-900" @if (filled($portalCookieInput) || $errors->has('portalCookieInput')) open @endif>
                        <summary class="admin-worker-disclosure__summary">
                            <span>Nhập Cookie thủ công (dự phòng)</span>
                            <x-filament::icon icon="heroicon-o-chevron-down" class="admin-worker-chevron" aria-hidden="true" />
                        </summary>
                        <div class="admin-worker-disclosure__body mt-3 min-w-0 space-y-2.5">
                            <p class="text-xs text-gray-600 dark:text-gray-300">Chỉ dùng khi không thể đăng nhập bằng QR.</p>
                            <label for="portal-cookie-input" class="admin-worker-task-description font-medium">Cookie Shopee Affiliate</label>
                            <textarea
                                id="portal-cookie-input"
                                wire:model="portalCookieInput"
                                rows="3"
                                autocomplete="off"
                                spellcheck="false"
                                placeholder="Dán chuỗi Cookie (SPC_EC=...; SPC_ST=...), lệnh cURL, hoặc JSON từ Cookie-Editor..."
                                class="block w-full min-w-0 rounded-lg border-gray-300 bg-white font-mono text-gray-950 shadow-sm focus:border-primary-500 focus:ring-primary-500 dark:border-white/15 dark:bg-gray-950 dark:text-white"
                            ></textarea>
                            <div class="admin-worker-actions flex min-w-0 flex-wrap items-center justify-end gap-2">
                                <x-filament::button
                                    type="button"
                                    size="xs"
                                    color="primary"
                                    icon="heroicon-o-shield-check"
                                    wire:click="savePortalCookie(false)"
                                    wire:loading.attr="disabled"
                                    wire:target="savePortalCookie,refreshPortalCookie"
                                >
                                    Lưu &amp; Xác minh
                                </x-filament::button>
                                <x-filament::button
                                    type="button"
                                    size="xs"
                                    color="success"
                                    icon="heroicon-o-bolt"
                                    wire:click="savePortalCookie(true)"
                                    wire:loading.attr="disabled"
                                    wire:target="savePortalCookie,refreshPortalCookie"
                                >
                                    Lưu &amp; Test tạo link
                                </x-filament::button>
                            </div>
                        </div>
                    </details>
                </div>

                {{-- Technical API endpoint & Bearer token details tucked into collapsible disclosure --}}
                <details
                    class="admin-worker-disclosure admin-worker-endpoint-details min-w-0 rounded-xl border border-gray-200 bg-white p-4 dark:border-white/10 dark:bg-gray-900"
                    data-worker-endpoint-details
                    @if ($generatedPortalApiToken) open @endif
                >
                    <summary class="admin-worker-disclosure__summary flex min-w-0 cursor-pointer flex-wrap items-center justify-between gap-2 select-none">
                        <span class="min-w-0 text-sm font-semibold text-gray-950 dark:text-white">
                            Endpoint API tạo Short Link (Tương thích Shopee)
                        </span>
                        <x-filament::badge :color="$portal['has_api_token'] ? 'success' : 'gray'">
                            {{ $portal['has_api_token'] ? 'Đã cấp Bearer Token' : 'Chưa bật Token' }}
                        </x-filament::badge>
                        <x-filament::icon icon="heroicon-o-chevron-down" class="admin-worker-chevron" aria-hidden="true" />
                    </summary>

                    <div class="admin-worker-disclosure__body mt-3 min-w-0 space-y-3">
                        <p class="text-xs text-gray-600 dark:text-gray-300">API Short Link trực tiếp bằng Cookie Shopee (Portal API)</p>
                        <div class="flex flex-wrap items-center gap-2">
                        @if (count($portal['cookie_names']) > 0)
                            <x-filament::badge color="gray">
                                {{ count($portal['cookie_names']) }} cookie đã mã hóa
                            </x-filament::badge>
                        @endif

                        @if ($portal['endpoint_used'])
                            <x-filament::badge color="info">
                                Endpoint: {{ $portal['endpoint_used'] }}
                            </x-filament::badge>
                        @endif
                        </div>
                        <div class="min-w-0 space-y-2 text-xs text-gray-600 dark:text-gray-300">
                            <div class="admin-worker-code-row flex min-w-0 items-center gap-2 rounded-lg bg-gray-50 px-2.5 py-1.5 dark:bg-white/5">
                                <div
                                    class="admin-worker-code-scroll min-w-0 flex-1 overflow-x-auto font-mono"
                                    data-admin-scroll="true"
                                    tabindex="0"
                                    role="region"
                                    aria-label="Đường dẫn API tạo Short Link"
                                >
                                    <code class="whitespace-nowrap">POST {{ $portal['api_endpoint_url'] }}</code>
                                </div>
                                <button type="button" class="admin-worker-copy-btn shrink-0 font-sans font-medium text-primary-600 hover:underline dark:text-primary-400" aria-label="Sao chép URL API tạo Short Link" x-on:click="copyValue('api-url', @js($portal['api_endpoint_url']), 'URL API')">
                                    <x-filament::icon icon="heroicon-o-document-duplicate" class="admin-worker-copy-icon" aria-hidden="true" />
                                    <span x-text="copiedKey === 'api-url' ? 'Đã chép' : 'Chép'">Chép</span>
                                </button>
                            </div>

                            <div class="admin-worker-code-row flex min-w-0 items-center gap-2 rounded-lg bg-gray-50 px-2.5 py-1.5 dark:bg-white/5">
                                <div
                                    class="admin-worker-code-scroll min-w-0 flex-1 overflow-x-auto font-mono"
                                    data-admin-scroll="true"
                                    tabindex="0"
                                    role="region"
                                    aria-label="Đường dẫn API làm mới phiên"
                                >
                                    <code class="whitespace-nowrap">POST {{ $portal['api_refresh_url'] }}</code>
                                </div>
                                <button type="button" class="admin-worker-copy-btn shrink-0 font-sans font-medium text-primary-600 hover:underline dark:text-primary-400" aria-label="Sao chép URL API làm mới phiên" x-on:click="copyValue('api-refresh-url', @js($portal['api_refresh_url']), 'URL Làm mới API')">
                                    <x-filament::icon icon="heroicon-o-document-duplicate" class="admin-worker-copy-icon" aria-hidden="true" />
                                    <span x-text="copiedKey === 'api-refresh-url' ? 'Đã chép' : 'Chép'">Chép</span>
                                </button>
                            </div>

                            <p class="break-words text-xs text-gray-500 dark:text-gray-400">
                                Gọi thẳng endpoint non-SAP của Shopee Affiliate (<code>/api/v3/link/conversion</code>, <code>/api/v1/link/gen_by_item</code>, <code>/api/v1/link/gen_by_custom</code>) và tự chuyển qua Chromium LG (<code>sz-sdk</code> cho <code>batchCustomLink</code>) khi gặp mã <code>90309999</code>. Hỗ trợ cả <code>linkParams</code> (<code>originalLink</code> + <code>advancedLinkParams.subId1..5</code>) lẫn <code>urls</code> + <code>sub_ids</code>.
                            </p>
                        </div>

                        @if ($generatedPortalApiToken)
                            <div class="min-w-0 rounded-lg border border-primary-300/70 bg-primary-50 p-2.5 text-xs text-primary-950 dark:border-primary-500/40 dark:bg-primary-500/10 dark:text-primary-100">
                                <div class="flex min-w-0 flex-wrap items-center justify-between gap-2">
                                    <span class="font-semibold">Bearer Token mới (chỉ hiển thị 1 lần):</span>
                                    <button type="button" class="admin-worker-copy-btn font-semibold text-primary-700 underline dark:text-primary-300" aria-label="Sao chép API Token" x-on:click="copyValue('api-token', @js($generatedPortalApiToken), 'API Token')">
                                        <span x-text="copiedKey === 'api-token' ? 'Đã chép' : 'Sao chép Token'">Sao chép Token</span>
                                    </button>
                                </div>
                                <code class="mt-1 block break-all">{{ $generatedPortalApiToken }}</code>
                            </div>
                        @endif

                        <div class="admin-worker-actions flex min-w-0 flex-wrap items-center gap-2 pt-1">
                            <x-filament::button
                                type="button"
                                size="xs"
                                color="primary"
                                icon="heroicon-o-key"
                                wire:click="rotatePortalApiToken"
                            >
                                {{ $portal['has_api_token'] ? 'Tạo lại Token mới' : 'Tạo API Token' }}
                            </x-filament::button>
                            @if ($portal['has_api_token'])
                                <x-filament::button
                                    type="button"
                                    size="xs"
                                    color="danger"
                                    icon="heroicon-o-no-symbol"
                                    wire:click="revokePortalApiToken"
                                    wire:confirm="Thu hồi Bearer Token hiện tại?"
                                >
                                    Thu hồi Token
                                </x-filament::button>
                            @endif
                        </div>
                    </div>
                </details>
            </div>
        </x-filament::section>

        {{-- 1. VPS 24/7 Server-side Shortlink Status --}}
        <x-filament::section icon="heroicon-o-server-stack" icon-color="success" class="admin-worker-vps-info">
            <x-slot name="heading">Chế độ link rút gọn VPS 24/7 (không cần Browser Worker)</x-slot>
            <x-slot name="description">Hệ thống tự động tạo link nội bộ <code>/go/{code}</code> chuyển hướng 302 trực tiếp tới <code>s.shopee.vn/an_redir</code>, giữ nguyên Affiliate ID và đầy đủ 5 vị trí Sub ID mà không cần mở máy tính hay chạy worker trình duyệt.</x-slot>

            <div class="min-w-0 space-y-3">
                <div class="admin-worker-badges flex min-w-0 flex-wrap items-center gap-2">
                    <x-filament::badge :color="$this->hasAlwaysAvailableFallback ? 'success' : 'warning'">{{ $this->hasAlwaysAvailableFallback ? 'Có bước dự phòng 24/7 đang bật' : 'Chưa bật bước dự phòng 24/7' }}</x-filament::badge>
                    <x-filament::badge color="info">/go/{code} → 302 s.shopee.vn/an_redir</x-filament::badge>
                    @if ($this->activeAffiliateAccount)
                        <x-filament::badge color="gray">
                            Affiliate ID đang khóa: {{ $this->activeAffiliateAccount->affiliate_id }} ({{ $this->activeAffiliateAccount->name }})
                        </x-filament::badge>
                    @else
                        <x-filament::badge color="warning">Chưa kích hoạt tài khoản Affiliate</x-filament::badge>
                    @endif
                </div>
                <p class="text-sm text-gray-600 dark:text-gray-300">
                    Nếu một nguồn không dùng được, hệ thống thử nguồn dự phòng kế tiếp đang bật theo <strong>Thứ tự ưu tiên &amp; Fallback</strong>. Trạng thái cấu hình dự phòng này không xác nhận phiên Shopee đang hoạt động.
                </p>
            </div>
        </x-filament::section>

        {{-- 2. Configurable Shortlink Fallback Priority Chain --}}
        <x-filament::section icon="heroicon-o-arrows-up-down" icon-color="primary" class="admin-worker-fallback">
            <x-slot name="heading">Thứ tự ưu tiên &amp; Fallback tạo link rút gọn</x-slot>
            <x-slot name="description">Sắp xếp thứ tự và bật/tắt từng nguồn tạo link cho Shopee Việt Nam. Hệ thống thử từ trên xuống dưới và dừng ở nguồn đầu tiên thành công.</x-slot>

            @php
                $fallbackRows = $this->fallbackChainRows;
                $totalFallbackRows = count($fallbackRows);
                $hasUnsavedFallback = $this->hasUnsavedFallbackChanges();
                $activeExecutionSteps = [];
                foreach ($fallbackRows as $activeRow) {
                    if (! $activeRow['enabled'] || $activeRow['shadowed_by']) {
                        continue;
                    }
                    $activeExecutionSteps[] = $activeRow['priority'].'. '.$activeRow['title'];
                }
            @endphp

            <div class="min-w-0 space-y-4">
                @if (count($activeExecutionSteps) > 0)
                    <div class="min-w-0 break-words rounded-xl border border-primary-200/80 bg-primary-50/70 px-3.5 py-2.5 text-xs text-primary-950 dark:border-primary-500/30 dark:bg-primary-500/10 dark:text-primary-100">
                        <span class="font-semibold">Thứ tự đang chạy thực tế:</span>
                        <span class="ml-1">{{ implode(' → ', $activeExecutionSteps) }}</span>
                    </div>
                @endif
                <div class="flex min-w-0 flex-wrap items-center justify-between gap-3">
                    <div class="admin-worker-badges flex min-w-0 flex-wrap items-center gap-2">
                        @if ($hasUnsavedFallback)
                            <x-filament::badge color="warning" icon="heroicon-o-exclamation-triangle">Có thay đổi chưa lưu</x-filament::badge>
                        @else
                            <x-filament::badge color="success" icon="heroicon-o-check-circle">Đang áp dụng</x-filament::badge>
                        @endif
                        @if (! $this->hasAlwaysAvailableFallback)
                            <x-filament::badge color="danger" icon="heroicon-o-shield-exclamation">Chế độ fail-closed (không có bước dự phòng 24/7)</x-filament::badge>
                        @endif
                    </div>

                    <div class="admin-worker-actions flex min-w-0 flex-wrap items-center gap-2">
                        <x-filament::button
                            type="button"
                            size="sm"
                            color="gray"
                            icon="heroicon-o-arrow-path"
                            wire:click="resetFallbackChainDefaults"
                            wire:loading.attr="disabled"
                            wire:target="resetFallbackChainDefaults,saveFallbackChain"
                        >
                            Khôi phục mặc định
                        </x-filament::button>
                        <x-filament::button
                            type="button"
                            size="sm"
                            color="primary"
                            icon="heroicon-o-check"
                            wire:click="saveFallbackChain"
                            wire:loading.attr="disabled"
                            wire:target="saveFallbackChain,resetFallbackChainDefaults"
                        >
                            Lưu thứ tự fallback
                        </x-filament::button>
                    </div>
                </div>

                @if (! $this->hasAlwaysAvailableFallback)
                    <div class="min-w-0 break-words rounded-xl border border-amber-300/70 bg-amber-50 p-3 text-sm text-amber-900 dark:border-amber-500/40 dark:bg-amber-500/10 dark:text-amber-200">
                        Bạn đang tắt cả <strong>Link nội bộ /go/{code}</strong> và <strong>Link an_redir trực tiếp</strong>. Nếu các nguồn phía trên (LG Worker / AddLiveTag) gặp captcha hoặc lỗi, hệ thống sẽ trả về lỗi 422 thay vì tạo link dự phòng.
                    </div>
                @endif

                <ol class="admin-worker-step-list min-w-0 space-y-3" aria-label="Danh sách thứ tự ưu tiên fallback tạo link rút gọn">
                    @foreach ($fallbackRows as $rowIndex => $row)
                        <li
                            wire:key="fallback-step-{{ $row['key'] }}"
                            class="admin-worker-step-item flex min-w-0 flex-col gap-3 rounded-xl border p-4 transition sm:flex-row sm:items-center sm:justify-between {{ $row['enabled'] ? 'border-gray-200 bg-white dark:border-white/10 dark:bg-gray-900' : 'border-dashed border-gray-200/80 bg-gray-50/70 opacity-75 dark:border-white/10 dark:bg-gray-950/40' }}"
                        >
                            <div class="flex min-w-0 flex-1 items-start gap-3">
                                <span class="inline-flex h-8 w-8 shrink-0 items-center justify-center rounded-lg text-xs font-bold tabular-nums {{ $row['enabled'] ? 'bg-primary-50 text-primary-700 ring-1 ring-inset ring-primary-600/20 dark:bg-primary-500/15 dark:text-primary-300 dark:ring-primary-400/30' : 'bg-gray-100 text-gray-500 dark:bg-white/5 dark:text-gray-400' }}">
                                    #{{ $row['priority'] }}
                                </span>
                                <div class="min-w-0 flex-1 space-y-1">
                                    <div class="admin-worker-badges flex min-w-0 flex-wrap items-center gap-2">
                                        <p class="min-w-0 break-words text-sm font-semibold text-gray-950 dark:text-white">{{ $row['title'] }}</p>
                                        <x-filament::badge color="gray">{{ $row['output_format'] }}</x-filament::badge>
                                        <x-filament::badge :color="$row['status_color']">{{ $row['status_label'] }}</x-filament::badge>
                                        @if (! $row['enabled'])
                                            <x-filament::badge color="gray">Đang tắt</x-filament::badge>
                                        @elseif ($row['shadowed_by'])
                                            <x-filament::badge color="warning">Đứng sau bước luôn sẵn sàng</x-filament::badge>
                                        @endif
                                    </div>
                                    <p class="break-words text-xs leading-relaxed text-gray-600 dark:text-gray-400">{{ $row['description'] }}</p>
                                    @if ($row['shadowed_by'])
                                        <p class="break-words text-xs text-amber-700 dark:text-amber-300">
                                            Lưu ý: Đứng sau <strong>{{ $row['shadowed_by'] }}</strong> (luôn thành công 24/7). Đưa mục này lên trên nếu muốn ưu tiên gọi trước.
                                        </p>
                                    @endif
                                </div>
                            </div>

                            <div class="admin-worker-actions flex min-w-0 shrink-0 flex-wrap items-center gap-2 sm:justify-end">
                                <x-filament::button
                                    type="button"
                                    size="xs"
                                    color="gray"
                                    icon="heroicon-o-arrow-up"
                                    :disabled="$rowIndex === 0"
                                    wire:click="moveFallbackStep('{{ $row['key'] }}', -1)"
                                    aria-label="Đưa {{ $row['title'] }} lên ưu tiên cao hơn"
                                >
                                    Lên
                                </x-filament::button>
                                <x-filament::button
                                    type="button"
                                    size="xs"
                                    color="gray"
                                    icon="heroicon-o-arrow-down"
                                    :disabled="$rowIndex === $totalFallbackRows - 1"
                                    wire:click="moveFallbackStep('{{ $row['key'] }}', 1)"
                                    aria-label="Đưa {{ $row['title'] }} xuống ưu tiên thấp hơn"
                                >
                                    Xuống
                                </x-filament::button>
                                <x-filament::button
                                    type="button"
                                    size="xs"
                                    :color="$row['enabled'] ? 'success' : 'gray'"
                                    :icon="$row['enabled'] ? 'heroicon-o-check-circle' : 'heroicon-o-pause-circle'"
                                    wire:click="toggleFallbackStep('{{ $row['key'] }}')"
                                    aria-pressed="{{ $row['enabled'] ? 'true' : 'false' }}"
                                >
                                    {{ $row['enabled'] ? 'Đang bật' : 'Đang tắt' }}
                                </x-filament::button>
                            </div>
                        </li>
                    @endforeach
                </ol>

                <p class="break-words text-xs text-gray-500 dark:text-gray-400">
                    Các nguồn chưa hỗ trợ rút gọn tự động: <strong>Shopee Affiliate Open API</strong> (hiện chỉ đồng bộ đơn hàng <code>conversionReport</code>) và <strong>Gán link thủ công</strong> (thực hiện từng bản ghi tại mục <em>Lịch sử đổi link</em>). Thay đổi trên chưa áp dụng cho đến khi bấm <strong>Lưu thứ tự fallback</strong>.
                </p>
            </div>
        </x-filament::section>

        {{-- 3. Optional Legacy Browser Worker Section --}}
        <x-filament::section collapsible :collapsed="! $this->isLegacySectionExpanded()">
            <x-slot name="heading">Kết nối Shopee Affiliate</x-slot>
            <x-slot name="description">Tùy chọn nâng cao (Legacy Browser Worker — không bắt buộc khi đã dùng chế độ VPS 24/7).</x-slot>
            <div @if ($this->shouldPollLegacyWorker()) wire:poll.5s.keep-alive="refreshConnection" @endif class="min-w-0 space-y-4">
                <div class="admin-worker-badges flex min-w-0 flex-wrap items-center gap-3">
                    <x-filament::badge :color="$connectionStatus === 'ready' ? 'success' : 'gray'">{{ $workerConnectionLabels[$connectionStatus] ?? 'Chưa sẵn sàng' }}</x-filament::badge>
                    <x-filament::badge :color="$this->active() ? 'success' : 'gray'">{{ $this->active() ? 'Đang bật tạo short link' : 'Chưa bật tạo short link' }}</x-filament::badge>
                </div>
                @if ($this->lgAvailable())
                    <p class="text-sm font-medium text-gray-900 dark:text-gray-100">Máy chủ xử lý: {{ $this->workerProvider() === 'lg' ? 'LG Termux' : 'Windows (đang chuyển sang LG)' }}</p>
                    <p class="text-sm text-gray-600 dark:text-gray-300">Chọn Kết nối trên LG. Sau đó mở Shopee ngay trong trình duyệt để đăng nhập nếu cần. Phiên được lưu riêng trên VPS; không cần AnyDesk hoặc bật máy Windows.</p>
                    @if ((int) session()->get('shopee_console_until', 0) >= now()->timestamp && in_array($connectionStatus, ['connecting', 'login_required', 'account_mismatch', 'operator_required', 'unsupported_form', 'display_required'], true))
                        <x-filament::button tag="a" href="/admin/shopee-worker-console" target="_blank" rel="noopener noreferrer" :spa-mode="false" icon="heroicon-o-arrow-top-right-on-square">Mở Shopee</x-filament::button>
                        <p class="text-sm text-gray-600 dark:text-gray-300">Giữ trang quản lý này mở để tự xác minh và kích hoạt short link sau khi đăng nhập.</p>
                    @endif
                @elseif ($launchUrl)
                    <x-filament::button tag="a" :href="$launchUrl" :spa-mode="false" icon="heroicon-o-arrow-top-right-on-square">Mở Shopee</x-filament::button>
                    <p class="text-sm text-gray-600 dark:text-gray-300">Cho phép mở ứng dụng nếu trình duyệt hỏi, sau đó đăng nhập Shopee. Mã kết nối có hiệu lực 5 phút.</p>
                @elseif ($connectionStatus !== 'ready')
                    <p class="text-sm text-gray-600 dark:text-gray-300">Chọn Kết nối rồi Mở Shopee trên máy Windows đã cài worker. Chỉ kết nối khi tài khoản được phép tự động hóa Custom Link. Hệ thống tự kiểm tra đúng Affiliate ID, sản phẩm và Sub ID trước khi bật tạo link.</p>
                @endif
                @if (in_array($connectionStatus, ['account_mismatch', 'unsupported_form', 'operator_required'], true))
                    <p class="text-sm text-gray-600 dark:text-gray-300">Kiểm tra tài khoản hoặc yêu cầu xác minh trong cửa sổ Shopee. Nếu vẫn chưa kết nối, đóng riêng cửa sổ worker rồi chọn Kết nối lại.</p>
                @endif
                @if ($connectionStatus === 'ready')
                    <p class="text-sm text-gray-600 dark:text-gray-300">Phiên Shopee đã được nhận diện. Hệ thống kiểm tra affiliate, sản phẩm và tracking trên mỗi short link. {{ $this->workerProvider() === 'lg' ? 'Có thể đóng tab đăng nhập và tắt máy Windows.' : 'Có thể thu nhỏ Chromium; không đóng cửa sổ worker.' }}</p>
                @endif
                @if ($diagnosticLink)
                    <a href="{{ $diagnosticLink }}" target="_blank" rel="noopener noreferrer" class="break-all text-sm text-primary-600 underline hover:text-primary-500 dark:text-primary-400 dark:hover:text-primary-300">{{ $diagnosticLink }}</a>
                @endif
            </div>
        </x-filament::section>
    </div>
</x-filament-panels::page>
