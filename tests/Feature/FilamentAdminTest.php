<?php

namespace Tests\Feature;

use App\Filament\Auth\AdminLogin;
use App\Filament\Pages\ImportShopeeReport;
use App\Filament\Pages\ManageSettings;
use App\Filament\Resources\CashbackOrders\CashbackOrderResource;
use App\Filament\Resources\CashbackOrders\Pages\ListCashbackOrders;
use App\Filament\Resources\CashbackOrders\Pages\ViewCashbackOrder;
use App\Filament\Resources\ConvertedLinks\ConvertedLinkResource;
use App\Filament\Resources\ImportBatches\ImportBatchResource;
use App\Filament\Resources\PrivacyRequests\Pages\ManagePrivacyRequests;
use App\Filament\Resources\Users\Pages\EditUser;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Filament\Resources\WalletTransactions\WalletTransactionResource;
use App\Filament\Resources\Withdrawals\Pages\ListWithdrawals;
use App\Filament\Resources\Withdrawals\Pages\ViewWithdrawal;
use App\Filament\Resources\Withdrawals\WithdrawalResource;
use App\Filament\Widgets\DashboardStatsOverview;
use App\Models\AdminAuditLog;
use App\Models\AffiliateAccount;
use App\Models\AppSetting;
use App\Models\CashbackOrder;
use App\Models\ConvertedLink;
use App\Models\ImportBatch;
use App\Models\PrivacyRequest;
use App\Models\Referral;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Models\Withdrawal;
use App\Services\WalletService;
use Filament\Actions\Testing\TestAction;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class FilamentAdminTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $member;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();

        AppSetting::current(fresh: true)->update(['admin_operational_reauth_required' => true]);

        $this->admin = User::factory()->create([
            'name' => 'Admin Boss',
            'email' => 'admin@example.test',
            'is_admin' => true,
        ]);

        $this->member = User::factory()->create([
            'name' => 'Nguyen Van A',
            'email' => 'member@example.test',
            'is_admin' => false,
            'pending_balance' => 30000,
            'available_balance' => 120000,
            'bank_code' => 'VCB',
            'bank_account_number' => '0123456789',
            'bank_account_name' => 'NGUYEN VAN A',
        ]);
    }

    public function test_web_login_cannot_access_admin_and_verified_admin_session_expires(): void
    {
        $this->actingAs($this->admin, 'web')->get('/admin')->assertRedirect('/admin/login');

        $this->actingAs($this->admin, 'admin')->get('/admin')->assertRedirect('/admin/login');
        AppSetting::current()->update(['session_lifetime_minutes' => 60]);
        $this->actingAsVerifiedAdmin($this->admin)->get('/admin')->assertOk();
        $this->travel(31)->minutes();
        $this->get('/admin')->assertOk();
        $this->travel(31)->minutes();
        $this->get('/admin')->assertOk();
        $this->travel(61)->minutes();
        $this->get('/admin')->assertRedirect('/admin/login');
    }

    public function test_admin_without_passkey_can_log_in_with_password_and_access_dashboard(): void
    {
        $this->get('/admin/login')->assertOk()
            ->assertSee('filament-admin.css?v='.filemtime(public_path('filament-admin.css')))
            ->assertSee('favicon.svg?v='.filemtime(public_path('favicon.svg')))
            ->assertSee('brand/logo-mark.svg?v='.filemtime(public_path('brand/logo-mark.svg')));

        Livewire::test(AdminLogin::class)
            ->set('data.email', $this->admin->email)
            ->call('authenticate')
            ->assertSet('stage', 'password')
            ->set('data.password', 'incorrect-password')
            ->call('authenticate')
            ->assertHasErrors('data.password');
        $this->assertGuest('admin');

        Livewire::test(AdminLogin::class)
            ->set('data.email', $this->admin->email)
            ->call('authenticate')
            ->assertSet('stage', 'password')
            ->set('data.password', 'password')
            ->call('authenticate')
            ->assertHasNoErrors();
        $this->assertAuthenticatedAs($this->admin, 'admin');
        $this->assertSame($this->admin->id, session('admin.authentication.id'));
        $this->get('/admin')->assertOk();
        $this->get('/admin/passkeys')->assertOk()->assertSee('Tạo passkey đầu tiên')->assertSee('Thêm passkey');
    }

    public function test_existing_totp_configuration_does_not_force_an_otp_challenge(): void
    {
        $this->admin->saveAppAuthenticationSecret('JBSWY3DPEHPK3PXP');
        Livewire::test(AdminLogin::class)
            ->set('data.email', $this->admin->email)
            ->call('authenticate')
            ->set('data.password', 'password')
            ->call('authenticate')
            ->assertHasNoErrors();
        $this->assertAuthenticatedAs($this->admin, 'admin');
        $this->get('/admin')->assertOk();
    }

    public function test_non_admin_user_receives_403_on_admin_panel_and_all_resources_and_pages(): void
    {
        $batch = ImportBatch::create([
            'filename' => 'sample.csv',
            'uploaded_by' => $this->admin->id,
            'total_rows' => 1,
            'inserted_rows' => 1,
        ]);

        $order = CashbackOrder::create([
            'unique_item_key' => 'ORD-403-1',
            'user_id' => $this->member->id,
            'import_batch_id' => $batch->id,
            'order_id' => 'ORD403',
            'item_id' => '111',
            'item_name' => 'Tai nghe Bluetooth',
            'shopee_status' => 'Completed',
            'payout_status' => CashbackOrder::PAYOUT_READY,
            'order_amount_vnd' => 200000,
            'net_commission_vnd' => 20000,
            'cashback_rate_percent' => 70,
            'cashback_amount_vnd' => 14000,
            'unlocked_amount_vnd' => 0,
            'has_clawback' => false,
        ]);

        $withdrawal = app(WalletService::class)->createWithdrawal($this->member, 60000);
        $tx = WalletTransaction::query()->firstOrFail();

        $urls = [
            '/admin',
            '/admin/manage-settings',
            '/admin/import-shopee-report',
            '/admin/affiliate-accounts',
            '/admin/converted-links',
            '/admin/users',
            "/admin/users/{$this->member->id}/edit",
            '/admin/cashback-orders',
            "/admin/cashback-orders/{$order->id}",
            '/admin/withdrawals',
            "/admin/withdrawals/{$withdrawal->id}",
            '/admin/wallet-transactions',
            "/admin/wallet-transactions/{$tx->id}",
            '/admin/import-batches',
            "/admin/import-batches/{$batch->id}",
        ];

        $this->get('/admin')->assertRedirect('/admin/login');

        foreach ($urls as $url) {
            $this->actingAs($this->member, 'admin')
                ->get($url)
                ->assertForbidden();
        }
    }

    public function test_admin_can_access_dashboard_all_pages_resources_and_vietqr_withdrawal_view(): void
    {
        $account = AffiliateAccount::create([
            'name' => 'Main Shopee Aff',
            'affiliate_id' => '17312345678',
            'is_active' => true,
        ]);

        $link = ConvertedLink::create([
            'user_id' => $this->member->id,
            'affiliate_account_id' => $account->id,
            'affiliate_id' => '17312345678',
            'country' => 'vn',
            'shop_id' => '100',
            'item_id' => '200',
            'raw_input' => 'https://shopee.vn/product/100/200',
            'clean_landing_url' => 'https://shopee.vn/product/100/200',
            'affiliate_link' => 'https://s.shopee.vn/an_redir?origin_link=https%3A%2F%2Fshopee.vn%2Fproduct%2F100%2F200&affiliate_id=17312345678',
            'sub_id' => "u{$this->member->id}-cb-web",
            'source' => ConvertedLink::SOURCE_WEB,
            'cashback_rate_snapshot' => 70,
            'was_short_link' => false,
        ]);

        $batch = ImportBatch::create([
            'filename' => 'shopee_2026_12.csv',
            'uploaded_by' => $this->admin->id,
            'total_rows' => 2,
            'inserted_rows' => 2,
            'updated_rows' => 0,
            'cancelled_rows' => 0,
            'clawback_rows' => 1,
            'skipped_rows' => 0,
            'total_delta_vnd' => 14000,
            'summary_json' => [
                'detected_columns' => ['order_id' => 'Order ID', 'net_commission_vnd' => 'Net Commission'],
                'errors' => [],
            ],
        ]);

        $order = CashbackOrder::create([
            'unique_item_key' => 'ORD-200-1',
            'user_id' => $this->member->id,
            'converted_link_id' => $link->id,
            'import_batch_id' => $batch->id,
            'order_id' => 'ORD200',
            'item_id' => '200',
            'item_name' => 'Bàn phím cơ không dây',
            'shopee_status' => 'Completed',
            'payout_status' => CashbackOrder::PAYOUT_READY,
            'order_amount_vnd' => 500000,
            'net_commission_vnd' => 50000,
            'cashback_rate_percent' => 70,
            'cashback_amount_vnd' => 35000,
            'unlocked_amount_vnd' => 5000,
            'has_clawback' => true,
            'ordered_at' => now(),
        ]);

        $withdrawal = app(WalletService::class)->createWithdrawal($this->member, 60000);
        $tx = WalletTransaction::query()->firstOrFail();

        $this->actingAsVerifiedAdmin($this->admin)->get('/admin')
            ->assertOk()
            ->assertSee('data-admin-widget-skeleton="dashboard-stats"', false)
            ->assertSee('Đơn có truy thu')
            ->assertSee('/admin/withdrawals')
            ->assertDontSee('FilamentInfoWidget');

        Livewire::actingAs($this->admin, 'admin')
            ->test(DashboardStatsOverview::class)
            ->assertSee('Lệnh rút chờ duyệt')
            ->assertSee('1 lệnh')
            ->assertSee('1 sản phẩm')
            ->assertSee('60.000đ')
            ->assertSee('30.000đ');

        $adminUrls = [
            '/admin/manage-settings',
            '/admin/import-shopee-report',
            '/admin/addlivetag-tools',
            '/admin/analytics',
            '/admin/privacy-requests',
            '/admin/seo-center',
            '/admin/affiliate-accounts',
            '/admin/converted-links',
            "/admin/converted-links/{$link->id}",
            '/admin/users',
            "/admin/users/{$this->member->id}/edit",
            '/admin/cashback-orders',
            "/admin/cashback-orders/{$order->id}",
            '/admin/withdrawals',
            '/admin/wallet-transactions',
            "/admin/wallet-transactions/{$tx->id}",
            '/admin/import-batches',
            "/admin/import-batches/{$batch->id}",
        ];

        foreach ($adminUrls as $url) {
            $this->actingAsVerifiedAdmin($this->admin)->get($url)->assertOk();
        }

        // Withdrawal view page MUST render live VietQR URL & transfer details
        $expectedQrUrl = $withdrawal->vietQrUrl('compact2');
        $this->assertNotNull($expectedQrUrl);
        $this->assertStringStartsWith('data:image/svg+xml;base64,', $expectedQrUrl);

        $this->actingAsVerifiedAdmin($this->admin)
            ->get("/admin/withdrawals/{$withdrawal->id}")
            ->assertOk()
            ->assertSee('data:image/svg+xml;base64,')->assertDontSee('https://img.vietqr.io/image/')
            ->assertSee($withdrawal->transfer_code)
            ->assertSee('0123456789')
            ->assertSee('NGUYEN VAN A');

        // Verify read-only contracts on audit resources
        $this->assertFalse(ConvertedLinkResource::canCreate());
        $this->assertFalse(ConvertedLinkResource::canEdit($link));
        $this->assertFalse(ConvertedLinkResource::canDelete($link));
        $this->assertFalse(ConvertedLinkResource::canDeleteAny());
        $this->assertFalse(WalletTransactionResource::canCreate());
        $this->assertFalse(WalletTransactionResource::canEdit($tx));
        $this->assertFalse(WalletTransactionResource::canDelete($tx));
        $this->assertFalse(ImportBatchResource::canCreate());
        $this->assertFalse(ImportBatchResource::canEdit($batch));
        $this->assertFalse(ImportBatchResource::canDelete($batch));
        $this->assertFalse(CashbackOrderResource::canCreate());
        $this->assertFalse(CashbackOrderResource::canEdit($order));
        $this->assertFalse(WithdrawalResource::canCreate());
        $this->assertFalse(WithdrawalResource::canEdit($withdrawal));
    }

    public function test_privacy_request_table_can_be_searched_by_reference_and_filtered_by_status(): void
    {
        $received = PrivacyRequest::create([
            'reference' => '11111111-1111-4111-8111-111111111111',
            'user_id' => $this->member->id,
            'kind' => 'access',
            'status' => 'received',
            'message' => 'Please provide a copy of my data.',
            'response_due_at' => now()->addDays(2),
        ]);

        $reviewing = PrivacyRequest::create([
            'reference' => '22222222-2222-4222-8222-222222222222',
            'user_id' => $this->member->id,
            'kind' => 'correct',
            'status' => 'reviewing',
            'message' => 'Please correct my account details.',
            'response_due_at' => now()->addDays(2),
        ]);

        Livewire::actingAs($this->admin, 'admin')
            ->test(ManagePrivacyRequests::class)
            ->assertOk()
            ->assertCanSeeTableRecords([$received, $reviewing])
            ->filterTable('status', 'received')
            ->assertCanSeeTableRecords([$received])
            ->assertCanNotSeeTableRecords([$reviewing]);

        Livewire::actingAs($this->admin, 'admin')
            ->test(ManagePrivacyRequests::class)
            ->searchTable($reviewing->reference)
            ->assertCanSeeTableRecords([$reviewing])
            ->assertCanNotSeeTableRecords([$received]);
    }

    public function test_manage_settings_page_persists_changes_to_app_settings(): void
    {
        foreach ([
            'general' => ['brand_name' => 'HoanTienPro', 'brand_slogan' => 'Hoàn tiền siêu nhanh 24/7', 'support_url' => 'https://t.me/hoantienpro_support'],
            'telegram' => ['telegram_bot_username' => '@HoanTienProBot'],
            'cashback' => ['default_cashback_rate' => 75, 'auto_unlock_completed' => true],
            'withdrawals' => [
                'first_withdrawal_min_vnd' => 60000, 'subsequent_withdrawal_min_vnd' => 15000,
                'withdrawal_fee_vnd' => 1100,
            ],
        ] as $section => $data) {
            Livewire::actingAs($this->admin, 'admin')
                ->test(ManageSettings::class, ['section' => $section])
                ->fillForm($data)
                ->callAction('confirmSettings', arguments: ['operation' => 'save'], data: ['confirmation_password' => 'password'])
                ->assertHasNoFormErrors()
                ->assertHasNoActionErrors()
                ->assertNotified();
        }

        $fresh = AppSetting::current(fresh: true);
        $this->assertSame('HoanTienPro', $fresh->brand_name);
        $this->assertSame('Hoàn tiền siêu nhanh 24/7', $fresh->brand_slogan);
        $this->assertSame('https://t.me/hoantienpro_support', $fresh->support_url);
        $this->assertSame('HoanTienProBot', $fresh->telegram_bot_username);
        $this->assertSame(75, $fresh->default_cashback_rate);
        $this->assertTrue($fresh->auto_unlock_completed);
        $this->assertSame(60000, $fresh->first_withdrawal_min_vnd);
        $this->assertSame(15000, $fresh->subsequent_withdrawal_min_vnd);
        $this->assertSame(1100, $fresh->withdrawal_fee_vnd);
        $this->assertSame(AppSetting::DEFAULT_TRANSFER_PREFIX, $fresh->bank_transfer_prefix);
    }

    public function test_user_resource_prevents_direct_balance_edit_and_adjusts_via_wallet_service(): void
    {
        Livewire::actingAs($this->admin, 'admin')
            ->test(EditUser::class, ['record' => $this->member->getKey()])
            ->assertFormFieldExists('custom_cashback_rate')
            ->assertFormFieldExists('withdrawal_locked')
            ->assertFormFieldExists('is_admin')
            ->assertFormFieldDoesNotExist('pending_balance')
            ->assertFormFieldDoesNotExist('available_balance')
            ->fillForm([
                'custom_cashback_rate' => 85,
                'withdrawal_locked' => true,
                'confirmation_password' => 'password',
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->member->refresh();
        $this->assertSame(85, $this->member->custom_cashback_rate);
        $this->assertTrue($this->member->withdrawal_locked);

        $userAudit = AdminAuditLog::query()
            ->where('action', 'user.updated')
            ->where('subject_id', $this->member->id)
            ->sole();
        $this->assertSame($this->admin->id, $userAudit->admin_id);
        $this->assertSame(['custom_cashback_rate' => null, 'withdrawal_locked' => false], $userAudit->old_values_json);
        $this->assertSame(['custom_cashback_rate' => 85, 'withdrawal_locked' => true], $userAudit->new_values_json);

        Livewire::actingAs($this->admin, 'admin')
            ->test(ListUsers::class)
            ->callAction(TestAction::make('adjustWallet')->table($this->member), data: [
                'confirmation_password' => 'password',
                'bucket' => WalletTransaction::BUCKET_AVAILABLE,
                'amount_vnd' => 25000,
                'note' => 'Bù thưởng sự kiện 12.12',
            ])
            ->assertHasNoActionErrors()
            ->assertNotified();

        $this->member->refresh();
        $this->assertSame(145000, $this->member->available_balance);
        $this->assertDatabaseHas('wallet_transactions', [
            'user_id' => $this->member->id,
            'type' => WalletTransaction::TYPE_ADMIN_ADJUST,
            'balance_bucket' => WalletTransaction::BUCKET_AVAILABLE,
            'amount_vnd' => 25000,
            'balance_before' => 120000,
            'balance_after' => 145000,
            'note' => 'Bù thưởng sự kiện 12.12',
            'created_by' => $this->admin->id,
        ]);
    }

    public function test_withdrawal_resource_approve_and_reject_actions_work_via_wallet_service(): void
    {
        $walletService = app(WalletService::class);

        // 1. Test Approve on ViewWithdrawal
        $w1 = $walletService->createWithdrawal($this->member, 50000);
        $this->assertSame(70000, $this->member->fresh()->available_balance);

        Livewire::actingAs($this->admin, 'admin')
            ->test(ViewWithdrawal::class, ['record' => $w1->getKey()])
            ->callAction('approve', data: ['confirmation_password' => 'incorrect-password'])
            ->assertHasActionErrors(['confirmation_password' => 'current_password']);
        $this->assertSame(Withdrawal::STATUS_PENDING, $w1->fresh()->status);

        Livewire::actingAs($this->admin, 'admin')
            ->test(ViewWithdrawal::class, ['record' => $w1->getKey()])
            ->callAction('approve', data: [
                'confirmation_password' => 'password',
                'admin_note' => 'Đã CK VCB mã FT999',
            ])
            ->assertHasNoActionErrors()
            ->assertNotified();

        $w1->refresh();
        $this->assertSame(Withdrawal::STATUS_PAID, $w1->status);
        $this->assertSame($this->admin->id, $w1->processed_by);
        $this->assertSame('Đã CK VCB mã FT999', $w1->admin_note);
        $this->assertNotNull($w1->processed_at);

        $w1Audit = AdminAuditLog::query()
            ->where('action', 'withdrawal.approved')
            ->where('subject_id', $w1->id)
            ->sole();
        $this->assertSame($this->admin->id, $w1Audit->admin_id);
        $this->assertSame(['status' => Withdrawal::STATUS_PENDING], $w1Audit->old_values_json);
        $this->assertSame(Withdrawal::STATUS_PAID, $w1Audit->new_values_json['status'] ?? null);
        $this->assertSame('Đã CK VCB mã FT999', $w1Audit->reason);

        // 2. Test Reject & Refund on ViewWithdrawal (subsequent withdrawal >= 10,000đ)
        $w2 = $walletService->createWithdrawal($this->member, 20000);
        $this->assertSame(50000, $this->member->fresh()->available_balance);

        Livewire::actingAs($this->admin, 'admin')
            ->test(ViewWithdrawal::class, ['record' => $w2->getKey()])
            ->callAction('reject', data: [
                'confirmation_password' => 'password',
                'reason' => 'Sai số tài khoản ngân hàng',
            ])
            ->assertHasNoActionErrors()
            ->assertNotified();

        $w2->refresh();
        $this->assertSame(Withdrawal::STATUS_REJECTED, $w2->status);
        $this->assertSame('Sai số tài khoản ngân hàng', $w2->admin_note);
        $this->assertSame(70000, $this->member->fresh()->available_balance);
        $this->assertDatabaseHas('wallet_transactions', [
            'user_id' => $this->member->id,
            'type' => WalletTransaction::TYPE_WITHDRAWAL_REFUND,
            'amount_vnd' => 20000,
        ]);

        $w2Audit = AdminAuditLog::query()
            ->where('action', 'withdrawal.rejected')
            ->where('subject_id', $w2->id)
            ->sole();
        $this->assertSame($this->admin->id, $w2Audit->admin_id);
        $this->assertSame(['status' => Withdrawal::STATUS_PENDING], $w2Audit->old_values_json);
        $this->assertSame(Withdrawal::STATUS_REJECTED, $w2Audit->new_values_json['status'] ?? null);
        $this->assertSame('Sai số tài khoản ngân hàng', $w2Audit->reason);

        // 3. Test quick VietQR & Approve action on ListWithdrawals table (must write exactly 1 audit entry, no duplicate)
        $w3 = $walletService->createWithdrawal($this->member, 15000);

        Livewire::actingAs($this->admin, 'admin')
            ->test(ListWithdrawals::class)
            ->callAction(TestAction::make('vietqrApprove')->table($w3), data: [
                'confirmation_password' => 'password',
                'admin_note' => 'Quét VietQR OK',
            ])
            ->assertHasNoActionErrors()
            ->assertNotified();

        $this->assertSame(Withdrawal::STATUS_PAID, $w3->fresh()->status);

        $w3Audit = AdminAuditLog::query()
            ->where('action', 'withdrawal.approved')
            ->where('subject_id', $w3->id)
            ->sole();
        $this->assertSame('Quét VietQR OK', $w3Audit->reason);

        // 4. Test Reject action on ListWithdrawals table (must write exactly 1 audit entry, no duplicate)
        $w4 = $walletService->createWithdrawal($this->member, 10000);

        Livewire::actingAs($this->admin, 'admin')
            ->test(ListWithdrawals::class)
            ->callAction(TestAction::make('reject')->table($w4), data: [
                'confirmation_password' => 'password',
                'reason' => 'Từ chối từ bảng danh sách',
            ])
            ->assertHasNoActionErrors()
            ->assertNotified();

        $this->assertSame(Withdrawal::STATUS_REJECTED, $w4->fresh()->status);

        $w4Audit = AdminAuditLog::query()
            ->where('action', 'withdrawal.rejected')
            ->where('subject_id', $w4->id)
            ->sole();
        $this->assertSame('Từ chối từ bảng danh sách', $w4Audit->reason);
    }

    public function test_edit_user_caps_custom_cashback_rate_by_platform_margin_and_audits_sensitive_and_bank_changes(): void
    {
        // Default min_platform_margin_percent = 15% => max custom_cashback_rate = 85%.
        Livewire::actingAs($this->admin, 'admin')
            ->test(EditUser::class, ['record' => $this->member->getKey()])
            ->fillForm([
                'custom_cashback_rate' => 86,
                'confirmation_password' => 'password',
            ])
            ->call('save')
            ->assertHasFormErrors(['custom_cashback_rate' => 'max']);

        $this->assertNull($this->member->fresh()->custom_cashback_rate);
        $this->assertSame(0, AdminAuditLog::query()->where('action', 'user.updated')->count());

        // Raise min_platform_margin_percent to 25% => dynamic cap becomes 75%.
        AppSetting::current(fresh: true)->applySectionPayload('margin_guardrails', [
            'min_platform_margin_percent' => 25,
        ]);

        Livewire::actingAs($this->admin, 'admin')
            ->test(EditUser::class, ['record' => $this->member->getKey()])
            ->fillForm([
                'custom_cashback_rate' => 76,
                'confirmation_password' => 'password',
            ])
            ->call('save')
            ->assertHasFormErrors(['custom_cashback_rate' => 'max']);

        Livewire::actingAs($this->admin, 'admin')
            ->test(EditUser::class, ['record' => $this->member->getKey()])
            ->fillForm([
                'custom_cashback_rate' => 75,
                'is_admin' => true,
                'withdrawal_locked' => true,
                'confirmation_password' => 'password',
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->member->refresh();
        $this->assertSame(75, $this->member->custom_cashback_rate);
        $this->assertTrue($this->member->is_admin);
        $this->assertTrue($this->member->withdrawal_locked);

        $audit = AdminAuditLog::query()
            ->where('action', 'user.updated')
            ->where('subject_id', $this->member->id)
            ->sole();
        $this->assertSame([
            'is_admin' => false,
            'custom_cashback_rate' => null,
            'withdrawal_locked' => false,
        ], $audit->old_values_json);
        $this->assertSame([
            'is_admin' => true,
            'custom_cashback_rate' => 75,
            'withdrawal_locked' => true,
        ], $audit->new_values_json);

        // Editing a non-sensitive attribute alone must not emit an extra user.updated audit row.
        Livewire::actingAs($this->admin, 'admin')
            ->test(EditUser::class, ['record' => $this->member->getKey()])
            ->fillForm([
                'name' => 'Nguyen Van A Updated',
                'confirmation_password' => 'password',
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame(1, AdminAuditLog::query()->where('action', 'user.updated')->count());

        // Server-side guard in EditUser::handleRecordUpdate() blocks rate > 75% and flags bank collision + audits bank change.
        $this->actingAs($this->admin, 'admin');

        $editPage = new class extends EditUser
        {
            /**
             * @param  array<string, mixed>  $data
             */
            public function invokeHandleRecordUpdate(Model $record, array $data): Model
            {
                return $this->handleRecordUpdate($record, $data);
            }
        };

        try {
            $editPage->invokeHandleRecordUpdate($this->member->fresh(), [
                'custom_cashback_rate' => 80,
            ]);
            $this->fail('Expected ValidationException when custom_cashback_rate breaches platform margin floor.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('data.custom_cashback_rate', $exception->errors());
        }

        $referrer = User::factory()->create([
            'bank_code' => 'MB',
            'bank_account_number' => '9988776655',
            'bank_account_name' => 'NGUYEN REFERRER',
        ]);
        $this->member->forceFill(['referred_by_user_id' => $referrer->id])->save();

        $referral = Referral::query()->create([
            'referrer_id' => $referrer->id,
            'referred_user_id' => $this->member->id,
            'referral_code_used' => $referrer->referral_code,
            'source' => 'web',
            'status' => Referral::STATUS_REGISTERED,
            'fraud_status' => Referral::FRAUD_CLEAN,
        ]);

        $editPage->invokeHandleRecordUpdate($this->member->fresh(), [
            'bank_code' => 'MB',
            'bank_account_number' => '9988776655',
            'bank_account_name' => 'NGUYEN VAN A',
        ]);

        $referral->refresh();
        $this->assertSame(Referral::FRAUD_FLAGGED, $referral->fraud_status);
        $this->assertContains('same_bank_account', $referral->risk_flags_json ?? []);

        $bankAudit = AdminAuditLog::query()
            ->where('action', 'user.updated')
            ->where('subject_id', $this->member->id)
            ->latest('id')
            ->firstOrFail();
        $this->assertSame('VCB', $bankAudit->old_values_json['bank_code'] ?? null);
        $this->assertSame('MB', $bankAudit->new_values_json['bank_code'] ?? null);
        $this->assertSame('[REDACTED]', $bankAudit->old_values_json['bank_account_number'] ?? null);
        $this->assertSame('[REDACTED]', $bankAudit->new_values_json['bank_account_number'] ?? null);
    }

    public function test_cashback_order_resource_unlock_record_and_bulk_actions(): void
    {
        $order1 = CashbackOrder::create([
            'unique_item_key' => 'ORD-UNLOCK-1',
            'user_id' => $this->member->id,
            'order_id' => 'ORDUNLOCK1',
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

        $order2 = CashbackOrder::create([
            'unique_item_key' => 'ORD-UNLOCK-2',
            'user_id' => $this->member->id,
            'order_id' => 'ORDUNLOCK2',
            'item_id' => '102',
            'item_name' => 'Chuột không dây',
            'shopee_status' => 'Completed',
            'payout_status' => CashbackOrder::PAYOUT_READY,
            'commission_certainty' => CashbackOrder::CERTAINTY_CONFIRMED,
            'order_amount_vnd' => 200000,
            'net_commission_vnd' => 20000,
            'cashback_rate_percent' => 70,
            'cashback_amount_vnd' => 14000,
            'unlocked_amount_vnd' => 0,
            'has_clawback' => false,
        ]);

        // Verified session (login proof) is required for the grace proof
        // written by the single unlock below to be honoured by the bulk leg.
        $this->actingAsVerifiedAdmin($this->admin);

        Livewire::actingAs($this->admin, 'admin')
            ->test(ViewCashbackOrder::class, ['record' => $order1->getKey()])
            ->callAction('unlockOrder', data: ['confirmation_password' => 'password'])
            ->assertNotified();

        $this->assertSame(CashbackOrder::PAYOUT_UNLOCKED, $order1->fresh()->payout_status);
        $this->assertSame(23000, $this->member->fresh()->pending_balance);
        $this->assertSame(127000, $this->member->fresh()->available_balance);

        // Bulk unlock now rides on the grace proof written by the single
        // unlock above, so no password is submitted here.
        Livewire::actingAs($this->admin, 'admin')
            ->test(ListCashbackOrders::class)
            ->selectTableRecords([$order2->getKey()])
            ->callAction(TestAction::make('unlockOrders')->table()->bulk())
            ->assertNotified();

        $this->assertSame(CashbackOrder::PAYOUT_UNLOCKED, $order2->fresh()->payout_status);
        $this->assertSame(9000, $this->member->fresh()->pending_balance);
        $this->assertSame(141000, $this->member->fresh()->available_balance);
    }

    public function test_import_shopee_report_page_dry_run_then_commit_workflow(): void
    {
        $this->actingAsVerifiedAdmin($this->admin);

        Storage::fake('local');

        $csvContent = implode("\n", [
            'Order ID,Item ID,Item Name,Order Status,Purchase Value,Net Affiliate Commission,Sub_id1',
            "SP261210001,99001,Sạc dự phòng 20000mAh,Pending,300000,30000,{$this->member->attribution_code}",
            "SP261210002,99002,Cáp sạc Type-C,Completed,100000,10000,{$this->member->attribution_code}",
        ]);

        $file = UploadedFile::fake()->createWithContent('shopee_report.csv', $csvContent);

        $component = Livewire::actingAs($this->admin, 'admin')
            ->test(ImportShopeeReport::class)
            ->set('data.report_file', $file)
            ->call('runDryRun')
            ->assertNotified();

        // Dry-run MUST NOT write to DB
        $this->assertSame(0, ImportBatch::count());
        $this->assertSame(0, CashbackOrder::count());

        $preview = $component->get('preview');
        $this->assertIsArray($preview);
        $this->assertSame(2, $preview['total_rows']);
        $this->assertSame(2, $preview['inserted_rows']);
        $this->assertSame(28000, $preview['total_delta_vnd']); // floor(30000*0.7) + floor(10000*0.7) = 21000 + 7000
        $this->assertTrue($component->instance()->canCommit());

        $stagedPath = $component->get('stagedRelativePath');
        $this->assertNotNull($stagedPath);
        Storage::disk('local')->assertExists($stagedPath);

        // Step 2: Commit into DB
        $component->callAction('commitImport', data: ['confirmation_password' => 'password'])
            ->assertHasNoActionErrors()
            ->assertNotified();

        $this->assertSame(1, ImportBatch::count());
        $this->assertSame(2, CashbackOrder::count());
        $this->assertSame(51000, $this->member->fresh()->pending_balance); // 30000 + 21000
        $this->assertSame(127000, $this->member->fresh()->available_balance); // 120000 + 7000 completed auto-unlocked
        $this->assertNull($component->get('preview'));
        Storage::disk('local')->assertMissing($stagedPath);
    }
}
