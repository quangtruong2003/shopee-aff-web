<x-filament-panels::page>
    <x-filament::section heading="Gmail SMTP" description="Cấu hình email xác thực và thông báo. Chỉ lưu sau khi Gmail chấp nhận email kiểm tra gửi đến chính địa chỉ gửi.">
        <div class="space-y-4">
            @if($smtp)
                <x-filament::badge color="success">Đã cấu hình</x-filament::badge>
                <p>Địa chỉ gửi: {{ $smtp['email'] }}</p>
                <p class="text-sm text-gray-500">SMTP chấp nhận lần cuối: {{ $smtp['accepted_at'] }}. Không đồng nghĩa email đã đến hộp thư.</p>
            @else
                <x-filament::badge color="warning">Chưa cấu hình</x-filament::badge>
            @endif
            @if(session('smtp_success'))<p role="status" class="text-success-600">{{ session('smtp_success') }}</p>@endif
            @if(session('smtp_error'))<p role="alert" class="text-danger-600">{{ session('smtp_error') }}</p>@endif
            <form method="POST" action="{{ route('filament.admin.gmail-smtp.store') }}" class="space-y-4">
                @csrf
                <div>
                    <label for="smtp-email" class="block text-sm font-medium mb-1">Địa chỉ Gmail gửi</label>
                    <x-filament::input.wrapper><x-filament::input id="smtp-email" name="email" type="email" :value="$smtp['email'] ?? ''" maxlength="254" autocomplete="email" required /></x-filament::input.wrapper>
                </div>
                <div>
                    <label for="smtp-password" class="block text-sm font-medium mb-1">App Password</label>
                    <x-filament::input.wrapper><x-filament::input id="smtp-password" name="password" type="password" autocomplete="new-password" maxlength="32" required /></x-filament::input.wrapper>
                    <p class="text-sm text-gray-500 mt-1">16 ký tự từ Google App Passwords. Không nhập mật khẩu đăng nhập Google. Không hiển thị lại mật khẩu đã lưu.</p>
                </div>
                <div class="text-sm text-gray-500">smtp.gmail.com · 465 · TLS</div>
                <x-filament::button type="submit">Gửi email kiểm tra và lưu</x-filament::button>
            </form>
            <a href="https://myaccount.google.com/apppasswords" target="_blank" rel="noopener noreferrer" class="text-primary-600 underline">Tạo App Password tại Google</a>
        </div>
    </x-filament::section>
</x-filament-panels::page>
