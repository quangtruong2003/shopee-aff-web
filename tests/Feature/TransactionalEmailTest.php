<?php

namespace Tests\Feature;

use App\Models\AppSetting;
use App\Models\User;
use App\Services\TransactionalEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Mailer\Exception\TransportException;
use Tests\TestCase;

class TransactionalEmailTest extends TestCase
{
    use RefreshDatabase;

    public function test_verification_uses_the_admin_key_and_preserves_the_signed_link(): void
    {
        config(['mail.default' => 'log', 'app.url' => 'https://hoantienshopee.online']);
        AppSetting::current()->update(['resend_api_keys' => ['primary' => ['re_fixture_sender']]]);
        Http::preventStrayRequests();
        Http::fake([TransactionalEmail::RESEND_ENDPOINT => Http::response(['id' => 'test-message-id'])]);
        $user = User::factory()->unverified()->create();

        $this->actingAs($user)->post(route('verification.send'))->assertSessionHas('success');

        Http::assertSent(fn (Request $request): bool => $request->hasHeader('Authorization', 'Bearer re_fixture_sender')
            && $request->hasHeader('Idempotency-Key')
            && str_contains($request['from'], 'noreply@hoantienshopee.online')
            && $request['to'] === [$user->email]
            && str_contains($request['text'], 'https://hoantienshopee.online/verify-email/')
            && str_contains($request['text'], 'signature='));
    }

    public function test_withdrawal_otp_is_sent_with_the_resend_key(): void
    {
        config(['mail.default' => 'log']);
        AppSetting::current()->update(['resend_api_keys' => ['primary' => ['re_fixture_sender']]]);
        Http::preventStrayRequests();
        Http::fake([TransactionalEmail::RESEND_ENDPOINT => Http::response(['id' => 'withdrawal-message-id'])]);
        $user = User::factory()->create(['available_balance' => 100000, 'bank_code' => 'VCB', 'bank_account_number' => '0123456789', 'bank_account_name' => 'NGUYEN VAN AN']);
        $this->actingAs($user)->postJson(route('profile.reauth'), ['scope' => 'bank', 'current_password' => 'password'])->assertOk();
        $preview = $this->postJson(route('wallet.preview'), ['amount_vnd' => 50000, 'bank_code' => 'VCB', 'bank_account_number' => '0123456789', 'bank_account_name' => 'NGUYEN VAN AN'])->assertOk();

        $this->postJson(route('wallet.withdraw.otp'), ['confirmation' => $preview->json('token')])->assertOk()->assertJsonPath('sent', true);

        Http::assertSent(fn (Request $request): bool => $request->hasHeader('Authorization', 'Bearer re_fixture_sender')
            && $request['to'] === [$user->email]
            && str_contains($request['subject'], 'Mã xác thực rút tiền')
            && str_contains($request['html'], 'Xác thực lệnh rút tiền')
            && ! str_contains($request['html'], '0123456789'));
    }

    #[DataProvider('senderRejections')]
    public function test_resend_uses_the_backup_account_after_a_definitive_sender_rejection(int $status, array $error): void
    {
        AppSetting::current()->update(['resend_api_keys' => [
            'primary' => ['re_fixture_revoked'],
            'backup' => ['re_fixture_backup'],
        ]]);
        Http::preventStrayRequests();
        Http::fake([TransactionalEmail::RESEND_ENDPOINT => Http::sequence()
            ->push($error, $status)
            ->push(['id' => 'test-message-id'])]);

        app(TransactionalEmail::class)->text('buyer@example.test', 'Test', 'Message');

        Http::assertSentCount(2);
        [[$first], [$next]] = Http::recorded()->all();
        $this->assertTrue($first->hasHeader('Authorization', 'Bearer re_fixture_revoked'));
        $this->assertTrue($next->hasHeader('Authorization', 'Bearer re_fixture_backup'));
        $this->assertStringContainsString('noreply@hoantienshopee.online', $first['from']);
        $this->assertStringContainsString('noreply@mail-backup.hoantienshopee.online', $next['from']);
        $this->assertNotSame($first->header('Idempotency-Key'), $next->header('Idempotency-Key'));
    }

    public static function senderRejections(): array
    {
        return [
            'invalid key' => [400, ['name' => 'validation_error', 'message' => 'API key is invalid']],
            'revoked key' => [403, ['name' => 'restricted_api_key']],
            'unverified sender' => [403, ['name' => 'validation_error', 'message' => 'The hoantienshopee.online domain is not verified.']],
        ];
    }

    #[DataProvider('nonCredentialFailures')]
    public function test_resend_preserves_the_quota_and_does_not_retry_an_uncertain_send(int $status, string $reason): void
    {
        AppSetting::current()->update(['resend_api_keys' => [
            'primary' => ['re_fixture_primary'],
            'backup' => ['re_fixture_backup'],
        ]]);
        Http::preventStrayRequests();
        Http::fake([TransactionalEmail::RESEND_ENDPOINT => Http::response(['name' => $reason], $status)]);

        try {
            app(TransactionalEmail::class)->text('buyer@example.test', 'Test', 'Message');
            $this->fail('Expected the provider to reject delivery.');
        } catch (TransportException $exception) {
            $this->assertSame('Resend did not accept the email.', $exception->getMessage());
        }

        Http::assertSentCount(1);
    }

    public static function nonCredentialFailures(): array
    {
        return [
            'invalid payload' => [400, 'validation_error'],
            'daily quota' => [429, 'daily_quota_exceeded'],
            'provider error' => [500, 'application_error'],
        ];
    }
}
