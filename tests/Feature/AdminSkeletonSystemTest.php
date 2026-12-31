<?php

namespace Tests\Feature;

use App\Models\User;
use App\Providers\Filament\AdminPanelProvider;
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
            ->assertSee('data-archetype="detail"', false)
            ->assertSee('data-archetype="withdrawal-detail"', false)
            ->assertSee('data-archetype="form"', false)
            ->assertSee('data-archetype="admin-settings"', false)
            ->assertSee('data-archetype="settings"', false)
            ->assertSee('data-archetype="settings-pane"', false)
            ->assertSee('data-archetype="shopee-api"', false)
            ->assertSee('data-archetype="commission-check"', false)
            ->assertSee('data-archetype="analytics-tools"', false)
            ->assertSee('data-archetype="compact-card"', false)
            ->assertSee('data-archetype="minimal"', false)
            ->assertSee('data-archetype="error"', false)
            ->assertSee("setAttribute('aria-busy', 'true')", false)
            ->assertSee('role="status"', false)
            ->assertSee('Đang tải nội dung trang…')
            ->assertSee('Không thể tải trang')
            ->assertSee('Thử lại')
            ->assertSee('Tải lại trang')
            ->assertSee('window.__shopeeAdminSkeletonBound', false)
            ->assertSee('const DELAY_MS = 150;', false)
            ->assertSee('const TABLE_DELAY_MS = 150;', false)
            ->assertSee('const MIN_SHOW_MS = 0;', false)
            ->assertSee('const FADE_MS = 120;', false)
            ->assertSee('const LONG_LOAD_MS = 5000;', false)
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
            '--shopee-paper: var(--bg, #ffffff);',
            '--shopee-surface: var(--panel, #ffffff);',
            '--shopee-paper: var(--bg, #000000);',
            '--shopee-surface: var(--panel, #101010);',
            '--admin-skel-base: #eceef2;',
            '--admin-skel-highlight: rgba(255, 255, 255, 0.72);',
            '--admin-skel-base: #1c1c1c;',
            '--admin-skel-highlight: rgba(255, 255, 255, 0.08);',
            '--admin-skel-paper: var(--bg, #ffffff);',
            '--admin-skel-paper: var(--bg, #000000);',
            '--admin-skel-surface: var(--panel, #ffffff);',
            '--admin-skel-surface: var(--panel, #101010);',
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

        // Panel colors remain configured in Filament while stylesheet uses V2 neutral/blue tokens (no legacy Stone brown).
        $colors = Filament::getPanel('admin')->getColors();
        $this->assertSame(AdminPanelProvider::BRAND_PRIMARY, $colors['primary']);
        $this->assertSame(Color::Stone, $colors['gray']);

        foreach ([
            '#181716',
            '#232220',
            '#3a3734',
            '#111814',
            '#19211c',
            '#f8f7f4',
            '#09090b',
            '#18181b',
            '#e4e4e7',
            '#f59e0b',
            '#b45309',
            '#d97706',
            '#fbbf24',
            '--gray-50:',
            '--gray-500:',
            '--primary-600:',
            '--primary-700:',
        ] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $css);
        }
    }

    public function test_admin_spa_skeleton_covers_all_21_resources_and_10_custom_pages(): void
    {
        $html = $this->actingAsVerifiedAdmin($this->admin)
            ->get('/admin')
            ->assertOk()
            ->getContent();

        $this->assertIsString($html);

        $expectedResourceSlugs = [
            'admin-audit-logs',
            'affiliate-accounts',
            'article-categories',
            'articles',
            'cashback-orders',
            'converted-links',
            'flash-campaigns',
            'import-batches',
            'legal-documents',
            'missions',
            'privacy-requests',
            'promo-codes',
            'referral-commissions',
            'referrals',
            'seo-metadata',
            'seo-redirects',
            'users',
            'vip-plans',
            'vip-subscriptions',
            'wallet-transactions',
            'withdrawals',
        ];

        $expectedCustomPageSlugs = [
            'addlivetag-tools',
            'analytics',
            'executive-profit',
            'import-shopee-report',
            'seo-center',
            'gmail-smtp',
            'passkeys',
            'shopee-browser-worker',
        ];

        foreach ([...$expectedResourceSlugs, ...$expectedCustomPageSlugs] as $slug) {
            $this->assertStringContainsString("'{$slug}'", $html, "Missing SPA skeleton slug: {$slug}");
        }

        $this->assertStringContainsString("targetPath === '/admin'", $html);
        $this->assertStringContainsString("targetPath === '/admin/manage-settings'", $html);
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
