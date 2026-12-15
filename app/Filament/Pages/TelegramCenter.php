<?php

namespace App\Filament\Pages;

use App\Models\AppSetting;
use App\Models\User;
use App\Services\MemberNotificationOutbox;
use App\Services\TelegramRuntime;
use BackedEnum;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Facades\DB;
use UnitEnum;

class TelegramCenter extends Page
{
    protected string $view = 'filament.pages.telegram-center';

    protected static string|UnitEnum|null $navigationGroup = 'Tài chính & Thành viên';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-chat-bubble-left-right';

    protected static ?int $navigationSort = 4;

    protected static ?string $navigationLabel = 'Telegram Center';

    protected static ?string $title = 'Telegram Center';

    public function getBreadcrumbs(): array
    {
        return [
            'Tài chính & Thành viên',
            $this->getTitle(),
        ];
    }

    public string $reason = '';

    public string $templateKind = 'order';

    public string $templateBody = '';

    public static function canAccess(): bool
    {
        return (bool) auth('admin')->user()?->is_admin;
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);
        $this->templateBody = MemberNotificationOutbox::template('order');
    }

    public function changeFlag(string $name, bool $paused): void
    {
        abort_unless(static::canAccess(), 403);
        $this->validate(['reason' => 'required|string|min:10|max:500']);
        TelegramRuntime::pause(auth('admin')->user(), $name, $paused, $this->reason);
        $this->reason = '';
        Notification::make()->title('Đã cập nhật trạng thái bảo trì')->success()->send();
    }

    public function loadTemplate(): void
    {
        abort_unless(static::canAccess(), 403);
        abort_unless(isset(MemberNotificationOutbox::TEMPLATES[$this->templateKind]), 422);
        $this->templateBody = MemberNotificationOutbox::template($this->templateKind);
    }

    public function saveTemplate(bool $restore = false): void
    {
        abort_unless(static::canAccess(), 403);
        $this->validate(['reason' => 'required|string|min:10|max:500', 'templateKind' => 'required|string', 'templateBody' => 'required|string|max:500']);
        $kind = $this->templateKind;
        abort_unless(isset(MemberNotificationOutbox::TEMPLATES[$kind]), 422);
        $body = $restore ? MemberNotificationOutbox::TEMPLATES[$kind] : trim($this->templateBody);
        if (! MemberNotificationOutbox::validTemplate($kind, $body)) {
            $this->addError('templateBody', 'Giữ đúng các biến mặc định, không HTML, URL hoặc tỷ lệ.');

            return;
        }
        DB::transaction(function () use ($kind, $body, $restore): void {
            if ($restore) {
                DB::table('member_notification_templates')->where('kind', $kind)->delete();
            } else {
                DB::table('member_notification_templates')->updateOrInsert(['kind' => $kind], ['body' => $body, 'updated_at' => now()]);
            }
            DB::table('telegram_operations_audit')->insert(['actor_id' => auth('admin')->id(), 'action' => $restore ? 'template_restore' : 'template_update', 'subject' => $kind, 'reason' => trim($this->reason), 'created_at' => now()]);
        });
        $this->templateBody = $body;
        $this->reason = '';
        Notification::make()->title('Đã lưu mẫu thông báo')->success()->send();
    }

    protected function getViewData(): array
    {
        abort_unless(static::canAccess(), 403);
        $settings = AppSetting::current();
        $counts = fn (string $table) => DB::table($table)->select('status')->selectRaw('COUNT(*) AS total')->groupBy('status')->pluck('total', 'status')->all();

        return [
            'botConfigured' => $settings->effectiveTelegramBotToken() !== '',
            'botName' => $settings->effectiveTelegramBotUsername(),
            'webhookConfigured' => $settings->effectiveTelegramWebhookSecret() !== '',
            'lastSync' => $settings->last_reconciled_at,
            'telegramUsers' => User::query()->whereNotNull('telegram_id')->whereNull('merged_into_user_id')->count(),
            'blocked' => DB::table('member_notification_preferences')->where('telegram_blocked', true)->count(),
            'delivery' => $counts('member_notifications'), 'updates' => $counts('telegram_updates'), 'shopping' => $counts('telegram_shopping_items'),
            'queueCount' => DB::table('jobs')->count(), 'failedCount' => DB::table('failed_jobs')->count(),
            'oldest' => DB::table('member_notifications')->where('status', 'queued')->min('created_at'),
            'flags' => collect(TelegramRuntime::FLAGS)->mapWithKeys(fn ($flag) => [$flag => ['configured' => (bool) config('services.telegram.'.$flag), 'paused' => DB::table('telegram_runtime_flags')->where('name', $flag)->where('paused', true)->exists(), 'enabled' => TelegramRuntime::enabled($flag)]]),
            'audit' => DB::table('telegram_operations_audit')->latest('id')->limit(20)->get(),
            'templates' => MemberNotificationOutbox::TEMPLATES,
            'recent' => DB::table('member_notifications')->latest('id')->limit(20)->get(['id', 'kind', 'status', 'attempts', 'created_at']),
        ];
    }
}
