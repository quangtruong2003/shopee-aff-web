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
