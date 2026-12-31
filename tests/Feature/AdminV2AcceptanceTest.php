<?php

namespace Tests\Feature;

use App\Filament\Auth\SafeAdminLoginResponse;
use App\Filament\Pages\OperationsDashboard;
use App\Models\AppSetting;
use App\Models\CashbackOrder;
use App\Models\User;
use App\Models\Withdrawal;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class AdminV2AcceptanceTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $member;

    protected function setUp(): void
    {
        parent::setUp();

        AppSetting::current(fresh: true);

        $this->admin = User::factory()->create([
            'name' => 'Admin V2 Acceptance',
            'email' => 'admin-v2-acceptance@example.test',
            'is_admin' => true,
        ]);

        $this->member = User::factory()->create([
            'name' => 'Member V2 Acceptance',
            'email' => 'member-v2-acceptance@example.test',
            'is_admin' => false,
            'available_balance' => 300000,
        ]);
    }

    public function test_safe_admin_login_response_only_allows_same_origin_admin_intended_urls(): void
    {
        $session = app('session.store');
        $session->start();
        $request = Request::create(url('/admin/login'), 'GET');
        $request->setLaravelSession($session);

        $session->put('url.intended', 'https://evil.test/steal');
        $blocked = (new SafeAdminLoginResponse)->toResponse($request);
        $this->assertSame(Filament::getUrl(), $blocked->getTargetUrl());
        $this->assertNull($session->get('url.intended'));

        $session->put('url.intended', '/admin/withdrawals?tab=pending');
        $allowed = (new SafeAdminLoginResponse)->toResponse($request);
        $this->assertSame($request->getSchemeAndHttpHost().'/admin/withdrawals?tab=pending', $allowed->getTargetUrl());
    }

    public function test_overview_marks_selected_period_button_for_assistive_tech(): void
    {
        $this->actingAsVerifiedAdmin($this->admin);

        $html = $this->get('/admin?days=14')->assertOk()->getContent();
        $this->assertIsString($html);
        $this->assertMatchesRegularExpression("/setDays\\('14'\\)[^>]*aria-pressed=\"true\"/", $html);
        $this->assertMatchesRegularExpression("/setDays\\('30'\\)[^>]*aria-pressed=\"false\"/", $html);
    }

    public function test_table_page_size_cookie_is_validated_and_applied_server_side(): void
    {
        $this->actingAsVerifiedAdmin($this->admin);

        $valid = $this->withUnencryptedCookie('shopee_admin_page_size', '25')
            ->get('/admin/users')
            ->assertOk()
            ->getContent();
        $this->assertIsString($valid);
        $this->assertMatchesRegularExpression('/tableRecordsPerPage(?:&quot;|\\"|"):25/', $valid);

        $invalid = $this->withUnencryptedCookie('shopee_admin_page_size', '999')
            ->get('/admin/users')
            ->assertOk()
            ->getContent();
        $this->assertIsString($invalid);
        $this->assertMatchesRegularExpression('/tableRecordsPerPage(?:&quot;|\\"|"):10/', $invalid);
    }

    public function test_detail_heading_includes_record_identifier_and_status_subheading(): void
    {
        $this->actingAsVerifiedAdmin($this->admin);

        $withdrawal = Withdrawal::create([
            'user_id' => $this->member->id,
            'idempotency_key' => (string) Str::uuid(),
            'amount_vnd' => 350000,
            'fee_vnd' => 5000,
            'net_amount_vnd' => 345000,
            'bank_code' => 'VCB',
            'bank_account_number' => '123400001234',
            'bank_account_name' => 'NGUYEN VAN AN',
            'transfer_code' => 'WD-V2-HEAD',
            'status' => Withdrawal::STATUS_PENDING,
        ]);

        $this->get(route('filament.admin.resources.withdrawals.view', ['record' => $withdrawal]))
            ->assertOk()
            ->assertSee('Lệnh rút tiền · WD-V2-HEAD')
            ->assertSee('Chờ duyệt · 350.000 ₫');

        $order = new CashbackOrder;
        $order->forceFill([
            'user_id' => $this->member->id,
            'unique_item_key' => 'V2-HEAD-ORDER',
            'order_id' => 'ORD-V2-HEAD',
            'shop_id' => '123456789',
            'item_id' => '45364504028',
            'item_name' => 'Sản phẩm tiêu đề V2',
            'shopee_status' => 'Completed',
            'payout_status' => CashbackOrder::PAYOUT_PENDING,
            'order_amount_vnd' => 200000,
            'net_commission_vnd' => 20000,
            'cashback_rate_percent' => 50,
            'cashback_amount_vnd' => 10000,
            'ordered_at' => now(),
        ])->save();

        $this->get(route('filament.admin.resources.cashback-orders.view', ['record' => $order]))
            ->assertOk()
            ->assertSee('Đơn hoàn tiền · ORD-V2-HEAD')
            ->assertSee('Shopee:');
    }

    public function test_dashboard_unknown_session_state_is_neutral_and_exposes_no_secret(): void
    {
        AppSetting::current(fresh: true)->saveShopeePortalCookie('SPC_SECRET=top-secret-cookie', [
            'status' => 'unverified',
            'last_error_code' => '<script>alert(1)</script>',
        ]);

        $this->actingAsVerifiedAdmin($this->admin);

        Livewire::actingAs($this->admin, 'admin')
            ->test(OperationsDashboard::class)
            ->assertSee('Tổng quan vận hành')
            ->assertSee('Chưa kiểm tra')
            ->assertDontSee('top-secret-cookie')
            ->assertDontSee('<script>alert(1)</script>', false);
    }

    public function test_all_sixteen_manage_settings_sections_and_legacy_links_are_reachable(): void
    {
        $this->actingAsVerifiedAdmin($this->admin);

        $titles = [
            'general' => 'Thương hiệu',
            'storefront' => 'Hiển thị & Trang chủ',
            'cashback' => 'Hoàn tiền',
            'withdrawals' => 'Rút tiền',
            'shopee' => 'API Shopee',
            'telegram' => 'Telegram',
            'google' => 'Google OAuth',
            'vouchers' => 'Voucher',
            'seo' => 'SEO & Tìm kiếm',
            'analytics' => 'Đo lường & GA4',
            'ai' => 'AI Nội dung',
            'security' => 'Bảo mật & xác minh',
            'margin_guardrails' => 'Biên lợi nhuận & Ngân sách',
            'referral' => 'Giới thiệu & CTV',
            'vip_membership' => 'Gói VIP & VietQR',
            'promotions_missions' => 'Khuyến mãi & Nhiệm vụ',
        ];

        foreach ($titles as $slug => $title) {
            $this->get('/admin/manage-settings/'.$slug)
                ->assertOk()
                ->assertSee($title);
        }

        $this->get('/admin/manage-settings')->assertOk()->assertSee('Thương hiệu');
        $this->get('/admin/manage-settings?section=telegram')->assertRedirect('/admin/manage-settings/telegram');
        $this->get('/admin/manage-settings/not-a-section')->assertNotFound();
    }
}
