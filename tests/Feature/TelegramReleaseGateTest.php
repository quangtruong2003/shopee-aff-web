<?php

namespace Tests\Feature;

use App\Jobs\ConvertTelegramShoppingItem;
use App\Jobs\ProcessTelegramUpdate;
use App\Models\AppSetting;
use App\Models\User;
use App\Services\GmailSmtp;
use App\Services\LedgerIntegrity;
use App\Services\MemberNotificationOutbox;
use App\Services\SecurityEmailDelivery;
use App\Services\ShoppingService;
use App\Services\TelegramBotService;
use App\Services\TelegramRuntime;
use App\Services\TelegramShoppingBulk;
use App\Services\TelegramUpdateInbox;
use App\Services\WalletService;
use App\Services\WithdrawalOtpService;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class TelegramReleaseGateTest extends TestCase
{
    use RefreshDatabase;

    public function test_production_disabled_rollout_never_falls_back_to_legacy_payout(): void
    {
        $member = User::factory()->acceptedTerms()->create(['telegram_id' => 991001]);
        config(['services.telegram.financial_writes_enabled' => false]);
        app()->instance('env', 'production');
        try {
            $this->assertTrue(TelegramRuntime::emailRequired());
            $this->assertFalse(TelegramRuntime::withdrawalAvailable());
            $this->assertSame([], app(WithdrawalOtpService::class)->availableMethods($member));
            $csrf = Str::random(40);
            $this->actingAs($member)->withSession(['_token' => $csrf])->postJson(route('wallet.preview'), ['amount_vnd' => 50000, '_token' => $csrf])->assertStatus(503);
            $this->withSession(['_token' => $csrf])->postJson(route('wallet.withdraw.otp'), ['method' => 'telegram', '_token' => $csrf])->assertStatus(503);
            try {
                app(WalletService::class)->createWithdrawal($member, 50000);
                $this->fail('Production accepted payout while disabled.');
            } catch (DomainException $e) {
                $this->assertStringContainsString('bảo trì', $e->getMessage());
            }
            $this->assertDatabaseCount('withdrawals', 0);
        } finally {
            app()->instance('env', 'testing');
        }
    }

    public function test_production_ledger_mismatch_and_missing_email_proof_are_rejected(): void
    {
        config(['services.telegram.financial_writes_enabled' => true, 'mail.default' => 'smtp']);
        AppSetting::current()->update(['bank_cooldown_hours' => 0, 'first_withdrawal_min_vnd' => 50000, 'withdrawal_fee_vnd' => 1000]);
        $member = User::factory()->acceptedTerms()->create(['telegram_id' => 991002, 'bank_code' => 'VCB', 'bank_account_number' => '1234567890', 'bank_account_name' => 'FIXTURE']);
        $wallet = app(WalletService::class);
        $wallet->recordLedgerEntry($member, 'admin_adjust', 'available', 100000);
        $this->assertTrue(app(LedgerIntegrity::class)->matches($member->fresh()));
        $this->assertSame(0, app(LedgerIntegrity::class)->mismatchedCount());
        $member->forceFill(['available_balance' => 110000])->save();
        $this->assertFalse(app(LedgerIntegrity::class)->matches($member->fresh()));
        $this->assertSame(1, app(LedgerIntegrity::class)->mismatchedCount());
        app()->instance('env', 'production');
        try {
            try {
                $wallet->createWithdrawal($member, 50000);
                $this->fail('Unreconciled account accepted payout.');
            } catch (DomainException $e) {
                $this->assertStringContainsString('đối chiếu', $e->getMessage());
            }
            $member->forceFill(['available_balance' => 100000])->save();
            $confirmation = ['key' => (string) Str::uuid(), 'expires' => now()->addMinutes(5)->timestamp, 'balance' => 100000, 'fee' => 1000, 'minimum' => 50000];
            try {
                $wallet->createWithdrawal($member, 50000, 'VCB', '1234567890', 'FIXTURE', $confirmation, authorize: static fn () => null);
                $this->fail('Production accepted a withdrawal without consumed email OTP.');
            } catch (DomainException $e) {
                $this->assertStringContainsString('OTP', $e->getMessage());
            }
            $this->assertDatabaseCount('withdrawals', 0);
            $this->assertDatabaseCount('wallet_transactions', 1);
            $this->assertSame(100000, $member->fresh()->available_balance);
        } finally {
            app()->instance('env', 'testing');
        }
    }

    public function test_production_policy_accepts_only_bound_email_otp_and_holds_once(): void
    {
        config(['services.telegram.bot_token' => '123456:release-fixture', 'services.telegram.financial_writes_enabled' => true, 'services.telegram.mini_app_enabled' => true, 'services.telegram.outbox_enabled' => true, 'mail.default' => 'smtp']);
        AppSetting::current()->update(['bank_cooldown_hours' => 0, 'first_withdrawal_min_vnd' => 50000, 'withdrawal_fee_vnd' => 1000]);
        $member = User::factory()->acceptedTerms()->create(['telegram_id' => 991004, 'bank_code' => 'VCB', 'bank_account_number' => '1234567890', 'bank_account_name' => 'FIXTURE']);
        app(WalletService::class)->recordLedgerEntry($member, 'admin_adjust', 'available', 100000);
        $code = null;
        $this->mock(SecurityEmailDelivery::class, function ($mock) use (&$code): void {
            $mock->shouldReceive('send')->once()->andReturnUsing(function ($email, $purpose, $otp) use (&$code): void {
                $code = $otp;
            });
        });
        Http::preventStrayRequests();
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true])]);
        $fields = ['auth_date' => (string) now()->timestamp, 'query_id' => (string) Str::uuid(), 'user' => json_encode(['id' => 991004, 'first_name' => 'Fixture'], JSON_THROW_ON_ERROR)];
        ksort($fields);
        $pairs = [];
        foreach ($fields as $key => $value) {
            $pairs[] = $key.'='.$value;
        }
        $fields['hash'] = hash_hmac('sha256', implode("\n", $pairs), hash_hmac('sha256', '123456:release-fixture', 'WebAppData', true));
        $token = $this->postJson('/api/telegram/mini-app/session', ['init_data' => http_build_query($fields, '', '&', PHP_QUERY_RFC3986)])->assertCreated()->json('token');
        app()->instance('env', 'production');
        try {
            $preview = $this->withToken($token)->postJson('/api/telegram/mini-app/payout/preview', ['amount_vnd' => 50000])->assertOk()->json();
            $payload = ['confirmation' => $preview['confirmation']];
            $this->postJson('/api/telegram/mini-app/payout/otp', $payload)->assertOk()->assertJsonPath('channel', 'email');
            $receipt = $this->postJson('/api/telegram/mini-app/payout/confirm', [...$payload, 'otp' => $code])->assertOk()->assertJsonPath('status', 'pending')->json();
            $this->postJson('/api/telegram/mini-app/payout/confirm', [...$payload, 'otp' => $code])->assertOk()->assertJsonPath('id', $receipt['id']);
            $this->assertSame(50000, $member->fresh()->available_balance);
            $this->assertTrue(app(LedgerIntegrity::class)->matches($member->fresh()));
            $this->assertDatabaseCount('withdrawals', 1);
            $this->assertDatabaseCount('member_notifications', 1);
        } finally {
            app()->instance('env', 'testing');
        }
    }

    public function test_crashed_update_and_shopping_claims_are_not_replayed(): void
    {
        $member = User::factory()->acceptedTerms()->create(['telegram_id' => 991003]);
        $update = DB::table('telegram_updates')->insertGetId(['bot_key' => hash('sha256', 'fixture'), 'update_id' => 1,
            'payload' => Crypt::encryptString('{}'), 'status' => 'processing', 'created_at' => now()->subMinutes(6), 'updated_at' => now()->subMinutes(6)]);
        $shopping = DB::table('telegram_shopping_items')->insertGetId(['user_id' => $member->id, 'telegram_id' => $member->telegram_id,
            'batch_id' => (string) Str::uuid(), 'position' => 1, 'total' => 1, 'input' => Crypt::encryptString('https://shopee.vn/product/1/2'), 'status' => 'processing',
            'attempts' => 1, 'expires_at' => now()->addHour(), 'created_at' => now()->subMinutes(6), 'updated_at' => now()->subMinutes(6)]);
        app(TelegramUpdateInbox::class)->recover();
        app(TelegramShoppingBulk::class)->prune();
        $this->assertDatabaseHas('telegram_updates', ['id' => $update, 'status' => 'uncertain', 'payload' => null]);
        $this->assertDatabaseHas('telegram_shopping_items', ['id' => $shopping, 'status' => 'uncertain', 'input' => null]);
        Http::preventStrayRequests();
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true])]);
        (new ProcessTelegramUpdate($update))->handle(app(TelegramBotService::class));
        (new ConvertTelegramShoppingItem($shopping))->handle(app(ShoppingService::class), app(TelegramBotService::class));
        Http::assertNothingSent();
        $this->assertDatabaseCount('converted_links', 0);
    }

    public function test_log_transport_never_claims_email_delivery(): void
    {
        $member = User::factory()->acceptedTerms()->create(['telegram_id' => null]);
        config(['services.telegram.outbox_enabled' => true, 'mail.default' => 'log']);
        DB::table('member_notification_preferences')->insert(['user_id' => $member->id, 'email_fallback' => true]);
        $outbox = app(MemberNotificationOutbox::class);
        $outbox->emit($member, 'bank_changed', '1');
        $outbox->drain();
        $this->assertDatabaseHas('member_notifications', ['kind' => 'bank_changed', 'status' => 'in_app', 'delivered_at' => null]);
        $this->artisan('telegram:readiness', ['--strict' => true])->expectsOutputToContain('"mail_transport_configured": false')->assertExitCode(1);
    }

    public function test_admin_gmail_configuration_takes_precedence_for_otp_and_notification(): void
    {
        $member = User::factory()->acceptedTerms()->create(['telegram_id' => null]);
        config(['services.telegram.outbox_enabled' => true, 'mail.default' => 'log']);
        DB::table('gmail_smtp_settings')->insert(['id' => 1, 'email' => 'fixture@example.test', 'encrypted_password' => Crypt::encryptString(str_repeat('x', 16)), 'accepted_at' => now()]);
        DB::table('member_notification_preferences')->insert(['user_id' => $member->id, 'email_fallback' => true]);
        $this->partialMock(GmailSmtp::class, function ($mock) use ($member): void {
            $mock->shouldReceive('sendUsing')->once()->with('fixture@example.test', str_repeat('x', 16), $member->email, 'Hoàn tiền Shopee – rút tiền', \Mockery::on(fn ($body) => str_contains($body, '123456')));
            $mock->shouldReceive('sendUsing')->once()->with('fixture@example.test', str_repeat('x', 16), $member->email, 'Thông báo Hoàn tiền Shopee', \Mockery::type('string'));
        });
        app(SecurityEmailDelivery::class)->send($member->email, 'rút tiền', '123456');
        $outbox = app(MemberNotificationOutbox::class);
        $outbox->emit($member, 'bank_changed', '1');
        $outbox->drain();
        $this->assertDatabaseHas('member_notifications', ['kind' => 'bank_changed', 'status' => 'email_delivered']);
        $this->artisan('telegram:readiness')->expectsOutputToContain('"mail_transport_configured": true')->assertExitCode(0);
    }

    public function test_polling_lock_blocks_second_worker_before_api_request(): void
    {
        $lockPath = storage_path('app/private/telegram-poll.lock');
        $lockDir = dirname($lockPath);
        if (! is_dir($lockDir)) {
            mkdir($lockDir, 0755, true);
        }
        $lock = fopen($lockPath, 'c');
        $this->assertIsResource($lock);
        try {
            $this->assertTrue(flock($lock, LOCK_EX | LOCK_NB));
            Http::preventStrayRequests();
            Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true])]);
            $this->artisan('telegram:poll', ['--once' => true])->expectsOutput('Một tiến trình polling đang hoạt động.')->assertExitCode(1);
            Http::assertNothingSent();
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
            @unlink($lockPath);
        }
    }
}
