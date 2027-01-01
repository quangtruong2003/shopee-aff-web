<?php

namespace Tests\Feature;

use App\Filament\Auth\AdminLogin;
use App\Filament\Pages\GmailSmtpSettings;
use App\Filament\Pages\SeoCenter;
use App\Filament\Resources\AffiliateAccounts\Pages\EditAffiliateAccount;
use App\Filament\Resources\AffiliateAccounts\Pages\ListAffiliateAccounts;
use App\Filament\Resources\CashbackOrders\Pages\ListCashbackOrders;
use App\Filament\Resources\CashbackOrders\Pages\ViewCashbackOrder;
use App\Filament\Resources\FlashCampaigns\Pages\CreateFlashCampaign;
use App\Filament\Resources\FlashCampaigns\Pages\EditFlashCampaign;
use App\Filament\Resources\Missions\Pages\CreateMission;
use App\Filament\Resources\Missions\Pages\EditMission;
use App\Filament\Resources\PromoCodes\Pages\CreatePromoCode;
use App\Filament\Resources\PromoCodes\Pages\EditPromoCode;
use App\Filament\Resources\Users\Pages\EditUser;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Filament\Resources\VipPlans\Pages\CreateVipPlan;
use App\Filament\Resources\VipPlans\Pages\EditVipPlan;
use App\Filament\Resources\VipSubscriptions\Pages\ViewVipSubscription;
use App\Filament\Resources\Withdrawals\Pages\ListWithdrawals;
use App\Http\Middleware\AdminSessionSecurity;
use App\Models\AdminAuditLog;
use App\Models\AffiliateAccount;
use App\Models\AppSetting;
use App\Models\CashbackOrder;
use App\Models\FlashCampaign;
use App\Models\Mission;
use App\Models\PromoCode;
use App\Models\User;
use App\Models\VipPlan;
use App\Models\VipSubscription;
use App\Models\WalletTransaction;
use App\Models\Withdrawal;
use App\Services\OpenRouterSeo;
use App\Services\VipService;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\MonetizationDefaultsSeeder;
use Filament\Actions\DeleteAction;
use Filament\Actions\Testing\TestAction;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AdminHardeningTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create([
            'name' => 'Hardening Admin',
            'email' => 'hardening-admin@example.test',
            'is_admin' => true,
        ]);
    }

    public function test_secure_operational_defaults_are_applied(): void
    {
        $defaults = AppSetting::defaults();
        $this->assertTrue($defaults['profile_reauth_required']);
        $this->assertSame(24, $defaults['bank_cooldown_hours']);
        $this->assertTrue($defaults['admin_operational_reauth_required']);

        $setting = AppSetting::current(fresh: true);
        $this->assertTrue($setting->profileReauthRequired());
        $this->assertSame(24, $setting->bankCooldownHours());
        $this->assertTrue($setting->operationalReauthRequired());

        $nullRow = new AppSetting([
            'profile_reauth_required' => null,
            'bank_cooldown_hours' => null,
            'admin_operational_reauth_required' => null,
        ]);
        $this->assertTrue($nullRow->profileReauthRequired());
        $this->assertSame(24, $nullRow->bankCooldownHours());
        $this->assertTrue($nullRow->operationalReauthRequired());

        DB::table('app_settings')->where('id', $setting->id)->update([
            'profile_reauth_required' => false,
            'bank_cooldown_hours' => 0,
            'admin_operational_reauth_required' => false,
        ]);
        $migration = require database_path('migrations/2026_12_28_120000_enable_secure_operational_defaults.php');
        $migration->up();

        $migrated = AppSetting::current(fresh: true);
        $this->assertTrue($migrated->profileReauthRequired());
        $this->assertSame(24, $migrated->bankCooldownHours());
        $this->assertTrue($migrated->operationalReauthRequired());
    }

    public function test_reset_section_defaults_validates_cross_field_constraints(): void
    {
        $setting = AppSetting::current(fresh: true);
        $setting->applySectionPayload('margin_guardrails', ['min_platform_margin_percent' => 5]);
        $setting->applySectionPayload('cashback', ['default_cashback_rate' => 95]);

        try {
            AppSetting::current(fresh: true)->resetSectionToDefaults('margin_guardrails');
            $this->fail('Expected reset margin conflict with default cashback rate.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('data.min_platform_margin_percent', $exception->errors());
        }
        $this->assertSame(5, AppSetting::current(fresh: true)->effectiveMinPlatformMarginPercent());

        $settings = AppSetting::current(fresh: true);
        $settings->applySectionPayload('cashback', ['default_cashback_rate' => 70]);
        $settings->applySectionPayload('promotions_missions', ['missions_daily_budget_vnd' => 0]);
        $settings->applySectionPayload('margin_guardrails', [
            'promo_daily_budget_vnd' => 100_000,
            'promo_monthly_budget_vnd' => 1_000_000,
        ]);

        try {
            AppSetting::current(fresh: true)->resetSectionToDefaults('promotions_missions');
            $this->fail('Expected reset missions conflict with current promo daily budget.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('data.missions_daily_budget_vnd', $exception->errors());
        }
        $this->assertSame(0, AppSetting::current(fresh: true)->effectiveMissionsDailyBudgetVnd());
    }

    public function test_settings_saves_reload_locked_extra_settings_before_writing(): void
    {
        $stale = AppSetting::current(fresh: true);
        AppSetting::current(fresh: true)->recordOrderSyncTelemetry('ok', 'lg_worker');

        $stale->applySectionPayload('telegram', ['telegram_link_token_ttl_minutes' => 45]);

        $fresh = AppSetting::current(fresh: true);
        $this->assertSame(45, $fresh->effectiveTelegramLinkTokenTtlMinutes());
        $this->assertSame('ok', $fresh->orderSyncTelemetry()['last_status']);
        $this->assertSame('lg_worker', $fresh->orderSyncTelemetry()['last_source']);
    }

    public function test_gmail_smtp_save_requires_operational_step_up_on_both_entrypoints(): void
    {
        Mail::shouldReceive('build')->never();
        $this->actingAs($this->admin, 'admin');
        AdminSessionSecurity::record(session()->driver(), $this->admin);

        $this->post('/admin/gmail-smtp/save', [
            'email' => 'new@example.test',
            'password' => str_repeat('x', 16),
        ])->assertRedirect('/admin/gmail-smtp')->assertSessionHas('smtp_error');

        $this->post('/admin/gmail-smtp/save', [
            'email' => 'new@example.test',
            'password' => str_repeat('x', 16),
            'confirmation_password' => 'wrong-password',
        ])->assertRedirect('/admin/gmail-smtp')->assertSessionHas('smtp_error');

        $this->assertDatabaseCount('gmail_smtp_settings', 0);
        $this->assertSame(0, AdminAuditLog::query()->where('action', 'settings.updated')->count());

        $page = Livewire::actingAs($this->admin, 'admin')
            ->test(GmailSmtpSettings::class)
            ->set('email', 'new@example.test')
            ->set('password', str_repeat('x', 16))
            ->call('save')
            ->assertSet('confirmation_password', '')
            ->assertSet('password', '');

        $this->assertNotNull($page->get('statusError'));
        $this->assertDatabaseCount('gmail_smtp_settings', 0);
        $this->assertSame(0, AdminAuditLog::query()->where('action', 'settings.updated')->count());
    }

    #[DataProvider('adminManagedCreateCases')]
    public function test_create_resources_require_step_up(string $pageClass, array $payload, string $modelClass): void
    {
        $this->actingAsVerifiedAdmin($this->admin);
        $this->assertSame(0, $modelClass::query()->count());

        Livewire::actingAs($this->admin, 'admin')
            ->test($pageClass)
            ->fillForm($payload)
            ->call('create')
            ->assertHasFormErrors(['confirmation_password' => 'required']);

        $this->assertSame(0, $modelClass::query()->count());

        session()->forget('admin.step_up');

        Livewire::actingAs($this->admin, 'admin')
            ->test($pageClass)
            ->fillForm([...$payload, 'confirmation_password' => 'password'])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertSame(1, $modelClass::query()->count());
    }

    public static function adminManagedCreateCases(): array
    {
        return [
            'promo_code' => [
                CreatePromoCode::class,
                [
                    'code' => 'HARDEN1',
                    'name' => 'Hardening Promo',
                    'reward_type' => PromoCode::REWARD_CASHBACK_BOOST_TICKET,
                    'reward_value' => 5,
                    'min_commission_vnd' => 0,
                    'ticket_ttl_hours' => 48,
                    'max_uses_per_user' => 1,
                    'is_active' => true,
                ],
                PromoCode::class,
            ],
            'flash_campaign' => [
                CreateFlashCampaign::class,
                [
                    'title' => 'Hardening Flash',
                    'slug' => 'hardening-flash',
                    'boost_percent' => 5,
                    'max_bonus_per_order_vnd' => 30000,
                    'min_order_amount_vnd' => 100000,
                    'is_active' => true,
                    'starts_at' => now()->subHour()->format('Y-m-d H:i:s'),
                    'ends_at' => now()->addHour()->format('Y-m-d H:i:s'),
                ],
                FlashCampaign::class,
            ],
            'vip_plan' => [
                CreateVipPlan::class,
                [
                    'name' => 'Hardening VIP',
                    'slug' => 'hardening-vip',
                    'duration_days' => 30,
                    'price_vnd' => 50000,
                    'cashback_boost_percent' => 5,
                    'monthly_boost_cap_vnd' => 100000,
                    'is_active' => true,
                    'sort_order' => 1,
                ],
                VipPlan::class,
            ],
            'mission' => [
                CreateMission::class,
                [
                    'title' => 'Hardening Mission',
                    'key' => 'hardening-mission',
                    'mission_type' => Mission::TYPE_PROFILE_BANK_SETUP,
                    'target_count' => 1,
                    'period' => Mission::PERIOD_ONCE,
                    'reward_type' => Mission::REWARD_WALLET_BONUS,
                    'reward_value' => 2000,
                    'is_active' => true,
                    'sort_order' => 1,
                ],
                Mission::class,
            ],
        ];
    }

    #[DataProvider('adminManagedEditCases')]
    public function test_edit_resources_require_step_up(string $pageClass, string $caseKey, array $update): void
    {
        $this->actingAsVerifiedAdmin($this->admin);
        $record = $this->makeEditableRecord($caseKey);

        Livewire::actingAs($this->admin, 'admin')
            ->test($pageClass, ['record' => $record->getKey()])
            ->fillForm($update)
            ->call('save')
            ->assertHasFormErrors(['confirmation_password' => 'required']);

        session()->forget('admin.step_up');

        Livewire::actingAs($this->admin, 'admin')
            ->test($pageClass, ['record' => $record->getKey()])
            ->fillForm([...$update, 'confirmation_password' => 'password'])
            ->call('save')
            ->assertHasNoFormErrors();

        foreach ($update as $field => $expected) {
            $this->assertSame($expected, $record->fresh()->{$field});
        }
    }

    public static function adminManagedEditCases(): array
    {
        return [
            'promo_code' => [EditPromoCode::class, 'promo_code', ['reward_value' => 7]],
            'flash_campaign' => [EditFlashCampaign::class, 'flash_campaign', ['boost_percent' => 8]],
            'vip_plan' => [EditVipPlan::class, 'vip_plan', ['price_vnd' => 65000]],
            'mission' => [EditMission::class, 'mission', ['reward_value' => 3500]],
        ];
    }

    public function test_vip_plan_delete_requires_step_up(): void
    {
        $this->actingAsVerifiedAdmin($this->admin);
        $plan = VipPlan::query()->create([
            'name' => 'Delete Guard VIP',
            'slug' => 'delete-guard-vip',
            'duration_days' => 30,
            'price_vnd' => 50000,
            'cashback_boost_percent' => 5,
            'monthly_boost_cap_vnd' => 100000,
            'is_active' => true,
            'sort_order' => 1,
        ]);

        Livewire::actingAs($this->admin, 'admin')
            ->test(EditVipPlan::class, ['record' => $plan->getKey()])
            ->callAction(DeleteAction::class)
            ->assertHasActionErrors(['confirmation_password']);

        $this->assertModelExists($plan);

        session()->forget('admin.step_up');

        Livewire::actingAs($this->admin, 'admin')
            ->test(EditVipPlan::class, ['record' => $plan->getKey()])
            ->callAction(DeleteAction::class, data: ['confirmation_password' => 'password'])
            ->assertHasNoActionErrors();

        $this->assertModelMissing($plan);
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'vip_plan.deleted', 'subject_id' => $plan->id]);
    }

    public function test_last_admin_cannot_be_demoted_but_second_admin_allows_it(): void
    {
        $this->actingAsVerifiedAdmin($this->admin);

        $editPage = new class extends EditUser
        {
            public function invokeHandleRecordUpdate(Model $record, array $data): Model
            {
                return $this->handleRecordUpdate($record, $data);
            }
        };

        try {
            $editPage->invokeHandleRecordUpdate($this->admin->fresh(), [
                'is_admin' => false,
                'confirmation_password' => 'password',
            ]);
            $this->fail('Expected last-admin demotion to be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('data.is_admin', $exception->errors());
        }
        $this->assertTrue($this->admin->fresh()->is_admin);

        $secondAdmin = User::factory()->create(['is_admin' => true]);
        $editPage->invokeHandleRecordUpdate($this->admin->fresh(), [
            'is_admin' => false,
            'confirmation_password' => 'password',
        ]);

        $this->assertFalse($this->admin->fresh()->is_admin);
        $this->assertTrue($secondAdmin->fresh()->is_admin);
    }

    public function test_affiliate_deactivation_and_delete_guards_step_up_and_audit(): void
    {
        $this->actingAsVerifiedAdmin($this->admin);
        $account = AffiliateAccount::query()->create([
            'name' => 'Sole Active Affiliate',
            'affiliate_id' => '17311112222',
            'is_active' => true,
        ]);

        Livewire::actingAs($this->admin, 'admin')
            ->test(EditAffiliateAccount::class, ['record' => $account->getKey()])
            ->fillForm(['is_active' => false, 'confirmation_password' => 'password'])
            ->call('save')
            ->assertHasFormErrors(['is_active']);

        $this->assertTrue($account->fresh()->is_active);

        AppSetting::current(fresh: true)->applySectionPayload('shopee', [
            'shopee_fallback_affiliate_id' => '17399998888',
        ]);

        session()->forget('admin.step_up');
        Livewire::actingAs($this->admin, 'admin')
            ->test(EditAffiliateAccount::class, ['record' => $account->getKey()])
            ->fillForm(['is_active' => false, 'confirmation_password' => 'password'])
            ->call('save')
            ->assertHasFormErrors(['is_active']);

        $this->assertTrue($account->fresh()->is_active);

        $otherAccount = AffiliateAccount::query()->create([
            'name' => 'Backup Active Affiliate',
            'affiliate_id' => '17399997777',
            'is_active' => false,
        ]);
        DB::table('affiliate_accounts')
            ->whereIn('id', [$account->id, $otherAccount->id])
            ->update(['is_active' => true]);

        session()->forget('admin.step_up');
        Livewire::actingAs($this->admin, 'admin')
            ->test(EditAffiliateAccount::class, ['record' => $account->getKey()])
            ->fillForm(['is_active' => false, 'confirmation_password' => 'password'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertFalse($account->fresh()->is_active);
        $this->assertTrue($otherAccount->fresh()->is_active);
        $this->assertDatabaseHas('admin_audit_logs', [
            'action' => 'affiliate_account.updated',
            'subject_id' => $account->id,
        ]);

        // Reactivate and confirm deletion of an active account is blocked.
        $account->refresh();
        $account->update(['is_active' => true]);
        $this->assertTrue($account->fresh()->is_active);
        session()->forget('admin.step_up');
        Livewire::actingAs($this->admin, 'admin')
            ->test(EditAffiliateAccount::class, ['record' => $account->getKey()])
            ->callAction(DeleteAction::class, data: ['confirmation_password' => 'password'])
            ->assertHasNoActionErrors();
        $this->assertModelExists($account);

        // Inactive deletion requires step-up and writes an audit log.
        $account->refresh();
        $account->update(['is_active' => false]);
        session()->forget('admin.step_up');
        Livewire::actingAs($this->admin, 'admin')
            ->test(EditAffiliateAccount::class, ['record' => $account->getKey()])
            ->callAction(DeleteAction::class)
            ->assertHasActionErrors(['confirmation_password']);

        $this->assertModelExists($account);

        Livewire::actingAs($this->admin, 'admin')
            ->test(EditAffiliateAccount::class, ['record' => $account->getKey()])
            ->callAction(DeleteAction::class, data: ['confirmation_password' => 'password'])
            ->assertHasNoActionErrors();

        $this->assertModelMissing($account);
        $this->assertDatabaseHas('admin_audit_logs', [
            'action' => 'affiliate_account.deleted',
            'subject_id' => $account->id,
        ]);
    }

    public function test_affiliate_bulk_delete_blocks_active_and_requires_step_up(): void
    {
        $this->actingAsVerifiedAdmin($this->admin);
        $active = AffiliateAccount::query()->create([
            'name' => 'Bulk Active Affiliate',
            'affiliate_id' => '17322223333',
            'is_active' => true,
        ]);
        $inactive = AffiliateAccount::query()->create([
            'name' => 'Bulk Inactive Affiliate',
            'affiliate_id' => '17333334444',
            'is_active' => false,
        ]);

        Livewire::actingAs($this->admin, 'admin')
            ->test(ListAffiliateAccounts::class)
            ->selectTableRecords([$active->getKey()])
            ->callAction(TestAction::make('delete')->table()->bulk(), data: ['confirmation_password' => 'password'])
            ->assertHasNoActionErrors();

        $this->assertModelExists($active);

        session()->forget('admin.step_up');
        Livewire::actingAs($this->admin, 'admin')
            ->test(ListAffiliateAccounts::class)
            ->selectTableRecords([$inactive->getKey()])
            ->callAction(TestAction::make('delete')->table()->bulk(), data: [])
            ->assertHasActionErrors(['confirmation_password']);

        $this->assertModelExists($inactive);

        Livewire::actingAs($this->admin, 'admin')
            ->test(ListAffiliateAccounts::class)
            ->selectTableRecords([$inactive->getKey()])
            ->callAction(TestAction::make('delete')->table()->bulk(), data: ['confirmation_password' => 'password'])
            ->assertHasNoActionErrors();

        $this->assertModelMissing($inactive);
        $this->assertDatabaseHas('admin_audit_logs', [
            'action' => 'affiliate_account.deleted',
            'subject_id' => $inactive->id,
        ]);
    }

    public function test_wallet_unlock_and_bulk_unlock_write_admin_audit_logs(): void
    {
        $this->actingAsVerifiedAdmin($this->admin);
        $member = User::factory()->create();

        $order1 = $this->makeReadyOrder($member, 'AUDIT-UNLOCK-1', 'UNLOCKAUDIT1');
        $order2 = $this->makeReadyOrder($member, 'AUDIT-UNLOCK-2', 'UNLOCKAUDIT2');

        Livewire::actingAs($this->admin, 'admin')
            ->test(ViewCashbackOrder::class, ['record' => $order1->getKey()])
            ->callAction('unlockOrder', data: ['confirmation_password' => 'password'])
            ->assertHasNoActionErrors();

        $this->assertDatabaseHas('admin_audit_logs', [
            'action' => 'cashback_order.unlocked',
            'subject_id' => $order1->id,
            'admin_id' => $this->admin->id,
        ]);

        Livewire::actingAs($this->admin, 'admin')
            ->test(ListCashbackOrders::class)
            ->selectTableRecords([$order2->getKey()])
            ->callAction(TestAction::make('unlockOrders')->table()->bulk(), data: [])
            ->assertHasNoActionErrors();

        $this->assertDatabaseHas('admin_audit_logs', [
            'action' => 'cashback_orders.bulk_unlocked',
            'admin_id' => $this->admin->id,
        ]);

        Livewire::actingAs($this->admin, 'admin')
            ->test(ListUsers::class)
            ->callAction(TestAction::make('adjustWallet')->table($member), data: [
                'bucket' => WalletTransaction::BUCKET_AVAILABLE,
                'amount_vnd' => 10000,
                'note' => 'Audit check adjustment',
            ])
            ->assertHasNoActionErrors();

        $this->assertDatabaseHas('admin_audit_logs', [
            'action' => 'wallet.adjusted',
            'subject_id' => $member->id,
        ]);
    }

    public function test_withdrawal_bank_search_finds_records_older_than_two_thousand_rows(): void
    {
        $this->actingAsVerifiedAdmin($this->admin);
        $member = User::factory()->create();
        $now = now()->format('Y-m-d H:i:s');
        $fillerAccount = Crypt::encryptString('1111111111');
        $fillerName = Crypt::encryptString('FILLER NAME');
        $targetAccount = Crypt::encryptString('9988776655');
        $targetName = Crypt::encryptString('NGUYEN TARGET');

        $rows = [[
            'user_id' => $member->id,
            'amount_vnd' => 50000,
            'fee_vnd' => 0,
            'net_amount_vnd' => 50000,
            'bank_code' => 'VCB',
            'bank_account_number' => $targetAccount,
            'bank_account_name' => $targetName,
            'transfer_code' => 'RTTARGET0001',
            'status' => Withdrawal::STATUS_PENDING,
            'created_at' => $now,
            'updated_at' => $now,
        ]];

        for ($i = 1; $i <= 2004; $i++) {
            $rows[] = [
                'user_id' => $member->id,
                'amount_vnd' => 50000,
                'fee_vnd' => 0,
                'net_amount_vnd' => 50000,
                'bank_code' => 'VCB',
                'bank_account_number' => $fillerAccount,
                'bank_account_name' => $fillerName,
                'transfer_code' => 'RTFILL'.str_pad((string) $i, 6, '0', STR_PAD_LEFT),
                'status' => Withdrawal::STATUS_PENDING,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('withdrawals')->insert($chunk);
        }

        $target = Withdrawal::query()->where('transfer_code', 'RTTARGET0001')->firstOrFail();
        $target->syncSearchTokens();
        $this->assertGreaterThan(2000, Withdrawal::query()->where('id', '>', $target->id)->count());

        Livewire::actingAs($this->admin, 'admin')
            ->test(ListWithdrawals::class)
            ->searchTable('9988776655')
            ->assertCanSeeTableRecords([$target]);
    }

    public function test_admin_login_is_neutral_for_every_identifier_and_uses_discoverable_passkeys(): void
    {
        $adminWithKey = User::factory()->create(['is_admin' => true, 'email' => 'with-key@example.test']);
        $adminWithKey->passkeys()->create(['name' => 'Key', 'credential_id' => 'fixture-neutral-key', 'credential' => []]);
        User::factory()->create(['is_admin' => true, 'email' => 'without-key@example.test']);

        foreach (['with-key@example.test', 'without-key@example.test', 'nobody@example.test'] as $email) {
            $component = Livewire::test(AdminLogin::class)
                ->set('data.email', $email)
                ->call('authenticate')
                ->assertSet('stage', 'password')
                ->assertSee('Đăng nhập bằng passkey')
                ->assertDontSee('Xác minh bằng passkey');

            $this->assertNull(session('admin.passkey_account'));
            $component->call('usePasskeyLogin')
                ->assertSet('stage', 'passkey')
                ->assertSee('Xác minh bằng passkey');
        }

        $this->withSession(['admin.passkey_login_expires' => now()->addMinute()->timestamp])
            ->postJson(route('filament.admin.passkeys.login-options'))
            ->assertOk()
            ->assertJsonPath('options.userVerification', 'required')
            ->assertJsonCount(0, 'options.allowCredentials');
    }

    public function test_passkey_and_openrouter_changes_write_admin_audit_logs(): void
    {
        $this->actingAsVerifiedAdmin($this->admin);
        $key = $this->admin->passkeys()->create([
            'name' => 'Old Key Name',
            'credential_id' => 'fixture-audit-key',
            'credential' => [],
        ]);

        $this->patchJson(route('filament.admin.passkeys.rename', $key->id), [
            'confirmation_password' => 'password',
            'name' => 'New Key Name',
        ])->assertOk();

        $this->assertDatabaseHas('admin_audit_logs', [
            'action' => 'passkey.renamed',
            'admin_id' => $this->admin->id,
            'subject_id' => $this->admin->id,
        ]);

        AppSetting::current(fresh: true)->update([
            'seo_openrouter_key' => 'sk-or-old-key',
            'seo_openrouter_model' => 'old/model',
        ]);

        $openRouter = Mockery::mock(OpenRouterSeo::class);
        $openRouter->shouldReceive('models')->andReturn(['new/model' => 'New Model']);
        $openRouter->shouldReceive('validModel')->andReturn(true);
        $openRouter->shouldReceive('verifyKey')->andReturn(true);
        $this->app->instance(OpenRouterSeo::class, $openRouter);

        Livewire::actingAs($this->admin, 'admin')
            ->test(SeoCenter::class)
            ->callAction('configureOpenRouter', data: [
                'confirmation_password' => 'password',
                'api_key' => 'sk-or-new-key',
                'model' => 'new/model',
            ])
            ->assertHasNoActionErrors();

        $audit = AdminAuditLog::query()->where('action', 'integration.openrouter_updated')->latest('id')->firstOrFail();
        $this->assertSame('new/model', $audit->new_values_json['model'] ?? null);
        $this->assertStringNotContainsString('sk-or-new-key', json_encode($audit->new_values_json, JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString('sk-or-old-key', json_encode($audit->old_values_json, JSON_THROW_ON_ERROR));

        Livewire::actingAs($this->admin, 'admin')
            ->test(SeoCenter::class)
            ->callAction('disconnectOpenRouter', data: ['confirmation_password' => 'password'])
            ->assertHasNoActionErrors();

        $this->assertDatabaseHas('admin_audit_logs', [
            'action' => 'integration.openrouter_cleared',
            'admin_id' => $this->admin->id,
        ]);
    }

    public function test_database_seeder_does_not_create_a_default_admin_password(): void
    {
        $this->seed(DatabaseSeeder::class);

        $this->assertDatabaseMissing('users', ['email' => 'admin@shopee-aff.test']);
        $this->assertDatabaseCount('app_settings', 1);
    }

    public function test_admin_money_fields_enforce_upper_bounds(): void
    {
        $this->actingAsVerifiedAdmin($this->admin);
        $member = User::factory()->create(['available_balance' => 100000]);

        Livewire::actingAs($this->admin, 'admin')
            ->test(ListUsers::class)
            ->callAction(TestAction::make('adjustWallet')->table($member), data: [
                'confirmation_password' => 'password',
                'bucket' => WalletTransaction::BUCKET_AVAILABLE,
                'amount_vnd' => 2_000_000_000_000,
                'note' => 'Overflow check',
            ])
            ->assertHasActionErrors(['amount_vnd']);

        $this->assertSame(100000, $member->fresh()->available_balance);

        Livewire::actingAs($this->admin, 'admin')
            ->test(CreatePromoCode::class)
            ->fillForm([
                'confirmation_password' => 'password',
                'code' => 'OVERFLOW1',
                'name' => 'Overflow Promo',
                'reward_type' => PromoCode::REWARD_FIXED_WALLET_BONUS,
                'reward_value' => 5000,
                'min_commission_vnd' => 0,
                'budget_cap_vnd' => 3_000_000_000,
                'max_uses_per_user' => 1,
                'is_active' => true,
            ])
            ->call('create')
            ->assertHasFormErrors(['budget_cap_vnd']);
    }

    public function test_expired_unactivated_vietqr_vip_order_can_be_approved_as_exception(): void
    {
        $this->seed(MonetizationDefaultsSeeder::class);
        $this->actingAsVerifiedAdmin($this->admin);

        AppSetting::current(fresh: true)->applySectionPayload('vip_membership', [
            'vip_enabled' => true,
            'vip_vietqr_enabled' => true,
            'vip_receiving_bank_code' => 'VCB',
            'vip_receiving_bank_account' => '012345678900',
            'vip_receiving_bank_name' => 'CONG TY HOAN TIEN',
            'vip_transfer_prefix' => 'VIP',
        ]);

        $plan = VipPlan::query()->where('slug', 'vip-thang')->firstOrFail();
        $buyer = User::factory()->create();
        $order = app(VipService::class)->createVietQrOrder($buyer, $plan, 'expired-vip-hardening-1');
        $order->forceFill([
            'status' => VipSubscription::STATUS_EXPIRED,
            'admin_note' => 'Tự động hết hạn sau 24 giờ chưa nhận thanh toán VietQR.',
        ])->save();

        Livewire::actingAs($this->admin, 'admin')
            ->test(ViewVipSubscription::class, ['record' => $order->getKey()])
            ->callAction(TestAction::make('approveVietQr')->schemaComponent('vip-payment-evidence', schema: 'infolist'), data: [
                'confirmation_password' => 'password',
                'note' => 'Đã đối chiếu sao kê, khách chuyển trước hạn.',
            ])
            ->assertHasNoActionErrors();

        $this->assertSame(VipSubscription::STATUS_ACTIVE, $order->fresh()->status);
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'vip.approved', 'subject_id' => $order->id]);
    }

    private function makeEditableRecord(string $caseKey): PromoCode|FlashCampaign|VipPlan|Mission
    {
        return match ($caseKey) {
            'promo_code' => PromoCode::query()->create([
                'code' => 'EDITPROMO1',
                'name' => 'Edit Promo',
                'reward_type' => PromoCode::REWARD_CASHBACK_BOOST_TICKET,
                'reward_value' => 5,
                'min_commission_vnd' => 0,
                'ticket_ttl_hours' => 48,
                'max_uses_per_user' => 1,
                'is_active' => true,
            ]),
            'flash_campaign' => FlashCampaign::query()->create([
                'title' => 'Edit Flash',
                'slug' => 'edit-flash',
                'boost_percent' => 5,
                'max_bonus_per_order_vnd' => 30000,
                'min_order_amount_vnd' => 100000,
                'is_active' => true,
                'starts_at' => now()->subHour(),
                'ends_at' => now()->addHour(),
            ]),
            'vip_plan' => VipPlan::query()->create([
                'name' => 'Edit VIP',
                'slug' => 'edit-vip',
                'duration_days' => 30,
                'price_vnd' => 50000,
                'cashback_boost_percent' => 5,
                'monthly_boost_cap_vnd' => 100000,
                'is_active' => true,
                'sort_order' => 1,
            ]),
            'mission' => Mission::query()->create([
                'title' => 'Edit Mission',
                'key' => 'edit-mission',
                'mission_type' => Mission::TYPE_PROFILE_BANK_SETUP,
                'target_count' => 1,
                'period' => Mission::PERIOD_ONCE,
                'reward_type' => Mission::REWARD_WALLET_BONUS,
                'reward_value' => 2000,
                'is_active' => true,
                'sort_order' => 1,
            ]),
        };
    }

    private function makeReadyOrder(User $member, string $uniqueKey, string $orderId): CashbackOrder
    {
        return CashbackOrder::create([
            'unique_item_key' => $uniqueKey,
            'user_id' => $member->id,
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
}
