<?php

namespace Tests\Feature;

use App\Jobs\ProcessTelegramUpdate;
use App\Models\AppSetting;
use App\Models\LegalDocument;
use App\Models\User;
use App\Services\TelegramBotService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class TelegramFirstFoundationTest extends TestCase
{
    use RefreshDatabase;

    private int $updateId = 100;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.telegram.bot_token' => '123456:fixture-token',
            'services.telegram.webhook_secret' => 'fixture-secret',
            'services.telegram.mini_app_enabled' => true,
            'app.url' => 'https://cashback.example.test',
        ]);
        AppSetting::clearCache();
        Http::preventStrayRequests();
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 10]])]);
    }

    public function test_durable_database_queue_acknowledges_before_processing_and_deduplicates(): void
    {
        config(['queue.default' => 'database', 'queue.connections.database.connection' => null, 'queue.connections.database.after_commit' => false]);
        $payload = $this->message();
        $this->webhook($payload)->assertOk();
        $this->webhook($payload)->assertOk();
        $this->assertDatabaseCount('jobs', 1);
        $this->assertDatabaseCount('users', 0);
        $this->assertDatabaseCount('telegram_updates', 1);
        $row = DB::table('telegram_updates')->first();
        $this->assertSame('queued', $row->status);
        $this->assertStringNotContainsString('/start', $row->payload);
        Http::assertNothingSent();

        $this->assertDatabaseHas('jobs', ['queue' => 'interactions']);
        $job = Queue::connection('database')->pop('interactions');
        $this->assertNotNull($job);
        $job->fire();
        $job->delete();
        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseHas('users', ['telegram_id' => 80001, 'email' => null]);
        $this->assertDatabaseHas('telegram_updates', ['id' => $row->id, 'status' => 'processed', 'payload' => null]);
        $sent = count(Http::recorded());
        (new ProcessTelegramUpdate($row->id))->handle(app(TelegramBotService::class));
        $this->assertCount($sent, Http::recorded());
    }

    public function test_queue_configuration_failure_does_not_acknowledge_or_lose_update(): void
    {
        config(['queue.default' => 'database', 'queue.connections.database.after_commit' => true]);
        $this->webhook($this->message())->assertStatus(503);
        $this->assertDatabaseCount('telegram_updates', 0);
        $this->assertDatabaseCount('jobs', 0);
        Http::assertNothingSent();
    }

    public function test_onboarding_acceptance_updates_same_menu_and_rejects_stale_and_foreign_callbacks(): void
    {
        $this->webhook($this->message())->assertOk();
        $state = DB::table('telegram_conversations')->first();
        $user = User::where('telegram_id', 80001)->firstOrFail();
        $this->assertSame('onboarding', $state->screen);
        $this->assertFalse(LegalDocument::hasAccepted($user));
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/sendMessage') && str_contains($request['text'], 'Không cần email'));

        $this->webhook($this->callbackUpdate($state->version, 'accept', 80002))->assertOk();
        $this->assertFalse(LegalDocument::hasAccepted($user));
        $this->webhook($this->callbackUpdate($state->version, 'accept'))->assertOk();
        $this->assertTrue(LegalDocument::hasAccepted($user));
        $home = DB::table('telegram_conversations')->first();
        $this->assertSame('home', $home->screen);
        $this->assertSame((int) $state->message_id, (int) $home->message_id);
        $this->assertNotSame($state->version, $home->version);
        $this->webhook($this->callbackUpdate($state->version, 'accept'))->assertOk();
        $this->assertSame($home->version, DB::table('telegram_conversations')->value('version'));

        $this->webhook($this->callbackUpdate($home->version, 'wallet'))->assertOk();
        $wallet = DB::table('telegram_conversations')->first();
        $this->assertSame('wallet', $wallet->screen);
        $this->webhook($this->callbackUpdate($wallet->version, 'home'))->assertOk();
        $this->assertSame('home', DB::table('telegram_conversations')->value('screen'));
        $this->assertCount(1, Http::recorded(fn ($request) => str_ends_with($request->url(), '/sendMessage')));
        $this->assertDatabaseCount('legal_acceptances', 1);
        $this->assertDatabaseCount('users', 1);
    }

    private function message(): array
    {
        return ['update_id' => ++$this->updateId, 'message' => [
            'message_id' => 1, 'from' => ['id' => 80001, 'first_name' => 'Minh'],
            'chat' => ['id' => 80001, 'type' => 'private'], 'text' => '/start',
        ]];
    }

    private function callbackUpdate(string $version, string $screen, int $from = 80001): array
    {
        return ['update_id' => ++$this->updateId, 'callback_query' => [
            'id' => 'callback-'.$this->updateId, 'from' => ['id' => $from, 'first_name' => 'Minh'],
            'message' => ['message_id' => 10, 'chat' => ['id' => 80001, 'type' => 'private']],
            'data' => 'tf:'.$version.':'.$screen,
        ]];
    }

    private function webhook(array $payload)
    {
        return $this->postJson('/api/telegram/webhook', $payload, ['X-Telegram-Bot-Api-Secret-Token' => 'fixture-secret']);
    }
}
