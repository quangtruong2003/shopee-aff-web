<x-filament-panels::page>
    <div class="space-y-6" wire:poll.30s>
        <x-filament::section heading="Tổng quan">
            <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                <div><p class="text-sm text-gray-500">Bot</p><strong>{{ $botConfigured ? 'Đã cấu hình' : 'Chưa cấu hình' }}</strong><p>{{ $botName }}</p></div>
                <div><p class="text-sm text-gray-500">Thành viên Telegram</p><strong>{{ number_format($telegramUsers) }}</strong><p>{{ $blocked }} đang ngừng nhận qua bot</p></div>
                <div><p class="text-sm text-gray-500">Webhook secret</p><strong>{{ $webhookConfigured ? 'Có cấu hình' : 'Chưa cấu hình' }}</strong><p>Không phải kiểm tra kết nối trực tiếp.</p></div>
                <div><p class="text-sm text-gray-500">Queue database</p><strong>{{ $queueCount }} jobs · {{ $failedCount }} lỗi</strong></div>
                <div><p class="text-sm text-gray-500">Đối soát gần nhất</p><strong>{{ $lastSync?->format('d/m/Y H:i') ?? 'Chưa có' }}</strong></div>
                <div><p class="text-sm text-gray-500">Outbox chờ lâu nhất</p><strong>{{ $oldest ?? 'Không có' }}</strong></div>
            </div>
            <div class="mt-4 flex flex-wrap gap-2">
                <x-filament::button tag="a" :href="\App\Filament\Pages\ManageSettings::getUrl(['section'=>'telegram'])" color="gray">Cấu hình Bot</x-filament::button>
                <x-filament::button tag="a" :href="\App\Filament\Resources\Users\UserResource::getUrl('index')" color="gray">Thành viên</x-filament::button>
                <x-filament::button tag="a" :href="\App\Filament\Resources\AccountMergeRequests\AccountMergeRequestResource::getUrl('index')" color="gray">Hợp nhất</x-filament::button>
            </div>
        </x-filament::section>
        <x-filament::section heading="Hàng đợi và kết quả gửi">
            <div class="grid gap-4 sm:grid-cols-3">
                @foreach(['Outbox'=>$delivery,'Bot updates'=>$updates,'Đổi nhiều link'=>$shopping] as $label=>$states)
                    <div><h3 class="font-semibold">{{ $label }}</h3>
                        @forelse($states as $state=>$count)<p class="text-sm">{{ $state }}: {{ $count }}</p>@empty<p>Chưa có dữ liệu</p>@endforelse
                    </div>
                @endforeach
            </div>
            <p class="mt-3 text-sm">Uncertain: không xác định đã gửi hay chưa. Không tự gửi lại để tránh trùng.</p>
            <div class="mt-4 overflow-x-auto">
                <table class="w-full text-sm"><thead><tr><th class="text-left">ID</th><th class="text-left">Loại</th><th class="text-left">Trạng thái</th><th class="text-left">Lần thử</th></tr></thead><tbody>
                    @foreach($recent as $row)<tr class="border-t border-gray-200 dark:border-gray-700"><td class="py-2">{{ $row->id }}</td><td>{{ $row->kind }}</td><td>{{ $row->status }}</td><td>{{ $row->attempts }}</td></tr>@endforeach
                </tbody></table>
            </div>
        </x-filament::section>
        <x-filament::section heading="Bảo trì theo chức năng">
            <p class="text-sm">Chỉ cho phép tạm dừng hoặc khôi phục chức năng đã được bật trong cấu hình triển khai. Không hạ cấp xác thực rút tiền.</p>
            <label class="mt-3 block text-sm" for="telegram-reason">Lý do thay đổi (bắt buộc)</label>
            <x-filament::input.wrapper><x-filament::input id="telegram-reason" wire:model="reason" maxlength="500" /></x-filament::input.wrapper>
            @error('reason')<p class="text-danger-600 text-sm">{{ $message }}</p>@enderror
            @foreach($flags as $name=>$flag)
                <div class="flex items-center justify-between gap-3 border-t border-gray-200 py-3 dark:border-gray-700">
                    <div><strong>{{ $name }}</strong><p class="text-sm">{{ !$flag['configured'] ? 'Tắt tại môi trường' : ($flag['paused'] ? 'Đang bảo trì' : 'Đang bật') }}</p></div>
                    <x-filament::button color="gray" :disabled="!$flag['configured']" wire:click="changeFlag('{{ $name }}', {{ $flag['paused'] ? 'false' : 'true' }})" wire:confirm="Xác nhận thay đổi trạng thái chức năng?">{{ $flag['paused'] ? 'Khôi phục' : 'Tạm dừng' }}</x-filament::button>
                </div>
            @endforeach
        </x-filament::section>
        <x-filament::section heading="Mẫu thông báo">
            <label for="template-kind">Loại sự kiện</label>
            <x-filament::input.wrapper><x-filament::input.select id="template-kind" wire:model="templateKind" wire:change="loadTemplate">
                @foreach($templates as $kind=>$body)<option value="{{ $kind }}">{{ $kind }}</option>@endforeach
            </x-filament::input.select></x-filament::input.wrapper>
            <p class="text-sm">Mặc định: {{ $templates[$templateKind] ?? '' }}</p>
            <label for="template-body">Nội dung (văn bản thuần)</label>
            <textarea id="template-body" wire:model="templateBody" rows="4" maxlength="500" class="w-full rounded-lg border-gray-300 bg-white p-2 dark:border-gray-700 dark:bg-gray-900"></textarea>
            @error('templateBody')<p class="text-danger-600">{{ $message }}</p>@enderror
            <p class="text-sm">Xem trước: {{ strtr($templateBody, ['{code}'=>'RT1234567890','{amount}'=>'50.000']) }}</p>
            <div class="flex flex-wrap gap-2"><x-filament::button wire:click="saveTemplate(false)">Lưu mẫu</x-filament::button><x-filament::button color="gray" wire:click="saveTemplate(true)">Khôi phục mặc định</x-filament::button></div>
        </x-filament::section>
        <x-filament::section heading="Nhật ký quản trị">
            @forelse($audit as $row)<p class="border-b py-2 text-sm">{{ $row->created_at }} · Admin #{{ $row->actor_id }} · {{ $row->action }} {{ $row->subject }} · {{ $row->reason }}</p>@empty<p>Chưa có thay đổi.</p>@endforelse
        </x-filament::section>
    </div>
</x-filament-panels::page>
