<?php

namespace App\Providers;

use App\Models\AppSetting;
use App\Models\User;
use App\Services\AdminNotificationService;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\ServiceProvider;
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
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Admin-tunable session lifetime; DB wins over SESSION_LIFETIME env. Guarded for migrate/fresh-install when table is absent.
        try {
            if (Schema::hasTable('app_settings') && Schema::hasColumn('app_settings', 'session_lifetime_minutes')) {
                config(['session.lifetime' => AppSetting::current()->sessionLifetimeMinutes()]);
            }
        } catch (Throwable) {
            // ponytail: fall back to env/config default until settings table exists.
        }

        User::created(function (User $user): void {
            if (! $user->is_admin) {
                DB::afterCommit(fn () => app(AdminNotificationService::class)->send(
                    'Thành viên mới đăng ký',
                    'Mã thành viên: '.$user->trackingCode(),
                    url: route('filament.admin.resources.users.edit', ['record' => $user]),
                ));
            }
        });

        Queue::failing(function (JobFailed $event): void {
            $job = $event->job->resolveName();
            app(AdminNotificationService::class)->send(
                'Tác vụ nền thất bại',
                class_basename($job).' chưa được xử lý thành công. Kiểm tra nhật ký hệ thống.',
                'danger',
                deduplicationKey: 'queue-failed:'.$job,
            );
        });

        Vite::usePreloadTagAttributes(static fn (string $entry): array => $entry === 'fonts'
            ? ['media' => '(min-width: 1024px) and (hover: hover) and (pointer: fine)']
            : []);
    }
}
