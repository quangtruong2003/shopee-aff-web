<?php

namespace Tests\Feature;

use App\Models\AppSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class ErrorPagesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        AppSetting::clearCache();
        AppSetting::create(AppSetting::defaults());
    }

    public function test_missing_page_renders_vietnamese_layout_with_navigation_links(): void
    {
        $response = $this->get('/khong-ton-tai-'.uniqid());

        $response->assertNotFound()
            ->assertSee('lang="vi"', false)
            ->assertSee('Không tìm thấy trang')
            ->assertSee('Về trang chủ')
            ->assertSee('Tìm voucher')
            ->assertSee('Xem hướng dẫn');
    }

    public function test_expired_and_throttled_pages_render_vietnamese_copy(): void
    {
        Route::middleware('web')->get('/_error-pages/419', fn () => abort(419));
        Route::middleware('web')->get('/_error-pages/429', fn () => abort(429));

        $this->get('/_error-pages/419')
            ->assertStatus(419)
            ->assertSee('lang="vi"', false)
            ->assertSee('Phiên làm việc đã hết hạn')
            ->assertSee('Đăng nhập lại');

        $this->get('/_error-pages/429')
            ->assertStatus(429)
            ->assertSee('lang="vi"', false)
            ->assertSee('Bạn thao tác quá nhanh')
            ->assertSee('Về trang chủ');
    }

    public function test_enabled_growth_pages_are_linked_from_public_navigation(): void
    {
        $setting = AppSetting::current(fresh: true);
        $setting->applySectionPayload('referral', ['referral_enabled' => true]);
        $setting->applySectionPayload('vip_membership', ['vip_enabled' => true]);
        $setting->applySectionPayload('promotions_missions', ['missions_enabled' => true]);

        $this->get(route('converter.index'))
            ->assertOk()
            ->assertSee(route('vip.index'), false)
            ->assertSee(route('referrals.index'), false)
            ->assertSee(route('growth.index'), false)
            ->assertSee('Gói VIP')
            ->assertSee('Mời bạn bè')
            ->assertSee('Ưu đãi thành viên');
    }

    public function test_disabled_growth_pages_are_not_linked_from_public_navigation(): void
    {
        $this->get(route('converter.index'))
            ->assertOk()
            ->assertDontSee(route('vip.index'), false)
            ->assertDontSee(route('referrals.index'), false)
            ->assertDontSee(route('growth.index'), false);
    }

    public function test_forbidden_page_renders_vietnamese_copy_and_recovery_links(): void
    {
        Route::middleware('web')->get('/_error-pages/403', fn () => abort(403));

        $this->get('/_error-pages/403')
            ->assertStatus(403)
            ->assertSee('lang="vi"', false)
            ->assertSee('Không có quyền truy cập')
            ->assertSee('Lỗi 403')
            ->assertSee('Về trang chủ')
            ->assertSee('Liên hệ hỗ trợ');
    }

    public function test_server_and_maintenance_pages_render_minimal_vietnamese_copy(): void
    {
        foreach ([
            500 => 'Hệ thống gặp sự cố',
            503 => 'Hệ thống đang bảo trì',
        ] as $status => $heading) {
            $html = view('errors.'.$status)->render();

            $this->assertStringContainsString('lang="vi"', $html);
            $this->assertStringContainsString($heading, $html);
            $this->assertStringContainsString('Về trang chủ', $html);
            $this->assertStringContainsString('Liên hệ hỗ trợ', $html);
            $this->assertStringNotContainsString('Server Error', $html);
            $this->assertStringNotContainsString('Page Expired', $html);
        }
    }
}
