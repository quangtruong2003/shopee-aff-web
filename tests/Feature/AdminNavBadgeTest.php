<?php

namespace Tests\Feature;

use App\Filament\Pages\OperationsDashboard;
use App\Filament\Resources\ArticleCategories\ArticleCategoryResource;
use App\Filament\Resources\CashbackOrders\CashbackOrderResource;
use App\Filament\Resources\LegalDocuments\LegalDocumentResource;
use App\Filament\Resources\PrivacyRequests\PrivacyRequestResource;
use App\Filament\Resources\SeoMetadata\SeoMetadataResource;
use App\Filament\Resources\SeoRedirects\SeoRedirectResource;
use App\Models\AppSetting;
use App\Models\CashbackOrder;
use App\Models\PrivacyRequest;
use App\Models\User;
use App\Models\Withdrawal;
use App\Services\AdminNavigationBadgeService;
use Filament\Facades\Filament;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class AdminNavBadgeTest extends TestCase
{
    use RefreshDatabase;

    public function test_sidebar_groups_and_order_match_spec(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $this->actingAs($admin, 'admin');

        $flatDefault = collect(Filament::getNavigation())
            ->flatMap(fn ($group) => collect($group->getItems())->map(fn ($item) => [
                $group->getLabel(),
                $item->getLabel() instanceof Htmlable ? $item->getLabel()->toHtml() : $item->getLabel(),
                $item->getSort(),
            ]))
            ->values();

        // Safe default state: disabled & empty monetization resources stay hidden; ExecutiveProfit lives in Tài chính & Thành viên.
        $this->assertSame([
            [null, OperationsDashboard::getNavigationLabel(), OperationsDashboard::getNavigationSort()],
            ['Đơn hàng & Hoàn tiền', 'Đơn hoàn tiền', 1],
            ['Đơn hàng & Hoàn tiền', 'Import & Đồng bộ đơn', 2],
            ['Đơn hàng & Hoàn tiền', 'Lịch sử Import', 3],
            ['Tài chính & Thành viên', 'Lệnh rút tiền', 1],
            ['Tài chính & Thành viên', 'Sổ cái ví', 2],
            ['Tài chính & Thành viên', 'Thành viên', 3],
            ['Tài chính & Thành viên', 'Lợi nhuận & Tăng trưởng', 4],
            ['Affiliate & Công cụ', 'Tài khoản Affiliate', 1],
            ['Affiliate & Công cụ', 'Lịch sử đổi link', 2],
            ['Affiliate & Công cụ', 'Công cụ AddLiveTag', 3],
            ['Affiliate & Công cụ', 'Shopee Browser Worker', 4],
            ['Nội dung & Blog', 'Bài viết', 1],
            ['Nội dung & Blog', 'Danh mục bài viết', 2],
            ['SEO & Tăng trưởng', 'Thống kê tăng trưởng', 1],
            ['SEO & Tăng trưởng', 'Trung tâm SEO', 2],
            ['SEO & Tăng trưởng', 'Metadata SEO', 3],
            ['SEO & Tăng trưởng', 'Chuyển hướng 301', 4],
            ['Pháp lý & Riêng tư', 'Tài liệu pháp lý', 1],
            ['Pháp lý & Riêng tư', 'Yêu cầu & Khiếu nại', 2],
            ['Cài đặt & Hệ thống', 'Cài đặt hệ thống', 1],
            ['Cài đặt & Hệ thống', 'Email SMTP', 2],
            ['Cài đặt & Hệ thống', 'Bảo mật tài khoản Admin', 3],
            ['Cài đặt & Hệ thống', 'Nhật ký kiểm toán', 4],
        ], $flatDefault->all());
    }

    public function test_sidebar_includes_opt_in_monetization_resources_when_flags_enabled(): void
    {
        AppSetting::current(fresh: true)->applySectionPayload('referral', ['referral_enabled' => true]);
        AppSetting::current(fresh: true)->applySectionPayload('vip_membership', ['vip_enabled' => true]);
        AppSetting::current(fresh: true)->applySectionPayload('promotions_missions', [
            'promo_codes_enabled' => true,
            'flash_deals_enabled' => true,
            'missions_enabled' => true,
        ]);

        $admin = User::factory()->create(['is_admin' => true]);
        $this->actingAs($admin, 'admin');

        $flatEnabled = collect(Filament::getNavigation())
            ->flatMap(fn ($group) => collect($group->getItems())->map(fn ($item) => [
                $group->getLabel(),
                $item->getLabel() instanceof Htmlable ? $item->getLabel()->toHtml() : $item->getLabel(),
                $item->getSort(),
            ]))
            ->values();

        $this->assertSame([
            [null, OperationsDashboard::getNavigationLabel(), OperationsDashboard::getNavigationSort()],
            ['Đơn hàng & Hoàn tiền', 'Đơn hoàn tiền', 1],
            ['Đơn hàng & Hoàn tiền', 'Import & Đồng bộ đơn', 2],
            ['Đơn hàng & Hoàn tiền', 'Lịch sử Import', 3],
            ['Tài chính & Thành viên', 'Lệnh rút tiền', 1],
            ['Tài chính & Thành viên', 'Sổ cái ví', 2],
            ['Tài chính & Thành viên', 'Thành viên', 3],
            ['Tài chính & Thành viên', 'Lợi nhuận & Tăng trưởng', 4],
            ['Giới thiệu & VIP', 'Đơn & Gói VIP', 2],
            ['Giới thiệu & VIP', 'Lượt giới thiệu', 3],
            ['Giới thiệu & VIP', 'Hoa hồng giới thiệu', 4],
            ['Khuyến mãi & Nhiệm vụ', 'Gói VIP', 1],
            ['Khuyến mãi & Nhiệm vụ', 'Mã khuyến mãi', 2],
            ['Khuyến mãi & Nhiệm vụ', 'Chiến dịch Flash Boost', 3],
            ['Khuyến mãi & Nhiệm vụ', 'Nhiệm vụ thành viên', 4],
            ['Affiliate & Công cụ', 'Tài khoản Affiliate', 1],
            ['Affiliate & Công cụ', 'Lịch sử đổi link', 2],
            ['Affiliate & Công cụ', 'Công cụ AddLiveTag', 3],
            ['Affiliate & Công cụ', 'Shopee Browser Worker', 4],
            ['Nội dung & Blog', 'Bài viết', 1],
            ['Nội dung & Blog', 'Danh mục bài viết', 2],
            ['SEO & Tăng trưởng', 'Thống kê tăng trưởng', 1],
            ['SEO & Tăng trưởng', 'Trung tâm SEO', 2],
            ['SEO & Tăng trưởng', 'Metadata SEO', 3],
            ['SEO & Tăng trưởng', 'Chuyển hướng 301', 4],
            ['Pháp lý & Riêng tư', 'Tài liệu pháp lý', 1],
            ['Pháp lý & Riêng tư', 'Yêu cầu & Khiếu nại', 2],
            ['Cài đặt & Hệ thống', 'Cài đặt hệ thống', 1],
            ['Cài đặt & Hệ thống', 'Email SMTP', 2],
            ['Cài đặt & Hệ thống', 'Bảo mật tài khoản Admin', 3],
            ['Cài đặt & Hệ thống', 'Nhật ký kiểm toán', 4],
        ], $flatEnabled->all());
    }

    public function test_grouped_links_have_icons_and_parent_child_hierarchy_is_balanced(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $this->actingAs($admin, 'admin');

        $panel = Filament::getCurrentOrDefaultPanel();
        $this->assertTrue($panel->isSidebarCollapsibleOnDesktop());
        $this->assertTrue($panel->hasNavigationHierarchyInBreadcrumbs());
        $this->assertTrue($panel->hasUnsavedChangesAlerts());

        foreach (Filament::getNavigation() as $group) {
            $label = $group->getLabel();
            $label = $label instanceof Htmlable ? $label->toHtml() : $label;

            if ($label === null) {
                continue;
            }

            $this->assertNotNull($group->getIcon(), "Parent group [{$label}] must have an icon");
            $this->assertTrue($group->isCollapsible(), "Parent group [{$label}] must be collapsible");

            $this->assertTrue($group->isCollapsed(), "Parent [{$label}] should be collapsed by default");

            $count = count($group->getItems());
            $this->assertGreaterThanOrEqual(2, $count, "Parent group [{$label}] must not be a 1-item orphan");
            $this->assertLessThanOrEqual(4, $count, "Parent group [{$label}] must not cram more than 4 items");

            foreach ($group->getItems() as $item) {
                $this->assertNotNull($item->getIcon(), "Item [{$item->getLabel()}] in group [{$label}] has no icon");
                $this->assertNotSame('', $item->getIcon());
            }
        }
    }

    public function test_resources_missing_vietnamese_labels_expose_them(): void
    {
        $cases = [
            ArticleCategoryResource::class => 'Danh mục bài viết',
            LegalDocumentResource::class => 'Tài liệu pháp lý',
            PrivacyRequestResource::class => 'Yêu cầu & Khiếu nại',
            SeoMetadataResource::class => 'Metadata SEO',
            SeoRedirectResource::class => 'Chuyển hướng 301',
        ];

        foreach ($cases as $resource => $expected) {
            $this->assertSame($expected, $resource::getModelLabel(), "{$resource} model label mismatch");
            $this->assertSame($expected, $resource::getPluralModelLabel(), "{$resource} plural model label mismatch");
        }
    }

    public function test_sidebar_shows_only_meaningful_queue_badges_and_skips_record_totals(): void
    {
        $member = User::factory()->create();
        User::factory()->count(2)->create();
        Withdrawal::query()->create([
            'user_id' => $member->id,
            'idempotency_key' => 'badge-withdrawal-pending',
            'amount_vnd' => 50000,
            'fee_vnd' => 0,
            'net_amount_vnd' => 50000,
            'bank_code' => 'VCB',
            'bank_account_number' => '123400001234',
            'bank_account_name' => 'NGUYEN VAN A',
            'transfer_code' => 'BADGEWD01',
            'status' => Withdrawal::STATUS_PENDING,
        ]);
        AdminNavigationBadgeService::flush();
        $this->actingAs(User::factory()->create(['is_admin' => true]), 'admin');

        $items = collect(Filament::getNavigation())
            ->flatMap(fn ($group) => $group->getItems())
            ->keyBy(fn ($item) => $item->getLabel());

        // Record totals are intentionally not injected as badges.
        $this->assertNull($items['Thành viên']->getBadge());
        $this->assertNull($items['Bài viết']->getBadge());
        $this->assertNull($items['Công cụ AddLiveTag']->getBadge());

        // Queue badges carry their unit in plain text for touch/screen-reader users.
        $this->assertSame('1 lệnh', $items['Lệnh rút tiền']->getBadge());
        $this->assertStringContainsString('1 lệnh rút đang chờ duyệt', (string) $items['Lệnh rút tiền']->getBadgeTooltip());
    }

    public function test_privacy_badge_counts_open_requests_and_flags_overdue(): void
    {
        $member = User::factory()->create();

        foreach (range(1, 2) as $i) {
            PrivacyRequest::create([
                'reference' => (string) Str::uuid(),
                'user_id' => $member->id,
                'kind' => 'access',
                'status' => 'reviewing',
                'message' => "Request {$i}",
                'response_due_at' => now()->addDays(2),
            ]);
        }

        PrivacyRequest::create([
            'reference' => (string) Str::uuid(),
            'user_id' => $member->id,
            'kind' => 'correct',
            'status' => 'received',
            'message' => 'Overdue request',
            'response_due_at' => now()->subDay(),
        ]);

        PrivacyRequest::create([
            'reference' => (string) Str::uuid(),
            'user_id' => $member->id,
            'kind' => 'erase',
            'status' => 'responded',
            'message' => 'Done request',
            'response_due_at' => now()->subDay(),
        ]);

        $this->actingAs(User::factory()->create(['is_admin' => true]), 'admin');

        $this->assertSame('3 yêu cầu', PrivacyRequestResource::getNavigationBadge());
        $this->assertSame('danger', PrivacyRequestResource::getNavigationBadgeColor());
    }

    public function test_privacy_badge_hidden_when_no_open_requests(): void
    {
        $member = User::factory()->create();

        PrivacyRequest::create([
            'reference' => (string) Str::uuid(),
            'user_id' => $member->id,
            'kind' => 'access',
            'status' => 'responded',
            'message' => 'Done request',
            'response_due_at' => now()->subDay(),
        ]);

        $this->actingAs(User::factory()->create(['is_admin' => true]), 'admin');

        $this->assertNull(PrivacyRequestResource::getNavigationBadge());
    }

    public function test_privacy_badge_warns_when_open_but_none_overdue(): void
    {
        $member = User::factory()->create();

        PrivacyRequest::create([
            'reference' => (string) Str::uuid(),
            'user_id' => $member->id,
            'kind' => 'access',
            'status' => 'reviewing',
            'message' => 'Pending request',
            'response_due_at' => now()->addDays(2),
        ]);

        PrivacyRequest::create([
            'reference' => (string) Str::uuid(),
            'user_id' => $member->id,
            'kind' => 'correct',
            'status' => 'responded',
            'message' => 'Done request',
            'response_due_at' => now()->subDay(),
        ]);

        $this->actingAs(User::factory()->create(['is_admin' => true]), 'admin');

        $this->assertSame('1 yêu cầu', PrivacyRequestResource::getNavigationBadge());
        $this->assertSame('warning', PrivacyRequestResource::getNavigationBadgeColor());
    }

    public function test_cashback_badge_counts_ready_only_never_clawback(): void
    {
        $member = User::factory()->create();

        foreach (range(1, 2) as $i) {
            CashbackOrder::create([
                'unique_item_key' => 'badge-ready-'.$i,
                'user_id' => $member->id,
                'order_id' => 'BADGE-READY-'.$i,
                'item_id' => (string) $i,
                'shopee_status' => 'Completed',
                'payout_status' => CashbackOrder::PAYOUT_READY,
            ]);
        }

        CashbackOrder::create([
            'unique_item_key' => 'badge-clawback-1',
            'user_id' => $member->id,
            'order_id' => 'BADGE-CLAWBACK-1',
            'item_id' => '99',
            'shopee_status' => 'Completed',
            'payout_status' => CashbackOrder::PAYOUT_CLAWBACK,
            'has_clawback' => true,
        ]);

        $this->actingAs(User::factory()->create(['is_admin' => true]), 'admin');

        $this->assertSame('2 nhóm', CashbackOrderResource::getNavigationBadge());
        $this->assertSame('info', CashbackOrderResource::getNavigationBadgeColor());

        $orders = collect(Filament::getNavigation())->first(fn ($group) => $group->getLabel() === 'Đơn hàng & Hoàn tiền');
        $item = collect($orders->getItems())->first();
        $this->assertSame('2 nhóm', $item->getBadge());
        $this->assertSame('info', $item->getBadgeColor());
        $this->assertStringContainsString('2 nhóm', $item->getBadgeTooltip());
    }
}
