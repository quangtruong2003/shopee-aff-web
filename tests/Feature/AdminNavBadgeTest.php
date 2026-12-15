<?php

namespace Tests\Feature;

use App\Filament\Pages\OperationsDashboard;
use App\Filament\Resources\ArticleCategories\ArticleCategoryResource;
use App\Filament\Resources\CashbackOrders\CashbackOrderResource;
use App\Filament\Resources\LegalDocuments\LegalDocumentResource;
use App\Filament\Resources\PrivacyRequests\PrivacyRequestResource;
use App\Filament\Resources\SeoMetadata\SeoMetadataResource;
use App\Filament\Resources\SeoRedirects\SeoRedirectResource;
use App\Models\CashbackOrder;
use App\Models\PrivacyRequest;
use App\Models\User;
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

        $flat = collect(Filament::getNavigation())
            ->flatMap(fn ($group) => collect($group->getItems())->map(fn ($item) => [
                $group->getLabel(),
                $item->getLabel() instanceof Htmlable ? $item->getLabel()->toHtml() : $item->getLabel(),
                $item->getSort(),
            ]))
            ->values();

        $this->assertSame([
            [null, OperationsDashboard::getNavigationLabel(), OperationsDashboard::getNavigationSort()],
            ['Hoàn tiền & Đơn hàng', 'Đơn hoàn tiền', 1],
            ['Hoàn tiền & Đơn hàng', 'Import & Đồng bộ đơn', 2],
            ['Hoàn tiền & Đơn hàng', 'Lịch sử Import', 3],
            ['Tài chính', 'Lệnh rút tiền', 1],
            ['Tài chính', 'Sổ cái ví', 2],
            ['Thành viên', 'Người dùng', 1],
            ['Thành viên', 'Telegram Center', 2],
            ['Thành viên', 'Yêu cầu hỗ trợ', 3],
            ['Affiliate & Dữ liệu', 'Tài khoản Affiliate', 1],
            ['Affiliate & Dữ liệu', 'Lịch sử đổi link', 2],
            ['Affiliate & Dữ liệu', 'Công cụ AddLiveTag', 3],
            ['Affiliate & Dữ liệu', 'Shopee Browser Worker', 4],
            ['Nội dung', 'Bài viết', 1],
            ['Nội dung', 'Danh mục bài viết', 2],
            ['SEO & Phân tích', 'Thống kê tăng trưởng', 1],
            ['SEO & Phân tích', 'SEO Center', 2],
            ['SEO & Phân tích', 'Metadata SEO', 3],
            ['SEO & Phân tích', 'Redirect 301', 4],
            ['Pháp lý & quyền riêng tư', 'Tài liệu pháp lý', 1],
            ['Pháp lý & quyền riêng tư', 'Yêu cầu dữ liệu và khiếu nại', 2],
            ['Pháp lý & quyền riêng tư', 'Hợp nhất tài khoản', 3],
            ['Cài đặt hệ thống', 'Thương hiệu', -1],
            ['Cài đặt hệ thống', 'Bảo mật & xác minh', -1],
            ['Cài đặt hệ thống', 'Hoàn tiền', -1],
            ['Cài đặt hệ thống', 'Rút tiền', -1],
            ['Cài đặt hệ thống', 'Telegram', -1],
            ['Cài đặt hệ thống', 'Google OAuth', -1],
            ['Cài đặt hệ thống', 'API Shopee', -1],
            ['Cài đặt hệ thống', 'Voucher', -1],
            ['Cài đặt hệ thống', 'Email SMTP', 1],
            ['Cài đặt hệ thống', 'Bảo mật tài khoản', 2],
        ], $flat->all());
    }

    public function test_grouped_links_have_icons_and_settings_can_expand_its_own_pages(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $this->actingAs($admin, 'admin');

        foreach (Filament::getNavigation() as $group) {
            $label = $group->getLabel();
            $label = $label instanceof Htmlable ? $label->toHtml() : $label;

            if ($label === null) {
                continue;
            }

            if ($label === 'Cài đặt hệ thống') {
                $this->assertTrue($group->isCollapsible());
                $this->assertTrue($group->isCollapsed());
                $this->assertSame(
                    ['general', 'security', 'cashback', 'withdrawals', 'telegram', 'google', 'shopee', 'vouchers'],
                    collect($group->getItems())->map(fn ($item): ?string => parse_url($item->getUrl(), PHP_URL_PATH))
                        ->filter(fn (?string $path): bool => str_starts_with($path ?? '', '/admin/manage-settings/'))
                        ->map(fn (string $path): string => basename($path))->values()->all(),
                );
            } else {
                $this->assertLessThanOrEqual(4, count($group->getItems()), "Group [{$label}] exceeds 4 items");
            }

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
            PrivacyRequestResource::class => 'Yêu cầu dữ liệu và khiếu nại',
            SeoMetadataResource::class => 'Metadata SEO',
            SeoRedirectResource::class => 'Redirect 301',
        ];

        foreach ($cases as $resource => $expected) {
            $this->assertSame($expected, $resource::getModelLabel(), "{$resource} model label mismatch");
            $this->assertSame($expected, $resource::getPluralModelLabel(), "{$resource} plural model label mismatch");
        }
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

        $this->assertSame('3', PrivacyRequestResource::getNavigationBadge());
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

        $this->assertSame('1', PrivacyRequestResource::getNavigationBadge());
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

        $this->assertSame('2', CashbackOrderResource::getNavigationBadge());
        $this->assertSame('info', CashbackOrderResource::getNavigationBadgeColor());
    }
}
