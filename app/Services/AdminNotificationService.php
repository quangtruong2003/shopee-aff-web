<?php

namespace App\Services;

use App\Models\User;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

class AdminNotificationService
{
    public function send(string $title, string $body, string $status = 'info', ?string $url = null, ?string $deduplicationKey = null): void
    {
        try {
            if ($deduplicationKey !== null && ! Cache::add('admin.notice:'.hash('sha256', $deduplicationKey), true, now()->addHour())) {
                return;
            }

            User::query()->where('is_admin', true)->chunkById(100, function ($admins) use ($title, $body, $status, $url): void {
                foreach ($admins as $admin) {
                    $notification = Notification::make()->title($title)->body($body)->status($status);
                    if ($url !== null) {
                        $notification->actions([
                            Action::make('view')
                                ->label('Xem chi tiết')
                                ->url($url)
                                ->markAsRead(),
                        ]);
                    }
                    $admin->notifyNow($notification->toDatabase());
                }
            });
        } catch (Throwable $exception) {
            Log::warning('Admin database notification failed.', ['exception_class' => $exception::class]);
        }
    }
}
