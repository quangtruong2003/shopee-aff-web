<x-filament-panels::page>
    <div class="admin-operations">
        <section aria-label="Trạng thái tài chính hiện tại">
            {{ $this->content }}
        </section>

        <div class="admin-operations__grid">
            <section class="admin-operations__card" aria-labelledby="credited-title">
                <div class="admin-operations__head">
                    <div>
                        <h2 id="credited-title">Tiền hoàn đã cộng ví</h2>
                        <strong class="admin-operations__amount">{{ number_format($credited, 0, ',', '.') }} ₫</strong>
                    </div>
                    <label class="admin-operations__range">
                        <span>Khoảng thời gian</span>
                        <select wire:model.live="days">
                            <option value="7">7 ngày</option>
                            <option value="30">30 ngày</option>
                            <option value="90">90 ngày</option>
                        </select>
                    </label>
                </div>
                <div class="admin-operations__chart" role="list" aria-label="Tiền hoàn theo ngày">
                    @foreach ($series as $day)
                        @php($height = (int) round($day['amount'] / $maxAmount * 100))
                        <div role="listitem" class="admin-operations__bar-slot" title="{{ $day['date'] }} · {{ number_format($day['amount'], 0, ',', '.') }} ₫">
                            <span class="admin-operations__bar" style="--amount: {{ $height }}%"></span>
                            <span class="fi-sr-only">{{ $day['date'] }} {{ number_format($day['amount'], 0, ',', '.') }} đồng</span>
                        </div>
                    @endforeach
                </div>
                <div class="admin-operations__dates" aria-hidden="true"><span>{{ $series[0]['date'] }}</span><span>{{ end($series)['date'] }}</span></div>
                <div class="admin-operations__mini">
                    <a href="{{ $linksUrl }}"><span>Link đã đổi</span><strong>{{ number_format($linkCount, 0, ',', '.') }}</strong></a>
                    <div><span>Hoa hồng sau hoàn tiền</span><strong>{{ number_format($margin, 0, ',', '.') }} ₫</strong></div>
                </div>
            </section>

            <section class="admin-operations__card" aria-labelledby="pending-title">
                <div class="admin-operations__head">
                    <h2 id="pending-title">Cần xử lý</h2>
                    <a class="admin-operations__link" href="{{ $pendingUrl }}">Tất cả lệnh chờ</a>
                </div>
                <ul class="admin-operations__queue">
                    @forelse ($withdrawals as $withdrawal)
                        <li>
                            <a href="{{ $withdrawalUrls[$withdrawal->id] }}">
                                <span><strong>{{ $withdrawal->transfer_code }}</strong><small>{{ $withdrawal->created_at->format('H:i · d/m') }}</small></span>
                                <strong>{{ number_format($withdrawal->net_amount_vnd, 0, ',', '.') }} ₫</strong>
                            </a>
                        </li>
                    @empty
                        <li class="admin-operations__empty">Không có lệnh rút chờ xử lý.</li>
                    @endforelse
                </ul>
                <a class="admin-operations__followup" href="{{ $clawbackUrl }}">
                    <span>Cảnh báo Clawback</span><strong>{{ $clawbacks }} đơn</strong>
                </a>
            </section>
        </div>

        <section class="admin-operations__card" aria-labelledby="services-title">
            <h2 id="services-title">Tích hợp & đối soát</h2>
            <div class="admin-operations__services">
                <a href="{{ $emailUrl }}">
                    <x-filament::icon icon="heroicon-o-envelope" />
                    <span><strong>Email Resend</strong><small>{{ $lastMail['status'] ?? ($mailReady ? 'Đã cấu hình gửi email' : 'Chưa cấu hình gửi email') }}</small></span>
                </a>
                <a href="{{ $telegramUrl }}">
                    <x-filament::icon icon="heroicon-o-paper-airplane" />
                    <span><strong>Telegram</strong><small>{{ $telegramReady ? 'Đã cấu hình bot' : 'Chưa cấu hình bot' }}</small></span>
                </a>
                <a href="{{ $importUrl }}">
                    <x-filament::icon icon="heroicon-o-arrow-path" />
                    <span><strong>Đồng bộ đơn</strong><small>{{ $lastImport ? 'Báo cáo gần nhất '.$lastImport->format('H:i · d/m') : 'Chưa có báo cáo nhập' }}</small></span>
                </a>
            </div>
        </section>
    </div>
</x-filament-panels::page>
