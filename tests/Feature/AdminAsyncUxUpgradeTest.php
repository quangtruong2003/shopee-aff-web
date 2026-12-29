<?php

namespace Tests\Feature;

use App\Filament\Pages\AddLiveTagTools;
use App\Filament\Pages\Analytics;
use App\Filament\Pages\ImportShopeeReport;
use App\Filament\Pages\SeoCenter;
use App\Filament\Resources\LegalDocuments\Pages\ManageLegalDocuments;
use App\Filament\Resources\PrivacyRequests\Pages\ManagePrivacyRequests;
use App\Filament\Resources\SeoMetadata\Pages\ManageSeoMetadata;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Filament\Resources\Withdrawals\Pages\ListWithdrawals;
use App\Models\AppSetting;
use App\Models\CashbackOrder;
use App\Models\LegalDocument;
use App\Models\PrivacyRequest;
use App\Models\SeoMetadata;
use App\Models\User;
use App\Models\Withdrawal;
use App\Services\AddLiveTagConversionSyncService;
use App\Services\AdminNavigationBadgeService;
use App\Services\GoogleSeoReporting;
use App\Services\SeoHealthMonitor;
use Carbon\CarbonImmutable;
use Filament\Actions\Testing\TestAction;
use Filament\Notifications\Notification;
use Filament\Notifications\NotificationMailbox;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Mockery;
use Tests\TestCase;

class AdminAsyncUxUpgradeTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $member;

    protected function setUp(): void
    {
        parent::setUp();

        AppSetting::current(fresh: true);

        $this->admin = User::factory()->create([
            'name' => 'Admin QA',
            'email' => 'admin-qa@example.test',
            'referral_code' => 'QAADMNX8',
            'is_admin' => true,
        ]);

        $this->member = User::factory()->create([
            'name' => 'Tran Thi B',
            'email' => 'member-b@example.test',
            'referral_code' => 'QAMEMBER',
            'is_admin' => false,
            'available_balance' => 250000,
            'bank_code' => 'VCB',
            'bank_account_number' => '9876543210',
            'bank_account_name' => 'TRAN THI B',
        ]);
    }

    public function test_record_search_rejects_non_digit_numeric_strings_and_populates_withdrawal_subtitle(): void
    {
        $withdrawal = Withdrawal::create([
            'user_id' => $this->member->id,
            'idempotency_key' => (string) Str::uuid(),
            'amount_vnd' => 150000,
            'fee_vnd' => 0,
            'net_amount_vnd' => 150000,
            'bank_code' => 'VCB',
            'bank_account_number' => '9876543210',
            'bank_account_name' => 'TRAN THI B',
            'transfer_code' => 'SBW-SUB99',
            'status' => Withdrawal::STATUS_PENDING,
        ]);

        foreach (['1e5', '-1', '1.5', '+1'] as $malformed) {
            $this->actingAsVerifiedAdmin($this->admin)
                ->postJson(route('filament.admin.palette.search'), ['query' => $malformed])
                ->assertOk()
                ->assertHeader('Cache-Control', 'no-store, private')
                ->assertJsonPath('results', []);
        }

        $response = $this->actingAsVerifiedAdmin($this->admin)
            ->postJson(route('filament.admin.palette.search'), ['query' => 'SBW-SUB'])
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private');

        $withdrawals = array_values(array_filter(
            $response->json('results'),
            fn (array $item): bool => ($item['type'] ?? null) === 'withdrawal',
        ));

        $this->assertCount(1, $withdrawals);
        $this->assertSame($withdrawal->id, $withdrawals[0]['id']);
        $this->assertSame('Tran Thi B · 150.000đ', $withdrawals[0]['subtitle']);
    }

    public function test_navigation_badge_service_caches_tab_counts_and_flushes_on_mutations(): void
    {
        $this->freezeTime();
        AdminNavigationBadgeService::flush();

        CashbackOrder::create([
            'unique_item_key' => 'tab-pending-1',
            'user_id' => $this->member->id,
            'order_id' => 'TAB-P1',
            'item_id' => '1',
            'shopee_status' => 'Pending',
            'payout_status' => CashbackOrder::PAYOUT_PENDING,
        ]);
        CashbackOrder::create([
            'unique_item_key' => 'tab-ready-1',
            'user_id' => $this->member->id,
            'order_id' => 'TAB-R1',
            'item_id' => '2',
            'shopee_status' => 'Completed',
            'payout_status' => CashbackOrder::PAYOUT_READY,
        ]);
        CashbackOrder::create([
            'unique_item_key' => 'tab-unlocked-1',
            'user_id' => $this->member->id,
            'order_id' => 'TAB-U1',
            'item_id' => '3',
            'shopee_status' => 'Completed',
            'payout_status' => CashbackOrder::PAYOUT_UNLOCKED,
        ]);
        CashbackOrder::create([
            'unique_item_key' => 'tab-review-clawback',
            'user_id' => null,
            'order_id' => 'TAB-RC1',
            'item_id' => '4',
            'shopee_status' => 'Completed',
            'payout_status' => CashbackOrder::PAYOUT_CLAWBACK,
            'attribution_review' => true,
            'has_clawback' => true,
        ]);

        Withdrawal::create([
            'user_id' => $this->member->id,
            'idempotency_key' => (string) Str::uuid(),
            'amount_vnd' => 50000,
            'fee_vnd' => 0,
            'net_amount_vnd' => 50000,
            'bank_code' => 'VCB',
            'bank_account_number' => '9876543210',
            'bank_account_name' => 'TRAN THI B',
            'transfer_code' => 'WD-P1',
            'status' => Withdrawal::STATUS_PENDING,
        ]);
        Withdrawal::create([
            'user_id' => $this->member->id,
            'idempotency_key' => (string) Str::uuid(),
            'amount_vnd' => 60000,
            'fee_vnd' => 0,
            'net_amount_vnd' => 60000,
            'bank_code' => 'VCB',
            'bank_account_number' => '9876543210',
            'bank_account_name' => 'TRAN THI B',
            'transfer_code' => 'WD-D1',
            'status' => Withdrawal::STATUS_PAID,
        ]);
        Withdrawal::create([
            'user_id' => $this->member->id,
            'idempotency_key' => (string) Str::uuid(),
            'amount_vnd' => 70000,
            'fee_vnd' => 0,
            'net_amount_vnd' => 70000,
            'bank_code' => 'VCB',
            'bank_account_number' => '9876543210',
            'bank_account_name' => 'TRAN THI B',
            'transfer_code' => 'WD-X1',
            'status' => Withdrawal::STATUS_REJECTED,
        ]);

        PrivacyRequest::create([
            'reference' => (string) Str::uuid(),
            'user_id' => $this->member->id,
            'kind' => 'access',
            'status' => 'received',
            'message' => 'Overdue open',
            'response_due_at' => now()->subHour(),
        ]);
        PrivacyRequest::create([
            'reference' => (string) Str::uuid(),
            'user_id' => $this->member->id,
            'kind' => 'correct',
            'status' => 'reviewing',
            'message' => 'On-time open',
            'response_due_at' => now()->addDay(),
        ]);
        PrivacyRequest::create([
            'reference' => (string) Str::uuid(),
            'user_id' => $this->member->id,
            'kind' => 'erase',
            'status' => 'closed',
            'message' => 'Closed req',
            'response_due_at' => now()->subDay(),
            'closed_at' => now()->subHour(),
        ]);

        $this->assertSame([
            'all' => 4,
            'pending' => 1,
            'ready' => 1,
            'confirmed' => 1,
            'review' => 1,
            'clawback' => 1,
            'unattributed' => 1,
        ], AdminNavigationBadgeService::cashbackOrderTabCounts());

        $this->assertSame([
            'all' => 3,
            'pending' => 1,
            'paid' => 1,
            'rejected' => 1,
        ], AdminNavigationBadgeService::withdrawalTabCounts());

        $this->assertSame([
            'all' => 3,
            'open' => 2,
            'overdue' => 1,
            'closed' => 1,
        ], AdminNavigationBadgeService::privacyRequestTabCounts());

        // Memoized reads execute zero queries.
        DB::flushQueryLog();
        DB::enableQueryLog();
        AdminNavigationBadgeService::cashbackOrderTabCounts();
        AdminNavigationBadgeService::withdrawalTabCounts();
        AdminNavigationBadgeService::privacyRequestTabCounts();
        $this->assertCount(0, DB::getQueryLog());
        DB::disableQueryLog();

        // Explicit flush + new record refreshes counts.
        Withdrawal::create([
            'user_id' => $this->member->id,
            'idempotency_key' => (string) Str::uuid(),
            'amount_vnd' => 80000,
            'fee_vnd' => 0,
            'net_amount_vnd' => 80000,
            'bank_code' => 'VCB',
            'bank_account_number' => '9876543210',
            'bank_account_name' => 'TRAN THI B',
            'transfer_code' => 'WD-P2',
            'status' => Withdrawal::STATUS_PENDING,
        ]);
        AdminNavigationBadgeService::flush();

        $this->assertSame(2, AdminNavigationBadgeService::withdrawalTabCounts()['pending']);
        $this->assertSame(4, AdminNavigationBadgeService::withdrawalTabCounts()['all']);
    }

    public function test_list_withdrawals_resets_active_tab_when_status_filter_conflicts_with_pending_tab(): void
    {
        $pending = Withdrawal::create([
            'user_id' => $this->member->id,
            'idempotency_key' => (string) Str::uuid(),
            'amount_vnd' => 50000,
            'fee_vnd' => 0,
            'net_amount_vnd' => 50000,
            'bank_code' => 'VCB',
            'bank_account_number' => '9876543210',
            'bank_account_name' => 'TRAN THI B',
            'transfer_code' => 'SBW-PEND1',
            'status' => Withdrawal::STATUS_PENDING,
        ]);
        $paid = Withdrawal::create([
            'user_id' => $this->member->id,
            'idempotency_key' => (string) Str::uuid(),
            'amount_vnd' => 60000,
            'fee_vnd' => 0,
            'net_amount_vnd' => 60000,
            'bank_code' => 'VCB',
            'bank_account_number' => '9876543210',
            'bank_account_name' => 'TRAN THI B',
            'transfer_code' => 'SBW-PAID1',
            'status' => Withdrawal::STATUS_PAID,
        ]);

        Livewire::actingAs($this->admin, 'admin')
            ->test(ListWithdrawals::class)
            ->assertSet('activeTab', 'pending')
            ->assertCanSeeTableRecords([$pending])
            ->assertCanNotSeeTableRecords([$paid])
            ->filterTable('status', Withdrawal::STATUS_PAID)
            ->assertSet('activeTab', 'all')
            ->assertCanSeeTableRecords([$paid])
            ->assertCanNotSeeTableRecords([$pending]);
    }

    public function test_users_table_searches_by_u_prefix_case_insensitively(): void
    {
        $other = User::factory()->create([
            'name' => 'Le Van C',
            'email' => 'other-c@example.test',
            'referral_code' => 'QACR7XYZ',
            'is_admin' => false,
        ]);

        Livewire::actingAs($this->admin, 'admin')
            ->test(ListUsers::class)
            ->searchTable("u{$this->member->id}")
            ->assertCanSeeTableRecords([$this->member])
            ->assertCanNotSeeTableRecords([$other, $this->admin])
            ->searchTable("U{$this->member->id}")
            ->assertCanSeeTableRecords([$this->member])
            ->assertCanNotSeeTableRecords([$other, $this->admin]);
    }

    public function test_seo_metadata_noindex_toggle_updates_database_and_respects_authorization(): void
    {
        $meta = SeoMetadata::create([
            'route_name' => 'seo.about',
            'title' => 'Giới thiệu',
            'description' => 'Mô tả giới thiệu',
            'noindex' => false,
        ]);

        Livewire::actingAs($this->admin, 'admin')
            ->test(ManageSeoMetadata::class)
            ->call('updateTableColumnState', 'noindex', (string) $meta->getKey(), true)
            ->assertNotified();

        $this->assertTrue((bool) $meta->fresh()->noindex);

        // When policy denies update on SeoMetadata, toggle must not mutate DB.
        Gate::before(fn (?User $user, string $ability, array $arguments): ?bool => $ability === 'update'
            && ($arguments[0] ?? null) instanceof SeoMetadata ? false : null);

        Livewire::actingAs($this->admin, 'admin')
            ->test(ManageSeoMetadata::class)
            ->call('updateTableColumnState', 'noindex', (string) $meta->getKey(), false);

        $this->assertTrue((bool) $meta->fresh()->noindex);
    }

    public function test_privacy_request_tabs_filter_accurately_and_error_paths_halt_cleanly(): void
    {
        $overdue = PrivacyRequest::create([
            'reference' => '11111111-1111-4111-8111-000000000001',
            'user_id' => $this->member->id,
            'kind' => 'access',
            'status' => 'received',
            'message' => 'Overdue open request',
            'response_due_at' => now()->subDay(),
        ]);
        $open = PrivacyRequest::create([
            'reference' => '22222222-2222-4222-8222-000000000002',
            'user_id' => $this->member->id,
            'kind' => 'correct',
            'status' => 'reviewing',
            'message' => 'Active open request',
            'response_due_at' => now()->addDays(2),
        ]);
        $closed = PrivacyRequest::create([
            'reference' => '33333333-3333-4333-8333-000000000003',
            'user_id' => $this->member->id,
            'kind' => 'erase',
            'status' => 'closed',
            'message' => 'Already closed',
            'response_due_at' => now()->subDays(3),
            'closed_at' => now()->subDay(),
        ]);

        Livewire::actingAs($this->admin, 'admin')
            ->test(ManagePrivacyRequests::class)
            ->assertSet('activeTab', 'all')
            ->assertCanSeeTableRecords([$overdue, $open, $closed])
            ->set('activeTab', 'open')
            ->assertCanSeeTableRecords([$overdue, $open])
            ->assertCanNotSeeTableRecords([$closed])
            ->set('activeTab', 'overdue')
            ->assertCanSeeTableRecords([$overdue])
            ->assertCanNotSeeTableRecords([$open, $closed])
            ->set('activeTab', 'closed')
            ->assertCanSeeTableRecords([$closed])
            ->assertCanNotSeeTableRecords([$overdue, $open])
            ->filterTable('status', 'received')
            ->assertSet('activeTab', 'all')
            ->assertCanSeeTableRecords([$overdue])
            ->assertCanNotSeeTableRecords([$open, $closed]);

        // PrivacyRequest respond invalid status transition (reviewing -> closed) halts cleanly with danger toast.
        Livewire::actingAs($this->admin, 'admin')
            ->test(ManagePrivacyRequests::class)
            ->callAction(TestAction::make('respond')->table($open), data: [
                'status' => 'closed',
                'message' => 'Trying to close directly from reviewing',
            ])
            ->assertActionHalted(TestAction::make('respond')->table($open));

        $notification = $this->lastNotification();
        $this->assertNotNull($notification);
        $this->assertSame('danger', $notification->getStatus());
        $this->assertSame('reviewing', $open->fresh()->status);

        // LegalDocument EditAction failure halts cleanly without sending a false "Saved" notification.
        $draft = LegalDocument::create([
            'kind' => 'terms',
            'version' => '3.0',
            'title' => 'Original Draft',
            'sections' => [['title' => 'S1', 'body' => 'Body']],
            'published_at' => null,
            'effective_at' => now()->addDay(),
        ]);

        // Simulate duplicate unique constraint / DB error during save by creating a colliding version.
        LegalDocument::create([
            'kind' => 'terms',
            'version' => '3.1',
            'title' => 'Existing Version',
            'sections' => [['title' => 'S1', 'body' => 'Body']],
            'published_at' => null,
            'effective_at' => now()->addDay(),
        ]);

        Livewire::actingAs($this->admin, 'admin')
            ->test(ManageLegalDocuments::class)
            ->callAction(TestAction::make('edit')->table($draft), data: [
                'kind' => 'terms',
                'version' => '3.1',
                'title' => 'Should Halt',
                'sections' => [['title' => 'S1', 'body' => 'Updated body']],
            ])
            ->assertActionHalted(TestAction::make('edit')->table($draft));

        $legalNotification = $this->lastNotification();
        $this->assertNotNull($legalNotification);
        $this->assertSame('danger', $legalNotification->getStatus());
        $this->assertSame('Original Draft', $draft->fresh()->title);
    }

    public function test_seo_center_url_tabs_lazy_view_data_and_google_sync(): void
    {
        $this->actingAsVerifiedAdmin($this->admin);

        // On overview tab, heavy audit/google services must NOT be invoked.
        $healthMock = Mockery::mock(SeoHealthMonitor::class);
        $healthMock->shouldNotReceive('report');
        $this->app->instance(SeoHealthMonitor::class, $healthMock);

        $googleMock = Mockery::mock(GoogleSeoReporting::class);
        $googleMock->shouldNotReceive('report');
        $this->app->instance(GoogleSeoReporting::class, $googleMock);

        Livewire::actingAs($this->admin, 'admin')
            ->test(SeoCenter::class)
            ->call('loadSeoCenter')
            ->assertSet('activeTab', 'overview')
            ->assertSee('Trạng thái SEO tổng quan');

        // Invalid URL tab sanitizes back to overview.
        Livewire::actingAs($this->admin, 'admin')
            ->withQueryParams(['tab' => 'unknown-tab'])
            ->test(SeoCenter::class)
            ->assertSet('activeTab', 'overview');

        // Google tab sync invokes GoogleSeoReporting::sync('gsc') and sends success toast.
        $syncMock = Mockery::mock(GoogleSeoReporting::class);
        $syncMock->shouldReceive('sync')->once()->with('gsc')->andReturn(true);
        $syncMock->shouldReceive('report')->with('gsc')->andReturn(['status' => 'unconfigured', 'data' => null]);
        $syncMock->shouldReceive('report')->with('ga4')->andReturn(['status' => 'unconfigured', 'data' => null]);
        $this->app->instance(GoogleSeoReporting::class, $syncMock);

        Livewire::actingAs($this->admin, 'admin')
            ->withQueryParams(['tab' => 'google'])
            ->test(SeoCenter::class)
            ->assertSet('activeTab', 'google')
            ->call('syncGoogleReport', 'gsc')
            ->assertNotified('Đã đồng bộ lại Google Search Console');
    }

    public function test_import_shopee_report_validates_sync_date_range_and_sets_last_error(): void
    {
        $this->actingAsVerifiedAdmin($this->admin);
        AppSetting::current(fresh: true)->update(['shopee_data_api_key' => 'TEST_KEY']);

        $syncMock = Mockery::mock(AddLiveTagConversionSyncService::class);
        $syncMock->shouldNotReceive('dryRun');
        $this->app->instance(AddLiveTagConversionSyncService::class, $syncMock);

        Livewire::actingAs($this->admin, 'admin')
            ->test(ImportShopeeReport::class)
            ->set('syncFrom', '2026-12-20')
            ->set('syncTo', '2026-12-10')
            ->call('runApiSyncDryRun')
            ->assertHasErrors(['syncFrom'])
            ->assertSet('lastErrorSource', 'api')
            ->assertSet('preview', null)
            ->assertNotified();

        $page = Livewire::actingAs($this->admin, 'admin')
            ->test(ImportShopeeReport::class)
            ->set('syncFrom', 'not-a-date')
            ->set('syncTo', '2026-12-10')
            ->call('runApiSyncDryRun')
            ->assertHasErrors(['syncFrom'])
            ->assertSet('lastErrorSource', 'api');

        $this->assertNotNull($page->get('lastError'));
    }

    public function test_addlivetag_tools_filter_reset_methods_restore_defaults_and_clear_errors(): void
    {
        $this->actingAsVerifiedAdmin($this->admin);

        Livewire::actingAs($this->admin, 'admin')
            ->withQueryParams(['tab' => 'invalid-tab'])
            ->test(AddLiveTagTools::class)
            ->assertSet('activeTab', 'market')
            ->set('marketSort', 'price')
            ->set('marketPriceMin', 50000)
            ->set('marketLimit', 90)
            ->set('marketError', 'Simulated error')
            ->set('marketResult', ['ok' => true, 'products' => []])
            ->call('resetMarketFilters')
            ->assertSet('marketSort', 'revenue_all')
            ->assertSet('marketPriceMin', null)
            ->assertSet('marketLimit', 50)
            ->assertSet('marketError', null)
            ->assertSet('marketResult', null)
            ->set('liveMode', 'commission')
            ->set('livePriceMin', 99000)
            ->set('liveMaxPerShop', 8)
            ->set('liveError', 'Live error')
            ->call('resetLiveFilters')
            ->assertSet('liveMode', 'hot')
            ->assertSet('livePriceMin', 20000)
            ->assertSet('liveMaxPerShop', 3)
            ->assertSet('liveError', null)
            ->set('batchCacheOnly', true)
            ->set('batchMaxApi', 5)
            ->set('batchSub1', 'campaign-a')
            ->set('batchError', 'Batch error')
            ->call('resetBatchFilters')
            ->assertSet('batchCacheOnly', false)
            ->assertSet('batchMaxApi', 20)
            ->assertSet('batchSub1', '')
            ->assertSet('batchError', null);
    }

    public function test_analytics_url_query_params_and_malformed_url_fallback_safety(): void
    {
        $this->actingAsVerifiedAdmin($this->admin);

        $today = CarbonImmutable::now('Asia/Ho_Chi_Minh')->startOfDay();
        $from = $today->subDays(4)->toDateString();
        $to = $today->subDays(1)->toDateString();

        // Valid custom date range from URL applies cleanly.
        Livewire::actingAs($this->admin, 'admin')
            ->withQueryParams(['from' => $from, 'to' => $to])
            ->test(Analytics::class)
            ->assertSet('appliedFrom', $from)
            ->assertSet('appliedTo', $to)
            ->assertSet('rangeError', null);

        // Valid preset from URL applies cleanly.
        Livewire::actingAs($this->admin, 'admin')
            ->withQueryParams(['preset' => 30])
            ->test(Analytics::class)
            ->assertSet('activePreset', 30)
            ->assertSet('appliedFrom', $today->subDays(29)->toDateString())
            ->assertSet('appliedTo', $today->toDateString())
            ->assertSet('rangeError', null);

        // Malformed URL params never 500 and fall back cleanly to 7-day default with rangeError.
        $this->actingAsVerifiedAdmin($this->admin)
            ->get('/admin/analytics?from=not-a-date&to=9999-99-99')
            ->assertOk();

        $malformed = Livewire::actingAs($this->admin, 'admin')
            ->withQueryParams(['from' => '2026-99-99', 'to' => 'invalid'])
            ->test(Analytics::class)
            ->assertSet('activePreset', 7)
            ->assertSet('appliedFrom', $today->subDays(6)->toDateString())
            ->assertSet('appliedTo', $today->toDateString());

        $this->assertNotNull($malformed->get('rangeError'));

        $invalidPreset = Livewire::actingAs($this->admin, 'admin')
            ->withQueryParams(['preset' => 999])
            ->test(Analytics::class)
            ->assertSet('activePreset', 7);

        $this->assertNotNull($invalidPreset->get('rangeError'));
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
