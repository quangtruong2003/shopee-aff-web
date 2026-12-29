<?php

namespace Tests\Feature;

use App\Filament\Auth\AdminStepUp;
use App\Filament\Pages\AddLiveTagTools;
use App\Filament\Pages\ImportShopeeReport;
use App\Filament\Pages\ManageSettings;
use App\Filament\Resources\CashbackOrders\Pages\ListCashbackOrders;
use App\Filament\Resources\CashbackOrders\Pages\ViewCashbackOrder;
use App\Filament\Resources\LegalDocuments\Pages\ManageLegalDocuments;
use App\Filament\Resources\PrivacyRequests\Pages\ManagePrivacyRequests;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Filament\Resources\Withdrawals\Pages\ViewWithdrawal;
use App\Models\AppSetting;
use App\Models\CashbackOrder;
use App\Models\ImportBatch;
use App\Models\LegalDocument;
use App\Models\PrivacyRequest;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Models\Withdrawal;
use App\Services\AddLiveTagClient;
use App\Services\AddLiveTagConversionSyncService;
use App\Services\ShopeeAffiliateService;
use App\Services\WalletService;
use Filament\Actions\Testing\TestAction;
use Filament\Notifications\Notification;
use Filament\Notifications\NotificationMailbox;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Exceptions\MethodNotFoundException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Mockery;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class AdminSensitiveActionsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $member;

    protected function setUp(): void
    {
        parent::setUp();

        AppSetting::current(fresh: true)->update(['admin_operational_reauth_required' => true]);

        $this->admin = User::factory()->create(['is_admin' => true]);
        $this->member = User::factory()->create([
            'is_admin' => false,
            'pending_balance' => 30000,
            'available_balance' => 120000,
            'bank_code' => 'VCB',
            'bank_account_number' => '0123456789',
            'bank_account_name' => 'NGUYEN VAN A',
        ]);
    }

    public function test_unlock_without_password_is_blocked_and_with_password_succeeds_and_writes_grace(): void
    {
        $this->actingAsVerifiedAdmin($this->admin);

        $order = $this->makeReadyOrder('SENS-UNLOCK-1', 'SENSUNLOCK1');

        Livewire::actingAs($this->admin, 'admin')
            ->test(ViewCashbackOrder::class, ['record' => $order->getKey()])
            ->callAction('unlockOrder', data: [])
            ->assertHasActionErrors(['confirmation_password']);

        $this->assertSame(CashbackOrder::PAYOUT_READY, $order->fresh()->payout_status);
        $this->assertFalse(AdminStepUp::hasFreshProof($this->admin));

        Livewire::actingAs($this->admin, 'admin')
            ->test(ViewCashbackOrder::class, ['record' => $order->getKey()])
            ->callAction('unlockOrder', data: ['confirmation_password' => 'password'])
            ->assertHasNoActionErrors()
            ->assertNotified();

        $this->assertSame(CashbackOrder::PAYOUT_UNLOCKED, $order->fresh()->payout_status);
        $this->assertTrue(AdminStepUp::hasFreshProof($this->admin));

        // Second unlock without password passes (grace).
        $second = $this->makeReadyOrder('SENS-UNLOCK-2', 'SENSUNLOCK2');

        Livewire::actingAs($this->admin, 'admin')
            ->test(ViewCashbackOrder::class, ['record' => $second->getKey()])
            ->callAction('unlockOrder', data: [])
            ->assertHasNoActionErrors()
            ->assertNotified();

        $this->assertSame(CashbackOrder::PAYOUT_UNLOCKED, $second->fresh()->payout_status);
    }

    public function test_bulk_unlock_requires_password_and_grace_skips_second_bulk(): void
    {
        $this->actingAsVerifiedAdmin($this->admin);

        $order1 = $this->makeReadyOrder('SENS-BULK-1', 'SENSBULK1');
        $order2 = $this->makeReadyOrder('SENS-BULK-2', 'SENSBULK2');

        Livewire::actingAs($this->admin, 'admin')
            ->test(ListCashbackOrders::class)
            ->selectTableRecords([$order1->getKey()])
            ->callAction(TestAction::make('unlockOrders')->table()->bulk(), data: [])
            ->assertHasActionErrors(['confirmation_password']);

        $this->assertSame(CashbackOrder::PAYOUT_READY, $order1->fresh()->payout_status);
        $this->assertFalse(AdminStepUp::hasFreshProof($this->admin));

        Livewire::actingAs($this->admin, 'admin')
            ->test(ListCashbackOrders::class)
            ->selectTableRecords([$order1->getKey()])
            ->callAction(TestAction::make('unlockOrders')->table()->bulk(), data: ['confirmation_password' => 'password'])
            ->assertHasNoActionErrors()
            ->assertNotified();

        $this->assertSame(CashbackOrder::PAYOUT_UNLOCKED, $order1->fresh()->payout_status);
        $this->assertTrue(AdminStepUp::hasFreshProof($this->admin));

        Livewire::actingAs($this->admin, 'admin')
            ->test(ListCashbackOrders::class)
            ->selectTableRecords([$order2->getKey()])
            ->callAction(TestAction::make('unlockOrders')->table()->bulk(), data: [])
            ->assertHasNoActionErrors()
            ->assertNotified();

        $this->assertSame(CashbackOrder::PAYOUT_UNLOCKED, $order2->fresh()->payout_status);
    }

    public function test_unlock_unexpected_throwable_shows_generic_danger_toast_without_leaking_detail(): void
    {
        $this->actingAsVerifiedAdmin($this->admin);

        $order = $this->makeReadyOrder('SENS-THROW-1', 'SENSTHROW1');

        $mock = Mockery::mock(WalletService::class);
        $mock->shouldReceive('unlockOrder')->once()->andThrow(new \RuntimeException('db secret detail'));
        $this->app->instance(WalletService::class, $mock);

        Livewire::actingAs($this->admin, 'admin')
            ->test(ViewCashbackOrder::class, ['record' => $order->getKey()])
            ->callAction('unlockOrder', data: ['confirmation_password' => 'password'])
            ->assertHasNoActionErrors();

        $notification = $this->lastNotification();

        $this->assertNotNull($notification);
        $this->assertSame('danger', $notification->getStatus());
        $this->assertStringNotContainsString('db secret detail', (string) ($notification->getTitle().' '.($notification->getBody() ?? '')));
        $this->assertSame(CashbackOrder::PAYOUT_READY, $order->fresh()->payout_status);
    }

    public function test_withdrawal_reject_success_toast_is_success_not_warning(): void
    {
        $this->actingAsVerifiedAdmin($this->admin);

        $withdrawal = app(WalletService::class)->createWithdrawal($this->member, 50000);

        Livewire::actingAs($this->admin, 'admin')
            ->test(ViewWithdrawal::class, ['record' => $withdrawal->getKey()])
            ->callAction('reject', data: [
                'confirmation_password' => 'password',
                'reason' => 'Sai số tài khoản ngân hàng',
            ])
            ->assertHasNoActionErrors();

        $notification = $this->lastNotification();

        $this->assertNotNull($notification);
        $this->assertSame('success', $notification->getStatus());
        $this->assertSame(Withdrawal::STATUS_REJECTED, $withdrawal->fresh()->status);
        $this->assertTrue(AdminStepUp::hasFreshProof($this->admin));
    }

    public function test_withdrawal_reject_without_password_is_blocked_and_grace_allows_second_reject(): void
    {
        $this->actingAsVerifiedAdmin($this->admin);

        $withdrawal = app(WalletService::class)->createWithdrawal($this->member, 50000);

        Livewire::actingAs($this->admin, 'admin')
            ->test(ViewWithdrawal::class, ['record' => $withdrawal->getKey()])
            ->callAction('reject', data: ['reason' => 'Sai số tài khoản ngân hàng'])
            ->assertHasActionErrors(['confirmation_password']);

        $this->assertSame(Withdrawal::STATUS_PENDING, $withdrawal->fresh()->status);

        Livewire::actingAs($this->admin, 'admin')
            ->test(ViewWithdrawal::class, ['record' => $withdrawal->getKey()])
            ->callAction('reject', data: [
                'confirmation_password' => 'password',
                'reason' => 'Sai số tài khoản ngân hàng',
            ])
            ->assertHasNoActionErrors();

        $this->assertSame(Withdrawal::STATUS_REJECTED, $withdrawal->fresh()->status);
        $this->assertTrue(AdminStepUp::hasFreshProof($this->admin));

        $second = app(WalletService::class)->createWithdrawal($this->member, 50000);

        Livewire::actingAs($this->admin, 'admin')
            ->test(ViewWithdrawal::class, ['record' => $second->getKey()])
            ->callAction('reject', data: ['reason' => 'Sai tên chủ tài khoản'])
            ->assertHasNoActionErrors();

        $this->assertSame(Withdrawal::STATUS_REJECTED, $second->fresh()->status);
    }

    public function test_operational_switch_allows_refund_without_creating_password_proof(): void
    {
        $this->actingAsVerifiedAdmin($this->admin);
        AppSetting::current()->update(['admin_operational_reauth_required' => false]);
        $available = $this->member->available_balance;
        $withdrawal = app(WalletService::class)->createWithdrawal($this->member, 50000);

        Livewire::actingAs($this->admin, 'admin')
            ->test(ViewWithdrawal::class, ['record' => $withdrawal->getKey()])
            ->callAction('reject', data: ['reason' => 'Chưa xác nhận được thông tin nhận tiền'])
            ->assertHasNoActionErrors();

        $this->assertSame(Withdrawal::STATUS_REJECTED, $withdrawal->fresh()->status);
        $this->assertSame($available, $this->member->fresh()->available_balance);
        $this->assertFalse(AdminStepUp::hasFreshProof($this->admin));
    }

    public function test_wallet_adjustment_requires_password_when_operational_reauth_is_enabled(): void
    {
        $this->actingAsVerifiedAdmin($this->admin);
        AppSetting::current()->update(['admin_operational_reauth_required' => true]);
        $availableBalance = $this->member->available_balance;

        Livewire::actingAs($this->admin, 'admin')
            ->test(ListUsers::class)
            ->callAction(TestAction::make('adjustWallet')->table($this->member), data: [
                'bucket' => WalletTransaction::BUCKET_AVAILABLE,
                'amount_vnd' => 25000,
                'note' => 'Bù thưởng theo vận hành',
            ])
            ->assertHasActionErrors(['confirmation_password' => 'required']);

        $this->assertSame($availableBalance, $this->member->fresh()->available_balance);
        $this->assertSame(0, $this->member->walletTransactions()->count());
        $this->assertFalse(AdminStepUp::hasFreshProof($this->admin));
    }

    public function test_wallet_adjustment_obeys_disabled_operational_reauth_and_keeps_ledger_audit(): void
    {
        $this->actingAsVerifiedAdmin($this->admin);
        AppSetting::current()->update(['admin_operational_reauth_required' => false]);
        $availableBalance = $this->member->available_balance;

        Livewire::actingAs($this->admin, 'admin')
            ->test(ListUsers::class)
            ->callAction(TestAction::make('adjustWallet')->table($this->member), data: [
                'bucket' => WalletTransaction::BUCKET_AVAILABLE,
                'amount_vnd' => 25000,
                'note' => 'Bù thưởng theo vận hành',
            ])
            ->assertHasNoActionErrors()
            ->assertNotified();

        $this->assertSame($availableBalance + 25000, $this->member->fresh()->available_balance);
        $transaction = $this->member->walletTransactions()->sole();
        $this->assertSame(WalletTransaction::TYPE_ADMIN_ADJUST, $transaction->type);
        $this->assertSame(25000, $transaction->amount_vnd);
        $this->assertSame('Bù thưởng theo vận hành', $transaction->note);
        $this->assertSame($this->admin->id, $transaction->created_by);
        $this->assertFalse(AdminStepUp::hasFreshProof($this->admin));
    }

    public function test_approve_unexpected_throwable_shows_generic_danger_toast_without_leaking_detail(): void
    {
        $this->actingAsVerifiedAdmin($this->admin);

        $withdrawal = app(WalletService::class)->createWithdrawal($this->member, 50000);

        $mock = Mockery::mock(WalletService::class);
        $mock->shouldReceive('approveWithdrawal')->once()->andThrow(new \RuntimeException('approve db secret detail'));
        $this->app->instance(WalletService::class, $mock);

        Livewire::actingAs($this->admin, 'admin')
            ->test(ViewWithdrawal::class, ['record' => $withdrawal->getKey()])
            ->callAction('approve', data: ['confirmation_password' => 'password'])
            ->assertHasNoActionErrors();

        $notification = $this->lastNotification();

        $this->assertNotNull($notification);
        $this->assertSame('danger', $notification->getStatus());
        $this->assertStringNotContainsString('approve db secret detail', (string) ($notification->getTitle().' '.($notification->getBody() ?? '')));
        $this->assertSame(Withdrawal::STATUS_PENDING, $withdrawal->fresh()->status);
    }

    public function test_reject_unexpected_throwable_shows_generic_danger_toast_without_leaking_detail(): void
    {
        $this->actingAsVerifiedAdmin($this->admin);

        $withdrawal = app(WalletService::class)->createWithdrawal($this->member, 50000);

        $mock = Mockery::mock(WalletService::class);
        $mock->shouldReceive('rejectWithdrawal')->once()->andThrow(new \RuntimeException('reject db secret detail'));
        $this->app->instance(WalletService::class, $mock);

        Livewire::actingAs($this->admin, 'admin')
            ->test(ViewWithdrawal::class, ['record' => $withdrawal->getKey()])
            ->callAction('reject', data: [
                'confirmation_password' => 'password',
                'reason' => 'Sai số tài khoản ngân hàng',
            ])
            ->assertHasNoActionErrors();

        $notification = $this->lastNotification();

        $this->assertNotNull($notification);
        $this->assertSame('danger', $notification->getStatus());
        $this->assertStringNotContainsString('reject db secret detail', (string) ($notification->getTitle().' '.($notification->getBody() ?? '')));
        $this->assertSame(Withdrawal::STATUS_PENDING, $withdrawal->fresh()->status);
    }

    public function test_adjust_wallet_unexpected_throwable_shows_generic_danger_and_password_writes_grace(): void
    {
        $this->actingAsVerifiedAdmin($this->admin);

        $mock = Mockery::mock(WalletService::class);
        $mock->shouldReceive('adjustBalance')->once()->andThrow(new \RuntimeException('adjust db secret detail'));
        $this->app->instance(WalletService::class, $mock);

        Livewire::actingAs($this->admin, 'admin')
            ->test(ListUsers::class)
            ->callAction(TestAction::make('adjustWallet')->table($this->member), data: [
                'confirmation_password' => 'password',
                'bucket' => 'available',
                'amount_vnd' => 25000,
                'note' => 'Bù thưởng',
            ])
            ->assertHasNoActionErrors();

        $notification = $this->lastNotification();

        $this->assertNotNull($notification);
        $this->assertSame('danger', $notification->getStatus());
        $this->assertStringNotContainsString('adjust db secret detail', (string) ($notification->getTitle().' '.($notification->getBody() ?? '')));
        $this->assertTrue(AdminStepUp::hasFreshProof($this->admin));
    }

    public function test_legal_publish_unexpected_throwable_shows_danger_toast_and_guards_still_abort(): void
    {
        $this->actingAsVerifiedAdmin($this->admin);

        // The publish action is visible() only on drafts, and Filament
        // re-evaluates visibility on the submit request — so a mounted-action
        // race never reaches the closure. Invoke the resolved production
        // action callback directly against an already-published record: the
        // in-transaction abort_if(409) must surface as the rethrown
        // HttpException and NOT be converted into a toast. If the guard were
        // swallowed into a toast, this leg fails (no exception thrown).
        $published = LegalDocument::create([
            'kind' => 'terms',
            'version' => '9.9',
            'title' => 'Published doc',
            'sections' => [['title' => 'S1', 'body' => 'Body']],
            'published_at' => now(),
            'effective_at' => now(),
        ]);

        $component = Livewire::actingAs($this->admin, 'admin')
            ->test(ManageLegalDocuments::class);

        $action = $component->instance()->getTable()->getAction('publish');
        $this->assertNotNull($action);

        try {
            $action->record($published)->call(['record' => $published]);
            $this->fail('Expected HttpException 409 from the publish abort guard, but the action callback completed without throwing.');
        } catch (HttpException $e) {
            $this->assertSame(409, $e->getStatusCode());
        }

        $this->assertNull($this->lastNotification());

        // Draft publish path: normal success still works (no DB error injected here).
        $draft = LegalDocument::create([
            'kind' => 'privacy',
            'version' => '9.8',
            'title' => 'Draft doc',
            'sections' => [['title' => 'S1', 'body' => 'Body']],
        ]);

        Livewire::actingAs($this->admin, 'admin')
            ->test(ManageLegalDocuments::class)
            ->callAction(TestAction::make('publish')->table($draft), data: [])
            ->assertNotified();

        $this->assertNotNull($draft->fresh()->published_at);
    }

    public function test_legal_publish_db_throwable_is_converted_to_generic_danger_toast(): void
    {
        $this->actingAsVerifiedAdmin($this->admin);

        $draft = LegalDocument::create([
            'kind' => 'terms',
            'version' => '8.8',
            'title' => 'Draft boom',
            'sections' => [['title' => 'S1', 'body' => 'Body']],
        ]);

        // Force the transaction inside publish() to throw a non-abort Throwable
        // by making the model update fail via a throwing event listener.
        LegalDocument::updating(function (): void {
            throw new \RuntimeException('legal db secret detail');
        });

        Livewire::actingAs($this->admin, 'admin')
            ->test(ManageLegalDocuments::class)
            ->callAction(TestAction::make('publish')->table($draft), data: []);

        $notification = $this->lastNotification();

        $this->assertNotNull($notification);
        $this->assertSame('danger', $notification->getStatus());
        $this->assertStringNotContainsString('legal db secret detail', (string) ($notification->getTitle().' '.($notification->getBody() ?? '')));
        $this->assertNull($draft->fresh()->published_at);
    }

    public function test_privacy_respond_validation_error_shows_danger_toast_without_bubbling(): void
    {
        $this->actingAsVerifiedAdmin($this->admin);

        $request = PrivacyRequest::submit($this->member, 'access', 'Please provide a copy of my data.');

        // 'closed' is not allowed from 'received' -> model throws ValidationException.
        Livewire::actingAs($this->admin, 'admin')
            ->test(ManagePrivacyRequests::class)
            ->callAction(TestAction::make('respond')->table($request), data: [
                'status' => 'closed',
                'message' => 'Closing without review',
            ])
            ->assertHasNoActionErrors();

        $notification = $this->lastNotification();

        $this->assertNotNull($notification);
        $this->assertSame('danger', $notification->getStatus());
        $this->assertStringContainsString('không hợp lệ', (string) $notification->getTitle());
        $this->assertSame('received', $request->fresh()->status);
    }

    public function test_privacy_respond_unexpected_throwable_shows_generic_danger_toast(): void
    {
        $this->actingAsVerifiedAdmin($this->admin);

        $request = PrivacyRequest::submit($this->member, 'correct', 'Please correct my details.');

        PrivacyRequest::updating(function (): void {
            throw new \RuntimeException('privacy db secret detail');
        });

        Livewire::actingAs($this->admin, 'admin')
            ->test(ManagePrivacyRequests::class)
            ->callAction(TestAction::make('respond')->table($request), data: [
                'status' => 'reviewing',
                'message' => 'Checking now',
            ])
            ->assertHasNoActionErrors();

        $notification = $this->lastNotification();

        $this->assertNotNull($notification);
        $this->assertSame('danger', $notification->getStatus());
        $this->assertStringNotContainsString('privacy db secret detail', (string) ($notification->getTitle().' '.($notification->getBody() ?? '')));
    }

    public function test_cloudflare_toggle_failure_after_five_wrong_passwords_is_throttled(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $key = $admin->passkeys()->create(['name' => 'Key', 'credential_id' => 'fixture-throttle', 'credential' => []]);
        $file = tempnam(sys_get_temp_dir(), 'access-throttle-');
        $account = str_repeat('1', 32);
        $app = '11111111-1111-1111-1111-111111111111';
        file_put_contents($file, json_encode(['account_id' => $account, 'app_id' => $app, 'owner_email' => $admin->email, 'token' => str_repeat('x', 32)], JSON_THROW_ON_ERROR));
        config(['services.cloudflare_admin_access.credentials_file' => $file]);

        try {
            $this->actingAsVerifiedAdmin($admin);
            $this->withSession(['admin.authentication.passkey' => $key->id]);

            $route = route('filament.admin.passkeys.cloudflare-access');

            for ($attempt = 1; $attempt <= 5; $attempt++) {
                $this->patchJson($route, ['enabled' => false, 'confirmation_password' => 'wrong-password'])
                    ->assertUnprocessable()
                    ->assertJsonValidationErrors('confirmation_password');
            }

            $this->patchJson($route, ['enabled' => false, 'confirmation_password' => 'password'])
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['confirmation_password' => AdminStepUp::THROTTLE_MESSAGE]);
        } finally {
            unlink($file);
        }
    }

    public function test_cloudflare_toggle_sends_success_notification_and_status_throttle(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $key = $admin->passkeys()->create(['name' => 'Key', 'credential_id' => 'fixture-cloudflare-notif', 'credential' => []]);
        $file = tempnam(sys_get_temp_dir(), 'access-notif-');
        $account = str_repeat('1', 32);
        $app = '11111111-1111-1111-1111-111111111111';
        file_put_contents($file, json_encode(['account_id' => $account, 'app_id' => $app, 'owner_email' => $admin->email, 'token' => str_repeat('x', 32)], JSON_THROW_ON_ERROR));
        config(['services.cloudflare_admin_access.credentials_file' => $file]);
        $url = 'https://api.cloudflare.com/client/v4/accounts/'.$account.'/access/apps/'.$app;
        $allow = ['name' => 'Owner allow', 'decision' => 'allow', 'precedence' => 1];
        $bypass = ['id' => $policyId = '22222222-2222-2222-2222-222222222222', 'name' => 'Shopee Cashback - temporary admin Access bypass', 'decision' => 'bypass', 'precedence' => 2, 'include' => [['everyone' => []]], 'exclude' => [], 'require' => []];
        $policies = [$allow];

        Http::preventStrayRequests();
        Http::fake([
            $url => Http::response(['success' => true, 'result' => ['type' => 'self_hosted', 'domain' => parse_url(config('app.url'), PHP_URL_HOST).'/admin']]),
            $url.'/policies*' => function ($request) use (&$policies, $allow, $bypass) {
                if ($request->method() === 'POST') {
                    $this->assertSame('bypass', $request['decision']);
                    $policies = [$allow, $bypass];
                }

                return Http::response(['success' => true, 'result' => $policies]);
            },
        ]);

        try {
            $this->actingAsVerifiedAdmin($admin);
            $this->withSession(['admin.authentication.passkey' => $key->id]);

            $this->patchJson(route('filament.admin.passkeys.cloudflare-access'), ['enabled' => false, 'confirmation_password' => 'password'])
                ->assertOk();

            $notification = $this->lastNotification();
            $this->assertNotNull($notification);
            $this->assertSame('success', $notification->getStatus());
            $this->assertStringContainsString('Cloudflare', (string) $notification->getTitle());

            // Status endpoint shares confirmPassword(): 5 wrong attempts throttle the 6th correct one.
            for ($attempt = 1; $attempt <= 5; $attempt++) {
                $this->patchJson(route('filament.admin.passkeys.status'), ['enabled' => true, 'confirmation_password' => 'wrong-password'])
                    ->assertUnprocessable()
                    ->assertJsonValidationErrors('confirmation_password');
            }

            $this->patchJson(route('filament.admin.passkeys.status'), ['enabled' => true, 'confirmation_password' => 'password'])
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['confirmation_password' => AdminStepUp::THROTTLE_MESSAGE]);
        } finally {
            unlink($file);
        }
    }

    public function test_addlivetag_retry_without_batch_shows_info_toast(): void
    {
        $this->actingAsVerifiedAdmin($this->admin);

        Livewire::actingAs($this->admin, 'admin')
            ->test(AddLiveTagTools::class)
            ->call('retryBatchPending');

        $notification = $this->lastNotification();

        $this->assertNotNull($notification);
        $this->assertSame('info', $notification->getStatus());
        $this->assertStringContainsString('batch', mb_strtolower((string) $notification->getTitle()));
    }

    public function test_addlivetag_batch_unexpected_throwable_shows_generic_danger_toast(): void
    {
        $this->actingAsVerifiedAdmin($this->admin);

        /** @var AddLiveTagClient $client */
        $client = Mockery::mock(AddLiveTagClient::class);
        $client->shouldReceive('getProductDataBatch')->once()->andThrow(new \RuntimeException('batch db secret detail'));
        $client->shouldReceive('sourceCooldownRemainingSeconds')->andReturn(0);
        $this->app->instance(AddLiveTagClient::class, $client);

        $affiliate = Mockery::mock(ShopeeAffiliateService::class);
        $affiliate->shouldReceive('resolveActiveAffiliateAccount')->andReturn(['affiliate_id' => '17335480149']);
        $this->app->instance(ShopeeAffiliateService::class, $affiliate);

        Livewire::actingAs($this->admin, 'admin')
            ->test(AddLiveTagTools::class)
            ->set('batchInput', '1589295236')
            ->call('runBatchLookup');

        $notification = $this->lastNotification();

        $this->assertNotNull($notification);
        $this->assertSame('danger', $notification->getStatus());
        $this->assertStringNotContainsString('batch db secret detail', (string) ($notification->getTitle().' '.($notification->getBody() ?? '')));
    }

    public function test_addlivetag_affiliate_resolve_throwable_shows_danger_toast_instead_of_silent_swallow(): void
    {
        $this->actingAsVerifiedAdmin($this->admin);

        $client = Mockery::mock(AddLiveTagClient::class);
        $client->shouldReceive('getProductDataBatch')->once()->andReturn([
            'ok' => true,
            'products' => [['input' => '1589295236', 'item_id' => '1589295236', 'status' => 'success']],
        ]);
        $client->shouldReceive('sourceCooldownRemainingSeconds')->andReturn(0);
        $this->app->instance(AddLiveTagClient::class, $client);

        $affiliate = Mockery::mock(ShopeeAffiliateService::class);
        $affiliate->shouldReceive('resolveActiveAffiliateAccount')->once()->andThrow(new \RuntimeException('affiliate db secret detail'));
        $this->app->instance(ShopeeAffiliateService::class, $affiliate);

        $component = Livewire::actingAs($this->admin, 'admin')
            ->test(AddLiveTagTools::class)
            ->set('batchInput', '1589295236')
            ->call('runBatchLookup');

        $notification = $this->lastNotification();

        $this->assertNotNull($notification);
        $this->assertSame('danger', $notification->getStatus());
        $this->assertStringNotContainsString('affiliate db secret detail', (string) ($notification->getTitle().' '.($notification->getBody() ?? '')));
        // Affiliate failure must not abort the lookup: batch result still set.
        $this->assertNotNull($component->get('batchResult'));
    }

    public function test_import_commit_without_password_is_blocked(): void
    {
        $this->actingAsVerifiedAdmin($this->admin);
        $this->stageImportPreview();

        Livewire::actingAs($this->admin, 'admin')
            ->test(ImportShopeeReport::class)
            ->callAction('commitImport', data: [])
            ->assertHasActionErrors(['confirmation_password']);

        $this->assertFalse(AdminStepUp::hasFreshProof($this->admin));
        $this->assertSame(0, ImportBatch::count());
        $this->assertSame(0, CashbackOrder::count());
    }

    public function test_import_commit_with_password_succeeds_and_snapshot_matches_preview(): void
    {
        $this->actingAsVerifiedAdmin($this->admin);
        $component = $this->stageImportPreview();

        $preview = $component->get('preview');
        $snapshot = session('admin.import_snapshot');
        $this->assertIsArray($snapshot);
        $this->assertSame($component->get('stagedRelativePath'), $snapshot['path'] ?? null);
        $this->assertSame(
            hash('sha256', json_encode([$snapshot['path'] ?? null, $snapshot['filters'] ?? null, $preview, $snapshot['original_name'] ?? null, $snapshot['source'] ?? null])),
            $snapshot['hash'] ?? null,
        );

        $component
            ->callAction('commitImport', data: ['confirmation_password' => 'password'])
            ->assertHasNoActionErrors()
            ->assertNotified();

        $this->assertSame(1, ImportBatch::count());
        $this->assertSame(2, CashbackOrder::count());
        $this->assertTrue(AdminStepUp::hasFreshProof($this->admin));
        $this->assertNull(session('admin.import_snapshot'));
    }

    public function test_import_commit_obeys_disabled_operational_reauth_without_creating_password_proof(): void
    {
        $this->actingAsVerifiedAdmin($this->admin);
        AppSetting::current()->update(['admin_operational_reauth_required' => false]);
        $component = $this->stageImportPreview();

        $component
            ->callAction('commitImport', data: [])
            ->assertHasNoActionErrors()
            ->assertNotified();

        $this->assertSame(1, ImportBatch::count());
        $this->assertSame(2, CashbackOrder::count());
        $this->assertFalse(AdminStepUp::hasFreshProof($this->admin));
        $this->assertNull(session('admin.import_snapshot'));
    }

    public function test_import_commit_is_not_exposed_as_a_direct_livewire_method(): void
    {
        $this->actingAsVerifiedAdmin($this->admin);
        AppSetting::current()->update(['admin_operational_reauth_required' => false]);
        $component = $this->stageImportPreview();

        try {
            $component->call('performCommit');
            $this->fail('The import commit must only be reachable through its confirmed action.');
        } catch (MethodNotFoundException) {
        }

        $this->assertSame(0, ImportBatch::count());
        $this->assertSame(0, CashbackOrder::count());
    }

    public function test_import_commit_refuses_when_staged_props_tampered_after_dry_run(): void
    {
        $this->actingAsVerifiedAdmin($this->admin);
        $component = $this->stageImportPreview();

        $path = $component->get('stagedRelativePath');
        $originalName = $component->get('stagedOriginalName');

        // Leg 1: path + filters swap.
        $component
            ->set('stagedRelativePath', 'shopee-imports/tampered.csv')
            ->set('stagedApiFilters', ['from' => '2026-01-01', 'to' => '2026-01-02'])
            ->callAction('commitImport', data: ['confirmation_password' => 'password'])
            ->assertHasNoActionErrors();

        $this->assertDangerMismatchToast();
        $this->assertSame(0, ImportBatch::count());
        $this->assertSame(0, CashbackOrder::count());

        // Leg 2: original-name swap (feeds parser selection at commit).
        // Proof is fresh from leg 1, so grace lets the empty-data submit through.
        $component
            ->set('stagedRelativePath', $path)
            ->set('stagedApiFilters', null)
            ->set('stagedOriginalName', 'tampered.xlsx')
            ->callAction('commitImport', data: []);
        $this->assertDangerMismatchToast();
        $this->assertSame(0, ImportBatch::count());

        // Leg 3: preview-source swap (selects file-vs-API commit branch).
        $component
            ->set('stagedOriginalName', $originalName)
            ->set('previewSource', 'api')
            ->callAction('commitImport', data: []);
        $this->assertDangerMismatchToast();
        $this->assertSame(0, ImportBatch::count());

        // Leg 4: restore exact staged state -> snapshot matches again, commit succeeds.
        $component
            ->set('previewSource', 'file')
            ->callAction('commitImport', data: [])
            ->assertHasNoActionErrors();
        $this->assertSame(1, ImportBatch::count());
        $this->assertSame(2, CashbackOrder::count());
    }

    private function assertDangerMismatchToast(): void
    {
        $notification = $this->lastNotification();

        $this->assertNotNull($notification);
        $this->assertSame('danger', $notification->getStatus());
        $this->assertStringContainsString('thay đổi so với bản xem trước', (string) $notification->getTitle());
    }

    public function test_import_commit_clears_password_state_on_success_and_failure(): void
    {
        $this->actingAsVerifiedAdmin($this->admin);
        $component = $this->stageImportPreview();

        // Failure leg: tampered staged state (+ password submitted) -> refused, password gone.
        $component
            ->set('stagedRelativePath', 'shopee-imports/tampered.csv')
            ->callAction('commitImport', data: ['confirmation_password' => 'password'])
            ->assertHasNoActionErrors();

        $this->assertNoPasswordState($component);
        $this->assertSame(0, ImportBatch::count());

        // Success leg on a fresh stage: password submitted -> committed, password gone.
        $component2 = $this->stageImportPreview();

        $component2
            ->callAction('commitImport', data: ['confirmation_password' => 'password'])
            ->assertHasNoActionErrors();

        $this->assertNoPasswordState($component2);
        $this->assertSame(1, ImportBatch::count());
    }

    public function test_import_api_dry_run_throwable_shows_generic_danger_toast(): void
    {
        $this->actingAsVerifiedAdmin($this->admin);

        $setting = AppSetting::current(fresh: true);
        $setting->shopee_data_api_key = 'ALT_TEST_KEY';
        $setting->save();
        AppSetting::clearCache();

        $mock = Mockery::mock(AddLiveTagConversionSyncService::class);
        $mock->shouldReceive('dryRun')->once()->andThrow(new \RuntimeException('ALT secret key detail'));
        $this->app->instance(AddLiveTagConversionSyncService::class, $mock);

        Livewire::actingAs($this->admin, 'admin')
            ->test(ImportShopeeReport::class)
            ->set('syncFrom', '2026-12-01')
            ->set('syncTo', '2026-12-07')
            ->call('runApiSyncDryRun');

        $notification = $this->lastNotification();

        $this->assertNotNull($notification);
        $this->assertSame('danger', $notification->getStatus());
        $this->assertStringNotContainsString('ALT secret key detail', (string) ($notification->getTitle().' '.($notification->getBody() ?? '')));
        $this->assertNull(session('admin.import_snapshot'));
    }

    public function test_import_reset_preview_shows_info_toast_and_clears_snapshot(): void
    {
        $this->actingAsVerifiedAdmin($this->admin);
        $component = $this->stageImportPreview();

        $this->assertNotNull(session('admin.import_snapshot'));

        $component->call('resetPreview');

        $notification = $this->lastNotification();

        $this->assertNotNull($notification);
        $this->assertSame('info', $notification->getStatus());
        $this->assertStringContainsString('Đã xoá bản xem trước.', (string) $notification->getTitle());
        $this->assertNull(session('admin.import_snapshot'));
        $this->assertNull($component->get('preview'));
    }

    public function test_operational_switch_skips_password_for_settings_including_security_and_credentials(): void
    {
        $this->actingAsVerifiedAdmin($this->admin);
        $setting = AppSetting::current(fresh: true);
        $setting->update(['admin_operational_reauth_required' => false, 'google_client_secret' => 'stored-google-secret']);

        Livewire::actingAs($this->admin, 'admin')
            ->test(ManageSettings::class, ['section' => 'general'])
            ->fillForm(['brand_name' => 'Thương hiệu mới'])
            ->set('data.google_client_secret', 'outside-section')
            ->callAction('confirmSettings', arguments: ['operation' => 'save'])
            ->assertHasNoActionErrors();
        $this->assertSame('Thương hiệu mới', $setting->fresh()->brand_name);
        $this->assertSame('stored-google-secret', $setting->fresh()->google_client_secret);
        $this->assertFalse(AdminStepUp::hasFreshProof($this->admin));

        foreach (['security', 'google'] as $section) {
            Livewire::actingAs($this->admin, 'admin')->test(ManageSettings::class, ['section' => $section])
                ->callAction('confirmSettings', arguments: ['operation' => 'save'])
                ->assertHasNoActionErrors();
        }
    }

    public function test_security_section_keeps_at_least_one_verification_method_enabled(): void
    {
        $this->actingAsVerifiedAdmin($this->admin);
        Livewire::actingAs($this->admin, 'admin')
            ->test(ManageSettings::class, ['section' => 'security'])
            ->fillForm(['google_step_up_enabled' => false, 'telegram_step_up_enabled' => false])
            ->set('data.confirmation_password', 'password')
            ->call('save')
            ->assertHasFormErrors(['google_step_up_enabled']);
        $this->assertFalse(AppSetting::current(fresh: true)->verificationMethodEnabled('email'));

        Livewire::actingAs($this->admin, 'admin')
            ->test(ManageSettings::class, ['section' => 'security'])
            ->fillForm(['google_step_up_enabled' => true])
            ->callAction('confirmSettings', arguments: ['operation' => 'save'], data: ['confirmation_password' => 'password'])
            ->assertHasNoErrors();
        $this->assertTrue(AppSetting::current(fresh: true)->verificationMethodEnabled('google'));
    }

    public function test_settings_save_rejects_grace_proof_without_password(): void
    {
        $this->actingAsVerifiedAdmin($this->admin);
        AdminStepUp::recordProof($this->admin);
        $this->assertTrue(AdminStepUp::hasFreshProof($this->admin));

        $brandBefore = AppSetting::current(fresh: true)->brand_name;

        // Empty-password leg: fresh grace must not satisfy always-password.
        Livewire::actingAs($this->admin, 'admin')
            ->test(ManageSettings::class)
            ->callAction('confirmSettings', arguments: ['operation' => 'save'], data: [])
            ->assertHasActionErrors(['confirmation_password' => 'required']);

        // A direct save request also requires confirmation when the policy is enabled.
        Livewire::actingAs($this->admin, 'admin')
            ->test(ManageSettings::class)
            ->fillForm(['brand_name' => 'MustNotPersistEmpty', 'confirmation_password' => ''])
            ->call('save')
            ->assertHasFormErrors(['confirmation_password' => 'required']);

        // Sending a test message is protected on the Telegram page as well.
        Livewire::actingAs($this->admin, 'admin')
            ->test(ManageSettings::class, ['section' => 'telegram'])
            ->callAction('sendTestTelegram', data: ['chat_id' => '123456789'])
            ->assertHasActionErrors(['confirmation_password' => 'required']);

        $this->assertSame($brandBefore, AppSetting::current(fresh: true)->brand_name);
        $this->assertTrue(AdminStepUp::hasFreshProof($this->admin));
    }

    public function test_settings_save_throttled_after_five_wrong_passwords(): void
    {
        $this->actingAsVerifiedAdmin($this->admin);

        for ($attempt = 1; $attempt <= 5; $attempt++) {
            Livewire::actingAs($this->admin, 'admin')
                ->test(ManageSettings::class)
                ->callAction('confirmSettings', arguments: ['operation' => 'save'], data: ['confirmation_password' => 'wrong-password'])
                ->assertHasActionErrors(['confirmation_password' => 'current_password']);
        }

        Livewire::actingAs($this->admin, 'admin')
            ->test(ManageSettings::class)
            ->callAction('confirmSettings', arguments: ['operation' => 'save'], data: ['confirmation_password' => 'password'])
            ->assertHasActionErrors(['confirmation_password' => AdminStepUp::THROTTLE_MESSAGE]);

        $this->assertFalse(AdminStepUp::hasFreshProof($this->admin));
    }

    public function test_settings_save_does_not_consume_or_refresh_grace_proof(): void
    {
        $this->actingAsVerifiedAdmin($this->admin);
        AdminStepUp::recordProof($this->admin);
        $issuedAt = session('admin.step_up.issued_at');
        $this->assertTrue(AdminStepUp::hasFreshProof($this->admin));

        $this->travel(5)->minutes();

        Livewire::actingAs($this->admin, 'admin')
            ->test(ManageSettings::class)
            ->callAction('confirmSettings', arguments: ['operation' => 'save'], data: ['confirmation_password' => 'password'])
            ->assertHasNoActionErrors();

        $this->assertSame('Đã lưu Thương hiệu', $this->lastNotification()?->getTitle());
        $this->assertSame($issuedAt, session('admin.step_up.issued_at'));
        $this->assertTrue(AdminStepUp::hasFreshProof($this->admin));
    }

    public function test_settings_save_without_existing_proof_does_not_mint_grace(): void
    {
        $this->actingAsVerifiedAdmin($this->admin);
        $this->assertFalse(AdminStepUp::hasFreshProof($this->admin));

        Livewire::actingAs($this->admin, 'admin')
            ->test(ManageSettings::class)
            ->callAction('confirmSettings', arguments: ['operation' => 'save'], data: ['confirmation_password' => 'password'])
            ->assertHasNoActionErrors();

        $this->assertNull(session('admin.step_up'));
        $this->assertFalse(AdminStepUp::hasFreshProof($this->admin));
    }

    private function stageImportPreview(): Testable
    {
        Storage::fake('local');

        $csvContent = implode("\n", [
            'Order ID,Item ID,Item Name,Order Status,Purchase Value,Net Affiliate Commission,Sub_id1',
            "SP261210001,99001,Sạc dự phòng 20000mAh,Pending,300000,30000,{$this->member->attribution_code}",
            "SP261210002,99002,Cáp sạc Type-C,Completed,100000,10000,{$this->member->attribution_code}",
        ]);

        $file = UploadedFile::fake()->createWithContent('shopee_report.csv', $csvContent);

        return Livewire::actingAs($this->admin, 'admin')
            ->test(ImportShopeeReport::class)
            ->set('data.report_file', $file)
            ->call('runDryRun');
    }

    private function assertNoPasswordState(Testable $component): void
    {
        $this->assertFalse(property_exists($component->instance(), 'commitConfirmationPassword'));
        $this->assertArrayNotHasKey('password', session('admin.import_snapshot') ?? []);
        $this->assertArrayNotHasKey('confirmation_password', session('admin.import_snapshot') ?? []);
    }

    private function makeReadyOrder(string $uniqueKey, string $orderId): CashbackOrder
    {
        return CashbackOrder::create([
            'unique_item_key' => $uniqueKey,
            'user_id' => $this->member->id,
            'order_id' => $orderId,
            'item_id' => '101',
            'item_name' => 'Áo thun cotton',
            'shopee_status' => 'Completed',
            'payout_status' => CashbackOrder::PAYOUT_READY,
            'commission_certainty' => CashbackOrder::CERTAINTY_CONFIRMED,
            'order_amount_vnd' => 100000,
            'net_commission_vnd' => 10000,
            'cashback_rate_percent' => 70,
            'cashback_amount_vnd' => 7000,
            'unlocked_amount_vnd' => 0,
            'has_clawback' => false,
        ]);
    }

    private function lastNotification(): ?Notification
    {
        $mailbox = app(NotificationMailbox::class);
        $mailbox->flush();

        $entries = $mailbox->pull();

        if ($entries === []) {
            return null;
        }

        return Notification::fromArray($entries[array_key_last($entries)]);
    }
}
