<?php

namespace Tests\Feature;

use App\Models\AppSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class TelegramMiniAppTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = '123456:TEST_BOT_TOKEN';

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.telegram.bot_token' => self::TOKEN, 'services.telegram.mini_app_enabled' => true]);
        AppSetting::clearCache();
        Http::preventStrayRequests();
    }

    public function test_launch_reuses_existing_identity_without_granting_web_or_admin_auth(): void
    {
        $user = User::factory()->create(['telegram_id' => 123456789]);
        $user->forceFill(['available_balance' => 125000, 'custom_cashback_rate' => 83, 'is_admin' => true])->save();
        $launch = $this->postJson('/api/telegram/mini-app/session', ['init_data' => $this->signedData(123456789)])
            ->assertCreated()->assertJsonPath('account.name', $user->name)->assertJsonPath('account.available_balance', 125000);
        $launch->assertJsonMissingPath('account.custom_cashback_rate')->assertJsonMissingPath('account.is_admin');
        $token = $launch->json('token');
        $this->assertGuest('web');
        $this->assertGuest('admin');
        $this->assertDatabaseCount('users', 1);
        $this->withToken($token)->getJson('/api/telegram/mini-app/account')->assertOk()->assertJsonPath('account.available_balance', 125000);
        $this->withToken($token)->deleteJson('/api/telegram/mini-app/session')->assertNoContent();
        $this->withToken($token)->getJson('/api/telegram/mini-app/account')->assertUnauthorized();
    }

    public function test_new_identity_does_not_require_email_and_reordered_replay_is_rejected(): void
    {
        $data = $this->signedData(123456790);
        $this->postJson('/api/telegram/mini-app/session', ['init_data' => $data])->assertCreated();
        $this->assertDatabaseHas('users', ['telegram_id' => 123456790, 'email' => null, 'password' => null]);
        $this->postJson('/api/telegram/mini-app/session', ['init_data' => implode('&', array_reverse(explode('&', $data)))])->assertConflict();
        $this->assertDatabaseCount('users', 1);
    }

    public function test_tampering_expiry_and_feature_disabled_fail_closed(): void
    {
        $data = $this->signedData(123456791);
        $this->postJson('/api/telegram/mini-app/session', ['init_data' => $data.'x'])->assertUnauthorized();
        $this->postJson('/api/telegram/mini-app/session', ['init_data' => $this->signedData(123456791, now()->subMinutes(6)->timestamp)])->assertUnauthorized();
        config(['services.telegram.mini_app_enabled' => false]);
        $this->postJson('/api/telegram/mini-app/session', ['init_data' => $data])->assertServiceUnavailable();
        $this->assertDatabaseCount('users', 0);
    }

    public function test_unlink_and_session_expiry_invalidate_access(): void
    {
        $token = $this->postJson('/api/telegram/mini-app/session', ['init_data' => $this->signedData(123456792)])->assertCreated()->json('token');
        User::where('telegram_id', 123456792)->update(['telegram_id' => null]);
        $this->withToken($token)->getJson('/api/telegram/mini-app/account')->assertUnauthorized();
        $token = $this->postJson('/api/telegram/mini-app/session', ['init_data' => $this->signedData(123456793)])->assertCreated()->json('token');
        $this->travel(31)->minutes();
        $this->withToken($token)->getJson('/api/telegram/mini-app/account')->assertUnauthorized();
    }

    public function test_terms_acceptance_is_explicit_versioned_and_scoped_to_session_owner(): void
    {
        $other = User::factory()->create();
        $this->getJson('/api/telegram/mini-app/terms')->assertUnauthorized();
        $data = $this->signedData(123456794);
        $token = $this->postJson('/api/telegram/mini-app/session', ['init_data' => $data])
            ->assertCreated()->assertJsonPath('account.terms_accepted', false)->json('token');
        $user = User::where('telegram_id', 123456794)->firstOrFail();
        $document = $this->withToken($token)->getJson('/api/telegram/mini-app/terms')->assertOk()->json('terms.id');
        $this->postJson('/api/telegram/mini-app/terms', ['document_id' => $document, 'accept_terms' => false])->assertUnprocessable();
        $this->postJson('/api/telegram/mini-app/terms', ['document_id' => $document + 1000, 'accept_terms' => true])->assertConflict();
        $this->postJson('/api/telegram/mini-app/terms', ['document_id' => $document, 'accept_terms' => true, 'user_id' => $other->id])
            ->assertOk()->assertJsonPath('account.terms_accepted', true);
        $this->assertDatabaseHas('legal_acceptances', ['user_id' => $user->id, 'legal_document_id' => $document]);
        $this->assertDatabaseMissing('legal_acceptances', ['user_id' => $other->id]);
        $this->deleteJson('/api/telegram/mini-app/session')->assertNoContent();
        $this->postJson('/api/telegram/mini-app/session', ['init_data' => $data])->assertConflict();
    }

    private function signedData(int $id, ?int $timestamp = null): string
    {
        $fields = ['auth_date' => (string) ($timestamp ?? now()->timestamp), 'user' => json_encode(['id' => $id, 'first_name' => 'Minh'], JSON_THROW_ON_ERROR)];
        ksort($fields);
        $pairs = [];
        foreach ($fields as $key => $value) {
            $pairs[] = $key.'='.$value;
        }
        $fields['hash'] = hash_hmac('sha256', implode("\n", $pairs), hash_hmac('sha256', self::TOKEN, 'WebAppData', true));

        return http_build_query($fields, '', '&', PHP_QUERY_RFC3986);
    }
}
