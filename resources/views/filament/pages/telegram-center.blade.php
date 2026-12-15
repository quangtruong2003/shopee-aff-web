<x-filament-panels::page>
    <style>
        #telegram-center-page {
            display: flex;
            flex-direction: column;
            gap: 1.25rem;
        }
        #telegram-center-page .tc-toolbar {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            justify-content: space-between;
            gap: 0.75rem;
            padding: 0.75rem 1rem;
            border-radius: 0.75rem;
            border: 1px solid #d4d4d8;
            background: #fafafa;
            font-size: 0.8125rem;
            color: #52525b;
        }
        .dark #telegram-center-page .tc-toolbar {
            border-color: rgba(255, 255, 255, 0.16);
            background: rgba(255, 255, 255, 0.04);
            color: #a1a1aa;
        }
        #telegram-center-page .tc-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(210px, 1fr));
            gap: 0.875rem;
        }
        #telegram-center-page .tc-stat {
            min-width: 0;
            overflow: hidden;
            padding: 0.875rem 1rem;
            border-radius: 0.75rem;
            border: 1px solid #d4d4d8;
            background: #ffffff;
        }
        .dark #telegram-center-page .tc-stat {
            border-color: rgba(255, 255, 255, 0.16);
            background: rgba(255, 255, 255, 0.03);
        }
        #telegram-center-page .tc-stat-label {
            font-size: 0.75rem;
            font-weight: 600;
            text-transform: uppercase;
            letter-spacing: 0.03em;
            color: #71717a;
            margin: 0 0 0.25rem;
        }
        .dark #telegram-center-page .tc-stat-label {
            color: #a1a1aa;
        }
        #telegram-center-page .tc-stat-value {
            display: block;
            font-size: 1rem;
            font-weight: 700;
            color: #18181b;
            overflow-wrap: anywhere;
            word-break: break-word;
        }
        .dark #telegram-center-page .tc-stat-value {
            color: #f4f4f5;
        }
        #telegram-center-page .tc-muted {
            font-size: 0.8125rem;
            line-height: 1.45;
            color: #52525b;
            margin: 0.25rem 0 0;
            overflow-wrap: anywhere;
            word-break: break-word;
        }
        .dark #telegram-center-page .tc-muted {
            color: #a1a1aa;
        }
        #telegram-center-page .tc-actions {
            display: flex;
            flex-wrap: wrap;
            gap: 0.5rem;
            margin-top: 1rem;
        }
        #telegram-center-page .tc-table-wrap {
            overflow-x: auto;
            margin-top: 0.875rem;
            border: 1px solid #d4d4d8;
            border-radius: 0.75rem;
        }
        .dark #telegram-center-page .tc-table-wrap {
            border-color: rgba(255, 255, 255, 0.16);
        }
        #telegram-center-page .tc-table {
            width: 100%;
            border-collapse: collapse;
            font-size: 0.875rem;
        }
        #telegram-center-page .tc-table th {
            text-align: left;
            padding: 0.625rem 0.75rem;
            font-size: 0.75rem;
            font-weight: 600;
            text-transform: uppercase;
            color: #52525b;
            background: #f4f4f5;
            border-bottom: 1px solid #d4d4d8;
        }
        .dark #telegram-center-page .tc-table th {
            color: #d4d4d8;
            background: rgba(255, 255, 255, 0.05);
            border-bottom-color: rgba(255, 255, 255, 0.14);
        }
        #telegram-center-page .tc-table td {
            padding: 0.625rem 0.75rem;
            border-top: 1px solid #e4e4e7;
            color: #18181b;
            vertical-align: top;
        }
        .dark #telegram-center-page .tc-table td {
            border-top-color: rgba(255, 255, 255, 0.1);
            color: #f4f4f5;
        }
        #telegram-center-page .tc-flag-row {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            justify-content: space-between;
            gap: 0.75rem;
            padding: 0.75rem 0;
            border-top: 1px solid #e4e4e7;
        }
        .dark #telegram-center-page .tc-flag-row {
            border-top-color: rgba(255, 255, 255, 0.12);
        }
        #telegram-center-page .tc-field {
            display: flex;
            flex-direction: column;
            gap: 0.375rem;
            margin-top: 0.75rem;
        }
        #telegram-center-page .tc-label {
            font-size: 0.875rem;
            font-weight: 600;
            color: #18181b;
        }
        .dark #telegram-center-page .tc-label {
            color: #f4f4f5;
        }
        #telegram-center-page .tc-textarea {
            width: 100%;
            border-radius: 0.5rem;
            border: 1.5px solid #71717a;
            background: #ffffff;
            color: #18181b;
            padding: 0.625rem 0.75rem;
            font-size: 0.875rem;
            line-height: 1.5;
        }
        #telegram-center-page .tc-textarea:focus {
            outline: 2px solid #ea580c;
            outline-offset: 1px;
            border-color: #ea580c;
        }
        .dark #telegram-center-page .tc-textarea {
            border-color: #a1a1aa;
            background: #18181b;
            color: #f4f4f5;
        }
        .dark #telegram-center-page .tc-textarea:focus {
            outline-color: #fb923c;
            border-color: #fb923c;
        }
        #telegram-center-page .fi-input-wrp {
            border: 1px solid #71717a;
        }
        .dark #telegram-center-page .fi-input-wrp {
            border-color: #a1a1aa;
        }
        #telegram-center-page .tc-preview {
            margin-top: 0.75rem;
            padding: 0.75rem 1rem;
            border-radius: 0.625rem;
            border: 1px dashed #71717a;
            background: #fafafa;
            font-size: 0.875rem;
            line-height: 1.5;
            color: #27272a;
        }
        .dark #telegram-center-page .tc-preview {
            border-color: #a1a1aa;
            background: rgba(255, 255, 255, 0.04);
            color: #e4e4e7;
        }
        #telegram-center-page .tc-err {
            font-size: 0.8125rem;
            font-weight: 500;
            color: #b91c1c;
            margin: 0.25rem 0 0;
        }
        .dark #telegram-center-page .tc-err {
            color: #fca5a5;
        }
        #telegram-center-page .tc-link {
            color: #c2410c;
            text-decoration: underline;
            font-weight: 500;
        }
        .dark #telegram-center-page .tc-link {
            color: #fb923c;
        }
        #telegram-center-page .tc-pill {
            display: inline-flex;
            align-items: center;
            padding: 0.15rem 0.55rem;
            border-radius: 9999px;
            font-size: 0.75rem;
            font-weight: 600;
        }
        #telegram-center-page .tc-pill--ok { background: #dcfce7; color: #166534; }
        #telegram-center-page .tc-pill--warn { background: #fef3c7; color: #92400e; }
        #telegram-center-page .tc-pill--danger { background: #fee2e2; color: #991b1b; }
        #telegram-center-page .tc-pill--muted { background: #f4f4f5; color: #52525b; }
        .dark #telegram-center-page .tc-pill--ok { background: rgba(34, 197, 94, 0.18); color: #86efac; }
        .dark #telegram-center-page .tc-pill--warn { background: rgba(245, 158, 11, 0.18); color: #fcd34d; }
        .dark #telegram-center-page .tc-pill--danger { background: rgba(239, 68, 68, 0.18); color: #fca5a5; }
        .dark #telegram-center-page .tc-pill--muted { background: rgba(255, 255, 255, 0.1); color: #d4d4d8; }
        #telegram-center-page .tc-audit-row {
            padding: 0.625rem 0;
            border-bottom: 1px solid #e4e4e7;
            font-size: 0.8125rem;
            line-height: 1.5;
            color: #27272a;
        }
        .dark #telegram-center-page .tc-audit-row {
            border-bottom-color: rgba(255, 255, 255, 0.1);
            color: #e4e4e7;
        }
    </style>

    <div id="telegram-center-page">
        <div class="tc-toolbar">
            <div>
                <strong>Cập nhật lúc:</strong> {{ $refreshedAt }} (giờ Việt Nam) ·
                <span>Correlation ID: <code>{{ $correlationId }}</code></span>
            </div>
            <x-filament::button color="gray" size="sm" wire:click="refreshTelemetry" wire:loading.attr="disabled">
                Làm mới dữ liệu
            </x-filament::button>
        </div>

        <x-filament::section heading="Tổng quan & Sức khỏe vận hành (không hiển thị khóa bí mật)">
            <div class="tc-grid">
                <div class="tc-stat">
                    <p class="tc-stat-label">Bot Telegram</p>
                    <strong class="tc-stat-value">{{ $botConfigured ? 'Đã cấu hình' : 'Chưa cấu hình' }}</strong>
                    <p class="tc-muted">{{ $botName ? '@'.ltrim($botName, '@') : 'Chưa có username' }}</p>
                </div>
                <div class="tc-stat">
                    <p class="tc-stat-label">Webhook Telegram</p>
                    <strong class="tc-stat-value">{{ $webhookConfigured ? 'Đã có secret' : 'Chưa có secret' }}</strong>
                    <p class="tc-muted">{{ $webhookUrl }}</p>
                </div>
                <div class="tc-stat">
                    <p class="tc-stat-label">Gmail SMTP</p>
                    <strong class="tc-stat-value">{{ $smtpStatus ? 'Đã xác nhận' : 'Chưa cấu hình' }}</strong>
                    <p class="tc-muted">
                        @if($smtpStatus)
                            {{ $smtpStatus['email'] }} · {{ $smtpStatus['accepted_at_formatted'] ?? $smtpStatus['accepted_at'] }}
                        @else
                            Chưa thiết lập tài khoản gửi email.
                        @endif
                    </p>
                </div>
                <div class="tc-stat">
                    <p class="tc-stat-label">Thành viên Telegram</p>
                    <strong class="tc-stat-value">{{ number_format($telegramUsers) }}</strong>
                    <p class="tc-muted">{{ $blocked }} đang chặn hoặc ngừng nhận qua bot</p>
                </div>
                <div class="tc-stat">
                    <p class="tc-stat-label">Hàng đợi nền (Queue)</p>
                    <strong class="tc-stat-value">{{ $queueCount }} chờ · {{ $failedCount }} lỗi</strong>
                    <p class="tc-muted">Outbox chờ lâu nhất: {{ $oldest ?? 'Không có' }}</p>
                </div>
                <div class="tc-stat">
                    <p class="tc-stat-label">Đối soát & Rủi ro</p>
                    <strong class="tc-stat-value">{{ $lastSync ?? 'Chưa có' }}</strong>
                    <p class="tc-muted">{{ $openRiskCount }} cảnh báo rủi ro đang mở</p>
                </div>
            </div>

            <div class="tc-actions">
                <x-filament::button tag="a" :href="\App\Filament\Pages\ManageSettings::getUrl(['section' => 'telegram'])" color="gray">Cấu hình Bot</x-filament::button>
                <x-filament::button tag="a" :href="\App\Filament\Pages\GmailSmtpSettings::getUrl()" color="gray">Email SMTP</x-filament::button>
                <x-filament::button tag="a" :href="\App\Filament\Resources\Users\UserResource::getUrl('index')" color="gray">Thành viên</x-filament::button>
                <x-filament::button tag="a" :href="\App\Filament\Resources\AccountMergeRequests\AccountMergeRequestResource::getUrl('index')" color="gray">Hợp nhất</x-filament::button>
            </div>
        </x-filament::section>

        @if($requiresStepUp || $graceNotice)
            <x-filament::section heading="Xác minh quản trị cho thao tác vận hành">
                @if($requiresStepUp && $hasPassword)
                    <div class="tc-field" style="margin-top: 0;">
                        <label class="tc-label" for="tc-stepup-password">Mật khẩu quản trị hiện tại</label>
                        <x-filament::input.wrapper>
                            <x-filament::input id="tc-stepup-password" type="password" wire:model="confirmationPassword" autocomplete="current-password" maxlength="4096" />
                        </x-filament::input.wrapper>
                        @error('confirmationPassword')<p class="tc-err">{{ $message }}</p>@enderror
                        <p class="tc-muted">Bắt buộc khi tạm dừng/khôi phục tính năng, lưu mẫu thông báo, thử lại tác vụ lỗi hoặc xử lý cảnh báo rủi ro.</p>
                    </div>
                @elseif($requiresStepUp && !$hasPassword)
                    <p class="tc-err" style="margin-top: 0;">
                        Phiên xác thực Passkey đã quá 5 phút. Vui lòng <a href="{{ $loginUrl }}" class="tc-link">xác thực lại bằng Passkey</a> trước khi thực hiện thay đổi vận hành.
                    </p>
                @elseif($graceNotice)
                    <p class="tc-muted" style="margin-top: 0;">{{ $graceNotice }}</p>
                @endif
            </x-filament::section>
        @endif

        <x-filament::section heading="Hàng đợi và kết quả gửi">
            <div class="tc-grid">
                @foreach(['Outbox' => $delivery, 'Bot updates' => $updates, 'Đổi nhiều link' => $shopping] as $label => $states)
                    <div class="tc-stat">
                        <p class="tc-stat-label">{{ $label }}</p>
                        @forelse($states as $state => $count)
                            <p class="tc-muted"><strong>{{ $statusLabels[$state] ?? $state }}:</strong> {{ $count }}</p>
                        @empty
                            <p class="tc-muted">Chưa có dữ liệu</p>
                        @endforelse
                    </div>
                @endforeach
            </div>
            <p class="tc-muted" style="margin-top: 0.75rem;">Trạng thái <strong>Chưa xác định (uncertain)</strong>: không xác định Telegram đã nhận hay chưa, hệ thống không tự gửi lại để tránh trùng.</p>

            @if($failedJobs->isNotEmpty())
                <div class="tc-table-wrap">
                    <table class="tc-table">
                        <thead>
                            <tr>
                                <th>Mã tác vụ lỗi (UUID)</th>
                                <th>Hàng đợi</th>
                                <th>Thời điểm lỗi (VN)</th>
                                <th>Thao tác</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($failedJobs as $job)
                                <tr>
                                    <td><code>{{ $job->uuid }}</code></td>
                                    <td>{{ $job->queue }}</td>
                                    <td>{{ $job->failed_at_formatted }}</td>
                                    <td>
                                        <x-filament::button size="xs" color="warning" wire:click="retryFailedJob('{{ $job->uuid }}')" wire:confirm="Đưa tác vụ này vào hàng đợi chạy lại?">
                                            Thử lại
                                        </x-filament::button>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif

            <div class="tc-table-wrap">
                <table class="tc-table">
                    <thead>
                        <tr>
                            <th>ID</th>
                            <th>Loại</th>
                            <th>Trạng thái</th>
                            <th>Lần thử</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($recent as $row)
                            <tr>
                                <td>{{ $row->id }}</td>
                                <td>{{ $row->kind }}</td>
                                <td>{{ $statusLabels[$row->status] ?? $row->status }}</td>
                                <td>{{ $row->attempts }}</td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="4" class="tc-muted">Chưa có thông báo nào trong hàng đợi gần đây.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </x-filament::section>

        <x-filament::section heading="Cảnh báo rủi ro hành vi & tài chính" description="Chỉ ghi nhận các tín hiệu tài chính/hành vi bất thường để quản trị viên xem xét. Không phạt VPN/đổi IP, không tự động tịch thu số dư.">
            <div class="tc-field" style="margin-top: 0;">
                <label class="tc-label" for="tc-risk-note">Ghi chú xử lý cảnh báo (bắt buộc khi đánh dấu đã xem hoặc bỏ qua)</label>
                <x-filament::input.wrapper>
                    <x-filament::input id="tc-risk-note" wire:model="riskReviewNote" maxlength="500" placeholder="Ví dụ: Đã kiểm tra lịch sử rút và xác nhận hợp lệ" />
                </x-filament::input.wrapper>
                @error('riskReviewNote')<p class="tc-err">{{ $message }}</p>@enderror
                @error('confirmationPassword')<p class="tc-err">{{ $message }}</p>@enderror
            </div>

            <div class="tc-table-wrap">
                <table class="tc-table">
                    <thead>
                        <tr>
                            <th>Thành viên</th>
                            <th>Mức độ</th>
                            <th>Tín hiệu</th>
                            <th>Trạng thái</th>
                            <th>Thời gian</th>
                            <th>Thao tác</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($riskEvents as $event)
                            @php
                                $tierClass = match($event->tier) {
                                    'critical', 'high' => 'tc-pill--danger',
                                    'medium' => 'tc-pill--warn',
                                    default => 'tc-pill--muted',
                                };
                                $statusClass = match($event->status) {
                                    'open' => 'tc-pill--warn',
                                    'reviewed' => 'tc-pill--ok',
                                    default => 'tc-pill--muted',
                                };
                            @endphp
                            <tr>
                                <td><strong>u{{ $event->user_id }}</strong></td>
                                <td><span class="tc-pill {{ $tierClass }}">{{ \App\Models\MemberRiskEvent::TIERS[$event->tier] ?? $event->tier }}</span></td>
                                <td>
                                    <strong>{{ $signalLabels[$event->signal_code] ?? $event->signal_code }}</strong>
                                    @if(!empty($event->review_note))
                                        <p class="tc-muted">Ghi chú: {{ $event->review_note }}</p>
                                    @endif
                                </td>
                                <td><span class="tc-pill {{ $statusClass }}">{{ \App\Models\MemberRiskEvent::STATUSES[$event->status] ?? $event->status }}</span></td>
                                <td>{{ $event->created_at?->timezone('Asia/Ho_Chi_Minh')->format('H:i · d/m/Y') }}</td>
                                <td>
                                    @if($event->status === \App\Models\MemberRiskEvent::STATUS_OPEN)
                                        <div style="display: flex; flex-wrap: wrap; gap: 0.35rem;">
                                            <x-filament::button size="xs" color="success" wire:click="reviewRiskEvent({{ $event->id }}, 'reviewed')">
                                                Đã xem xét
                                            </x-filament::button>
                                            <x-filament::button size="xs" color="gray" wire:click="reviewRiskEvent({{ $event->id }}, 'dismissed')">
                                                Bỏ qua
                                            </x-filament::button>
                                        </div>
                                    @else
                                        <span class="tc-muted">Admin #{{ $event->reviewed_by }}</span>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="6" class="tc-muted">Chưa có cảnh báo rủi ro nào.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </x-filament::section>

        <x-filament::section heading="Bảo trì theo chức năng">
            <p class="tc-muted" style="margin-top: 0;">Chỉ cho phép tạm dừng hoặc khôi phục chức năng đã được bật trong cấu hình triển khai. Không hạ cấp xác thực rút tiền.</p>
            <div class="tc-field">
                <label class="tc-label" for="telegram-reason">Lý do thay đổi (bắt buộc, tối thiểu 10 ký tự)</label>
                <x-filament::input.wrapper>
                    <x-filament::input id="telegram-reason" wire:model="reason" maxlength="500" />
                </x-filament::input.wrapper>
                @error('reason')<p class="tc-err">{{ $message }}</p>@enderror
                @error('confirmationPassword')<p class="tc-err">{{ $message }}</p>@enderror
            </div>
            <div style="margin-top: 0.75rem;">
                @foreach($flags as $name => $flag)
                    <div class="tc-flag-row">
                        <div>
                            <strong>{{ $name }}</strong>
                            <p class="tc-muted">{{ !$flag['configured'] ? 'Tắt tại môi trường' : ($flag['paused'] ? 'Đang bảo trì' : 'Đang bật') }}</p>
                        </div>
                        <x-filament::button color="gray" :disabled="!$flag['configured']" wire:click="changeFlag('{{ $name }}', {{ $flag['paused'] ? 'false' : 'true' }})" wire:confirm="Xác nhận thay đổi trạng thái chức năng?">
                            {{ $flag['paused'] ? 'Khôi phục' : 'Tạm dừng' }}
                        </x-filament::button>
                    </div>
                @endforeach
            </div>
        </x-filament::section>

        <x-filament::section heading="Mẫu thông báo">
            <div class="tc-field" style="margin-top: 0;">
                <label class="tc-label" for="template-kind">Loại sự kiện</label>
                <x-filament::input.wrapper>
                    <x-filament::input.select id="template-kind" wire:model="templateKind" wire:change="loadTemplate">
                        @foreach($templates as $kind => $body)
                            <option value="{{ $kind }}">{{ $kind }}</option>
                        @endforeach
                    </x-filament::input.select>
                </x-filament::input.wrapper>
                <p class="tc-muted">Mặc định: {{ $templates[$templateKind] ?? '' }}</p>
            </div>

            <div class="tc-field">
                <label class="tc-label" for="template-body">Nội dung (văn bản thuần)</label>
                <textarea id="template-body" wire:model.live="templateBody" rows="4" maxlength="500" class="tc-textarea"></textarea>
                @error('templateBody')<p class="tc-err">{{ $message }}</p>@enderror
            </div>

            <div class="tc-preview">
                <strong>Xem trước trực tiếp:</strong>
                <div style="margin-top: 0.25rem;">{{ strtr($templateBody, ['{code}' => 'RT1234567890', '{amount}' => '249.000', '{old_amount}' => '350.000', '{product}' => 'Tai nghe Bluetooth không dây']) }}</div>
            </div>

            <div class="tc-field">
                <label class="tc-label" for="template-reason">Lý do cập nhật mẫu (bắt buộc, tối thiểu 10 ký tự)</label>
                <x-filament::input.wrapper>
                    <x-filament::input id="template-reason" wire:model="templateReason" maxlength="500" placeholder="Ví dụ: Làm rõ thông báo cho người dùng" />
                </x-filament::input.wrapper>
                @error('templateReason')<p class="tc-err">{{ $message }}</p>@enderror
                @error('confirmationPassword')<p class="tc-err">{{ $message }}</p>@enderror
            </div>

            <div class="tc-actions">
                <x-filament::button wire:click="saveTemplate(false)">Lưu mẫu</x-filament::button>
                <x-filament::button color="gray" wire:click="saveTemplate(true)">Khôi phục mặc định</x-filament::button>
            </div>
        </x-filament::section>

        <x-filament::section heading="Nhật ký quản trị">
            @forelse($audit as $row)
                <p class="tc-audit-row">
                    {{ \Illuminate\Support\Carbon::parse((string) $row->created_at)->timezone('Asia/Ho_Chi_Minh')->format('H:i · d/m/Y') }} ·
                    <strong>Admin #{{ $row->actor_id }}</strong> ·
                    <code>{{ $row->action }}</code> {{ $row->subject }} ·
                    {{ $row->reason }}
                </p>
            @empty
                <p class="tc-muted">Chưa có thay đổi nào được ghi nhận.</p>
            @endforelse
        </x-filament::section>
    </div>
</x-filament-panels::page>
