<?php

namespace Tests\Feature;

use App\Mail\WithdrawalOtpMail;
use App\Models\AppSetting;
use App\Models\User;
use App\Services\TransactionalEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Mailer\Exception\TransportException;
use Tests\TestCase;

class TransactionalEmailTest extends TestCase
{
    use RefreshDatabase;

    public function test_verification_sends_a_six_digit_code_using_the_admin_key(): void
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
            && preg_match('/\b[0-9]{6}\b/', $request['text']));
    }

    public function test_withdrawal_otp_is_sent_with_the_resend_key(): void
    {
        config(['mail.default' => 'log']);
        AppSetting::current()->update(['resend_api_keys' => ['primary' => ['re_fixture_sender']]]);
        Http::preventStrayRequests();
        Http::fake([TransactionalEmail::RESEND_ENDPOINT => Http::response(['id' => 'withdrawal-message-id'])]);
        $user = User::factory()->create(['available_balance' => 100000, 'bank_code' => 'VCB', 'bank_account_number' => '0123456789', 'bank_account_name' => 'NGUYEN VAN AN']);
        $this->actingAs($user);
        $preview = $this->postJson(route('wallet.preview'), ['amount_vnd' => 50000, 'bank_code' => 'VCB', 'bank_account_number' => '0123456789', 'bank_account_name' => 'NGUYEN VAN AN'])->assertOk();

        $this->postJson(route('wallet.withdraw.otp'), ['method' => 'email', 'confirmation' => $preview->json('token')])->assertOk()->assertJsonPath('sent', true);

        Http::assertSent(fn (Request $request): bool => $request->hasHeader('Authorization', 'Bearer re_fixture_sender')
            && $request['to'] === [$user->email]
            && str_contains($request['subject'], 'Mã xác thực rút tiền')
            && str_contains($request['html'], 'Xác thực lệnh rút tiền')
            && ! str_contains($request['html'], '0123456789'));
    }

    public function test_resend_probe_checks_only_the_selected_saved_key_at_the_test_sink(): void
    {
        config([
            'mail.default' => 'smtp',
            'services.resend.from_address' => 'noreply@example.test',
            'services.resend.backup_from_address' => 'noreply-backup@example.test',
        ]);
        AppSetting::current()->update(['resend_api_keys' => [
            'primary' => ['re_saved_primary_first', 're_saved_primary_second'],
            'backup' => ['re_saved_backup'],
        ]]);
        Cache::forget('email.resend.last_delivery');
        Cache::forget('email.resend.last_probe');
        Http::preventStrayRequests();
        Http::fake([TransactionalEmail::RESEND_ENDPOINT => Http::response(['id' => 'resend_probe_message_id'])]);

        $result = app(TransactionalEmail::class)->probeResend('primary:1');

        $this->assertSame('success', $result['status']);
        $this->assertSame('Key chính #2', $result['credential_label']);
        $this->assertStringNotContainsString('resend_probe_message_id', (string) json_encode($result));
        Http::assertSent(fn (Request $request): bool => $request->hasHeader('Authorization', 'Bearer re_saved_primary_second')
            && $request->hasHeader('Idempotency-Key')
            && str_contains($request['from'], 'noreply@example.test')
            && $request['to'] === [TransactionalEmail::RESEND_TEST_RECIPIENT]);
        Http::assertSentCount(1);
        $this->assertNull(app(TransactionalEmail::class)->lastResendOutcome());
        $this->assertSame('Key chính #2', app(TransactionalEmail::class)->lastResendProbe('primary:1')['credential_label']);
        $this->assertNull(app(TransactionalEmail::class)->lastResendProbe('primary:0'));
    }

    #[DataProvider('resendProbeFailures')]
    public function test_resend_probe_returns_a_sanitized_scoped_failure(int $status, array $error, string $expectedStatus, string $expectedMessage): void
    {
        config(['services.resend.from_address' => 'noreply@example.test']);
        AppSetting::current()->update(['resend_api_keys' => [
            'primary' => ['re_saved_primary_first', 're_saved_primary_second'],
            'backup' => ['re_saved_backup'],
        ]]);
        Http::preventStrayRequests();
        Http::fake([TransactionalEmail::RESEND_ENDPOINT => Http::response($error, $status)]);

        $result = app(TransactionalEmail::class)->probeResend('primary:0');

        $this->assertSame('Key chính #1', $result['credential_label']);
        $this->assertSame($expectedStatus, $result['status']);
        $this->assertSame($expectedMessage, $result['message']);
        $this->assertStringNotContainsString('re_saved_primary_first', $result['message']);
        Http::assertSent(fn (Request $request): bool => $request->hasHeader('Authorization', 'Bearer re_saved_primary_first'));
        Http::assertSentCount(1);
    }

    public static function resendProbeFailures(): array
    {
        return [
            'invalid credentials' => [401, ['name' => 'invalid_api_key', 'message' => 're_saved_primary_first rejected'], 'invalid_credentials', 'API key Resend không hợp lệ hoặc không có quyền gửi.'],
            'unverified sender' => [403, ['name' => 'validation_error', 'message' => 'The example.test domain is not verified.'], 'sender_not_verified', 'Tên miền hoặc địa chỉ gửi chưa được xác minh cho key Resend này.'],
            'provider throttle' => [429, ['name' => 'rate_limit_exceeded', 'message' => 'Sensitive quota details'], 'throttled', 'Resend đang giới hạn yêu cầu. Vui lòng thử lại sau.'],
        ];
    }

    public function test_resend_probe_reports_network_failure_without_provider_details(): void
    {
        AppSetting::current()->update(['resend_api_keys' => ['primary' => ['re_saved_primary_first']]]);
        Http::preventStrayRequests();
        Http::fake([TransactionalEmail::RESEND_ENDPOINT => Http::failedConnection()]);

        $result = app(TransactionalEmail::class)->probeResend('primary:0');

        $this->assertSame('network_error', $result['status']);
        $this->assertSame('Không kết nối được Resend. Vui lòng kiểm tra mạng rồi thử lại.', $result['message']);
        Http::assertSentCount(1);
    }

    public function test_resend_probe_status_expires_when_selected_saved_key_changes(): void
    {
        AppSetting::current()->update(['resend_api_keys' => ['primary' => ['re_saved_primary_first']]]);
        Http::preventStrayRequests();
        Http::fake([TransactionalEmail::RESEND_ENDPOINT => Http::response(['id' => 'resend_probe_message_id'])]);

        app(TransactionalEmail::class)->probeResend('primary:0');
        $this->assertNotNull(app(TransactionalEmail::class)->lastResendProbe('primary:0'));

        AppSetting::current(fresh: true)->update(['resend_api_keys' => ['primary' => ['replacement_saved_key']]]);

        $this->assertNull(app(TransactionalEmail::class)->lastResendProbe('primary:0'));
    }

    public function test_smtp_sends_text_before_saved_resend_keys(): void
    {
        config(['mail.default' => 'smtp']);
        AppSetting::current()->update(['resend_api_keys' => ['primary' => ['re_saved_primary_first']]]);
        Http::preventStrayRequests();
        Mail::shouldReceive('raw')->once()->with('SMTP body', \Mockery::type(\Closure::class));

        app(TransactionalEmail::class)->text('buyer@example.test', 'Test subject', 'SMTP body');

        Http::assertNothingSent();
    }

    public function test_smtp_sends_withdrawal_otp_before_saved_resend_keys(): void
    {
        config(['mail.default' => 'smtp']);
        AppSetting::current()->update(['resend_api_keys' => ['primary' => ['re_saved_primary_first']]]);
        Http::preventStrayRequests();
        Mail::fake();
        $message = new WithdrawalOtpMail('123456', 50000, 2000, 48000, 'Vietcombank', '******6789');

        app(TransactionalEmail::class)->withdrawalOtp('buyer@example.test', $message);

        Mail::assertSent(WithdrawalOtpMail::class, fn (WithdrawalOtpMail $sent): bool => $sent->hasTo('buyer@example.test')
            && $sent->otp === '123456');
        Http::assertNothingSent();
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
