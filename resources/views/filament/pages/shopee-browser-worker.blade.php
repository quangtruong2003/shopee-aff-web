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
                    Khi cần link ngắn chính thức dạng <code>https://s.shopee.vn/...</code> cho các chiến dịch ưu tiên, sử dụng quy trình thủ công trên Chrome chính chủ ngay bên dưới. Sau khi xác minh thành công, link <code>/go/{code}</code> cũ sẽ tự động chuyển hướng thẳng sang link <code>s.shopee.vn</code> mới mà không làm hỏng link đã chia sẻ.
                </p>
            </div>
        </x-filament::section>

        {{-- 2. Primary Human-in-the-loop Workflow --}}
        <x-filament::section icon="heroicon-o-shield-check" icon-color="primary">
            <x-slot name="heading">Tạo &amp; xác minh link ngắn s.shopee.vn (Chrome chính chủ)</x-slot>
            <x-slot name="description">Quy trình hoàn toàn thủ công qua trình duyệt Chrome thật của quản trị viên — không tự động hóa giao diện Shopee, hệ thống chỉ chuẩn bị đúng thông số và đối chiếu lại chuyển hướng thực tế trước khi lưu.</x-slot>

            <div class="space-y-6">
                @if ($manualError)
                    <div role="alert" class="rounded-xl border border-danger-300 bg-danger-50 p-4 text-sm text-danger-800 dark:border-danger-700/60 dark:bg-danger-950/50 dark:text-danger-200">
                        <p class="font-semibold">Không thể hoàn tất thao tác</p>
                        <p class="mt-1">{{ $manualError }}</p>
                    </div>
                @endif

                {{-- Verified Result Banner --}}
                @if ($verifiedResult)
                    <div class="rounded-xl border border-success-300 bg-success-50 p-4 dark:border-success-700/60 dark:bg-success-950/40">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <div class="flex flex-wrap items-center gap-2">
                                <x-filament::badge color="success" icon="heroicon-o-check-badge">
                                    {{ $verifiedResult['mode'] === 'upgrade' ? 'Đã nâng cấp bản ghi #' . $verifiedResult['record_id'] : 'Đã lưu link ngắn mới #' . $verifiedResult['record_id'] }}
                                </x-filament::badge>
                                @if (! empty($verifiedResult['affiliate_id']))
                                    <x-filament::badge color="gray">Affiliate ID: {{ $verifiedResult['affiliate_id'] }}</x-filament::badge>
                                @endif
                            </div>
                        </div>

                        <div class="mt-3 grid grid-cols-1 gap-3 md:grid-cols-2">
                            <div class="rounded-lg border border-success-200 bg-white p-3 dark:border-success-800/50 dark:bg-gray-900">
                                <div class="text-xs font-medium text-gray-500 dark:text-gray-400">Link ngắn chính thức (s.shopee.vn)</div>
                                <div class="mt-1 flex items-center justify-between gap-2">
                                    <a href="{{ $verifiedResult['short_link'] }}" target="_blank" rel="noopener noreferrer" class="break-all font-mono text-sm font-semibold text-primary-600 underline hover:text-primary-500 dark:text-primary-400">
                                        {{ $verifiedResult['short_link'] }}
                                    </a>
                                    <x-filament::button
                                        type="button"
                                        size="xs"
                                        color="gray"
                                        outlined
                                        icon="heroicon-o-clipboard-document"
                                        x-on:click="copyValue('verified_short', @js($verifiedResult['short_link']), 'link ngắn s.shopee.vn')"
                                    >
                                        <span x-text="copiedKey === 'verified_short' ? 'Đã chép' : 'Sao chép'"></span>
                                    </x-filament::button>
                                </div>
                            </div>

                            @if (! empty($verifiedResult['internal_short_url']))
                                <div class="rounded-lg border border-success-200 bg-white p-3 dark:border-success-800/50 dark:bg-gray-900">
                                    <div class="text-xs font-medium text-gray-500 dark:text-gray-400">Link nội bộ (/go/{code} → 302 s.shopee.vn)</div>
                                    <div class="mt-1 flex items-center justify-between gap-2">
                                        <a href="{{ $verifiedResult['internal_short_url'] }}" target="_blank" rel="noopener noreferrer" class="break-all font-mono text-sm font-medium text-gray-900 underline dark:text-gray-100">
                                            {{ $verifiedResult['internal_short_url'] }}
                                        </a>
                                        <x-filament::button
                                            type="button"
                                            size="xs"
                                            color="gray"
                                            outlined
                                            icon="heroicon-o-clipboard-document"
                                            x-on:click="copyValue('verified_internal', @js($verifiedResult['internal_short_url']), 'link nội bộ /go')"
                                        >
                                            <span x-text="copiedKey === 'verified_internal' ? 'Đã chép' : 'Sao chép'"></span>
                                        </x-filament::button>
                                    </div>
                                </div>
                            @endif
                        </div>
                    </div>
                @endif

                {{-- Step 1: Prepare Parameters --}}
                <div class="rounded-xl border border-gray-200 p-4 dark:border-white/10">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <div>
                            <h3 class="text-base font-semibold text-gray-950 dark:text-white">Bước 1: Chuẩn bị thông số</h3>
                            <p class="mt-0.5 text-sm text-gray-600 dark:text-gray-400">
                                Nhập link sản phẩm Shopee VN để tạo mới, hoặc chọn một trong 10 bản ghi VN gần nhất chưa có link <code>s.shopee.vn</code> để nâng cấp.
                            </p>
                        </div>

                        @if ($selectedConvertedLinkId !== null)
                            <div class="flex items-center gap-2">
                                <x-filament::badge color="warning">Đang khóa theo bản ghi #{{ $selectedConvertedLinkId }}</x-filament::badge>
                                <x-filament::button
                                    type="button"
                                    size="xs"
                                    color="gray"
                                    outlined
                                    icon="heroicon-o-arrow-uturn-left"
                                    wire:click="resetManualWorkflow"
                                >
                                    Chuyển về tạo link mới
                                </x-filament::button>
                            </div>
                        @endif
                    </div>

                    <form wire:submit="prepareManualShortlink" class="mt-4 space-y-4">
                        <div class="space-y-1.5">
                            <label for="manual-product-input" class="block text-sm font-medium text-gray-900 dark:text-gray-100">
                                URL sản phẩm Shopee VN
                            </label>
                            <x-filament::input.wrapper :disabled="$selectedConvertedLinkId !== null">
                                <x-filament::input
                                    id="manual-product-input"
                                    type="text"
                                    wire:model="manualProductInput"
                                    placeholder="https://shopee.vn/product/1608621545/43363310862 hoặc link sản phẩm Shopee VN..."
                                    :disabled="$selectedConvertedLinkId !== null"
                                    maxlength="2048"
                                />
                            </x-filament::input.wrapper>
                        </div>

                        <div class="space-y-2">
                            <div class="flex flex-wrap items-center justify-between gap-2">
                                <span class="text-sm font-medium text-gray-900 dark:text-gray-100">
                                    5 vị trí Sub ID (giữ nguyên thứ tự các ô trống ở giữa)
                                </span>
                                @if ($selectedConvertedLinkId !== null)
                                    <span class="text-xs text-warning-600 dark:text-warning-400">Đã khóa đúng 5 Sub ID theo bản ghi gốc #{{ $selectedConvertedLinkId }}</span>
                                @endif
                            </div>

                            <div class="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-5">
                                @foreach ([1 => 'manualSub1', 2 => 'manualSub2', 3 => 'manualSub3', 4 => 'manualSub4', 5 => 'manualSub5'] as $slot => $prop)
                                    <div class="space-y-1">
                                        <label for="manual-sub-{{ $slot }}" class="block text-xs font-medium text-gray-600 dark:text-gray-400">
                                            Sub ID {{ $slot }}
                                        </label>
                                        <x-filament::input.wrapper :disabled="$selectedConvertedLinkId !== null">
                                            <x-filament::input
                                                id="manual-sub-{{ $slot }}"
                                                type="text"
                                                wire:model="{{ $prop }}"
                                                placeholder="Ô trống {{ $slot }}"
                                                :disabled="$selectedConvertedLinkId !== null"
                                                maxlength="50"
                                            />
                                        </x-filament::input.wrapper>
                                    </div>
                                @endforeach
                            </div>
                        </div>

                        <div class="flex flex-wrap items-center gap-3">
                            <x-filament::button
                                type="submit"
                                color="primary"
                                icon="heroicon-o-wrench-screwdriver"
                                wire:loading.attr="disabled"
                                wire:target="prepareManualShortlink"
                            >
                                Chuẩn bị thông số
                            </x-filament::button>

                            @if ($preparedPayload !== null || $manualProductInput !== '')
                                <x-filament::button
                                    type="button"
                                    color="gray"
                                    outlined
                                    icon="heroicon-o-x-mark"
                                    wire:click="resetManualWorkflow"
                                >
                                    Làm mới biểu mẫu
                                </x-filament::button>
                            @endif
                        </div>
                    </form>

                    {{-- Latest 10 VN ConvertedLink records pending s.shopee.vn upgrade --}}
                    <div class="mt-6 border-t border-gray-200 pt-4 dark:border-white/10">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <h4 class="text-sm font-semibold text-gray-900 dark:text-gray-100">
                                10 bản ghi Shopee VN gần nhất chưa có link s.shopee.vn
                            </h4>
                            <span class="text-xs text-gray-500 dark:text-gray-400">
                                Chọn để nạp đúng URL sạch, Affiliate ID và 5 ô Sub ID gốc
                            </span>
                        </div>

                        @if ($this->pendingUpgradeLinks->isEmpty())
                            <p class="mt-2 text-sm text-gray-500 dark:text-gray-400">
                                Hiện không có bản ghi VN nào đang chờ gắn link <code>s.shopee.vn</code>.
                            </p>
                        @else
                            <div class="mt-3 overflow-x-auto rounded-lg border border-gray-200 dark:border-white/10">
                                <table class="w-full divide-y divide-gray-200 text-left text-sm dark:divide-white/10">
                                    <thead class="bg-gray-50 text-xs uppercase text-gray-600 dark:bg-white/5 dark:text-gray-300">
                                        <tr>
                                            <th class="px-3 py-2">Bản ghi</th>
                                            <th class="px-3 py-2">Sản phẩm</th>
                                            <th class="px-3 py-2">Thành viên</th>
                                            <th class="px-3 py-2">Sub ID</th>
                                            <th class="px-3 py-2">Link /go</th>
                                            <th class="px-3 py-2 text-right">Thao tác</th>
                                        </tr>
                                    </thead>
                                    <tbody class="divide-y divide-gray-200 dark:divide-white/10">
                                        @foreach ($this->pendingUpgradeLinks as $pendingLink)
                                            <tr wire:key="pending-upgrade-{{ $pendingLink->id }}" class="{{ $selectedConvertedLinkId === $pendingLink->id ? 'bg-primary-50/60 dark:bg-primary-950/30' : '' }}">
                                                <td class="whitespace-nowrap px-3 py-2 font-mono text-xs text-gray-700 dark:text-gray-300">
                                                    #{{ $pendingLink->id }}
                                                </td>
                                                <td class="px-3 py-2">
                                                    <div class="max-w-xs truncate font-medium text-gray-900 dark:text-gray-100">
                                                        {{ $pendingLink->product_name ?: "SP {$pendingLink->shop_id}/{$pendingLink->item_id}" }}
                                                    </div>
                                                    <div class="font-mono text-xs text-gray-500 dark:text-gray-400">
                                                        {{ $pendingLink->shop_id }}/{{ $pendingLink->item_id }}
                                                    </div>
                                                </td>
                                                <td class="whitespace-nowrap px-3 py-2 text-xs text-gray-700 dark:text-gray-300">
                                                    {{ $pendingLink->user ? "{$pendingLink->user->name} (u{$pendingLink->user_id})" : 'Khách vãng lai' }}
                                                </td>
                                                <td class="whitespace-nowrap px-3 py-2 font-mono text-xs text-gray-700 dark:text-gray-300">
                                                    {{ $pendingLink->sub_id ?: '—' }}
                                                </td>
                                                <td class="whitespace-nowrap px-3 py-2 font-mono text-xs text-gray-700 dark:text-gray-300">
                                                    {{ $pendingLink->short_code ? '/go/' . $pendingLink->short_code : '—' }}
                                                </td>
                                                <td class="whitespace-nowrap px-3 py-2 text-right">
                                                    <x-filament::button
                                                        type="button"
                                                        size="xs"
                                                        :color="$selectedConvertedLinkId === $pendingLink->id ? 'warning' : 'gray'"
                                                        outlined
                                                        wire:click="selectRecordForManualUpgrade({{ $pendingLink->id }})"
                                                    >
                                                        {{ $selectedConvertedLinkId === $pendingLink->id ? 'Đang chọn' : 'Nâng cấp bản ghi' }}
                                                    </x-filament::button>
                                                </td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                        @endif
                    </div>
                </div>

                {{-- Prepared Copy Panel --}}
                @if ($preparedPayload)
                    <div class="rounded-xl border border-primary-300 bg-primary-50/40 p-4 dark:border-primary-700/60 dark:bg-primary-950/20">
                        <div class="flex flex-wrap items-center justify-between gap-3">
                            <div class="space-y-1">
                                <div class="flex flex-wrap items-center gap-2">
                                    <h3 class="text-base font-semibold text-gray-950 dark:text-white">
                                        Thông số đã chuẩn bị để dán vào Shopee Custom Link
                                    </h3>
                                    @if ($preparedPayload['mode'] === 'upgrade')
                                        <x-filament::badge color="warning">Nâng cấp bản ghi #{{ $preparedPayload['record_id'] }}</x-filament::badge>
                                    @else
                                        <x-filament::badge color="info">Tạo link mới</x-filament::badge>
                                    @endif
                                </div>
                                @if (! empty($preparedPayload['product_name']))
                                    <p class="text-sm text-gray-600 dark:text-gray-300">{{ $preparedPayload['product_name'] }}</p>
                                @endif
                            </div>

                            <x-filament::button
                                tag="a"
                                :href="$preparedPayload['custom_link_url']"
                                target="_blank"
                                rel="noopener noreferrer"
                                :spa-mode="false"
                                color="primary"
                                icon="heroicon-o-arrow-top-right-on-square"
                            >
                                Mở Shopee Custom Link (Chrome chính chủ)
                            </x-filament::button>
                        </div>

                        <div class="mt-4 grid grid-cols-1 gap-3 md:grid-cols-2">
                            <div class="rounded-lg border border-gray-200 bg-white p-3 dark:border-white/10 dark:bg-gray-900">
                                <div class="text-xs font-medium text-gray-500 dark:text-gray-400">Link sản phẩm sạch</div>
                                <div class="mt-1 flex items-center justify-between gap-2">
                                    <span class="break-all font-mono text-sm text-gray-900 dark:text-gray-100">{{ $preparedPayload['clean_landing_url'] }}</span>
                                    <x-filament::button
                                        type="button"
                                        size="xs"
                                        color="gray"
                                        outlined
                                        icon="heroicon-o-clipboard-document"
                                        x-on:click="copyValue('clean_url', @js($preparedPayload['clean_landing_url']), 'link sản phẩm sạch')"
                                    >
                                        <span x-text="copiedKey === 'clean_url' ? 'Đã chép' : 'Sao chép'"></span>
                                    </x-filament::button>
                                </div>
                            </div>

                            <div class="rounded-lg border border-gray-200 bg-white p-3 dark:border-white/10 dark:bg-gray-900">
                                <div class="text-xs font-medium text-gray-500 dark:text-gray-400">Affiliate ID đang khóa</div>
                                <div class="mt-1 flex items-center justify-between gap-2">
                                    <span class="font-mono text-sm font-semibold text-gray-900 dark:text-gray-100">{{ $preparedPayload['affiliate_id'] }}</span>
                                    <x-filament::button
                                        type="button"
                                        size="xs"
                                        color="gray"
                                        outlined
                                        icon="heroicon-o-clipboard-document"
                                        x-on:click="copyValue('affiliate_id', @js($preparedPayload['affiliate_id']), 'Affiliate ID')"
                                    >
                                        <span x-text="copiedKey === 'affiliate_id' ? 'Đã chép' : 'Sao chép'"></span>
                                    </x-filament::button>
                                </div>
                            </div>
                        </div>

                        <div class="mt-3 grid grid-cols-1 gap-2 sm:grid-cols-2 lg:grid-cols-5">
                            @foreach (range(0, 4) as $idx)
                                @php
                                    $slotValue = (string) ($preparedPayload['sub_ids'][$idx] ?? '');
                                    $slotNumber = $idx + 1;
                                    $copyKey = 'sub_' . $slotNumber;
                                @endphp
                                <div class="rounded-lg border border-gray-200 bg-white p-3 dark:border-white/10 dark:bg-gray-900">
                                    <div class="flex items-center justify-between gap-2">
                                        <span class="text-xs font-medium text-gray-500 dark:text-gray-400">Sub ID {{ $slotNumber }}</span>
                                        @if ($slotValue !== '')
                                            <x-filament::button
                                                type="button"
                                                size="xs"
                                                color="gray"
                                                outlined
                                                icon="heroicon-o-clipboard-document"
                                                x-on:click="copyValue(@js($copyKey), @js($slotValue), @js('Sub ID ' . $slotNumber))"
                                            >
                                                <span x-text="copiedKey === @js($copyKey) ? 'Đã chép' : 'Chép'"></span>
                                            </x-filament::button>
                                        @endif
                                    </div>
                                    <div class="mt-1.5 break-all font-mono text-sm {{ $slotValue !== '' ? 'font-medium text-gray-900 dark:text-gray-100' : 'italic text-gray-400 dark:text-gray-500' }}">
                                        {{ $slotValue !== '' ? $slotValue : '(để trống)' }}
                                    </div>
                                </div>
                            @endforeach
                        </div>

                        @if ($preparedPayload['sub_id'] !== '')
                            <p class="mt-3 text-xs text-gray-600 dark:text-gray-300">
                                Chuỗi Sub ID đối chiếu đầy đủ: <code class="font-mono font-semibold">{{ $preparedPayload['sub_id'] }}</code>
                                (các ô ghi <em>(để trống)</em> phải giữ trống đúng vị trí trên trang Shopee Custom Link).
                            </p>
                        @endif
                    </div>
                @endif

                {{-- Step 2: Paste & Verify Official Short Link --}}
                <div class="rounded-xl border border-gray-200 p-4 dark:border-white/10">
                    <h3 class="text-base font-semibold text-gray-950 dark:text-white">Bước 2: Dán &amp; Xác minh link s.shopee.vn</h3>
                    <p class="mt-0.5 text-sm text-gray-600 dark:text-gray-400">
                        Dán link ngắn <code>https://s.shopee.vn/...</code> vừa tạo thủ công trên Shopee Affiliate Portal. Hệ thống chỉ lưu khi xác minh chuyển hướng thực tế khớp 100% Affiliate ID, 5 vị trí Sub ID và đích sản phẩm.
                    </p>

                    <form wire:submit="verifyAndSaveManualShortlink" class="mt-4 flex flex-col gap-3 sm:flex-row sm:items-end">
                        <div class="flex-1 space-y-1.5">
                            <label for="pasted-short-link" class="block text-sm font-medium text-gray-900 dark:text-gray-100">
                                Link ngắn chính thức từ Shopee
                            </label>
                            <x-filament::input.wrapper>
                                <x-filament::input
                                    id="pasted-short-link"
                                    type="text"
                                    wire:model="pastedShortLink"
                                    placeholder="https://s.shopee.vn/..."
                                    maxlength="255"
                                />
                            </x-filament::input.wrapper>
                        </div>

                        <x-filament::button
                            type="submit"
                            color="success"
                            icon="heroicon-o-check-badge"
                            wire:loading.attr="disabled"
                            wire:target="verifyAndSaveManualShortlink"
                        >
                            Xác minh &amp; Lưu
                        </x-filament::button>
                    </form>
                </div>
            </div>
        </x-filament::section>

        {{-- 3. Optional Legacy Browser Worker Section --}}
        <x-filament::section collapsible :collapsed="! $this->isLegacySectionExpanded()">
            <x-slot name="heading">Kết nối Shopee Affiliate</x-slot>
            <x-slot name="description">Tùy chọn nâng cao (Legacy Browser Worker — không bắt buộc khi đã dùng chế độ VPS 24/7 và quy trình thủ công ở trên).</x-slot>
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
