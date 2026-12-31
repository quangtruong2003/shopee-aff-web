@php
    $columnLabels = [
        'source' => 'Nguồn dữ liệu',
        'order_id' => 'Mã đơn hàng',
        'item_id' => 'Mã sản phẩm',
        'model_id' => 'Mã phân loại',
        'item_name' => 'Tên sản phẩm',
        'quantity' => 'Số lượng',
        'shopee_status' => 'Trạng thái Shopee',
        'item_status' => 'Trạng thái sản phẩm',
        'fraud_status' => 'Trạng thái gian lận',
        'invalid_reason' => 'Lý do không hợp lệ',
        'buyer_type' => 'Loại người mua',
        'order_amount' => 'Giá trị đơn',
        'gross_commission' => 'Hoa hồng gộp',
        'mcn_fee' => 'Phí MCN',
        'net_commission' => 'Hoa hồng ròng',
        'net_commission_vnd' => 'Hoa hồng ròng',
        'clicked_at' => 'Thời điểm click',
        'ordered_at' => 'Thời điểm đặt',
        'completed_at' => 'Thời điểm hoàn thành',
        'sub_id' => 'Sub ID',
        'sub1' => 'Sub ID 1',
        'sub2' => 'Sub ID 2',
        'sub3' => 'Sub ID 3',
        'sub4' => 'Sub ID 4',
        'sub5' => 'Sub ID 5',
    ];
    $importTabs = [
        'file' => 'Cách 1 · Tải file báo cáo (CSV / XLSX)',
        'api' => 'Cách 2 · Đồng bộ tự động từ API',
    ];
@endphp
<x-filament-panels::page>
    <div class="shopee-admin-import">
        @if (! empty($syncTelemetry))
            <section class="admin-sync-telemetry" aria-label="Trạng thái đồng bộ đơn hàng tự động">
                <div class="admin-sync-telemetry__header">
                    <div class="admin-sync-telemetry__title-group">
                        <h2 class="admin-sync-telemetry__title">Đồng bộ đơn hàng Shopee tự động</h2>
                        <span class="admin-sync-pill admin-sync-pill--{{ $syncTelemetry['status_tone'] }}">
                            {{ $syncTelemetry['status_label'] }}
                        </span>
                    </div>
                    <x-filament::button
                        tag="a"
                        :href="$syncTelemetry['settings_url']"
                        :spa-mode="true"
                        color="gray"
                        size="xs"
                        outlined
                        icon="heroicon-o-cog-6-tooth"
                    >
                        Điều chỉnh chu kỳ
                    </x-filament::button>
                </div>

                <details data-sync-metrics @if (($syncTelemetry['last_status'] ?? '') === 'error' || ($syncTelemetry['historical_reconcile']['status'] ?? '') === 'error') open @endif>
                    <summary>Chi tiết lịch chạy và kết quả đồng bộ</summary>
                    <div class="admin-sync-telemetry__grid">
                        <div class="admin-sync-telemetry__cell">
                            <span class="admin-sync-telemetry__label">Chu kỳ định kỳ</span>
                            <strong class="admin-sync-telemetry__value">{{ $syncTelemetry['interval_label'] }}</strong>
                            <small class="admin-sync-telemetry__sub">
                                Quét {{ $syncTelemetry['lookback_days'] }} ngày · Đối soát sâu {{ $syncTelemetry['reconcile_days'] }} ngày (03:45 VN)
                            </small>
                        </div>
                        <div class="admin-sync-telemetry__cell">
                            <span class="admin-sync-telemetry__label">Nguồn API</span>
                            <strong class="admin-sync-telemetry__value">{{ $syncTelemetry['provider_label'] }}</strong>
                            <small class="admin-sync-telemetry__sub">
                                {{ $syncTelemetry['can_auto_sync'] ? 'Khóa API đã sẵn sàng' : 'Chưa đủ khóa API cho nguồn đã chọn' }}
                            </small>
                        </div>
                        <div class="admin-sync-telemetry__cell">
                            <span class="admin-sync-telemetry__label">Đồng bộ gần nhất</span>
                            <strong class="admin-sync-telemetry__value">{{ $syncTelemetry['last_run_at'] ?? 'Chưa chạy' }}</strong>
                            <small class="admin-sync-telemetry__sub">
                                @if ($syncTelemetry['last_status'] !== null)
                                    Nguồn: {{ $syncTelemetry['last_source_label'] }}
                                @else
                                    Lịch nền chạy theo cron <code>{{ $syncTelemetry['cron'] }}</code>
                                @endif
                            </small>
                        </div>
                        <div class="admin-sync-telemetry__cell">
                            <span class="admin-sync-telemetry__label">Kết quả gần nhất</span>
                            <div class="admin-sync-telemetry__status-line">
                                <span class="admin-sync-pill admin-sync-pill--{{ $syncTelemetry['last_status_tone'] }}">
                                    {{ $syncTelemetry['last_status_label'] }}
                                </span>
                            </div>
                            <small class="admin-sync-telemetry__sub">
                                @if ($syncTelemetry['last_status'] === 'ok')
                                    Tổng {{ number_format((int) ($syncTelemetry['last_summary']['total_rows'] ?? 0)) }} ·
                                    Mới {{ number_format((int) ($syncTelemetry['last_summary']['inserted_rows'] ?? 0)) }} ·
                                    Cập nhật {{ number_format((int) ($syncTelemetry['last_summary']['updated_rows'] ?? 0)) }}
                                @elseif ($syncTelemetry['last_status'] === 'empty')
                                    0 đơn mới trong cửa sổ quét
                                @elseif ($syncTelemetry['last_status'] === 'error')
                                    {{ $syncTelemetry['last_error_code'] ? 'Mã lỗi: '.$syncTelemetry['last_error_code'] : 'Cần kiểm tra cấu hình API' }}
                                @else
                                    Chưa ghi nhận lượt đồng bộ nào
                                @endif
                            </small>
                        </div>
                    </div>

                    @if (! empty($syncTelemetry['historical_reconcile']))
                        @php
                            $hist = $syncTelemetry['historical_reconcile'];
                        @endphp
                        <div class="admin-sync-telemetry__sub" data-historical-reconcile>
                            <strong>Đối soát lịch sử tự động:</strong> {{ $hist['status_label'] }} ·
                            Kiểm tra gần nhất: {{ $hist['last_run_at'] ?? 'chưa có' }} ·
                            Đã xử lý {{ number_format((int) $hist['processed_batches'], 0, ',', '.') }} lô /
                            {{ number_format((int) $hist['total_checked'], 0, ',', '.') }} dòng ·
                            Cập nhật {{ number_format((int) $hist['total_updated'], 0, ',', '.') }} ·
                            Biến động {{ number_format((int) $hist['total_delta_vnd'], 0, ',', '.') }}đ
                            @if ((int) $hist['anomaly_blocked_count'] > 0) · Bỏ qua an toàn {{ number_format((int) $hist['anomaly_blocked_count'], 0, ',', '.') }} dòng @endif
                            @if ($hist['status'] === 'error' && filled($hist['last_error'])) · <span role="alert">Lỗi{{ filled($hist['last_error_code']) ? ' ('.$hist['last_error_code'].')' : '' }}: {{ $hist['last_error'] }}</span> @endif
                        </div>
                    @endif

                    @if ($syncTelemetry['last_status'] === 'error' && filled($syncTelemetry['last_error']))
                        <div class="admin-sync-telemetry__error" role="alert">
                            <strong>
                                Lỗi đồng bộ gần nhất{{ filled($syncTelemetry['last_error_code']) ? ' ('.$syncTelemetry['last_error_code'].')' : '' }}:
                            </strong>
                            <span>{{ $syncTelemetry['last_error'] }}</span>
                        </div>
                    @endif

                    @if (! empty($syncTelemetry['recent_runs']))
                        <details class="admin-sync-telemetry__runs">
                            <summary>Lịch sử {{ count($syncTelemetry['recent_runs']) }} lượt đồng bộ gần nhất</summary>
                            <div class="admin-sync-telemetry__table-wrap">
                                <table class="admin-sync-telemetry__table">
                                    <thead>
                                        <tr>
                                            <th scope="col">Thời điểm (VN)</th>
                                            <th scope="col">Nguồn</th>
                                            <th scope="col">Trạng thái</th>
                                            <th scope="col">Khoảng ngày</th>
                                            <th scope="col">Kết quả</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @foreach ($syncTelemetry['recent_runs'] as $run)
                                            <tr>
                                                <td>{{ $run['run_at'] }}</td>
                                                <td>{{ $run['source_label'] }}</td>
                                                <td>
                                                    <span class="admin-sync-pill admin-sync-pill--{{ $run['status_tone'] }}">
                                                        {{ $run['status_label'] }}
                                                    </span>
                                                </td>
                                                <td>{{ $run['range'] }}</td>
                                                <td>{{ $run['detail'] }}</td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                        </details>
                    @endif
                </details>
            </section>
        @endif

        @if ($lastBatchSummary)
            <div class="shopee-admin-import__batch-summary" role="status" aria-live="polite">
                <div class="shopee-admin-import__batch-header">
                    <div>
                        <div class="shopee-admin-import__batch-title">
                            Đã ghi nhận Đợt Import #{{ $lastBatchSummary['id'] }} ({{ $lastBatchSummary['filename'] }})
                        </div>
                        <div class="shopee-admin-import__batch-details">
                            Tổng {{ number_format($lastBatchSummary['total_rows']) }} dòng ·
                            Mới: <strong>{{ number_format($lastBatchSummary['inserted_rows']) }}</strong> ·
                            Cập nhật: <strong>{{ number_format($lastBatchSummary['updated_rows']) }}</strong> ·
                            Hủy: <strong>{{ number_format($lastBatchSummary['cancelled_rows']) }}</strong> ·
                            Truy thu: <strong>{{ number_format($lastBatchSummary['clawback_rows']) }}</strong> ·
                            Biến động hoàn tiền: <strong>{{ ($lastBatchSummary['total_delta_vnd'] >= 0 ? '+' : '') . number_format($lastBatchSummary['total_delta_vnd'], 0, ',', '.') }}đ</strong>
                        </div>
                    </div>
                    <div class="shopee-admin-import__form-actions">
                        <x-filament::button tag="a" :href="$lastBatchSummary['url']" :spa-mode="true" color="success" size="sm">
                            Xem chi tiết đợt Import
                        </x-filament::button>
                        <x-filament::button tag="a" :href="\App\Filament\Resources\CashbackOrders\CashbackOrderResource::getUrl('index')" :spa-mode="true" color="gray" size="sm" outlined>
                            Xem đơn hoàn tiền
                        </x-filament::button>
                    </div>
                </div>
            </div>
        @endif

        <div
            class="shopee-admin-import__mode-tabs"
            role="tablist"
            aria-label="Chọn phương thức nhập đơn hàng"
            x-data="{
                onTabKeydown(e) {
                    const tabs = Array.from($el.querySelectorAll('[role=tab]:not(:disabled)'));
                    const idx = tabs.indexOf(e.target);
                    if (idx === -1) return;
                    let next = null;
                    if (e.key === 'ArrowRight') next = (idx + 1) % tabs.length;
                    else if (e.key === 'ArrowLeft') next = (idx - 1 + tabs.length) % tabs.length;
                    else if (e.key === 'Home') next = 0;
                    else if (e.key === 'End') next = tabs.length - 1;
                    if (next !== null) {
                        e.preventDefault();
                        tabs[next].focus();
                        tabs[next].click();
                    }
                }
            }"
            x-on:keydown="onTabKeydown($event)"
        >
            @foreach ($importTabs as $modeKey => $modeLabel)
                <button
                    type="button"
                    role="tab"
                    id="import-tab-{{ $modeKey }}"
                    aria-controls="import-mode-panel"
                    aria-selected="{{ $activeMode === $modeKey ? 'true' : 'false' }}"
                    tabindex="{{ $activeMode === $modeKey ? '0' : '-1' }}"
                    wire:click="setImportMode('{{ $modeKey }}')"
                    wire:loading.attr="disabled"
                    wire:target="runDryRun,runApiSyncDryRun,resetPreview,mountAction,callMountedAction"
                    class="alt-tab {{ $activeMode === $modeKey ? 'is-active' : '' }}"
                >
                    {{ $modeLabel }}
                </button>
            @endforeach
        </div>

        <div
            role="tabpanel"
            id="import-mode-panel"
            aria-labelledby="import-tab-{{ $activeMode }}"
            class="admin-loading-shell shopee-admin-import"
            wire:loading.attr="aria-busy"
            wire:target="setImportMode,runDryRun,runApiSyncDryRun"
        >
            <div class="admin-loading-overlay" wire:loading.flex.delay.default wire:target="setImportMode" aria-hidden="true">
                <div class="admin-skeleton-block" style="display: grid; gap: 0.75rem; width: 100%; padding: 1.25rem;">
                    <span class="admin-shimmer admin-skeleton-line admin-skeleton-line--lg"></span>
                    <span class="admin-shimmer admin-skeleton-line admin-skeleton-line--sm"></span>
                    <span class="admin-shimmer admin-skeleton-row"></span>
                    <span class="admin-shimmer admin-skeleton-row"></span>
                </div>
            </div>

            <div class="shopee-admin-import" wire:loading.class="admin-loading-dim" wire:target="setImportMode">
                @if ($activeMode === 'file')
                    <form wire:submit="runDryRun" class="shopee-admin-import__form">
                        {{ $this->form }}

                        <div class="shopee-admin-import__form-actions">
                            <x-filament::button
                                type="submit"
                                color="primary"
                                icon="heroicon-o-document-magnifying-glass"
                                :loading-indicator="false"
                                wire:loading.attr="disabled"
                                wire:target="runDryRun,resetPreview,mountAction,callMountedAction"
                            >
                                <span class="admin-btn-inline" wire:loading.attr="aria-busy" wire:target="runDryRun">
                                    <span class="admin-btn-inline__label">Xem trước đối soát thử</span>
                                    <span class="admin-btn-inline__spinner" aria-hidden="true"></span>
                                </span>
                            </x-filament::button>

                            @if ($preview !== null)
                                <x-filament::button
                                    type="button"
                                    color="gray"
                                    wire:click="resetPreview"
                                    wire:loading.attr="disabled"
                                    wire:target="runDryRun,resetPreview,mountAction,callMountedAction"
                                >
                                    Hủy kết quả xem trước
                                </x-filament::button>
                            @endif
                        </div>
                    </form>
                @else
                    <x-filament::section
                        heading="Đồng bộ đơn hàng thủ công từ API Shopee"
                        description="Kéo đơn hàng affiliate trực tiếp từ phiên LG Shopee Worker (cookie sẵn trên LG), AddLiveTag Conversion API hoặc Shopee Affiliate Open API. Dữ liệu luôn xem trước (Dry-run) trước khi ghi vào sổ cái ví."
                    >
                        @if ($lastApiSyncAt)
                            <p class="alt-muted-note">Lần đồng bộ thành công gần nhất: <strong>{{ $lastApiSyncAt }}</strong></p>
                        @endif

                        @if (! $addLiveTagConfigured)
                            <div class="admin-empty-state" style="margin-top: 0.75rem;">
                                <div class="admin-empty-state__icon" aria-hidden="true">
                                    <x-filament::icon icon="heroicon-o-key" class="h-6 w-6" />
                                </div>
                                <div class="admin-empty-state__title">Chưa cấu hình khóa API đồng bộ đơn Shopee</div>
                                <p class="admin-empty-state__desc">Vào Cài đặt hệ thống để thêm AddLiveTag API Key chính hoặc Shopee Open API App ID & Secret trước khi đồng bộ đơn hàng.</p>
                                <div class="admin-empty-state__actions">
                                    <x-filament::button tag="a" :href="\App\Filament\Pages\ManageSettings::getUrl(['section' => 'shopee'])" :spa-mode="true" color="primary" size="sm">
                                        Cấu hình API Shopee
                                    </x-filament::button>
                                </div>
                            </div>
                        @else
                            <form wire:submit="runApiSyncDryRun" class="shopee-admin-import__form" style="margin-top: 0.75rem;">
                                <div class="alt-filter-grid">
                                    <label class="alt-checkbox" style="grid-column: 1 / -1;">
                                        <input type="checkbox" wire:model.live="syncAllTime">
                                        <span>Đồng bộ toàn bộ lịch sử đơn hàng (lấy tất cả đơn trong 365 ngày qua)</span>
                                    </label>
                                    <label class="alt-field">
                                        <span>Từ ngày (giờ VN)</span>
                                        <input type="date" wire:model="syncFrom" class="alt-input" @disabled($syncAllTime) @error('syncFrom') aria-invalid="true" @enderror>
                                        @error('syncFrom')
                                            <span class="shopee-admin-settings__error" role="alert">{{ $message }}</span>
                                        @enderror
                                    </label>
                                    <label class="alt-field">
                                        <span>Đến ngày (giờ VN)</span>
                                        <input type="date" wire:model="syncTo" class="alt-input" @disabled($syncAllTime) @error('syncTo') aria-invalid="true" @enderror>
                                        @error('syncTo')
                                            <span class="shopee-admin-settings__error" role="alert">{{ $message }}</span>
                                        @enderror
                                    </label>
                                    <label class="alt-field">
                                        <span>Trạng thái đơn</span>
                                        <select wire:model="syncStatus" class="alt-input">
                                            <option value="all">Tất cả trạng thái</option>
                                            <option value="unpaid">Chưa thanh toán</option>
                                            <option value="pending">Đang xử lý / Chờ xác nhận</option>
                                            <option value="paid">Đã thanh toán</option>
                                            <option value="completed">Hoàn thành</option>
                                            <option value="cancelled">Đã hủy</option>
                                            <option value="invalid">Không hợp lệ</option>
                                        </select>
                                    </label>
                                    <label class="alt-field">
                                        <span>Lọc theo mã theo dõi Sub ID (tùy chọn)</span>
                                        <input type="text" wire:model="syncSubId" placeholder="VD: u12 hoặc cb" class="alt-input">
                                    </label>
                                    <label class="alt-field">
                                        <span>Mã đơn hàng Shopee (tùy chọn)</span>
                                        <input type="text" wire:model="syncOrderId" placeholder="VD: 261210ABC..." class="alt-input">
                                    </label>
                                </div>

                                <div class="shopee-admin-import__form-actions">
                                    <x-filament::button
                                        type="submit"
                                        color="primary"
                                        icon="heroicon-o-arrow-path"
                                        :loading-indicator="false"
                                        wire:loading.attr="disabled"
                                        wire:target="runApiSyncDryRun,resetPreview,mountAction,callMountedAction"
                                    >
                                        <span class="admin-btn-inline" wire:loading.attr="aria-busy" wire:target="runApiSyncDryRun">
                                            <span class="admin-btn-inline__label">Xem trước đồng bộ API</span>
                                            <span class="admin-btn-inline__spinner" aria-hidden="true"></span>
                                        </span>
                                    </x-filament::button>

                                    @if ($preview !== null)
                                        <x-filament::button
                                            type="button"
                                            color="gray"
                                            wire:click="resetPreview"
                                            wire:loading.attr="disabled"
                                            wire:target="runApiSyncDryRun,resetPreview,mountAction,callMountedAction"
                                        >
                                            Hủy kết quả xem trước
                                        </x-filament::button>
                                    @endif
                                </div>
                            </form>

                            @if ($apiSyncSummary)
                                <div class="alt-kpi-strip" style="margin-top: 1rem;">
                                    <div class="alt-kpi">
                                        <span>Tổng đơn từ API</span>
                                        <strong>{{ number_format((int) ($apiSyncSummary['orders'] ?? 0)) }}</strong>
                                    </div>
                                    <div class="alt-kpi">
                                        <span>Tổng giá trị đơn (GMV)</span>
                                        <strong>{{ number_format((float) ($apiSyncSummary['gmv'] ?? 0), 0, ',', '.') }}đ</strong>
                                    </div>
                                    <div class="alt-kpi">
                                        <span>Hoa hồng ước tính (sau phí MCN)</span>
                                        <strong>{{ number_format((float) ($apiSyncSummary['estimated_total_commission'] ?? 0), 0, ',', '.') }}đ</strong>
                                    </div>
                                    <div class="alt-kpi">
                                        <span>Lượt bấm / Tỷ lệ chuyển đổi</span>
                                        <strong>{{ number_format((int) ($apiSyncSummary['clicks'] ?? 0)) }} @if(isset($apiSyncSummary['conversion_rate']) && $apiSyncSummary['conversion_rate'] !== null) · {{ number_format((float) $apiSyncSummary['conversion_rate'], 1) }}% @endif</strong>
                                    </div>
                                </div>
                                @if (! empty($apiSyncSummary['truncated']))
                                    <p class="alt-warn-note" style="margin-top: 0.75rem;">
                                        Kết quả vượt giới hạn 5.000 dòng mỗi lượt ({{ number_format((int) ($apiSyncSummary['total_available'] ?? 0)) }} dòng). Hãy thu hẹp khoảng ngày để đồng bộ trọn vẹn.
                                    </p>
                                @endif
                            @endif
                        @endif
                    </x-filament::section>
                @endif

                @if ($lastError !== null && ($lastErrorSource === null || $lastErrorSource === $activeMode))
                    @php
                        $retryMethod = $lastErrorSource === 'api' ? 'runApiSyncDryRun' : 'runDryRun';
                    @endphp
                    <div class="admin-error-banner" role="alert">
                        <div class="admin-error-banner__body">
                            <strong>{{ $lastErrorSource === 'api' ? 'Không thể đồng bộ đơn từ AddLiveTag API' : 'Không thể phân tích tệp báo cáo' }}</strong>
                            <span>{{ $lastError }}</span>
                        </div>
                        <button
                            type="button"
                            class="admin-error-banner__retry"
                            wire:click="{{ $retryMethod }}"
                            wire:loading.attr="disabled"
                            wire:target="{{ $retryMethod }}"
                        >
                            <span class="admin-btn-inline" wire:loading.attr="aria-busy" wire:target="{{ $retryMethod }}">
                                <span class="admin-btn-inline__label">Thử lại</span>
                                <span class="admin-btn-inline__spinner" aria-hidden="true"></span>
                            </span>
                        </button>
                    </div>
                @endif
            </div>
        </div>

        <div
            class="admin-loading-shell"
            wire:loading.attr="aria-busy"
            wire:target="runDryRun,runApiSyncDryRun"
        >
            @if ($preview === null)
                <div
                    wire:loading.delay.short.block
                    wire:target="setImportMode,runDryRun,runApiSyncDryRun"
                    class="admin-shimmer--card admin-inline-skel admin-skel-region"
                    role="status"
                    aria-busy="true"
                    aria-label="Đang đối soát dữ liệu báo cáo Shopee"
                >
                    <span class="fi-sr-only">Đang phân tích và đối soát dữ liệu…</span>
                    <div class="admin-shimmer" style="width: 16rem; height: 1.05rem;"></div>
                    <div class="admin-inline-skel__kpis">
                        @for ($i = 0; $i < 6; $i++)
                            <div class="admin-inline-skel__kpi">
                                <div class="admin-shimmer" style="width: 64%; height: 0.75rem;"></div>
                                <div class="admin-shimmer" style="width: 52%; height: 1.4rem;"></div>
                            </div>
                        @endfor
                    </div>
                    <div class="admin-inline-skel__rows" aria-hidden="true">
                        @for ($r = 0; $r < 5; $r++)
                            <div class="admin-inline-skel__row">
                                <div class="admin-shimmer" style="width: 82%; height: 0.88rem;"></div>
                                <div class="admin-shimmer admin-shimmer--pill" style="width: 5.5rem; height: 1.3rem;"></div>
                                <div class="admin-shimmer" style="width: 72%; height: 0.88rem;"></div>
                                <div class="admin-shimmer" style="width: 65%; height: 0.88rem;"></div>
                            </div>
                        @endfor
                    </div>
                </div>
            @else
                <div class="admin-loading-overlay" wire:loading.flex.delay.default wire:target="runDryRun,runApiSyncDryRun" aria-hidden="true">
                    <div class="admin-skeleton-block" style="display: grid; gap: 1rem; width: 100%; padding: 1.25rem;">
                        <div class="shopee-admin-import__summary-grid" style="margin-bottom: 0;">
                            @for ($i = 0; $i < 6; $i++)
                                <div class="shopee-admin-import__metric">
                                    <span class="admin-shimmer admin-skeleton-line admin-skeleton-line--sm"></span>
                                    <span class="admin-shimmer admin-skeleton-line admin-skeleton-line--lg" style="margin-top: 0.5rem;"></span>
                                </div>
                            @endfor
                        </div>
                        <div class="shopee-admin-import__totals-grid" style="margin-bottom: 0;">
                            @for ($i = 0; $i < 3; $i++)
                                <div class="shopee-admin-import__metric">
                                    <span class="admin-shimmer admin-skeleton-line admin-skeleton-line--sm"></span>
                                    <span class="admin-shimmer admin-skeleton-line admin-skeleton-line--xl" style="margin-top: 0.5rem;"></span>
                                </div>
                            @endfor
                        </div>
                        <div style="display: grid; gap: 0.5rem;">
                            @for ($i = 0; $i < 5; $i++)
                                <span class="admin-shimmer admin-skeleton-row"></span>
                            @endfor
                        </div>
                    </div>
                </div>

                @php
                    $deltaVnd = (int) ($preview['total_delta_vnd'] ?? 0);
                    $deltaClass = $deltaVnd >= 0 ? 'shopee-admin-import__delta--positive' : 'shopee-admin-import__delta--negative';
                    $deltaPrefix = $deltaVnd >= 0 ? '+' : '';
                    $errors = $preview['errors'] ?? [];
                    $detectedColumns = $preview['detected_columns'] ?? [];
                    $previewRows = $preview['preview_rows'] ?? [];
                    $canCommitNow = $this->canCommit();
                    $hasClawbacks = ((int) ($preview['clawback_rows'] ?? 0)) > 0;
                @endphp

                <div wire:loading.class="admin-loading-dim" wire:target="runDryRun,runApiSyncDryRun,resetPreview">
                    <x-filament::section
                        heading="Bước 2: Kết quả đối soát thử — {{ $preview['filename'] ?? '' }}"
                        description="Chưa có dữ liệu nào được ghi vào cơ sở dữ liệu. Hãy kiểm tra kỹ các chỉ số biến động tiền hoàn trước khi xác nhận ghi."
                    >
                        <div class="shopee-admin-import__summary-grid">
                            <div class="shopee-admin-import__metric">
                                <div class="shopee-admin-import__metric-label">Tổng số dòng</div>
                                <div class="shopee-admin-import__metric-value">{{ number_format((int) ($preview['total_rows'] ?? 0)) }}</div>
                            </div>
                            <div class="shopee-admin-import__metric shopee-admin-import__metric--success">
                                <div class="shopee-admin-import__metric-label">Đơn mới</div>
                                <div class="shopee-admin-import__metric-value">{{ number_format((int) ($preview['inserted_rows'] ?? 0)) }}</div>
                            </div>
                            <div class="shopee-admin-import__metric shopee-admin-import__metric--info">
                                <div class="shopee-admin-import__metric-label">Cập nhật</div>
                                <div class="shopee-admin-import__metric-value">{{ number_format((int) ($preview['updated_rows'] ?? 0)) }}</div>
                            </div>
                            <div class="shopee-admin-import__metric">
                                <div class="shopee-admin-import__metric-label">Đơn hủy</div>
                                <div class="shopee-admin-import__metric-value">{{ number_format((int) ($preview['cancelled_rows'] ?? 0)) }}</div>
                            </div>
                            <div class="shopee-admin-import__metric {{ $hasClawbacks ? 'shopee-admin-import__metric--danger' : '' }}">
                                <div class="shopee-admin-import__metric-label">Truy thu (Clawback)</div>
                                <div class="shopee-admin-import__metric-value">{{ number_format((int) ($preview['clawback_rows'] ?? 0)) }}</div>
                            </div>
                            <div class="shopee-admin-import__metric shopee-admin-import__metric--warning">
                                <div class="shopee-admin-import__metric-label">Bỏ qua / Lỗi</div>
                                <div class="shopee-admin-import__metric-value">
                                    {{ number_format((int) ($preview['skipped_rows'] ?? 0)) }} / {{ count($errors) }}
                                </div>
                            </div>
                        </div>

                        <div class="shopee-admin-import__totals-grid">
                            <div class="shopee-admin-import__metric">
                                <div class="shopee-admin-import__metric-label">Tổng biến động tiền hoàn</div>
                                <div class="shopee-admin-import__metric-value {{ $deltaClass }}">
                                    {{ $deltaPrefix . number_format($deltaVnd, 0, ',', '.') }}đ
                                </div>
                            </div>
                            <div class="shopee-admin-import__metric">
                                <div class="shopee-admin-import__metric-label">Tổng hoa hồng ròng Shopee</div>
                                <div class="shopee-admin-import__metric-value">
                                    {{ number_format((int) ($preview['total_net_commission_vnd'] ?? 0), 0, ',', '.') }}đ
                                </div>
                            </div>
                            <div class="shopee-admin-import__metric">
                                <div class="shopee-admin-import__metric-label">Tổng tiền hoàn dự kiến</div>
                                <div class="shopee-admin-import__metric-value">
                                    {{ number_format((int) ($preview['total_cashback_vnd'] ?? 0), 0, ',', '.') }}đ
                                </div>
                            </div>
                        </div>

                        @if (! empty($detectedColumns))
                            <div class="shopee-admin-import__columns-box">
                                <div class="shopee-admin-import__sublabel">Cột dữ liệu tự động nhận diện từ báo cáo:</div>
                                <div class="shopee-admin-import__column-pills">
                                    @foreach ($detectedColumns as $canonical => $sourceHeader)
                                        <span class="shopee-admin-import__column-pill">
                                            <strong>{{ $columnLabels[$canonical] ?? $canonical }}</strong>
                                            <span class="shopee-admin-import__column-arrow">→</span>
                                            <span>{{ $sourceHeader }}</span>
                                        </span>
                                    @endforeach
                                </div>
                            </div>
                        @endif

                        @if (! empty($errors))
                            <div role="alert" class="shopee-admin-import__error-box">
                                <div class="shopee-admin-import__error-title">
                                    Phát hiện {{ count($errors) }} dòng lỗi (Cần khắc phục trước khi ghi vào hệ thống):
                                </div>
                                <ul class="shopee-admin-import__error-list">
                                    @foreach ($errors as $err)
                                        <li>Dòng {{ $err['row'] ?? '?' }}: {{ $err['reason'] ?? 'Lỗi không xác định' }}</li>
                                    @endforeach
                                </ul>
                            </div>
                        @endif

                        @if (! empty($previewRows))
                            <div>
                                <div class="shopee-admin-import__sublabel">
                                    Xem trước tối đa 25 dòng đầu tiên ({{ count($previewRows) }} / {{ number_format((int) ($preview['total_rows'] ?? 0)) }} dòng):
                                </div>
                                <div class="shopee-admin-import__table-scroll">
                                    <table class="shopee-admin-import__preview-table">
                                        <thead>
                                            <tr>
                                                <th scope="col">Dòng</th>
                                                <th scope="col">Hành động</th>
                                                <th scope="col">Mã đơn / Sản phẩm</th>
                                                <th scope="col">Thành viên</th>
                                                <th scope="col">Trạng thái Shopee</th>
                                                <th scope="col" class="num">Hoa hồng ròng</th>
                                                <th scope="col" class="num">Tỷ lệ</th>
                                                <th scope="col" class="num">Hoàn cũ → Mới</th>
                                                <th scope="col" class="num">Biến động</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            @foreach ($previewRows as $item)
                                                @php
                                                    $act = (string) ($item['action'] ?? 'skip');
                                                    $badgeModifier = match ($act) {
                                                        'insert' => 'insert',
                                                        'update' => 'update',
                                                        'clawback' => 'clawback',
                                                        'cancel' => 'cancel',
                                                        default => 'skip',
                                                    };
                                                    $actLabel = match ($act) {
                                                        'insert' => 'Mới',
                                                        'update' => 'Cập nhật',
                                                        'clawback' => 'Truy thu',
                                                        'cancel' => 'Hủy',
                                                        default => 'Bỏ qua',
                                                    };
                                                    $rowDelta = (int) ($item['delta_vnd'] ?? 0);
                                                    $rowDeltaClass = $rowDelta > 0 ? 'shopee-admin-import__delta--positive' : ($rowDelta < 0 ? 'shopee-admin-import__delta--negative' : '');
                                                @endphp
                                                <tr>
                                                    <td>#{{ $item['row'] ?? '' }}</td>
                                                    <td>
                                                        <span class="shopee-admin-import__badge shopee-admin-import__badge--{{ $badgeModifier }}">
                                                            {{ $actLabel }}
                                                        </span>
                                                    </td>
                                                    <td>
                                                        <div><strong>{{ $item['order_id'] ?? '' }}</strong></div>
                                                        @if (! empty($item['item_name']))
                                                            <div class="shopee-admin-import__item-name">{{ $item['item_name'] }}</div>
                                                        @endif
                                                    </td>
                                                    <td>{{ $item['user_label'] ?? '-' }}</td>
                                                    <td>{{ filled($item['shopee_status'] ?? null) ? \App\Models\CashbackOrder::labelForShopeeStatus((string) $item['shopee_status']) : '-' }}</td>
                                                    <td class="num">{{ number_format((int) ($item['net_commission_vnd'] ?? 0), 0, ',', '.') }}đ</td>
                                                    <td class="num">{{ (int) ($item['cashback_rate_percent'] ?? 0) }}%</td>
                                                    <td class="num">
                                                        {{ number_format((int) ($item['old_cashback_vnd'] ?? 0), 0, ',', '.') }}đ
                                                        →
                                                        <strong>{{ number_format((int) ($item['new_cashback_vnd'] ?? 0), 0, ',', '.') }}đ</strong>
                                                    </td>
                                                    <td class="num {{ $rowDeltaClass }}">
                                                        <strong>{{ ($rowDelta > 0 ? '+' : '') . number_format($rowDelta, 0, ',', '.') }}đ</strong>
                                                    </td>
                                                </tr>
                                            @endforeach
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                        @elseif (empty($errors))
                            <div class="admin-empty-state" style="margin-bottom: 1.25rem;">
                                <div class="admin-empty-state__icon" aria-hidden="true">
                                    <x-filament::icon icon="heroicon-o-document-magnifying-glass" class="h-6 w-6" />
                                </div>
                                <div class="admin-empty-state__title">Không có dòng đơn hàng nào trong kết quả đối soát</div>
                                <p class="admin-empty-state__desc">Thử nới lỏng khoảng thời gian lọc hoặc kiểm tra lại tệp báo cáo đã chọn.</p>
                                <div class="admin-empty-state__actions">
                                    <x-filament::button type="button" color="gray" size="sm" wire:click="resetPreview">
                                        Hủy kết quả xem trước
                                    </x-filament::button>
                                </div>
                            </div>
                        @endif

                        <div class="shopee-admin-import__commit-actions">
                            <div class="shopee-admin-import__commit-note">
                                @if ($canCommitNow)
                                    Đối soát sạch không có lỗi dòng. Bấm nút bên phải để ghi vào cơ sở dữ liệu và cập nhật sổ cái ví.
                                @else
                                    Nút xác nhận bị khóa cho đến khi báo cáo có dữ liệu hợp lệ và không phát sinh lỗi dòng.
                                @endif
                            </div>

                            <x-filament::button
                                type="button"
                                color="success"
                                size="lg"
                                icon="heroicon-o-check-badge"
                                :disabled="! $canCommitNow"
                                wire:click="mountAction('commitImport')"
                                wire:loading.attr="disabled"
                                wire:target="mountAction('commitImport')"
                            >
                                Xác nhận ghi vào hệ thống
                            </x-filament::button>
                        </div>
                    </x-filament::section>
                </div>
            @endif
        </div>
    </div>
</x-filament-panels::page>
