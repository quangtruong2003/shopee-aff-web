@php
    $columnLabels = [
        'order_id' => 'Mã đơn hàng',
        'item_id' => 'Mã sản phẩm',
        'model_id' => 'Mã phân loại',
        'item_name' => 'Tên sản phẩm',
        'shopee_status' => 'Trạng thái Shopee',
        'order_amount' => 'Giá trị đơn',
        'net_commission' => 'Hoa hồng ròng',
        'ordered_at' => 'Thời điểm đặt',
        'sub1' => 'Sub ID 1',
        'sub2' => 'Sub ID 2',
        'sub3' => 'Sub ID 3',
        'sub4' => 'Sub ID 4',
        'sub5' => 'Sub ID 5',
    ];
@endphp
<x-filament-panels::page>
    <div class="shopee-admin-import">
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
                    <x-filament::button tag="a" :href="$lastBatchSummary['url']" color="success" size="sm">
                        Xem chi tiết đợt Import
                    </x-filament::button>
                </div>
            </div>
        @endif

        <div class="shopee-admin-import__mode-tabs" role="tablist" aria-label="Chọn phương thức nhập đơn hàng">
            <button
                type="button"
                role="tab"
                wire:click="setImportMode('file')"
                class="alt-tab {{ $activeMode === 'file' ? 'is-active' : '' }}"
                aria-selected="{{ $activeMode === 'file' ? 'true' : 'false' }}"
            >
                Cách 1 · Tải file báo cáo (CSV / XLSX)
            </button>
            <button
                type="button"
                role="tab"
                wire:click="setImportMode('api')"
                class="alt-tab {{ $activeMode === 'api' ? 'is-active' : '' }}"
                aria-selected="{{ $activeMode === 'api' ? 'true' : 'false' }}"
            >
                Cách 2 · Đồng bộ tự động từ API
            </button>
        </div>

        @if ($activeMode === 'file')
            <form wire:submit="runDryRun" class="shopee-admin-import__form">
                {{ $this->form }}

                <div class="shopee-admin-import__form-actions">
                    <x-filament::button
                        type="submit"
                        color="primary"
                        icon="heroicon-o-document-magnifying-glass"
                        wire:loading.attr="disabled"
                        wire:target="runDryRun"
                    >
                        <span wire:loading.remove wire:target="runDryRun">Xem trước đối soát thử</span>
                        <span wire:loading wire:target="runDryRun">Đang phân tích tệp báo cáo…</span>
                    </x-filament::button>

                    @if ($preview !== null)
                        <x-filament::button
                            type="button"
                            color="gray"
                            wire:click="resetPreview"
                            wire:loading.attr="disabled"
                            wire:target="resetPreview"
                        >
                            Hủy kết quả xem trước
                        </x-filament::button>
                    @endif
                </div>
            </form>
        @else
            <x-filament::section
                heading="Đồng bộ đơn hàng tự động từ AddLiveTag API"
                description="Lấy trực tiếp đơn hàng affiliate Shopee đã trừ phí MCN bằng API Key đã lưu trong Cài đặt. Bạn cũng có thể hẹn lịch tự động chạy lệnh đồng bộ trên máy chủ."
            >
                @if ($lastApiSyncAt)
                    <p class="alt-muted-note">Lần đồng bộ gần nhất: <strong>{{ $lastApiSyncAt }}</strong></p>
                @endif

                @if (! $addLiveTagConfigured)
                    <div class="alt-form-footer" style="margin-top: 0.75rem;">
                        <p class="alt-muted-note">Chưa cấu hình AddLiveTag API Key chính. Vào Cài đặt hệ thống để thêm key trước khi đồng bộ.</p>
                        <x-filament::button tag="a" :href="\App\Filament\Pages\ManageSettings::getUrl(['section' => 'shopee'])" color="primary" size="sm">
                            Cấu hình API Shopee
                        </x-filament::button>
                    </div>
                @else
                    <div class="alt-filter-grid" style="margin-top: 0.75rem;">
                        <label class="alt-field">
                            <span>Từ ngày (giờ VN)</span>
                            <input type="date" wire:model="syncFrom" class="alt-input">
                        </label>
                        <label class="alt-field">
                            <span>Đến ngày (giờ VN)</span>
                            <input type="date" wire:model="syncTo" class="alt-input">
                        </label>
                        <label class="alt-field">
                            <span>Trạng thái đơn</span>
                            <select wire:model="syncStatus" class="alt-input">
                                <option value="all">Tất cả trạng thái</option>
                                <option value="pending">Đang xử lý</option>
                                <option value="paid">Đã thanh toán</option>
                                <option value="completed">Hoàn thành</option>
                                <option value="cancelled">Đã hủy</option>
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

                    <div class="shopee-admin-import__form-actions" style="margin-top: 0.9rem;">
                        <x-filament::button
                            type="button"
                            color="primary"
                            icon="heroicon-o-arrow-path"
                            wire:click="runApiSyncDryRun"
                            wire:loading.attr="disabled"
                            wire:target="runApiSyncDryRun"
                        >
                            <span wire:loading.remove wire:target="runApiSyncDryRun">Xem trước đồng bộ API</span>
                            <span wire:loading wire:target="runApiSyncDryRun">Đang tải dữ liệu từ API…</span>
                        </x-filament::button>

                        @if ($preview !== null)
                            <x-filament::button
                                type="button"
                                color="gray"
                                wire:click="resetPreview"
                                wire:loading.attr="disabled"
                                wire:target="resetPreview"
                            >
                                Hủy kết quả xem trước
                            </x-filament::button>
                        @endif
                    </div>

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

        @if ($preview !== null)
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
                                            <td>{{ $item['shopee_status'] ?? '-' }}</td>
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
                        wire:target="mountAction,callMountedAction"
                    >
                        Xác nhận ghi vào hệ thống
                    </x-filament::button>
                </div>
            </x-filament::section>
        @endif
    </div>
</x-filament-panels::page>
