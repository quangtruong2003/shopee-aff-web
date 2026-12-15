<?php

namespace Tests\Feature;

use App\Models\AppSetting;
use App\Models\CashbackOrder;
use App\Models\ConvertedLink;
use App\Models\ImportBatch;
use App\Models\LegalDocument;
use App\Models\PrivacyRequest;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Models\Withdrawal;
use App\Services\AdminNavigationBadgeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class AdminSecurityHardeningTest extends TestCase
{
    use RefreshDatabase;

    public function test_legal_document_policy_protects_published_records_while_allowing_drafts(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $member = User::factory()->create(['is_admin' => false]);

        $draft = LegalDocument::create([
            'kind' => 'terms',
            'version' => '2.0-draft',
            'title' => 'Draft terms',
            'sections' => [['title' => 'S1', 'body' => 'Body']],
            'published_at' => null,
            'effective_at' => now()->addDay(),
        ]);

        $published = LegalDocument::create([
            'kind' => 'privacy',
            'version' => '2.0-live',
            'title' => 'Published privacy',
            'sections' => [['title' => 'S1', 'body' => 'Body']],
            'published_at' => now(),
            'effective_at' => now(),
        ]);

        $this->assertTrue($admin->can('viewAny', LegalDocument::class));
        $this->assertTrue($admin->can('create', LegalDocument::class));
        $this->assertTrue($admin->can('update', $draft));
        $this->assertTrue($admin->can('delete', $draft));

        $this->assertTrue($admin->can('view', $published));
        $this->assertFalse($admin->can('update', $published));
        $this->assertFalse($admin->can('delete', $published));
        $this->assertFalse($admin->can('deleteAny', LegalDocument::class));

        $this->assertFalse($member->can('viewAny', LegalDocument::class));
        $this->assertFalse($member->can('update', $draft));
        $this->assertFalse($member->can('delete', $draft));
    }

    public function test_privacy_request_policy_blocks_create_delete_and_closed_updates(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $member = User::factory()->create(['is_admin' => false]);

        $open = PrivacyRequest::create([
            'reference' => (string) Str::uuid(),
            'user_id' => $member->id,
            'kind' => 'access',
            'status' => 'reviewing',
            'message' => 'Open request',
            'response_due_at' => now()->addDays(2),
        ]);

        $closed = PrivacyRequest::create([
            'reference' => (string) Str::uuid(),
            'user_id' => $member->id,
            'kind' => 'correct',
            'status' => 'closed',
            'message' => 'Closed request',
            'response_due_at' => now()->subDays(5),
            'closed_at' => now()->subDay(),
        ]);

        $this->assertTrue($admin->can('viewAny', PrivacyRequest::class));
        $this->assertTrue($admin->can('view', $open));
        $this->assertTrue($admin->can('view', $closed));
        $this->assertTrue($admin->can('update', $open));

        $this->assertFalse($admin->can('create', PrivacyRequest::class));
        $this->assertFalse($admin->can('update', $closed));
        $this->assertFalse($admin->can('delete', $open));
        $this->assertFalse($admin->can('delete', $closed));
        $this->assertFalse($admin->can('deleteAny', PrivacyRequest::class));

        $this->assertFalse($member->can('viewAny', PrivacyRequest::class));
        $this->assertFalse($member->can('update', $open));
    }

    public function test_immutable_audit_policies_block_create_update_and_delete_for_admins(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $member = User::factory()->create(['is_admin' => false]);

        $tx = WalletTransaction::create([
            'user_id' => $member->id,
            'type' => WalletTransaction::TYPE_ADMIN_ADJUST,
            'balance_bucket' => WalletTransaction::BUCKET_AVAILABLE,
            'amount_vnd' => 10000,
            'balance_before' => 0,
            'balance_after' => 10000,
            'note' => 'Immutable entry',
            'created_by' => $admin->id,
        ]);

        $link = ConvertedLink::create([
            'user_id' => $member->id,
            'affiliate_id' => '17312345678',
            'country' => 'vn',
            'shop_id' => '100',
            'item_id' => '200',
            'raw_input' => 'https://shopee.vn/product/100/200',
            'clean_landing_url' => 'https://shopee.vn/product/100/200',
            'affiliate_link' => 'https://s.shopee.vn/an_redir?origin_link=https%3A%2F%2Fshopee.vn%2Fproduct%2F100%2F200&affiliate_id=17312345678',
            'source' => ConvertedLink::SOURCE_WEB,
            'cashback_rate_snapshot' => 70,
        ]);

        $batch = ImportBatch::create([
            'uploaded_by' => $admin->id,
            'filename' => 'report.csv',
            'file_hash' => hash('sha256', 'report.csv'),
            'rows_total' => 1,
            'rows_created' => 1,
            'rows_updated' => 0,
            'rows_skipped' => 0,
            'rows_unmatched' => 0,
        ]);

        foreach ([$tx, $link, $batch] as $record) {
            $class = $record::class;
            $this->assertTrue($admin->can('viewAny', $class));
            $this->assertTrue($admin->can('view', $record));
            $this->assertFalse($admin->can('create', $class));
            $this->assertFalse($admin->can('update', $record));
            $this->assertFalse($admin->can('delete', $record));
            $this->assertFalse($admin->can('deleteAny', $class));
            $this->assertFalse($member->can('view', $record));
        }
    }

    public function test_navigation_badge_service_caches_counts_and_flushes_on_model_mutations(): void
    {
        $this->freezeTime();
        $member = User::factory()->create();

        AdminNavigationBadgeService::flush();
        $this->assertSame(0, AdminNavigationBadgeService::readyCashbackOrdersCount());
        $this->assertSame(0, AdminNavigationBadgeService::pendingWithdrawalsCount());
        $this->assertSame(0, AdminNavigationBadgeService::openPrivacyRequestsCount());
        $this->assertFalse(AdminNavigationBadgeService::hasOverduePrivacyRequests());

        // Second read in the same request executes 0 DB queries thanks to scoped memo.
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->assertSame(0, AdminNavigationBadgeService::readyCashbackOrdersCount());
        $this->assertSame(0, AdminNavigationBadgeService::pendingWithdrawalsCount());
        $this->assertSame(0, AdminNavigationBadgeService::openPrivacyRequestsCount());
        $this->assertFalse(AdminNavigationBadgeService::hasOverduePrivacyRequests());
        $this->assertCount(0, DB::getQueryLog());
        DB::disableQueryLog();

        // Creating models immediately flushes cached badge counts.
        $order = CashbackOrder::create([
            'unique_item_key' => 'nav-badge-ready-1',
            'user_id' => $member->id,
            'order_id' => 'NAV-ORD-1',
            'item_id' => '1001',
            'shopee_status' => 'Completed',
            'payout_status' => CashbackOrder::PAYOUT_READY,
        ]);
        $withdrawal = Withdrawal::create([
            'user_id' => $member->id,
            'amount_vnd' => 50000,
            'fee_vnd' => 0,
            'net_amount_vnd' => 50000,
            'bank_code' => 'VCB',
            'bank_account_number' => '0123456789',
            'bank_account_name' => 'NGUYEN VAN A',
            'transfer_code' => 'RT1234567890',
            'status' => Withdrawal::STATUS_PENDING,
        ]);
        $privacy = PrivacyRequest::create([
            'reference' => (string) Str::uuid(),
            'user_id' => $member->id,
            'kind' => 'access',
            'status' => 'received',
            'message' => 'Test badge',
            'response_due_at' => now()->addHour(),
        ]);

        $this->assertSame(1, AdminNavigationBadgeService::readyCashbackOrdersCount());
        $this->assertSame(1, AdminNavigationBadgeService::pendingWithdrawalsCount());
        $this->assertSame(1, AdminNavigationBadgeService::openPrivacyRequestsCount());
        $this->assertFalse(AdminNavigationBadgeService::hasOverduePrivacyRequests());

        // Time-travel past response_due_at flags overdue without needing a save event.
        $this->travel(2)->hours();
        $this->assertTrue(AdminNavigationBadgeService::hasOverduePrivacyRequests());

        // Updating status flushes counts immediately.
        $order->update(['payout_status' => CashbackOrder::PAYOUT_UNLOCKED]);
        $withdrawal->update(['status' => Withdrawal::STATUS_PAID]);
        $privacy->update(['status' => 'responded']);

        $this->assertSame(0, AdminNavigationBadgeService::readyCashbackOrdersCount());
        $this->assertSame(0, AdminNavigationBadgeService::pendingWithdrawalsCount());
        $this->assertSame(0, AdminNavigationBadgeService::openPrivacyRequestsCount());
        $this->assertFalse(AdminNavigationBadgeService::hasOverduePrivacyRequests());
    }

    public function test_app_setting_current_reads_without_schema_introspection_queries(): void
    {
        AppSetting::current(fresh: true);

        DB::flushQueryLog();
        DB::enableQueryLog();
        AppSetting::current();
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertCount(0, $queries);
    }
}
