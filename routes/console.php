<?php

use App\Services\InternalAnalyticsService;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('vouchers:sync')->everyTenMinutes()->withoutOverlapping(30);
Schedule::command('seo:indexnow')->hourly()->environments(['production'])->withoutOverlapping(15);
Schedule::command('seo:send-conversions')->everyFiveMinutes()->environments(['production'])->withoutOverlapping(10);
Schedule::command('seo:refresh-products')->everySixHours()->withoutOverlapping(30)->when(fn (): bool => (bool) config('seo.product_sync_enabled'));

Schedule::call(fn () => app(InternalAnalyticsService::class)->rollup())->name('internal-analytics-rollup')->dailyAt('03:15')->withoutOverlapping(30);
