<?php

namespace Tests\Feature;

use App\Jobs\SendTelegramMessageJob;
use App\Models\AppSetting;
use App\Models\User;
use App\Services\GoogleSeoReporting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Tests\TestCase;

class WeeklySeoReportTest extends TestCase
{
    use RefreshDatabase;

    public function test_digest_only_queues_linked_admins_once_and_does_not_invent_google_data(): void
    {
        AppSetting::current(fresh: true)->update(['telegram_bot_token' => 'test-token']);
        $admin = User::factory()->create(['is_admin' => true, 'telegram_id' => 123456]);
        User::factory()->create(['is_admin' => false, 'telegram_id' => 234567]);
        User::factory()->create(['is_admin' => true, 'telegram_id' => null]);
        $google = $this->mock(GoogleSeoReporting::class);
        $google->shouldReceive('report')->andReturn(['status' => 'unconfigured', 'data' => null]);
        Bus::fake([SendTelegramMessageJob::class]);

        $this->artisan('seo:weekly-report')->assertSuccessful();
        Bus::assertNotDispatched(SendTelegramMessageJob::class);
        $this->artisan('seo:weekly-report', ['--send' => true])->assertSuccessful();
        $this->artisan('seo:weekly-report', ['--send' => true])->assertSuccessful();
        Bus::assertDispatchedTimes(SendTelegramMessageJob::class, 1);
        Bus::assertDispatched(SendTelegramMessageJob::class, fn (SendTelegramMessageJob $job): bool => $job->chatId === $admin->telegram_id
            && str_contains($job->htmlMessage, 'GSC: chưa đồng bộ')
            && str_contains($job->htmlMessage, 'GA4 organic: chưa có dữ liệu'));
    }
}
