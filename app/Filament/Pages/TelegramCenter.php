<?php

namespace App\Filament\Pages;

use App\Filament\Auth\AdminStepUp;
use App\Http\Middleware\AdminSessionSecurity;
use App\Models\AppSetting;
use App\Models\MemberRiskEvent;
use App\Models\User;
use App\Services\GmailSmtp;
use App\Services\MemberNotificationOutbox;
use App\Services\MemberRiskEngine;
use App\Services\TelegramRuntime;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use UnitEnum;

class TelegramCenter extends Page
{
    protected string $view = 'filament.pages.telegram-center';

    protected static string|UnitEnum|null $navigationGroup = 'Tài chính & Thành viên';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-chat-bubble-left-right';

    protected static ?int $navigationSort = 4;

    protected static ?string $navigationLabel = 'Telegram Center';

    protected static ?string $title = 'Telegram Center';

    /**
     * @var array<string, string>
     */
    public const STATUS_LABELS = [
        'queued' => 'Đang chờ gửi',
        'sending' => 'Đang gửi',
        'delivered' => 'Đã gửi Telegram',
        'email_delivered' => 'Đã gửi Email dự phòng',
        'in_app' => 'Lưu trong ứng dụng',
        'suppressed' => 'Đã bỏ qua theo tùy chọn',
        'uncertain' => 'Chưa xác định',
        'failed' => 'Thất bại',
        'received' => 'Đã tiếp nhận',
        'processing' => 'Đang xử lý',
        'processed' => 'Đã xử lý',
        'done' => 'Hoàn tất',
        'discarded' => 'Đã hủy',
    ];

    public function getBreadcrumbs(): array
    {
        return [
            'Tài chính & Thành viên',
            $this->getTitle(),
        ];
    }

    public string $reason = '';

    public string $templateReason = '';

    public string $templateKind = 'order';

    public string $templateBody = '';

    public string $confirmationPassword = '';

    public string $riskReviewNote = '';

    public string $correlationId = '';

    public string $refreshedAt = '';

    public static function canAccess(): bool
    {
        return (bool) auth('admin')->user()?->is_admin;
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);
        $this->templateBody = MemberNotificationOutbox::template('order');
        $this->refreshTelemetry(notify: false);
    }

    public function refreshTelemetry(bool $notify = true): void
    {
        abort_unless(static::canAccess(), 403);
        $this->correlationId = (string) Str::uuid();
        $this->refreshedAt = now('Asia/Ho_Chi_Minh')->format('H:i:s · d/m/Y');

        if ($notify) {
            Notification::make()->title('Đã cập nhật dữ liệu vận hành mới nhất')->success()->send();
        }
    }

    public function changeFlag(string $name, bool $paused): void
    {
        $admin = auth('admin')->user();
        abort_unless($admin instanceof User && $admin->is_admin, 403);

        try {
            $this->confirmAdminStepUp($admin);
            $this->validate(
                ['reason' => 'required|string|min:10|max:500'],
                ['reason.required' => 'Vui lòng nhập lý do thay đổi tối thiểu 10 ký tự.', 'reason.min' => 'Lý do thay đổi cần tối thiểu 10 ký tự.'],
            );

            TelegramRuntime::pause($admin, $name, $paused, $this->reason);
            $this->reason = '';
            $this->resetValidation(['reason']);
            Notification::make()->title('Đã cập nhật trạng thái bảo trì')->success()->send();
        } finally {
            $this->confirmationPassword = '';
        }
    }

    public function loadTemplate(): void
    {
        abort_unless(static::canAccess(), 403);
        abort_unless(isset(MemberNotificationOutbox::TEMPLATES[$this->templateKind]), 422);
        $this->templateBody = MemberNotificationOutbox::template($this->templateKind);
        $this->resetValidation(['templateBody', 'templateReason']);
    }

    public function saveTemplate(bool $restore = false): void
    {
        $admin = auth('admin')->user();
        abort_unless($admin instanceof User && $admin->is_admin, 403);

        try {
            $this->confirmAdminStepUp($admin);

            $effectiveReason = trim($this->templateReason !== '' ? $this->templateReason : $this->reason);
            if (mb_strlen($effectiveReason) < 10 || mb_strlen($effectiveReason) > 500) {
                $this->addError('templateReason', 'Vui lòng nhập lý do cập nhật mẫu (từ 10 đến 500 ký tự).');

                return;
            }

            $this->validate([
                'templateKind' => 'required|string',
                'templateBody' => 'required|string|max:500',
            ]);

            $kind = $this->templateKind;
            abort_unless(isset(MemberNotificationOutbox::TEMPLATES[$kind]), 422);
            $body = $restore ? MemberNotificationOutbox::TEMPLATES[$kind] : trim($this->templateBody);
            if (! MemberNotificationOutbox::validTemplate($kind, $body)) {
                $this->addError('templateBody', 'Giữ đúng các biến mặc định, không HTML, URL hoặc tỷ lệ.');

                return;
            }

            DB::transaction(function () use ($admin, $kind, $body, $restore, $effectiveReason): void {
                if ($restore) {
                    DB::table('member_notification_templates')->where('kind', $kind)->delete();
                } else {
                    DB::table('member_notification_templates')->updateOrInsert(['kind' => $kind], ['body' => $body, 'updated_at' => now()]);
                }
                if (Schema::hasTable('telegram_operations_audit')) {
                    DB::table('telegram_operations_audit')->insert([
                        'actor_id' => $admin->id,
                        'action' => $restore ? 'template_restore' : 'template_update',
                        'subject' => $kind,
                        'reason' => $effectiveReason,
                        'created_at' => now(),
                    ]);
                }
            });

            $this->templateBody = $body;
            $this->templateReason = '';
            $this->reason = '';
            $this->resetValidation(['templateBody', 'templateReason']);
            Notification::make()->title('Đã lưu mẫu thông báo')->success()->send();
        } finally {
            $this->confirmationPassword = '';
        }
    }

    public function retryFailedJob(string $uuid): void
    {
        $admin = auth('admin')->user();
        abort_unless($admin instanceof User && $admin->is_admin, 403);

        try {
            $this->confirmAdminStepUp($admin);

            if (! preg_match('/\A[a-f0-9-]{36}\z/i', $uuid) || ! Schema::hasTable('failed_jobs')) {
                Notification::make()->title('Mã tác vụ lỗi không hợp lệ.')->warning()->send();

                return;
            }

            $job = DB::table('failed_jobs')->where('uuid', $uuid)->first(['uuid', 'queue']);
            if ($job === null) {
                Notification::make()->title('Tác vụ lỗi không còn tồn tại trong hàng đợi.')->warning()->send();

                return;
            }

            Artisan::call('queue:retry', ['id' => [$uuid]]);

            if (Schema::hasTable('telegram_operations_audit')) {
                DB::table('telegram_operations_audit')->insert([
                    'actor_id' => $admin->id,
                    'action' => 'failed_job_retried',
                    'subject' => (string) $job->uuid,
                    'reason' => 'Thử lại tác vụ nền trên hàng đợi '.($job->queue ?: 'default').' (corr: '.$this->correlationId.')',
                    'created_at' => now(),
                ]);
            }

            Notification::make()->title('Đã đưa tác vụ lỗi vào hàng đợi chạy lại.')->success()->send();
        } finally {
            $this->confirmationPassword = '';
        }
    }

    public function reviewRiskEvent(int $eventId, string $status): void
    {
        $admin = auth('admin')->user();
        abort_unless($admin instanceof User && $admin->is_admin, 403);

        try {
            $this->confirmAdminStepUp($admin);

            $this->validate(
                ['riskReviewNote' => 'required|string|min:5|max:500'],
                [
                    'riskReviewNote.required' => 'Vui lòng nhập ghi chú xử lý cảnh báo (tối thiểu 5 ký tự).',
                    'riskReviewNote.min' => 'Ghi chú xử lý cần tối thiểu 5 ký tự.',
                ],
            );

            $event = MemberRiskEvent::query()->findOrFail($eventId);
            app(MemberRiskEngine::class)->review($event, $admin, $status, $this->riskReviewNote);

            $this->riskReviewNote = '';
            $this->resetValidation(['riskReviewNote']);
            Notification::make()
                ->title($status === MemberRiskEvent::STATUS_REVIEWED ? 'Đã đánh dấu cảnh báo đã xem xét' : 'Đã bỏ qua cảnh báo rủi ro')
                ->success()
                ->send();
        } finally {
            $this->confirmationPassword = '';
        }
    }

    private function confirmAdminStepUp(User $admin): void
    {
        if (! AppSetting::current()->operationalReauthRequired()) {
            return;
        }

        if (AdminSessionSecurity::hasRecentPasskey(session()->driver()) || AdminStepUp::hasFreshProof($admin)) {
            return;
        }

        if (empty($admin->getAuthPassword())) {
            throw ValidationException::withMessages([
                'confirmationPassword' => ['Phiên xác thực Passkey đã quá 5 phút. Vui lòng đăng nhập lại bằng Passkey để tiếp tục.'],
            ]);
        }

        try {
            AdminStepUp::confirmOperation($admin, $this->confirmationPassword !== '' ? $this->confirmationPassword : null);
        } catch (ValidationException $e) {
            $messages = $e->errors()['confirmation_password'] ?? ['Mật khẩu quản trị hiện tại không hợp lệ.'];
            throw ValidationException::withMessages([
                'confirmationPassword' => $messages,
            ]);
        }
    }

    protected function getViewData(): array
    {
        abort_unless(static::canAccess(), 403);
        $settings = AppSetting::current();
        $admin = auth('admin')->user();
        $counts = fn (string $table): array => Schema::hasTable($table)
            ? DB::table($table)->select('status')->selectRaw('COUNT(*) AS total')->groupBy('status')->pluck('total', 'status')->all()
            : [];

        $smtpStatus = app(GmailSmtp::class)->status();
        if ($smtpStatus !== null && filled($smtpStatus['accepted_at'] ?? null)) {
            $smtpStatus['accepted_at_formatted'] = Carbon::parse((string) $smtpStatus['accepted_at'])
                ->timezone('Asia/Ho_Chi_Minh')
                ->format('H:i · d/m/Y');
        }

        $oldestQueued = Schema::hasTable('member_notifications')
            ? DB::table('member_notifications')->where('status', 'queued')->min('created_at')
            : null;

        $failedJobs = Schema::hasTable('failed_jobs')
            ? DB::table('failed_jobs')->latest('id')->limit(10)->get(['uuid', 'queue', 'failed_at'])->map(static function (object $job): object {
                $job->failed_at_formatted = filled($job->failed_at)
                    ? Carbon::parse((string) $job->failed_at)->timezone('Asia/Ho_Chi_Minh')->format('H:i · d/m/Y')
                    : '—';

                return $job;
            })
            : collect();

        $riskEvents = Schema::hasTable('member_risk_events')
            ? MemberRiskEvent::query()->orderByRaw("CASE WHEN status = 'open' THEN 0 ELSE 1 END")->latest('id')->limit(20)->get()
            : collect();

        $hasFreshStepUp = AdminSessionSecurity::hasRecentPasskey(session()->driver())
            || ($admin instanceof User && AdminStepUp::hasFreshProof($admin));
        $requiresStepUp = $settings->operationalReauthRequired() && ! $hasFreshStepUp;

        return [
            'botConfigured' => $settings->effectiveTelegramBotToken() !== '',
            'botName' => $settings->effectiveTelegramBotUsername(),
            'webhookConfigured' => $settings->effectiveTelegramWebhookSecret() !== '',
            'webhookUrl' => $settings->effectiveTelegramWebhookUrl(),
            'smtpStatus' => $smtpStatus,
            'lastSync' => $settings->last_reconciled_at?->timezone('Asia/Ho_Chi_Minh')->format('H:i · d/m/Y'),
            'telegramUsers' => User::query()->whereNotNull('telegram_id')->whereNull('merged_into_user_id')->count(),
            'blocked' => Schema::hasTable('member_notification_preferences')
                ? DB::table('member_notification_preferences')->where('telegram_blocked', true)->count()
                : 0,
            'delivery' => $counts('member_notifications'),
            'updates' => $counts('telegram_updates'),
            'shopping' => $counts('telegram_shopping_items'),
            'statusLabels' => self::STATUS_LABELS,
            'queueCount' => Schema::hasTable('jobs') ? DB::table('jobs')->count() : 0,
            'failedCount' => Schema::hasTable('failed_jobs') ? DB::table('failed_jobs')->count() : 0,
            'failedJobs' => $failedJobs,
            'oldest' => filled($oldestQueued)
                ? Carbon::parse((string) $oldestQueued)->timezone('Asia/Ho_Chi_Minh')->format('H:i · d/m/Y')
                : null,
            'flags' => collect(TelegramRuntime::FLAGS)->mapWithKeys(fn (string $flag): array => [
                $flag => [
                    'configured' => (bool) config('services.telegram.'.$flag),
                    'paused' => DB::table('telegram_runtime_flags')->where('name', $flag)->where('paused', true)->exists(),
                    'enabled' => TelegramRuntime::enabled($flag),
                ],
            ]),
            'audit' => DB::table('telegram_operations_audit')->latest('id')->limit(20)->get(),
            'templates' => MemberNotificationOutbox::TEMPLATES,
            'recent' => DB::table('member_notifications')->latest('id')->limit(20)->get(['id', 'kind', 'status', 'attempts', 'created_at']),
            'riskEvents' => $riskEvents,
            'openRiskCount' => $riskEvents->where('status', MemberRiskEvent::STATUS_OPEN)->count(),
            'signalLabels' => MemberRiskEngine::SIGNAL_LABELS,
            'requiresStepUp' => $requiresStepUp,
            'hasPassword' => $admin instanceof User && ! empty($admin->getAuthPassword()),
            'loginUrl' => Filament::getLoginUrl(),
            'graceNotice' => $settings->operationalReauthRequired() && $hasFreshStepUp
                ? 'Đã xác thực quản trị gần đây — không cần nhập lại mật khẩu.'
                : null,
        ];
    }
}
