<?php

namespace Tests\Feature;

use App\Models\User;
use Filament\Facades\Filament;
use Filament\Support\Colors\Color;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Vite;
use Tests\TestCase;

class AdminSkeletonSystemTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create([
            'name' => 'Admin Boss',
            'email' => 'admin-skeleton@example.test',
            'is_admin' => true,
        ]);
    }

    public function test_authenticated_admin_renders_all_six_spa_skeleton_archetypes_and_recovery_template(): void
    {
        $response = $this->actingAsVerifiedAdmin($this->admin)->get('/admin');

        $response->assertOk()
            ->assertSee('id="admin-spa-skeleton-templates"', false)
            ->assertSee('data-archetype="dashboard"', false)
            ->assertSee('data-archetype="table"', false)
            ->assertSee('data-archetype="form"', false)
            ->assertSee('data-archetype="settings"', false)
            ->assertSee('data-archetype="settings-pane"', false)
            ->assertSee('data-archetype="analytics-tools"', false)
            ->assertSee('data-archetype="compact-card"', false)
            ->assertSee('data-archetype="error"', false)
            ->assertSee('aria-busy="true"', false)
            ->assertSee('role="status"', false)
            ->assertSee('Đang tải nội dung trang…')
            ->assertSee('Không thể tải trang')
            ->assertSee('Thử lại')
            ->assertSee('Tải lại trang')
            ->assertSee('window.__shopeeAdminSkeletonBound', false)
            ->assertSee('const DELAY_MS = 0;', false)
            ->assertSee('const TABLE_DELAY_MS = 0;', false)
            ->assertSee('const MIN_SHOW_MS = 180;', false)
            ->assertSee('const FADE_MS = 150;', false)
            ->assertSee('const TIMEOUT_MS = 15000;', false)
            ->assertSee('applyOptimisticActiveNav', false)
            ->assertSee("ctn.hasAttribute('aria-busy')", false)
            ->assertSee('window.__shopeeAdminSkeletonFetchWrapped', false);
    }

    public function test_guest_login_page_does_not_render_authenticated_admin_skeleton_templates(): void
    {
        $this->get('/admin/login')
            ->assertOk()
            ->assertDontSee('id="admin-spa-skeleton-templates"', false);
    }

    public function test_admin_skeleton_script_respects_vite_csp_nonce(): void
    {
        Vite::useCspNonce('test-admin-skel-nonce');

        try {
            $html = $this->actingAsVerifiedAdmin($this->admin)
                ->get('/admin')
                ->assertOk()
                ->getContent();

            $this->assertMatchesRegularExpression(
                '/<script[^>]+nonce="test-admin-skel-nonce"[^>]*>[\s\S]*window\.__shopeeAdminSkeletonBound/',
                $html,
            );
        } finally {
            Vite::useCspNonce(null);
        }
    }

    public function test_shared_admin_shimmer_design_tokens_and_reduced_motion_rules_exist_in_stylesheet(): void
    {
        $css = file_get_contents(public_path('filament-admin.css'));
        $this->assertIsString($css);

        foreach ([
            '--shopee-layer-sticky: 12;',
            '--admin-skel-base: #e4e4e7;',
            '--admin-skel-highlight: rgba(255, 255, 255, 0.7);',
            '--admin-skel-base: rgba(255, 255, 255, 0.08);',
            '--admin-skel-highlight: rgba(255, 255, 255, 0.16);',
            '--admin-skel-paper: #fafafa;',
            '--admin-skel-paper: #09090b;',
            '--admin-skel-surface: #ffffff;',
            '--admin-skel-surface: #18181b;',
            '@keyframes admin-shimmer-sweep',
            '.admin-shimmer {',
            '.admin-shimmer--circle',
            '.admin-shimmer--pill',
            '.admin-shimmer--card',
            '.admin-shimmer-fade-in',
            '.admin-skel-region',
            '@media (prefers-reduced-motion: reduce)',
            '#admin-spa-skeleton-portal',
            '.admin-ta-skeleton-overlay',
        ] as $token) {
            $this->assertStringContainsString($token, $css);
        }

        // Admin stays 100% native Filament Zinc/Amber (zero custom green/beige/red panel hijacks).
        $this->assertSame(Color::Amber, Filament::getPanel('admin')->getColors()['primary']);

        foreach ([
            '#111814',
            '#19211c',
            '#f8f7f4',
            '#d13d22',
            '--gray-50:',
            '--gray-500:',
            '--primary-600:',
            '--primary-700:',
        ] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $css);
        }
    }

    public function test_custom_admin_tool_pages_include_inline_async_shimmer_skeletons(): void
    {
        $this->actingAsVerifiedAdmin($this->admin);

        $this->get('/admin/manage-settings/general')
            ->assertOk()
            ->assertSee('wire:loading.delay.short.flex', false)
            ->assertSee('admin-shimmer--card', false);

        $this->get('/admin/import-shopee-report')
            ->assertOk()
            ->assertSee('wire:target="setImportMode,runDryRun,runApiSyncDryRun"', false)
            ->assertSee('admin-inline-skel', false);

        $this->get('/admin/addlivetag-tools')
            ->assertOk()
            ->assertSee('admin-spa-skeleton-templates', false);
    }
}
