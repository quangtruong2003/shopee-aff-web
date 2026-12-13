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
                            Clawback: <strong>{{ number_format($lastBatchSummary['clawback_rows']) }}</strong> ·
                            Biến động hoàn tiền: <strong>{{ ($lastBatchSummary['total_delta_vnd'] >= 0 ? '+' : '') . number_format($lastBatchSummary['total_delta_vnd'], 0, ',', '.') }}đ</strong>
                        </div>
                    </div>
                    <x-filament::button tag="a" :href="$lastBatchSummary['url']" color="success" size="sm">
                        Xem chi tiết đợt Import
                    </x-filament::button>
                </div>
            </div>
        @endif

        <form wire:submit="runDryRun" class="shopee-admin-import__form">
            {{ $this->form }}

            <div class="shopee-admin-import__form-actions">
                <x-filament::button
                    type="submit"
                    color="primary"
                    icon="heroicon-o-document-magnifying-glass"
                    wire:loading.attr="disabled"
                >
                    Xem trước đối soát (Dry-run)
                </x-filament::button>

                @if ($preview !== null)
                    <x-filament::button
                        type="button"
                        color="gray"
                        wire:click="resetPreview"
                    >
                        Hủy kết quả xem trước
                    </x-filament::button>
                @endif
            </div>
        </form>

        <x-filament::section
            heading="Cách 2: Đồng bộ đơn hàng tự động từ AddLiveTag Conversion API"
            description="Lấy trực tiếp đơn hàng affiliate Shopee (type=items, trừ phí MCN tự động) bằng API Key đã lưu. Có thể chạy tự động bằng lệnh php artisan addlivetag:sync-conversions."
        >
            @if ($lastApiSyncAt)
                <p class="alt-muted-note">Đồng bộ AddLiveTag API gần nhất: <strong>{{ $lastApiSyncAt }}</strong></p>
            @endif

            @if (! $addLiveTagConfigured)
                <p class="alt-muted-note">Chưa cấu hình AddLiveTag API Key. Vào <strong>Cài đặt hệ thống</strong> để nhập Key trước khi đồng bộ.</p>
            @else
                <div class="alt-filter-grid">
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
                            <option value="pending">Đang xử lý (pending)</option>
                            <option value="paid">Đã thanh toán (paid)</option>
                            <option value="completed">Hoàn thành (completed)</option>
                            <option value="cancelled">Đã hủy (cancelled)</option>
                        </select>
                    </label>
                    <label class="alt-field">
                        <span>Lọc Sub ID (tùy chọn)</span>
                        <input type="text" wire:model="syncSubId" placeholder="VD: u12 hoặc cb" class="alt-input">
                    </label>
                    <label class="alt-field">
                        <span>Mã đơn hàng (tùy chọn)</span>
                        <input type="text" wire:model="syncOrderId" placeholder="VD: 261210ABC..." class="alt-input">
                    </label>
                </div>

                <div class="shopee-admin-import__form-actions" style="margin-top: 0.9rem;">
                    <x-filament::button
                        type="button"
                        color="info"
                        icon="heroicon-o-arrow-path"
                        wire:click="runApiSyncDryRun"
                        wire:loading.attr="disabled"
                    >
                        Xem trước đồng bộ API (Dry-run)
                    </x-filament::button>
                </div>

                @if ($apiSyncSummary)
                    <div class="alt-kpi-strip" style="margin-top: 1rem;">
                        <div class="alt-kpi">
                            <span>Tổng đơn (API)</span>
                            <strong>{{ number_format((int) ($apiSyncSummary['orders'] ?? 0)) }}</strong>
                        </div>
                        <div class="alt-kpi">
                            <span>GMV tổng</span>
                            <strong>{{ number_format((float) ($apiSyncSummary['gmv'] ?? 0), 0, ',', '.') }}đ</strong>
                        </div>
                        <div class="alt-kpi">
                            <span>HH ước tính (sau MCN)</span>
                            <strong>{{ number_format((float) ($apiSyncSummary['estimated_total_commission'] ?? 0), 0, ',', '.') }}đ</strong>
                        </div>
                        <div class="alt-kpi">
                            <span>Click / Tỷ lệ chuyển đổi</span>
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

        @if ($preview !== null)
            @php
                $deltaVnd = (int) ($preview['total_delta_vnd'] ?? 0);
                $deltaColor = $deltaVnd >= 0 ? '#17543e' : '#b42318';
                $deltaPrefix = $deltaVnd >= 0 ? '+' : '';
                $errors = $preview['errors'] ?? [];
                $detectedColumns = $preview['detected_columns'] ?? [];
                $previewRows = $preview['preview_rows'] ?? [];
                $canCommitNow = $this->canCommit();
            @endphp

            <x-filament::section heading="Bước 2: Kết quả đối soát thử (Dry-run) - {{ $preview['filename'] ?? '' }}" description="Chưa có dữ liệu nào được ghi vào cơ sở dữ liệu. Hãy kiểm tra các chỉ số dưới đây trước khi xác nhận.">
                <div class="shopee-admin-import__summary-grid" style="display: grid; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); gap: 0.75rem; margin-bottom: 1.25rem;">
                    <div style="padding: 0.875rem; border-radius: 0.75rem; border: 1px solid rgba(148, 163, 184, 0.3);">
                        <div style="font-size: 0.75rem; opacity: 0.75;">Tổng số dòng</div>
                        <div style="font-size: 1.35rem; font-weight: 700; margin-top: 0.25rem;">{{ number_format((int) ($preview['total_rows'] ?? 0)) }}</div>
                    </div>
                    <div style="padding: 0.875rem; border-radius: 0.75rem; border: 1px solid rgba(16, 185, 129, 0.35); background: rgba(16, 185, 129, 0.06);">
                        <div style="font-size: 0.75rem; color: #17543e;">Đơn mới</div>
                        <div style="font-size: 1.35rem; font-weight: 700; color: #17543e; margin-top: 0.25rem;">{{ number_format((int) ($preview['inserted_rows'] ?? 0)) }}</div>
                    </div>
                    <div style="padding: 0.875rem; border-radius: 0.75rem; border: 1px solid rgba(59, 130, 246, 0.35); background: rgba(59, 130, 246, 0.06);">
                        <div style="font-size: 0.75rem; color: #2563eb;">Cập nhật</div>
                        <div style="font-size: 1.35rem; font-weight: 700; color: #2563eb; margin-top: 0.25rem;">{{ number_format((int) ($preview['updated_rows'] ?? 0)) }}</div>
                    </div>
                    <div style="padding: 0.875rem; border-radius: 0.75rem; border: 1px solid rgba(148, 163, 184, 0.35);">
                        <div style="font-size: 0.75rem; opacity: 0.75;">Đơn hủy</div>
                        <div style="font-size: 1.35rem; font-weight: 700; margin-top: 0.25rem;">{{ number_format((int) ($preview['cancelled_rows'] ?? 0)) }}</div>
                    </div>
                    <div style="padding: 0.875rem; border-radius: 0.75rem; border: 1px solid {{ ((int) ($preview['clawback_rows'] ?? 0)) > 0 ? 'rgba(220, 38, 38, 0.45)' : 'rgba(148, 163, 184, 0.3)' }}; background: {{ ((int) ($preview['clawback_rows'] ?? 0)) > 0 ? 'rgba(220, 38, 38, 0.08)' : 'transparent' }};">
                        <div style="font-size: 0.75rem; color: {{ ((int) ($preview['clawback_rows'] ?? 0)) > 0 ? '#dc2626' : 'inherit' }};">Clawback (Truy thu)</div>
                        <div style="font-size: 1.35rem; font-weight: 700; color: {{ ((int) ($preview['clawback_rows'] ?? 0)) > 0 ? '#dc2626' : 'inherit' }}; margin-top: 0.25rem;">{{ number_format((int) ($preview['clawback_rows'] ?? 0)) }}</div>
                    </div>
                    <div style="padding: 0.875rem; border-radius: 0.75rem; border: 1px solid rgba(245, 158, 11, 0.35); background: rgba(245, 158, 11, 0.06);">
                        <div style="font-size: 0.75rem; color: #d97706;">Bỏ qua / Lỗi</div>
                        <div style="font-size: 1.35rem; font-weight: 700; color: #d97706; margin-top: 0.25rem;">
                            {{ number_format((int) ($preview['skipped_rows'] ?? 0)) }} / {{ count($errors) }}
                        </div>
                    </div>
                </div>

                <div class="shopee-admin-import__totals-grid" style="display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: 0.75rem; margin-bottom: 1.25rem;">
                    <div style="padding: 0.875rem 1rem; border-radius: 0.75rem; border: 1px solid rgba(148, 163, 184, 0.3);">
                        <div style="font-size: 0.75rem; opacity: 0.75;">Tổng biến động tiền hoàn (Delta)</div>
                        <div style="font-size: 1.25rem; font-weight: 700; color: {{ $deltaColor }}; margin-top: 0.2rem;">
                            {{ $deltaPrefix . number_format($deltaVnd, 0, ',', '.') }}đ
                        </div>
                    </div>
                    <div style="padding: 0.875rem 1rem; border-radius: 0.75rem; border: 1px solid rgba(148, 163, 184, 0.3);">
                        <div style="font-size: 0.75rem; opacity: 0.75;">Tổng hoa hồng ròng Shopee trong tệp</div>
                        <div style="font-size: 1.25rem; font-weight: 700; margin-top: 0.2rem;">
                            {{ number_format((int) ($preview['total_net_commission_vnd'] ?? 0), 0, ',', '.') }}đ
                        </div>
                    </div>
                    <div style="padding: 0.875rem 1rem; border-radius: 0.75rem; border: 1px solid rgba(148, 163, 184, 0.3);">
                        <div style="font-size: 0.75rem; opacity: 0.75;">Tổng tiền hoàn dự kiến của tệp</div>
                        <div style="font-size: 1.25rem; font-weight: 700; margin-top: 0.2rem;">
                            {{ number_format((int) ($preview['total_cashback_vnd'] ?? 0), 0, ',', '.') }}đ
                        </div>
                    </div>
                </div>

                @if (! empty($detectedColumns))
                    <div style="margin-bottom: 1.25rem;">
                        <div style="font-size: 0.8125rem; font-weight: 600; margin-bottom: 0.5rem;">Bản đồ cột tự động nhận diện:</div>
                        <div style="display: flex; flex-wrap: wrap; gap: 0.5rem;">
                            @foreach ($detectedColumns as $canonical => $sourceHeader)
                                <span style="display: inline-flex; align-items: center; gap: 0.35rem; padding: 0.25rem 0.625rem; border-radius: 9999px; font-size: 0.75rem; border: 1px solid rgba(148, 163, 184, 0.4);">
                                    <strong>{{ $canonical }}</strong>
                                    <span style="opacity: 0.65;">→</span>
                                    <span>{{ $sourceHeader }}</span>
                                </span>
                            @endforeach
                        </div>
                    </div>
                @endif

                @if (! empty($errors))
                    <div role="alert" style="margin-bottom: 1.25rem; padding: 0.875rem 1rem; border-radius: 0.75rem; background: rgba(220, 38, 38, 0.08); border: 1px solid rgba(220, 38, 38, 0.35);">
                        <div style="font-weight: 700; color: #dc2626; margin-bottom: 0.5rem;">
                            Phát hiện {{ count($errors) }} dòng lỗi (Cần khắc phục trước khi ghi vào hệ thống):
                        </div>
                        <ul style="margin: 0; padding-left: 1.25rem; font-size: 0.85rem; color: #dc2626;">
                            @foreach ($errors as $err)
                                <li>Dòng {{ $err['row'] ?? '?' }}: {{ $err['reason'] ?? 'Lỗi không xác định' }}</li>
                            @endforeach
                        </ul>
                    </div>
                @endif

                @if (! empty($previewRows))
                    <div style="margin-bottom: 1.25rem;">
                        <div style="font-size: 0.875rem; font-weight: 600; margin-bottom: 0.5rem;">
                            Xem trước tối đa 25 dòng đầu tiên ({{ count($previewRows) }} / {{ number_format((int) ($preview['total_rows'] ?? 0)) }} dòng):
                        </div>
                        <div class="shopee-admin-import__table-scroll" style="overflow-x: auto; border: 1px solid rgba(148, 163, 184, 0.3); border-radius: 0.75rem;">
                            <table class="shopee-admin-import__preview-table" style="width: 100%; border-collapse: collapse; font-size: 0.8125rem; text-align: left;">
                                <thead>
                                    <tr style="border-bottom: 1px solid rgba(148, 163, 184, 0.3); background: rgba(148, 163, 184, 0.08);">
                                        <th scope="col" style="padding: 0.625rem 0.75rem;">Dòng</th>
                                        <th scope="col" style="padding: 0.625rem 0.75rem;">Hành động</th>
                                        <th scope="col" style="padding: 0.625rem 0.75rem;">Mã đơn / Sản phẩm</th>
                                        <th scope="col" style="padding: 0.625rem 0.75rem;">Thành viên</th>
                                        <th scope="col" style="padding: 0.625rem 0.75rem;">TT Shopee</th>
                                        <th scope="col" style="padding: 0.625rem 0.75rem; text-align: right;">HH ròng</th>
                                        <th scope="col" style="padding: 0.625rem 0.75rem; text-align: right;">Tỷ lệ</th>
                                        <th scope="col" style="padding: 0.625rem 0.75rem; text-align: right;">Hoàn cũ → Mới</th>
                                        <th scope="col" style="padding: 0.625rem 0.75rem; text-align: right;">Delta</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($previewRows as $item)
                                        @php
                                            $act = (string) ($item['action'] ?? 'skip');
                                            $badgeStyle = match ($act) {
                                                'insert' => 'background: rgba(16, 185, 129, 0.15); color: #17543e;',
                                                'update' => 'background: rgba(59, 130, 246, 0.15); color: #2563eb;',
                                                'clawback' => 'background: rgba(220, 38, 38, 0.15); color: #dc2626;',
                                                'cancel' => 'background: rgba(100, 116, 139, 0.2); color: #475569;',
                                                default => 'background: rgba(148, 163, 184, 0.15); color: #64748b;',
                                            };
                                            $actLabel = match ($act) {
                                                'insert' => 'Mới',
                                                'update' => 'Cập nhật',
                                                'clawback' => 'Clawback',
                                                'cancel' => 'Hủy',
                                                default => 'Bỏ qua',
                                            };
                                            $rowDelta = (int) ($item['delta_vnd'] ?? 0);
                                        @endphp
                                        <tr style="border-bottom: 1px solid rgba(148, 163, 184, 0.2);">
                                            <td style="padding: 0.5rem 0.75rem;">#{{ $item['row'] ?? '' }}</td>
                                            <td style="padding: 0.5rem 0.75rem;">
                                                <span style="display: inline-block; padding: 0.15rem 0.5rem; border-radius: 9999px; font-weight: 600; font-size: 0.75rem; {{ $badgeStyle }}">
                                                    {{ $actLabel }}
                                                </span>
                                            </td>
                                            <td style="padding: 0.5rem 0.75rem;">
                                                <div style="font-weight: 600;">{{ $item['order_id'] ?? '' }}</div>
                                                @if (! empty($item['item_name']))
                                                    <div style="opacity: 0.75; max-width: 240px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis;">{{ $item['item_name'] }}</div>
                                                @endif
                                            </td>
                                            <td style="padding: 0.5rem 0.75rem;">{{ $item['user_label'] ?? '-' }}</td>
                                            <td style="padding: 0.5rem 0.75rem;">{{ $item['shopee_status'] ?? '-' }}</td>
                                            <td style="padding: 0.5rem 0.75rem; text-align: right;">{{ number_format((int) ($item['net_commission_vnd'] ?? 0), 0, ',', '.') }}đ</td>
                                            <td style="padding: 0.5rem 0.75rem; text-align: right;">{{ (int) ($item['cashback_rate_percent'] ?? 0) }}%</td>
                                            <td style="padding: 0.5rem 0.75rem; text-align: right; white-space: nowrap;">
                                                {{ number_format((int) ($item['old_cashback_vnd'] ?? 0), 0, ',', '.') }}đ
                                                →
                                                <strong>{{ number_format((int) ($item['new_cashback_vnd'] ?? 0), 0, ',', '.') }}đ</strong>
                                            </td>
                                            <td style="padding: 0.5rem 0.75rem; text-align: right; font-weight: 700; white-space: nowrap; color: {{ $rowDelta > 0 ? '#17543e' : ($rowDelta < 0 ? '#b42318' : 'inherit') }};">
                                                {{ ($rowDelta > 0 ? '+' : '') . number_format($rowDelta, 0, ',', '.') }}đ
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    </div>
                @endif

                <div class="shopee-admin-import__commit-actions">
                    <div style="font-size: 0.85rem; opacity: 0.85;">
                        @if ($canCommitNow)
                            Đối soát sạch không có lỗi dòng. Bấm nút bên phải để ghi vào cơ sở dữ liệu và cập nhật sổ cái ví.
                        @else
                            Nút xác nhận bị khóa cho đến khi báo cáo có dữ liệu hợp lệ và không phát sinh lỗi dòng.
                        @endif
                    </div>

                    <div style="min-width: 240px;">
                        <label for="commitConfirmationPassword" style="display:block;font-size:0.85rem;margin-bottom:0.35rem;">Mật khẩu quản trị hiện tại</label>
                        <input id="commitConfirmationPassword" type="password" autocomplete="current-password" wire:model="commitConfirmationPassword" placeholder="Nhập mật khẩu để xác nhận ghi" style="width:100%;">
                    </div>

                    <x-filament::button
                        type="button"
                        color="success"
                        size="lg"
                        icon="heroicon-o-check-badge"
                        :disabled="! $canCommitNow"
                        wire:click="commitImport"
                        wire:confirm="Xác nhận ghi toàn bộ báo cáo này vào hệ thống và cập nhật số dư ví thành viên?"
                        wire:loading.attr="disabled"
                    >
                        Xác nhận ghi vào hệ thống
                    </x-filament::button>
                </div>
            </x-filament::section>
        @endif
    </div>
</x-filament-panels::page>
