<x-filament-panels::page>
    @php
        $vnd = static fn (int|float $amount): string => number_format((int) $amount, 0, ',', '.').' ₫';
        $workErrors = is_array($work) ? ($work['errors'] ?? []) : [];
        $withdrawals = is_array($work['withdrawals'] ?? null) ? $work['withdrawals'] : null;
        $withdrawalLoadingAttributes = ($withdrawals['accessible'] ?? false)
            ? new \Illuminate\View\ComponentAttributeBag(\App\Filament\Resources\Withdrawals\Tables\WithdrawalsTable::loadingRegion()->navigationAttributes())
            : new \Illuminate\View\ComponentAttributeBag;
        $orders = is_array($work['orders'] ?? null) ? $work['orders'] : null;
        $privacy = is_array($work['privacy'] ?? null) ? $work['privacy'] : null;
        $monetization = is_array($work['monetization'] ?? null) ? $work['monetization'] : null;
        $hasWorkData = is_array($work) && empty($workErrors) && ! $workIsEmpty;
        $priorityQueue = match (true) {
            ($privacy['accessible'] ?? false) && ($privacy['overdue'] ?? 0) > 0 => 'privacy',
            ($orders['accessible'] ?? false) && ($orders['clawback'] ?? 0) > 0 => 'clawback',
            ($withdrawals['accessible'] ?? false) && ($withdrawals['pending'] ?? 0) > 0 => 'withdrawals',
            ($orders['accessible'] ?? false) && ($orders['review'] ?? 0) > 0 => 'review',
            ($monetization['referrals']['visible'] ?? false) && ($monetization['referrals']['flagged_any'] ?? 0) > 0 => 'referrals',
            ($orders['accessible'] ?? false) && ($orders['ready'] ?? 0) > 0 => 'ready',
            ($monetization['vip']['visible'] ?? false) && ($monetization['vip']['pending'] ?? 0) > 0 => 'vip',
            default => null,
        };
    @endphp
    <x-admin.pending-query
        target="setDays"
        alternate="$refresh"
        :allowed-arguments="['7', '14', '30', '90']"
        announcement="Đang cập nhật Tổng quan; cảnh báo hiện tại thuộc lần cập nhật gần nhất."
        class="admin-overview"
        data-admin-page="overview"
    >
        <div class="admin-ov-cols">
            <div class="admin-ov-main">
                @include('filament.pages.partials.operations-header', ['updatedAt' => $updatedAt, 'updatedDate' => $updatedDate])

                @if ($session !== null && $session['state'] === 'reauth')
                    <div class="admin-notice" role="alert" aria-describedby="admin-overview-last-snapshot">
                        <x-filament::icon icon="heroicon-o-exclamation-triangle" class="admin-notice__icon" />
                        <strong>Phiên Shopee cần đăng nhập lại</strong>
                        <a class="admin-jump admin-notice__link" href="{{ $session['worker_url'] }}" wire:navigate>
                            Kiểm tra kết nối
                            <x-filament::icon icon="heroicon-o-arrow-right" class="admin-jump__tail" />
                        </a>
                    </div>
                @elseif ($session !== null && $session['state'] === 'temp_error')
                    <div class="admin-notice" role="alert" aria-describedby="admin-overview-last-snapshot">
                        <x-filament::icon icon="heroicon-o-exclamation-triangle" class="admin-notice__icon" />
                        <strong>Kiểm tra phiên Shopee gặp lỗi tạm thời</strong>
                        <a class="admin-jump admin-notice__link" href="{{ $session['worker_url'] }}" wire:navigate>
                            Kiểm tra kết nối
                            <x-filament::icon icon="heroicon-o-arrow-right" class="admin-jump__tail" />
                        </a>
                    </div>
                @elseif (! $session)
                    <div class="admin-notice admin-notice--error" role="alert" aria-describedby="admin-overview-last-snapshot">
                        <x-filament::icon icon="heroicon-o-exclamation-triangle" class="admin-notice__icon" />
                        <strong>Không tải được trạng thái phiên Shopee</strong>
                        <button type="button" class="admin-link-btn" x-on:click="submitQuery('$refresh')" x-bind:aria-disabled="checking ? 'true' : null">Thử lại</button>
                    </div>
                @endif

                <section class="admin-work-section" aria-label="Việc cần xử lý" x-bind:aria-busy="checking ? 'true' : null">
                    <div class="admin-sectionhead between">
                        <h2>Việc cần xử lý</h2>
                        @if ($hasWorkData && $withdrawals && ! empty($withdrawals['allUrl']))
                            <a class="admin-jump admin-jump--inline" href="{{ $withdrawals['allUrl'] }}" wire:navigate x-bind:inert="checking">
                                Tất cả lệnh rút
                                <x-filament::icon icon="heroicon-o-chevron-right" class="admin-jump__tail" />
                            </a>
                        @endif
                    </div>

                    @if (($errors['work'] ?? false) || ! is_array($work))
                        <div class="admin-sheet admin-blank admin-blank--err" role="alert">
                            <x-filament::icon icon="heroicon-o-x-circle" class="admin-blank__icon" />
                            <strong>Không tải được hàng chờ việc cần xử lý</strong>
                            <span class="admin-muted">Các phần khác của Tổng quan vẫn dùng được.</span>
                            <button type="button" class="admin-btn admin-btn--control" x-on:click="submitQuery('$refresh')" x-bind:aria-disabled="checking ? 'true' : null">
                                <x-filament::icon icon="heroicon-o-arrow-path" class="admin-btn__icon" />
                                Thử lại
                            </button>
                        </div>
                    @elseif ($workIsEmpty)
                        <div class="admin-sheet admin-blank">
                            <x-filament::icon icon="heroicon-o-check-circle" class="admin-blank__icon" x-bind:style="checking ? { visibility: 'hidden' } : {}" />
                            <strong><x-admin.pending-value :intrinsic-neutral="true" target="setDays,$refresh" size="long" pending="checking" visible="showPending">Không có việc đang chờ</x-admin.pending-value></strong>
                            @if ($withdrawals && ! empty($withdrawals['allUrl']))
                                <a class="admin-jump admin-jump--inline" href="{{ $withdrawals['allUrl'] }}" wire:navigate x-bind:inert="checking">
                                    Xem tất cả lệnh rút
                                    <x-filament::icon icon="heroicon-o-chevron-right" class="admin-jump__tail" />
                                </a>
                            @endif
                        </div>
                    @else
                        <div class="admin-sheet admin-tasks">
                            <div class="admin-task admin-task--hdr" aria-hidden="true">
                                <span>Công việc</span>
                                <span>Số lượng</span>
                                <span class="admin-right">Chi tiết</span>
                                <span></span>
                            </div>

                            {{-- Lệnh rút chờ duyệt --}}
                            @if (isset($workErrors['withdrawals']))
                                <div class="admin-task admin-task--error" role="alert">
                                    <span>Không tải được lệnh rút chờ duyệt.</span>
                                    <button type="button" class="admin-link-btn" x-on:click="submitQuery('$refresh')" x-bind:aria-disabled="checking ? 'true' : null">Thử lại</button>
                                </div>
                            @elseif ($withdrawals && ($withdrawals['accessible'] ?? false))
                                <a @class(['admin-task', 'admin-task--priority' => $priorityQueue === 'withdrawals']) x-bind:style="checking && $el.classList.contains('admin-task--priority') ? { boxShadow: 'none', backgroundColor: 'transparent' } : {}" x-bind:inert="checking" x-bind:aria-hidden="checking ? 'true' : null" href="{{ $withdrawals['pendingUrl'] }}" {{ $withdrawalLoadingAttributes }} wire:navigate>
                                    <span class="admin-task__subject" x-bind:style="checking && $el.closest('.admin-task--priority') ? { fontWeight: '500' } : {}">
                                        <x-filament::icon icon="heroicon-o-banknotes" class="admin-task__icon" />
                                        Lệnh rút chờ duyệt
                                    </span>
                                    <span class="admin-task__quantity"><x-admin.pending-value :intrinsic-neutral="true" target="setDays,$refresh" size="short" pending="checking" visible="showPending">{{ number_format((int) $withdrawals['pending'], 0, ',', '.') }} lệnh</x-admin.pending-value></span>
                                    <span class="admin-task__detail"><x-admin.pending-value :intrinsic-neutral="true" align="end" target="setDays,$refresh" size="medium" pending="checking" visible="showPending">@if ($priorityQueue === 'withdrawals')<span class="admin-task__priority-label">Ưu tiên · </span>@endif {{ $vnd($withdrawals['gross']) }} đang giữ</x-admin.pending-value></span>
                                    <x-filament::icon icon="heroicon-o-chevron-right" class="admin-task__arr" />
                                </a>
                            @endif

                            {{-- Đơn hoàn tiền --}}
                            @if (isset($workErrors['orders']))
                                <div class="admin-task admin-task--error" role="alert">
                                    <span>Không tải được hàng chờ đơn hoàn tiền.</span>
                                    <button type="button" class="admin-link-btn" x-on:click="submitQuery('$refresh')" x-bind:aria-disabled="checking ? 'true' : null">Thử lại</button>
                                </div>
                            @elseif ($orders && ($orders['accessible'] ?? false))
                                <a @class(['admin-task', 'admin-task--priority' => $priorityQueue === 'ready']) x-bind:style="checking && $el.classList.contains('admin-task--priority') ? { boxShadow: 'none', backgroundColor: 'transparent' } : {}" x-bind:inert="checking" x-bind:aria-hidden="checking ? 'true' : null" href="{{ $orders['urls']['ready'] }}" wire:navigate>
                                    <span class="admin-task__subject" x-bind:style="checking && $el.closest('.admin-task--priority') ? { fontWeight: '500' } : {}">
                                        <x-filament::icon icon="heroicon-o-check-badge" class="admin-task__icon" />
                                        Chờ xác nhận hoa hồng
                                    </span>
                                    <span class="admin-task__quantity"><x-admin.pending-value :intrinsic-neutral="true" target="setDays,$refresh" size="short" pending="checking" visible="showPending">{{ number_format((int) $orders['ready'], 0, ',', '.') }} đơn</x-admin.pending-value></span>
                                    <span class="admin-task__detail"><x-admin.pending-value :intrinsic-neutral="true" align="end" target="setDays,$refresh" size="medium" pending="checking" visible="showPending">@if ($priorityQueue === 'ready')<span class="admin-task__priority-label">Ưu tiên · </span>@endif {{ $vnd($orders['ready_amount']) }} tạm tính</x-admin.pending-value></span>
                                    <x-filament::icon icon="heroicon-o-chevron-right" class="admin-task__arr" />
                                </a>
                                <a @class(['admin-task', 'admin-task--priority' => $priorityQueue === 'review']) x-bind:style="checking && $el.classList.contains('admin-task--priority') ? { boxShadow: 'none', backgroundColor: 'transparent' } : {}" x-bind:inert="checking" x-bind:aria-hidden="checking ? 'true' : null" href="{{ $orders['urls']['review'] }}" wire:navigate>
                                    <span class="admin-task__subject" x-bind:style="checking && $el.closest('.admin-task--priority') ? { fontWeight: '500' } : {}">
                                        <x-filament::icon icon="heroicon-o-magnifying-glass" class="admin-task__icon" />
                                        Đơn cần đối soát
                                    </span>
                                    <span class="admin-task__quantity"><x-admin.pending-value :intrinsic-neutral="true" target="setDays,$refresh" size="short" pending="checking" visible="showPending">{{ number_format((int) $orders['review'], 0, ',', '.') }} đơn</x-admin.pending-value></span>
                                    <span class="admin-task__detail admin-tone--warn"><x-admin.pending-value :intrinsic-neutral="true" align="end" target="setDays,$refresh" size="medium" pending="checking" visible="showPending">@if ($priorityQueue === 'review')<span class="admin-task__priority-label">Ưu tiên · </span>@endif Chưa rõ chủ đơn</x-admin.pending-value></span>
                                    <x-filament::icon icon="heroicon-o-chevron-right" class="admin-task__arr" />
                                </a>
                                <a @class(['admin-task', 'admin-task--priority' => $priorityQueue === 'clawback']) x-bind:style="checking && $el.classList.contains('admin-task--priority') ? { boxShadow: 'none', backgroundColor: 'transparent' } : {}" x-bind:inert="checking" x-bind:aria-hidden="checking ? 'true' : null" href="{{ $orders['urls']['clawback'] }}" wire:navigate>
                                    <span class="admin-task__subject" x-bind:style="checking && $el.closest('.admin-task--priority') ? { fontWeight: '500' } : {}">
                                        <x-filament::icon icon="heroicon-o-arrow-uturn-left" class="admin-task__icon" />
                                        Đơn có truy thu
                                    </span>
                                    <span class="admin-task__quantity"><x-admin.pending-value :intrinsic-neutral="true" target="setDays,$refresh" size="short" pending="checking" visible="showPending">{{ number_format((int) $orders['clawback'], 0, ',', '.') }} đơn</x-admin.pending-value></span>
                                    <span class="admin-task__detail admin-tone--danger"><x-admin.pending-value :intrinsic-neutral="true" align="end" target="setDays,$refresh" size="medium" pending="checking" visible="showPending">@if ($priorityQueue === 'clawback')<span class="admin-task__priority-label">Ưu tiên · </span>@endif Cần kiểm tra</x-admin.pending-value></span>
                                    <x-filament::icon icon="heroicon-o-chevron-right" class="admin-task__arr" />
                                </a>
                            @endif

                            {{-- Yêu cầu riêng tư --}}
                            @if (isset($workErrors['privacy']))
                                <div class="admin-task admin-task--error" role="alert">
                                    <span>Không tải được yêu cầu riêng tư.</span>
                                    <button type="button" class="admin-link-btn" x-on:click="submitQuery('$refresh')" x-bind:aria-disabled="checking ? 'true' : null">Thử lại</button>
                                </div>
                            @elseif ($privacy && ($privacy['accessible'] ?? false))
                                <div @class(['admin-task', 'admin-task--overlay', 'admin-task--priority' => $priorityQueue === 'privacy']) x-bind:style="checking && $el.classList.contains('admin-task--priority') ? { boxShadow: 'none', backgroundColor: 'transparent' } : {}">
                                    <span class="admin-task__subject" x-bind:style="checking && $el.closest('.admin-task--priority') ? { fontWeight: '500' } : {}">
                                        <x-filament::icon icon="heroicon-o-shield-check" class="admin-task__icon" />
                                        Yêu cầu riêng tư
                                    </span>
                                    <span class="admin-task__quantity"><x-admin.pending-value :intrinsic-neutral="true" target="setDays,$refresh" size="short" pending="checking" visible="showPending">{{ number_format((int) $privacy['open'], 0, ',', '.') }} yêu cầu</x-admin.pending-value></span>
                                    <span class="admin-task__detail">
                                        <x-admin.pending-value :intrinsic-neutral="true" align="end" target="setDays,$refresh" size="medium" pending="checking" visible="showPending">
                                        @if ((int) $privacy['overdue'] > 0)
                                            <a class="admin-task__sublink admin-tone--danger" href="{{ $privacy['overdueUrl'] }}" wire:navigate x-bind:inert="checking">Ưu tiên · {{ number_format((int) $privacy['overdue'], 0, ',', '.') }} quá hạn</a>
                                        @else
                                            <span class="admin-muted">Không quá hạn</span>
                                        @endif
                                        </x-admin.pending-value>
                                    </span>
                                    <x-filament::icon icon="heroicon-o-chevron-right" class="admin-task__arr" />
                                    <a class="admin-task__overlay-link" href="{{ $privacy['openUrl'] }}" wire:navigate x-bind:inert="checking" aria-label="Yêu cầu riêng tư — {{ (int) $privacy['open'] }} yêu cầu đang mở"></a>
                                </div>
                            @endif

                            {{-- VIP & Giới thiệu --}}
                            @if (isset($workErrors['monetization']))
                                <div class="admin-task admin-task--error" role="alert">
                                    <span>Không tải được phần kiểm duyệt VIP &amp; giới thiệu.</span>
                                    <button type="button" class="admin-link-btn" x-on:click="submitQuery('$refresh')" x-bind:aria-disabled="checking ? 'true' : null">Thử lại</button>
                                </div>
                            @elseif ($monetization && ($monetization['visible'] ?? false))
                                @if (($monetization['vip']['visible'] ?? false))
                                    <a @class(['admin-task', 'admin-task--priority' => $priorityQueue === 'vip']) x-bind:style="checking && $el.classList.contains('admin-task--priority') ? { boxShadow: 'none', backgroundColor: 'transparent' } : {}" x-bind:inert="checking" x-bind:aria-hidden="checking ? 'true' : null" href="{{ $monetization['vip']['url'] }}" wire:navigate>
                                        <span class="admin-task__subject" x-bind:style="checking && $el.closest('.admin-task--priority') ? { fontWeight: '500' } : {}">
                                            <x-filament::icon icon="heroicon-o-sparkles" class="admin-task__icon" />
                                            Đơn VIP chờ thanh toán
                                        </span>
                                        <span class="admin-task__quantity"><x-admin.pending-value :intrinsic-neutral="true" target="setDays,$refresh" size="short" pending="checking" visible="showPending">{{ number_format((int) $monetization['vip']['pending'], 0, ',', '.') }} đơn</x-admin.pending-value></span>
                                        <span class="admin-task__detail"><x-admin.pending-value :intrinsic-neutral="true" align="end" target="setDays,$refresh" size="medium" pending="checking" visible="showPending">@if ($priorityQueue === 'vip')<span class="admin-task__priority-label">Ưu tiên · </span>@endif {{ $vnd($monetization['vip']['pending_amount'] ?? 0) }} · VietQR</x-admin.pending-value></span>
                                        <x-filament::icon icon="heroicon-o-chevron-right" class="admin-task__arr" />
                                    </a>
                                @endif
                                @if (($monetization['referrals']['visible'] ?? false))
                                    <a @class(['admin-task', 'admin-task--priority' => $priorityQueue === 'referrals']) x-bind:style="checking && $el.classList.contains('admin-task--priority') ? { boxShadow: 'none', backgroundColor: 'transparent' } : {}" x-bind:inert="checking" x-bind:aria-hidden="checking ? 'true' : null" href="{{ $monetization['referrals']['urls']['flagged_any'] ?? $monetization['referrals']['urls']['fraud_flagged'] }}" wire:navigate>
                                        <span class="admin-task__subject" x-bind:style="checking && $el.closest('.admin-task--priority') ? { fontWeight: '500' } : {}">
                                            <x-filament::icon icon="heroicon-o-users" class="admin-task__icon" />
                                            Lượt giới thiệu
                                        </span>
                                        <span class="admin-task__quantity"><x-admin.pending-value :intrinsic-neutral="true" target="setDays,$refresh" size="short" pending="checking" visible="showPending">{{ number_format((int) $monetization['referrals']['flagged_any'], 0, ',', '.') }} lượt</x-admin.pending-value></span>
                                        <span class="admin-task__detail admin-tone--warn"><x-admin.pending-value :intrinsic-neutral="true" align="end" target="setDays,$refresh" size="medium" pending="checking" visible="showPending">@if ($priorityQueue === 'referrals')<span class="admin-task__priority-label">Ưu tiên · </span>@endif Bị đánh dấu</x-admin.pending-value></span>
                                        <x-filament::icon icon="heroicon-o-chevron-right" class="admin-task__arr" />
                                    </a>
                                @endif
                            @endif

                            @if ($withdrawals && ($withdrawals['accessible'] ?? false) && count($withdrawals['oldest'] ?? []) > 0)
                                <details class="admin-morelist" data-admin-oldest x-bind:inert="checking">
                                    <summary>
                                        <x-filament::icon icon="heroicon-o-chevron-right" class="admin-morelist__chevron" />
                                        Lệnh rút chờ lâu nhất
                                    </summary>
                                    @foreach ($withdrawals['oldest'] as $item)
                                        <a class="admin-taskdetail" href="{{ $item['url'] }}" wire:navigate>
                                            <span><x-admin.pending-value :intrinsic-neutral="true" target="setDays,$refresh" size="long" pending="checking" visible="showPending">{{ $item['transfer_code'] }} · {{ $item['member_name'] }}</x-admin.pending-value></span>
                                            <span><x-admin.pending-value :intrinsic-neutral="true" align="end" target="setDays,$refresh" size="long" pending="checking" visible="showPending">{{ $vnd($item['amount_vnd']) }} · {{ $item['wait_label'] }}</x-admin.pending-value></span>
                                        </a>
                                    @endforeach
                                </details>
                            @endif
                        </div>
                    @endif
                </section>

                <section class="admin-report" id="admin-report" aria-label="Hoạt động" x-bind:aria-busy="checking ? 'true' : null">
                    <div class="admin-reportbar">
                        <h2>Hoạt động</h2>
                        <div class="admin-segment admin-period-segment" role="group" aria-label="Khoảng thời gian">
                            @foreach (['7' => '7 ngày', '14' => '14 ngày', '30' => '30 ngày', '90' => '90 ngày'] as $value => $label)
                                <button type="button" class="admin-seg-btn" x-on:click="submitQuery('setDays', @js((string) $value))" x-bind:aria-disabled="checking ? 'true' : null" data-admin-period-command="setDays('{{ $value }}')" aria-pressed="{{ (string) $value === (string) $range ? 'true' : 'false' }}">{{ $label }}</button>
                            @endforeach
                        </div>
                    </div>

                    @if (($errors['chart'] ?? false) || ! is_array($period))
                        <div class="admin-sheet admin-blank admin-blank--err" role="alert">
                            <x-filament::icon icon="heroicon-o-exclamation-circle" class="admin-blank__icon" />
                            <strong>Chưa tải được báo cáo hoạt động</strong>
                            <span class="admin-muted">Dữ liệu hàng chờ vẫn sử dụng được.</span>
                            <button type="button" class="admin-btn admin-btn--control" x-on:click="submitQuery('$refresh')" x-bind:aria-disabled="checking ? 'true' : null">
                                <x-filament::icon icon="heroicon-o-arrow-path" class="admin-btn__icon" />
                                Thử lại
                            </button>
                        </div>
                    @else
                        <div class="admin-report__dates between muted small">
                            <span><x-admin.pending-value :intrinsic-neutral="true" target="setDays,$refresh" size="medium" pending="checking" visible="showPending">{{ $period['rangeLabel'] ?? '' }}</x-admin.pending-value></span>
                            <a class="admin-jump admin-jump--inline" href="{{ $period['executiveProfitUrl'] }}" x-bind:inert="checking" wire:navigate>
                                Xem báo cáo
                                <x-filament::icon icon="heroicon-o-arrow-up-right" class="admin-jump__tail" />
                            </a>
                        </div>
                        <div class="admin-report__body">
                            @include('filament.pages.partials.overview-plot', [
                                'plotId' => 'credited',
                                'plotTitle' => 'Tiền hoàn đã cộng ví',
                                'metricDisplay' => $vnd($period['credited']),
                                'plotSeries' => $period['series'],
                                'plotMax' => $period['maxAmount'],
                                'plotFormat' => 'currency',
                            ])
                            @include('filament.pages.partials.overview-plot', [
                                'plotId' => 'links',
                                'plotTitle' => 'Link đã đổi',
                                'metricDisplay' => number_format((int) $period['linkCount'], 0, ',', '.'),
                                'plotSeries' => $period['linkSeries'] ?? [],
                                'plotMax' => $period['linkMax'] ?? 1,
                                'plotFormat' => 'number',
                            ])
                            <div class="admin-sheet admin-profitbox between">
                                <div>
                                    <span class="admin-small admin-mid">Lợi nhuận ròng</span>
                                    <div class="admin-metric {{ ((int) $period['executiveNetProfit'] < 0 || ($period['executiveMarginAlert'] ?? false)) ? 'admin-tone--danger' : '' }}">
                                        <x-admin.pending-value :intrinsic-neutral="true" target="setDays,$refresh" size="medium" pending="checking" visible="showPending">{{ $vnd($period['executiveNetProfit']) }}</x-admin.pending-value>
                                    </div>
                                </div>
                                <a class="admin-jump admin-jump--inline" href="{{ $period['executiveProfitUrl'] }}" x-bind:inert="checking" aria-label="Xem báo cáo Lợi nhuận &amp; Tăng trưởng" wire:navigate>
                                    Xem lợi nhuận
                                    <x-filament::icon icon="heroicon-o-arrow-up-right" class="admin-jump__tail" />
                                </a>
                            </div>
                        </div>
                    @endif
                </section>
            </div>

            <aside class="admin-rail" aria-label="Trạng thái dịch vụ và lối tắt">
                <section x-bind:aria-busy="checking ? 'true' : null">
                    <h2>Trạng thái dịch vụ</h2>
                    @if (($errors['services'] ?? false) || $serviceRows === null)
                        <div class="admin-blank admin-blank--compact admin-blank--err" role="alert">
                            <span>{{ $errors['services'] ?? 'Không tải được trạng thái dịch vụ.' }}</span>
                            <button type="button" class="admin-link-btn" x-on:click="submitQuery('$refresh')" x-bind:aria-disabled="checking ? 'true' : null">Thử lại</button>
                        </div>
                    @else
                        @foreach ($serviceRows as $row)
                            <div class="admin-rail-stat">
                                <span>{{ $row['label'] }}</span>
                                <x-admin.pending-value :intrinsic-neutral="true" align="end" target="setDays,$refresh" size="medium" pending="checking" visible="showPending">
                                @if ($row['key'] === 'last-sync' && $row['tone'] === 'neutral')
                                    <strong class="admin-num">{{ $row['short_value'] ?? $row['value'] }}</strong>
                                @else
                                    <span class="admin-dot {{ $row['tone'] === 'ok' ? 'admin-dot--ok' : ($row['tone'] === 'attn' ? 'admin-dot--attn' : ($row['tone'] === 'err' ? 'admin-dot--err' : '')) }}">{{ $row['value'] }}</span>
                                @endif
                                </x-admin.pending-value>
                            </div>
                        @endforeach
                        @if ($session !== null && filled($session['checked_at'] ?? null))
                            <div class="admin-statusinfo">Kiểm tra phiên lúc <span style="display:inline-grid;max-inline-size:100%;vertical-align:baseline"><x-admin.pending-value :intrinsic-neutral="true" align="end" target="setDays,$refresh" size="medium" pending="checking" visible="showPending">{{ $session['checked_time'] ?? $session['checked_at'] }}</x-admin.pending-value></span></div>
                        @endif
                        <a class="admin-jump admin-space" href="{{ $session['worker_url'] ?? \App\Filament\Pages\ShopeeBrowserWorker::getUrl() }}" data-admin-loading-region="{{ \App\Filament\Pages\ShopeeBrowserWorker::loadingRegion()->navigationAttributes()['data-admin-loading-region'] }}" wire:navigate x-bind:inert="checking">
                            Xem kết nối Shopee
                            <x-filament::icon icon="heroicon-o-arrow-up-right" class="admin-jump__tail" />
                        </a>
                    @endif
                </section>

                <section x-bind:aria-busy="checking ? 'true' : null">
                    <h2>Số dư ví thành viên</h2>
                    @if (($errors['balances'] ?? false) || $balances === null)
                        <div class="admin-blank admin-blank--compact admin-blank--err" role="alert">
                            <span>{{ $errors['balances'] ?? 'Không tải được số dư ví thành viên.' }}</span>
                            <button type="button" class="admin-link-btn" x-on:click="submitQuery('$refresh')" x-bind:aria-disabled="checking ? 'true' : null">Thử lại</button>
                        </div>
                    @else
                        <div class="admin-rail-stat">
                            <span>Khả dụng</span>
                            <strong class="money"><x-admin.pending-value :intrinsic-neutral="true" align="end" target="setDays,$refresh" size="medium" pending="checking" visible="showPending">{{ $vnd($balances['available']) }}</x-admin.pending-value></strong>
                        </div>
                        <div class="admin-rail-stat">
                            <span>Đang tạm giữ</span>
                            <strong class="money"><x-admin.pending-value :intrinsic-neutral="true" align="end" target="setDays,$refresh" size="medium" pending="checking" visible="showPending">{{ $vnd($balances['held']) }}</x-admin.pending-value></strong>
                        </div>
                        <div class="admin-rail-stat">
                            <span>Chờ đối soát</span>
                            <strong class="money"><x-admin.pending-value :intrinsic-neutral="true" align="end" target="setDays,$refresh" size="medium" pending="checking" visible="showPending">{{ $vnd($balances['pending_reconciliation']) }}</x-admin.pending-value></strong>
                        </div>
                        @if (! empty($balances['ledgerUrl']))
                            @php
                                $walletLoadingAttributes = new \Illuminate\View\ComponentAttributeBag(\App\Filament\Resources\WalletTransactions\Tables\WalletTransactionsTable::loadingRegion()->navigationAttributes());
                            @endphp
                            <div class="admin-space">
                                <a class="admin-jump admin-jump--inline" href="{{ $balances['ledgerUrl'] }}" {{ $walletLoadingAttributes }} wire:navigate x-bind:inert="checking">
                                    Mở sổ cái ví
                                    <x-filament::icon icon="heroicon-o-arrow-up-right" class="admin-jump__tail" />
                                </a>
                            </div>
                        @endif
                    @endif
                </section>

                <section>
                    <h2>Truy cập nhanh</h2>
                    @foreach ($quickLinks as $link)
                        @php($quickLinkAttributes = $link['attributes'] ?? [])
                        <a class="admin-jump admin-jump--quick" href="{{ $link['url'] }}"@foreach ($quickLinkAttributes as $attrName => $attrValue) {{ $attrName }}="{{ $attrValue }}"@endforeach wire:navigate>
                            <x-filament::icon :icon="$link['icon']" class="admin-jump__lead" />
                            <span>{{ $link['label'] }}</span>
                            <x-filament::icon icon="heroicon-o-arrow-up-right" class="admin-jump__tail" />
                        </a>
                    @endforeach
                </section>

                @if ($privacy && ($privacy['accessible'] ?? false) && (int) $privacy['open'] > 0)
                    <section x-bind:aria-busy="checking ? 'true' : null">
                        <h2>Thời hạn phản hồi</h2>
                        <p class="admin-small admin-mid">
                            <x-admin.pending-value :intrinsic-neutral="true" target="setDays,$refresh" size="long" pending="checking" visible="showPending">
                            @if ((int) $privacy['overdue'] > 0)
                                {{ (int) $privacy['overdue'] }} trong {{ (int) $privacy['open'] }} yêu cầu riêng tư đã quá hạn.
                            @else
                                {{ (int) $privacy['open'] }} yêu cầu riêng tư đang mở, chưa có yêu cầu quá hạn.
                            @endif
                            </x-admin.pending-value>
                        </p>
                        @if ((int) $privacy['overdue'] > 0 && filled($privacy['overdueUrl'] ?? null))
                            <div class="admin-space">
                                <a class="admin-jump admin-jump--inline" href="{{ $privacy['overdueUrl'] }}" wire:navigate x-bind:inert="checking">
                                    Xem yêu cầu quá hạn
                                    <x-filament::icon icon="heroicon-o-arrow-up-right" class="admin-jump__tail" />
                                </a>
                            </div>
                        @endif
                    </section>
                @endif
            </aside>
        </div>
    </x-admin.pending-query>
</x-filament-panels::page>
