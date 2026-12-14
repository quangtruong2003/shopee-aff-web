<x-filament-panels::page>
    <x-filament::section>
        <x-slot name="heading">Kết nối Shopee Affiliate</x-slot>
        <x-slot name="description">Đăng nhập trực tiếp trên Shopee. Không cần App ID, App Secret hoặc nhập mã ghép nối.</x-slot>
        <div wire:poll.5s.keep-alive="refreshConnection" class="space-y-4">
            @php
                $labels = [
                    'ready' => 'Đã kết nối', 'display_required' => 'Cần mở Termux:X11 trên LG', 'idle' => 'Chưa kết nối', 'login_required' => 'Chờ đăng nhập Shopee',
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
                <p class="text-sm text-gray-600 dark:text-gray-300">Chọn Kết nối trên LG. Mở AnyDesk tới điện thoại LG, mở ứng dụng Termux:X11 và đăng nhập trực tiếp trên Shopee nếu cần. Giữ trang quản trị mở để hệ thống kiểm tra và tự chuyển sang LG sau khi xác minh short link. Không cần chạy worker trên Windows sau khi chuyển thành công.</p>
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
                <p class="text-sm text-gray-600 dark:text-gray-300">Phiên Shopee đã được nhận diện. Hệ thống kiểm tra affiliate, sản phẩm và tracking trên mỗi short link. {{ $this->workerProvider() === 'lg' ? 'Có thể ngắt AnyDesk và tắt máy Windows.' : 'Có thể thu nhỏ Chromium; không đóng cửa sổ worker.' }}</p>
            @endif
            @if ($diagnosticLink)
                <a href="{{ $diagnosticLink }}" target="_blank" rel="noopener noreferrer" class="break-all text-sm text-primary-600 underline">{{ $diagnosticLink }}</a>
            @endif
        </div>
    </x-filament::section>
</x-filament-panels::page>
