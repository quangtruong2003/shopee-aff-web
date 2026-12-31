<?php

namespace App\Providers;

use App\Filament\Auth\SafeAdminLoginResponse;
use App\Models\AppSetting;
use App\Models\User;
use App\Services\AdminNavigationBadgeService;
use App\Services\AdminNotificationService;
use Filament\Auth\Http\Responses\Contracts\LoginResponse;
use Illuminate\Auth\Events\Login;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Scheduling\CallbackEvent;
use Illuminate\Http\Request;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Laravel\Passkeys\Passkeys;
use Throwable;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        Passkeys::ignoreRoutes();
        $this->app->scoped(AdminNavigationBadgeService::class);
        $this->app->bind(LoginResponse::class, SafeAdminLoginResponse::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        if ($this->app->environment('testing')) {
            $fixtureNow = config('app.fixture_now');
            if (is_string($fixtureNow) && trim($fixtureNow) !== '') {
                $startedAt = config('app.fixture_started_at');
                $elapsed = is_numeric($startedAt) ? max(0, time() - (int) $startedAt) : 0;
                Carbon::setTestNow(Carbon::parse($fixtureNow)->addSeconds($elapsed));
            }
        }

        // Admin-tunable session lifetime; DB wins over SESSION_LIFETIME env. Guarded for fresh installs before migrate.
        try {
            config(['session.lifetime' => AppSetting::current()->sessionLifetimeMinutes()]);
        } catch (Throwable) {
            // Fall back to env/config default until settings table exists.
        }

        Event::listen(Login::class, function (Login $event): void {
            if (! $event->user instanceof User || ! $this->app->bound('request')) {
                return;
            }

            $request = $this->app->make('request');
            if ($request instanceof Request && $request->hasSession()) {
                $request->session()->put('auth_epoch', (int) ($event->user->getAttribute('session_epoch') ?? 0));
            }
        });

        User::created(function (User $user): void {
            if (! $user->is_admin) {
                DB::afterCommit(function () use ($user): void {
                    if (! AppSetting::current()->shouldAdminNotifyNewMember()) {
                        return;
                    }

                    app(AdminNotificationService::class)->send(
                        'Thành viên mới đăng ký',
                        'Mã thành viên: '.$user->trackingCode(),
                        url: route('filament.admin.resources.users.edit', ['record' => $user]),
                    );
                });
            }
        });

        Queue::failing(function (JobFailed $event): void {
            if (! AppSetting::current()->shouldAdminNotifyFailedJob()) {
                return;
            }

            $job = $event->job->resolveName();
            app(AdminNotificationService::class)->send(
                'Tác vụ nền thất bại',
                class_basename($job).' chưa được xử lý thành công. Kiểm tra nhật ký hệ thống.',
                'danger',
                deduplicationKey: 'queue-failed:'.$job,
            );
        });

        // Scheduled artisan commands run in a child process with __LARAVEL_CONTEXT set.
        Event::listen(CommandFinished::class, function (CommandFinished $event): void {
            $context = getenv('__LARAVEL_CONTEXT');
            if ($event->exitCode === 0 || ! is_string($context) || $context === '') {
                return;
            }

            $this->notifyFailedScheduledTask($event->command !== '' ? $event->command : 'artisan', $event->exitCode);
        });

        // Scheduled callbacks run in the scheduler process and report failures here.
        Event::listen(ScheduledTaskFailed::class, function (ScheduledTaskFailed $event): void {
            if (! $event->task instanceof CallbackEvent) {
                return;
            }

            $this->notifyFailedScheduledTask((string) ($event->task->description ?: 'scheduled callback'));
        });

        Vite::usePreloadTagAttributes(static fn (string $entry): array => $entry === 'fonts'
            ? ['media' => '(min-width: 1024px) and (hover: hover) and (pointer: fine)']
            : []);
    }

    private function notifyFailedScheduledTask(string $task, ?int $exitCode = null): void
    {
        if (! AppSetting::current()->shouldAdminNotifyFailedJob()) {
            return;
        }

        $name = Str::limit(trim($task), 120);
        $exit = $exitCode !== null ? ' (mã thoát '.$exitCode.')' : '';
        app(AdminNotificationService::class)->send(
            'Tác vụ định kỳ thất bại',
            'Lệnh '.$name.$exit.' chưa xử lý thành công. Kiểm tra nhật ký hệ thống.',
            'danger',
            deduplicationKey: 'scheduled-failed:'.$name,
        );
    }
}
