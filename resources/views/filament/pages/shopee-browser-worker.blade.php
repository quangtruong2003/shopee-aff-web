<x-filament-panels::page>
    <x-filament::section>
        <x-slot name="heading">Kiểm thử mở sản phẩm trên mobile</x-slot>
        <x-slot name="description">So sánh link dài, link bọc qua website và Universal Link. Không ảnh hưởng luồng tạo link của khách hàng.</x-slot>
        <x-filament::button tag="a" href="/admin/shopee-mobile-link-diagnostic" icon="heroicon-o-device-phone-mobile">Mở bộ kiểm thử</x-filament::button>
    </x-filament::section>
    <x-filament::section>
        <x-slot name="heading">Kết nối Shopee Affiliate</x-slot>
        <x-slot name="description">Đăng nhập trực tiếp trên Shopee. Không cần App ID, App Secret hoặc nhập mã ghép nối.</x-slot>
        <div wire:poll.5s.keep-alive="refreshConnection" class="space-y-4">
            @php
                $labels = [
                    'ready' => 'Đã kết nối', 'display_required' => 'Màn hình LG chưa sẵn sàng', 'idle' => 'Chưa kết nối', 'login_required' => 'Chờ đăng nhập Shopee',
                    'account_mismatch' => 'Sai tài khoản Affiliate', 'unsupported_form' => 'Giao diện Shopee chưa tương thích',
                    'operator_required' => 'Cần kiểm tra lại phiên Shopee', 'busy' => 'Đang xử lý',
                    'verifying' => 'Đang xác minh link', 'diagnostic_failed' => 'Không xác minh được link kiểm thử',
                    'connecting' => 'Đang kết nối', 'offline' => 'Chưa kết nối', 'not_configured' => 'Chưa kết nối',
                ];
            @endphp
            <div class="flex flex-wrap items-center gap-3">
                <x-filament::badge :color="$connectionStatus === 'ready' ? 'success' : 'gray'">{{ $labels[$connectionStatus] ?? 'Chưa sẵn sàng' }}</x-filament::badge>
                <x-filament::badge :color="$this->active() ? 'success' : 'gray'">{{ $this->active() ? 'Đang bật tạo short link' : 'Chưa bật tạo short link' }}</x-filament::badge>
            </div>
            @if ($this->lgAvailable())
                <p class="text-sm font-medium">Máy chủ xử lý: {{ $this->workerProvider() === 'lg' ? 'LG Termux' : 'Windows (đang chuyển sang LG)' }}</p>
                <p class="text-sm text-gray-600 dark:text-gray-300">Chọn Kết nối trên LG. Sau đó mở Shopee ngay trong trình duyệt để đăng nhập nếu cần. Phiên được lưu riêng trên VPS; không cần AnyDesk hoặc bật máy Windows.</p>
                @if ((int) session()->get('shopee_console_until', 0) >= now()->timestamp && in_array($connectionStatus, ['connecting', 'login_required', 'account_mismatch', 'operator_required', 'unsupported_form', 'display_required'], true))
                    <x-filament::button tag="a" href="/admin/shopee-worker-console" target="_blank" rel="noopener noreferrer" icon="heroicon-o-arrow-top-right-on-square">Mở Shopee</x-filament::button>
                    <p class="text-sm text-gray-600 dark:text-gray-300">Giữ trang quản lý này mở để tự xác minh và kích hoạt short link sau khi đăng nhập.</p>
                @endif
            @elseif ($launchUrl)
                <x-filament::button tag="a" :href="$launchUrl" icon="heroicon-o-arrow-top-right-on-square">Mở Shopee</x-filament::button>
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
                <a href="{{ $diagnosticLink }}" target="_blank" rel="noopener noreferrer" class="break-all text-sm text-primary-600 underline">{{ $diagnosticLink }}</a>
            @endif
        </div>
    </x-filament::section>
</x-filament-panels::page>
