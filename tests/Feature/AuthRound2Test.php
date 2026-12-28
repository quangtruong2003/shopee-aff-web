<?php

namespace Tests\Feature;

use App\Http\Middleware\EnforceSessionEpoch;
use App\Models\AppSetting;
use App\Models\LegalDocument;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

class AuthRound2Test extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        AppSetting::clearCache();
        AppSetting::create(AppSetting::defaults());
    }

    public function test_session_epoch_middleware_populates_zero_epoch_and_rejects_stale_sessions(): void
    {
        $fresh = User::factory()->create(['session_epoch' => 0]);
        [$response, $called, $store] = $this->runEpochMiddleware($fresh, null);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertTrue($called);
        $this->assertSame(0, $store->get('auth_epoch'));

        $epochOne = User::factory()->create(['session_epoch' => 1]);
        [$response, $called] = $this->runEpochMiddleware($epochOne, null);
        $this->assertSame(401, $response->getStatusCode());
        $this->assertFalse($called);
        $this->assertFalse(Auth::guard('web')->check());

        [$response, $called] = $this->runEpochMiddleware($epochOne, 0);
        $this->assertSame(401, $response->getStatusCode());
        $this->assertFalse($called);

        [$response, $called] = $this->runEpochMiddleware($epochOne, 1);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertTrue($called);
        $this->assertTrue(Auth::guard('web')->check());
    }

    public function test_privacy_center_only_marks_the_notifications_it_renders_as_read(): void
    {
        $user = User::factory()->create();
        $references = [];
        foreach (range(1, 7) as $index) {
            $reference = (string) Str::uuid();
            $references[$index] = $reference;
            DB::table('notifications')->insert([
                'id' => (string) Str::uuid(),
                'type' => 'privacy_request_update',
                'notifiable_type' => User::class,
                'notifiable_id' => $user->id,
                'data' => json_encode(['reference' => $reference, 'status_label' => 'Đã phản hồi'], JSON_THROW_ON_ERROR),
                'created_at' => now()->addSeconds($index),
                'updated_at' => now()->addSeconds($index),
            ]);
        }

        $response = $this->actingAs($user)->get(route('seo.privacy-center'))->assertOk();
        $response->assertSee($references[7])->assertSee($references[3]);
        $response->assertDontSee($references[2])->assertDontSee($references[1]);

        $unread = DB::table('notifications')->where('notifiable_id', $user->id)->whereNull('read_at')->pluck('data');
        $this->assertCount(2, $unread);
        foreach ($unread as $data) {
            $reference = json_decode((string) $data, true, 512, JSON_THROW_ON_ERROR)['reference'];
            $this->assertContains($reference, [$references[1], $references[2]]);
        }
    }

    public function test_telegram_widget_signup_does_not_create_user_when_terms_cannot_be_recorded(): void
    {
        $botToken = '987654321:AAFakeTelegramBotTokenForRound2';
        config(['services.telegram.bot_token' => $botToken, 'services.telegram.bot_username' => 'Round2Bot']);
        AppSetting::clearCache();
        LegalDocument::query()->update([
            'published_at' => now()->addDay(),
            'effective_at' => now()->addDay(),
        ]);

        $authData = [
            'id' => '555000222',
            'first_name' => 'Lan',
            'last_name' => 'Pham',
            'auth_date' => (string) time(),
        ];
        $payload = [...$authData, 'hash' => $this->signTelegramWidget($authData, $botToken)];

        $this->get(route('auth.telegram.callback', $payload))->assertOk()->assertSee('Xác nhận Telegram');
        $intent = session('auth.telegram_payload.intent');
        $this->post(route('auth.telegram.confirm'), ['intent' => $intent])
            ->assertRedirect(route('login'))
            ->assertSessionHas('error');

        $this->assertGuest();
        $this->assertDatabaseMissing('users', ['telegram_id' => 555000222]);
        $this->assertDatabaseCount('legal_acceptances', 0);
    }

    /**
     * @return array{0: Response, 1: bool, 2: Store}
     */
    private function runEpochMiddleware(User $user, ?int $sessionEpoch): array
    {
        $this->actingAs($user);
        $store = $this->app['session']->driver();
        $store->flush();
        $store->start();
        if ($sessionEpoch !== null) {
            $store->put('auth_epoch', $sessionEpoch);
        }

        $request = Request::create('/profile', 'GET', [], [], [], ['HTTP_ACCEPT' => 'application/json']);
        $request->setLaravelSession($store);
        $request->setUserResolver(fn () => Auth::guard('web')->user());

        $called = false;
        $response = (new EnforceSessionEpoch)->handle($request, function () use (&$called) {
            $called = true;

            return response('ok');
        });

        return [$response, $called, $store];
    }

    private function signTelegramWidget(array $data, string $botToken): string
    {
        $filtered = array_filter($data, static fn ($value, $key) => $key !== 'hash' && $value !== '', ARRAY_FILTER_USE_BOTH);
        ksort($filtered);
        $lines = [];
        foreach ($filtered as $key => $value) {
            $lines[] = "{$key}={$value}";
        }

        return hash_hmac('sha256', implode("\n", $lines), hash('sha256', $botToken, true));
    }
}
