<x-filament-panels::page>
    <div
        class="space-y-6"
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

        {{-- 1. VPS 24/7 Server-side Shortlink Status --}}
        <x-filament::section icon="heroicon-o-server-stack" icon-color="success">
            <x-slot name="heading">Chế độ link rút gọn VPS 24/7 (không cần Browser Worker)</x-slot>
            <x-slot name="description">Hệ thống tự động tạo link nội bộ <code>/go/{code}</code> chuyển hướng 302 trực tiếp tới <code>s.shopee.vn/an_redir</code>, giữ nguyên Affiliate ID và đầy đủ 5 vị trí Sub ID mà không cần mở máy tính hay chạy worker trình duyệt.</x-slot>

            <div class="space-y-3">
                <div class="flex flex-wrap items-center gap-2">
                    <x-filament::badge color="success" icon="heroicon-o-check-circle">VPS 24/7 đang hoạt động</x-filament::badge>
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
                    Khi Browser Worker bên dưới đang kết nối và bật tạo link, mọi link sản phẩm Shopee VN sẽ được tạo trực tiếp dạng <code>https://s.shopee.vn/...</code>; link <code>/go/{code}</code> cũ tự động chuyển hướng sang link chính thức mà không làm hỏng link đã chia sẻ.
                </p>
            </div>
        </x-filament::section>

        {{-- 3. Optional Legacy Browser Worker Section --}}
        <x-filament::section collapsible :collapsed="! $this->isLegacySectionExpanded()">
            <x-slot name="heading">Kết nối Shopee Affiliate</x-slot>
            <x-slot name="description">Tùy chọn nâng cao (Legacy Browser Worker — không bắt buộc khi đã dùng chế độ VPS 24/7).</x-slot>
            <div @if ($this->shouldPollLegacyWorker()) wire:poll.5s.keep-alive="refreshConnection" @endif class="space-y-4">
                @php
                    $labels = [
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
                @endphp
                <div class="flex flex-wrap items-center gap-3">
                    <x-filament::badge :color="$connectionStatus === 'ready' ? 'success' : 'gray'">{{ $labels[$connectionStatus] ?? 'Chưa sẵn sàng' }}</x-filament::badge>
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
