<?php

namespace Tests\Feature;

use App\Filament\Pages\TelegramCenter;
use App\Models\AppSetting;
use App\Models\CashbackOrder;
use App\Models\MemberSupportRequest;
use App\Models\User;
use App\Services\MemberNotificationOutbox;
use App\Services\ShopeeReportImportService;
use App\Services\TelegramRuntime;
use App\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class MemberOperationsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.telegram.outbox_enabled' => true, 'services.telegram.order_notifications_enabled' => true, 'services.telegram.bot_token' => '123456:operations-fixture', 'services.telegram.mini_app_enabled' => true, 'services.telegram.financial_writes_enabled' => true]);
        AppSetting::clearCache();
        Http::preventStrayRequests();
    }

    public function test_transaction_rollback_and_event_deduplication(): void
    {
        $user = User::factory()->acceptedTerms()->create(['telegram_id' => 91001]);
        $outbox = app(MemberNotificationOutbox::class);
        DB::beginTransaction();
        $outbox->emit($user, 'order', '1', ['code' => 'ORD-1', 'amount' => 5000, 'cashback_rate' => 70]);
        $this->assertDatabaseCount('member_notifications', 1);
        DB::rollBack();
        $this->assertDatabaseCount('member_notifications', 0);
        $outbox->emit($user, 'order', '1', ['code' => 'ORD-1', 'amount' => 5000]);
        $outbox->emit($user, 'order', '1', ['code' => 'ORD-1', 'amount' => 5000]);
        $this->assertDatabaseCount('member_notifications', 1);
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true])]);
        $outbox->drain();
        $outbox->drain();
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request['chat_id'] === 91001 && str_contains($request['text'], '5.000') && ! str_contains($request['text'], '%') && ! isset($request['parse_mode']));
        $this->assertDatabaseHas('member_notifications', ['status' => 'delivered', 'attempts' => 1]);
    }

    public function test_bounded_rate_limit_and_ambiguous_worker_recovery(): void
    {
        $user = User::factory()->acceptedTerms()->create(['telegram_id' => 91002]);
        $outbox = app(MemberNotificationOutbox::class);
        $outbox->emit($user, 'bank_changed', '1');
        Http::fake(['https://api.telegram.org/*' => Http::sequence()
            ->push(['ok' => false, 'parameters' => ['retry_after' => 60]], 429)
            ->push(['ok' => false, 'parameters' => ['retry_after' => 60]], 429)
            ->push(['ok' => false], 429)
            ->push(['ok' => false], 502)]);
        $outbox->drain();
        $outbox->drain();
        Http::assertSentCount(1);
        $this->travel(61)->seconds();
        $outbox->drain();
        $this->travel(61)->seconds();
        $outbox->drain();
        $this->assertDatabaseHas('member_notifications', ['status' => 'failed', 'attempts' => 3]);
        $outbox->emit($user, 'bank_changed', '2');
        $outbox->drain();
        $outbox->drain();
        $this->assertDatabaseHas('member_notifications', ['status' => 'uncertain', 'attempts' => 1]);
        $outbox->emit($user, 'bank_changed', '3');
        DB::table('member_notifications')->where('status', 'queued')->update(['status' => 'sending', 'claimed_at' => now()->subMinutes(3), 'attempts' => 1]);
        $outbox->drain();
        $this->assertSame(2, DB::table('member_notifications')->where('status', 'uncertain')->count());
        Http::assertSentCount(4);
    }

    public function test_blocked_bot_and_opt_out_preserve_required_in_app_messages(): void
    {
        $user = User::factory()->acceptedTerms()->create(['telegram_id' => 91003]);
        $this->actingAs($user)->putJson('/profile/activity/data/preferences', ['orders' => false, 'wallet' => false, 'email_fallback' => false])->assertOk()->assertJsonPath('orders', false);
        $outbox = app(MemberNotificationOutbox::class);
        $outbox->emit($user, 'order', '1', ['code' => 'ORD-1', 'amount' => 5000]);
        $outbox->emit($user, 'withdrawal_pending', '1', ['code' => 'RT1234567890', 'amount' => 50000]);
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => false], 403)]);
        $outbox->drain();
        $outbox->emit($user, 'bank_changed', '1');
        $outbox->drain();
        Http::assertSentCount(1);
        $this->assertDatabaseHas('member_notification_preferences', ['user_id' => $user->id, 'telegram_blocked' => true]);
        $this->assertSame(2, DB::table('member_notifications')->where('status', 'in_app')->count());
        $this->getJson('/profile/activity/data/inbox')->assertOk()->assertJsonCount(2, 'items')->assertJsonMissingPath('items.0.event_key');
        $id = DB::table('member_notifications')->where('kind', 'bank_changed')->value('id');
        $other = User::factory()->acceptedTerms()->create();
        $this->actingAs($other)->putJson('/profile/activity/data/inbox/'.$id.'/read')->assertNotFound();
        $this->actingAs($user)->putJson('/profile/activity/data/inbox/'.$id.'/read')->assertOk();
        $this->assertNotNull(DB::table('member_notifications')->where('id', $id)->value('read_at'));
        $this->assertSame(91003, $user->fresh()->telegram_id);
    }

    public function test_financial_events_are_durable_without_sending_inside_transaction(): void
    {
        $user = User::factory()->acceptedTerms()->create(['telegram_id' => 91004, 'available_balance' => 100000, 'bank_code' => 'VCB', 'bank_account_number' => '1234567890', 'bank_account_name' => 'FIXTURE']);
        AppSetting::current()->update(['first_withdrawal_min_vnd' => 50000, 'withdrawal_fee_vnd' => 1000, 'bank_cooldown_hours' => 0]);
        $wallet = app(WalletService::class);
        $admin = User::factory()->create(['is_admin' => true]);
        $withdrawal = $wallet->createWithdrawal($user, 50000);
        $this->assertSame(50000, $user->fresh()->available_balance);
        $this->assertDatabaseHas('member_notifications', ['kind' => 'withdrawal_pending', 'status' => 'queued']);
        $wallet->rejectWithdrawal($withdrawal, $admin, 'Fixture');
        $this->assertSame(100000, $user->fresh()->available_balance);
        $this->assertDatabaseHas('member_notifications', ['kind' => 'withdrawal_rejected', 'status' => 'queued']);
        $this->assertDatabaseCount('member_notifications', 2);
        Http::assertNothingSent();
    }

    public function test_real_report_import_and_unlock_create_only_positive_member_events(): void
    {
        $user = User::factory()->acceptedTerms()->create(['telegram_id' => 91007]);
        AppSetting::current()->update(['default_cashback_rate' => 70, 'auto_unlock_completed' => false]);
        $path = tempnam(sys_get_temp_dir(), 't06-report-');
        try {
            $import = app(ShopeeReportImportService::class);
            foreach (['Pending', 'Completed', 'Cancelled'] as $state) {
                $file = fopen($path, 'wb');
                fputcsv($file, ['Order ID', 'Item ID', 'Item Name', 'Order Status', 'Purchase Value', 'Net Affiliate Commission', 'Sub_id1', 'Purchase Time'], ',', '"', '');
                fputcsv($file, ['T06-ORDER', '200', 'Fixture', $state, 100000, $state === 'Cancelled' ? 0 : 10000, $user->attribution_code, '2026-12-14 10:00:00'], ',', '"', '');
                fclose($file);
                $import->commit($path, null, 'fixture.csv');
                $import->commit($path, null, 'fixture.csv');
                if ($state === 'Completed') {
                    app(WalletService::class)->unlockOrder(CashbackOrder::query()->where('order_id', 'T06-ORDER')->firstOrFail());
                }
            }
        } finally {
            unlink($path);
        }
        $this->assertDatabaseCount('member_notifications', 2);
        $this->assertDatabaseHas('member_notifications', ['kind' => 'order']);
        $this->assertDatabaseHas('member_notifications', ['kind' => 'wallet']);
        $this->assertSame(0, $user->fresh()->available_balance);
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true])]);
        app(MemberNotificationOutbox::class)->drain();
        Http::assertSentCount(2);
        Http::assertNotSent(fn ($request) => str_contains($request['text'], '%') || str_contains($request['text'], 'thu hồi'));
    }

    public function test_verified_email_fallback_only_with_consent_and_no_repeat_on_unknown_delivery(): void
    {
        $user = User::factory()->acceptedTerms()->create(['telegram_id' => 91008]);
        config(['mail.default' => 'array']);
        $this->actingAs($user)->putJson('/profile/activity/data/preferences', ['orders' => true, 'wallet' => true, 'email_fallback' => true])->assertOk();
        $outbox = app(MemberNotificationOutbox::class);
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => false], 403)]);
        $outbox->emit($user, 'bank_changed', '1');
        $outbox->drain();
        $outbox->drain();
        $this->assertDatabaseHas('member_notifications', ['kind' => 'bank_changed', 'status' => 'email_delivered', 'attempts' => 1]);
        Http::assertSentCount(1);
        $this->assertCount(1, Mail::mailer()->getSymfonyTransport()->messages());
        $this->actingAs($user)->putJson('/profile/activity/data/preferences', ['orders' => true, 'wallet' => true, 'email_fallback' => false])->assertOk();
        $outbox->emit($user, 'email_verified', '2');
        $outbox->drain();
        $this->assertDatabaseHas('member_notifications', ['kind' => 'email_verified', 'status' => 'in_app']);
        $this->assertCount(1, Mail::mailer()->getSymfonyTransport()->messages());
    }

    public function test_runtime_pause_keeps_data_and_does_not_enable_disabled_rollout(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $user = User::factory()->acceptedTerms()->create(['telegram_id' => 91005]);
        $outbox = app(MemberNotificationOutbox::class);
        TelegramRuntime::pause($admin, 'outbox_enabled', true, 'Bảo trì thử nghiệm');
        $outbox->emit($user, 'bank_changed', '1');
        $outbox->drain();
        $this->assertDatabaseHas('member_notifications', ['status' => 'queued']);
        Http::assertNothingSent();
        TelegramRuntime::pause($admin, 'outbox_enabled', false, 'Khôi phục thử nghiệm');
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true])]);
        $outbox->drain();
        $this->assertDatabaseHas('member_notifications', ['status' => 'delivered']);
        config(['services.telegram.account_merge_enabled' => false]);
        TelegramRuntime::pause($admin, 'account_merge_enabled', false, 'Không bật ngoài rollout');
        $this->assertFalse(TelegramRuntime::enabled('account_merge_enabled'));
        TelegramRuntime::pause($admin, 'financial_writes_enabled', true, 'Tạm dừng nghiệp vụ');
        $this->assertFalse(TelegramRuntime::miniAppPayoutAvailable());
        TelegramRuntime::pause($admin, 'withdrawals_enabled', true, 'Tạm dừng rút tiền toàn hệ thống');
        try {
            app(WalletService::class)->createWithdrawal($user, 50000);
            $this->fail('Withdrawal accepted during maintenance.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('bảo trì', $e->getMessage());
        }
        $this->assertDatabaseCount('withdrawals', 0);
        $this->assertDatabaseCount('telegram_operations_audit', 5);
    }

    public function test_support_evidence_encrypted_and_owner_scoped_without_financial_mutation(): void
    {
        Storage::fake('local');
        $user = User::factory()->acceptedTerms()->create();
        $other = User::factory()->acceptedTerms()->create();
        $this->actingAs($user);
        $input = ['kind' => 'missing_order', 'order_code' => 'ORD-001', 'ordered_on' => now()->subDay()->toDateString(), 'product' => 'Fixture', 'message' => 'Đơn hàng chưa được ghi nhận'];
        $this->post('/profile/activity/data/support', [...$input, 'evidence' => UploadedFile::fake()->image('fixture.png', 100, 100)], ['Accept' => 'application/json'])->assertCreated();
        $row = MemberSupportRequest::firstOrFail();
        $this->assertSame($input['message'], $row->details['message']);
        $this->assertStringNotContainsString($input['message'], $row->getRawOriginal('details'));
        $this->assertNotEmpty(Crypt::decryptString(Storage::disk('local')->get($row->evidence_path)));
        $this->getJson('/profile/activity/data/support')->assertOk()->assertJsonCount(1, 'items')->assertJsonMissingPath('items.0.evidence_path')->assertJsonPath('items.0.has_evidence', true);
        $this->postJson('/profile/activity/data/support', $input)->assertConflict();
        $this->actingAs($other)->getJson('/profile/activity/data/support')->assertOk()->assertJsonCount(0, 'items');
        $this->assertDatabaseCount('wallet_transactions', 0);
        $this->assertDatabaseCount('cashback_orders', 0);
    }

    public function test_admin_center_and_template_whitelist(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $this->actingAs($admin, 'admin');
        Livewire::test(TelegramCenter::class)->assertSee('Hàng đợi và kết quả gửi')
            ->set('reason', 'Kiểm thử mẫu thông báo')
            ->set('templateKind', 'order')
            ->set('templateBody', 'Đơn {code} nhận {amount} đ, {cashback_rate}%.')
            ->call('saveTemplate')->assertHasErrors('templateBody');
        Livewire::test(TelegramCenter::class)
            ->set('reason', 'Kiểm thử mẫu thông báo')
            ->set('templateKind', 'order')
            ->set('templateBody', 'Đơn {code} đã ghi nhận {amount} đ.')
            ->call('saveTemplate')->assertHasNoErrors();
        $this->assertSame('Đơn {code} đã ghi nhận {amount} đ.', MemberNotificationOutbox::template('order'));
        $this->assertFalse(MemberNotificationOutbox::validTemplate('order', '<b>{code} {amount}</b>'));
        $this->assertFalse(MemberNotificationOutbox::validTemplate('order', 'Đơn {code} nhận {amount} đ, tỷ lệ 70 phần trăm.'));
        $this->assertDatabaseHas('telegram_operations_audit', ['actor_id' => $admin->id, 'action' => 'template_update']);
    }

    public function test_mini_app_and_web_share_preferences_and_support(): void
    {
        $user = User::factory()->acceptedTerms()->create(['telegram_id' => 91006]);
        $fields = ['auth_date' => (string) now()->timestamp, 'query_id' => (string) Str::uuid(), 'user' => json_encode(['id' => 91006, 'first_name' => 'Fixture'], JSON_THROW_ON_ERROR)];
        ksort($fields);
        $pairs = [];
        foreach ($fields as $key => $value) {
            $pairs[] = $key.'='.$value;
        }
        $fields['hash'] = hash_hmac('sha256', implode("\n", $pairs), hash_hmac('sha256', '123456:operations-fixture', 'WebAppData', true));
        $token = $this->postJson('/api/telegram/mini-app/session', ['init_data' => http_build_query($fields, '', '&', PHP_QUERY_RFC3986)])->assertCreated()->json('token');
        $this->withToken($token)->putJson('/api/telegram/mini-app/member/preferences', ['orders' => false, 'wallet' => true, 'email_fallback' => false])->assertOk();
        $this->postJson('/api/telegram/mini-app/member/support', ['kind' => 'general', 'message' => 'Hỗ trợ fixture'])->assertCreated();
        $this->postJson('/api/telegram/mini-app/member/privacy', ['kind' => 'access', 'privacy_message' => 'Yêu cầu fixture'])->assertCreated();
        $this->actingAs($user)->getJson('/profile/activity/data/preferences')->assertOk()->assertJsonPath('orders', false);
        $this->getJson('/profile/activity/data/support')->assertOk()->assertJsonCount(1, 'items');
        $this->getJson('/profile/activity/data/privacy')->assertOk()->assertJsonCount(1, 'items');
    }
}
