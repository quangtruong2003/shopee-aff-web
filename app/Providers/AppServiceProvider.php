<?php

namespace App\Providers;

use App\Models\AppSetting;
use App\Models\User;
use App\Services\AdminNavigationBadgeService;
use App\Services\AdminNotificationService;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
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
        $this->app->scoped(AdminNavigationBadgeService::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Admin-tunable session lifetime; DB wins over SESSION_LIFETIME env. Guarded for fresh installs before migrate.
        try {
            config(['session.lifetime' => AppSetting::current()->sessionLifetimeMinutes()]);
        } catch (Throwable) {
            // Fall back to env/config default until settings table exists.
        }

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

        Vite::usePreloadTagAttributes(static fn (string $entry): array => $entry === 'fonts'
            ? ['media' => '(min-width: 1024px) and (hover: hover) and (pointer: fine)']
            : []);

        $this->configureRateLimiters();
    }

    private function configureRateLimiters(): void
    {
        $miniAppLimiters = [
            'mini-app-read' => [60, 240],
            'mini-app-payout' => [30, 120],
            'mini-app-merge' => [15, 60],
            'mini-app-sensitive' => [5, 30],
            'mini-app-shopping' => [30, 120],
        ];

        foreach ($miniAppLimiters as $name => [$userLimit, $ipLimit]) {
            RateLimiter::for($name, static function (Request $request) use ($name, $userLimit, $ipLimit): array {
                $miniUser = $request->attributes->get('telegram_mini_user');
                $userId = $miniUser instanceof User
                    ? $miniUser->getAuthIdentifier()
                    : $request->user()?->getAuthIdentifier();
                $ip = (string) $request->ip();

                $limits = [
                    Limit::perMinute($ipLimit)->by("{$name}:ip:{$ip}"),
                ];

                if ($userId !== null) {
                    array_unshift($limits, Limit::perMinute($userLimit)->by("{$name}:user:{$userId}"));
                }

                return $limits;
            });
        }
    }
}
