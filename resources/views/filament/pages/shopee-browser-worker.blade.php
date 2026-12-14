<x-filament-panels::page>
    <x-filament::section>
        <x-slot name="heading">Kết nối trình duyệt Shopee Affiliate</x-slot>
        <x-slot name="description">Không cần App ID hoặc App Secret. Phiên đăng nhập được giữ trên máy Windows đã cài worker, không truyền mật khẩu hoặc cookie về website.</x-slot>
        <div class="space-y-4">
            <div class="flex flex-wrap items-center gap-3">
                <x-filament::badge :color="$this->active() ? 'success' : 'gray'">
                    {{ $this->active() ? 'Đang bật tạo short link' : 'Chưa bật tạo short link' }}
                </x-filament::badge>
                <x-filament::button tag="a" href="shopee-aff-worker://open" icon="heroicon-o-arrow-top-right-on-square">
                    Mở Shopee Browser Worker
                </x-filament::button>
            </div>
            <p class="text-sm text-gray-600 dark:text-gray-300">Nhấn nút trên máy Windows đã cài launcher và cho phép trình duyệt mở ứng dụng. Chọn sao chép mã ghép nối trong terminal, dán vào mục Ghép nối worker ở trên, sau đó đăng nhập trực tiếp trong Chromium và làm theo hướng dẫn hiệu chỉnh. Nếu Shopee yêu cầu xác minh, thao tác thủ công.</p>
            <p class="text-sm text-gray-600 dark:text-gray-300">Sau khi kết nối, tạo một link kiểm thử, mở trên điện thoại và xác minh tracking. Chỉ bật tạo short link sau khi kiểm tra thành công. Nếu máy Windows tắt, hệ thống sẽ dùng cơ chế dự phòng hiện tại.</p>
            @if ($diagnosticLink)
                <div class="space-y-2">
                    <p class="text-sm font-medium">Link kiểm thử đã tạo</p>
                    <a href="{{ $diagnosticLink }}" target="_blank" rel="noopener noreferrer" class="break-all text-sm text-primary-600 underline">{{ $diagnosticLink }}</a>
                </div>
            @endif
        </div>
    </x-filament::section>
</x-filament-panels::page>
