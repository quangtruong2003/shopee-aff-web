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

    public function test_authenticated_admin_renders_only_neutral_navigation_status_and_recovery_templates(): void
    {
        $response = $this->actingAsVerifiedAdmin($this->admin)->get('/admin');

        $response->assertOk()
            ->assertSee('id="admin-spa-skeleton-templates"', false)
            ->assertSee('data-archetype="status"', false)
            ->assertDontSee('data-archetype="dashboard"', false)
            ->assertDontSee('data-archetype="table"', false)
            ->assertDontSee('data-archetype="form"', false)
            ->assertDontSee('data-archetype="detail"', false)
            ->assertDontSee('id="admin-spa-skeleton-shortcuts"', false)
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
            ->assertSee('const LONG_LOAD_MS = 5000;', false)
            ->assertSee('const TIMEOUT_MS = 15000;', false)
            ->assertSee("const PORTAL_ID = 'admin-navigation-status';", false)
            ->assertSee('authorizedDestinationLabel', false)
            ->assertDontSee('buildTableOverlay', false)
            ->assertDontSee('drawTableMask', false)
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
        $response = $this->actingAsVerifiedAdmin($this->admin)
            ->get('/admin')
            ->assertOk();

        $csp = (string) $response->headers->get('Content-Security-Policy');
        $this->assertSame(1, preg_match("/'nonce-([A-Za-z0-9+\\/=]+)'/", $csp, $match));
        $nonce = $match[1];

        $this->assertSame($nonce, Vite::cspNonce());
        $this->assertMatchesRegularExpression(
            '/<script[^>]+nonce="'.preg_quote($nonce, '/').'"[^>]*>[\s\S]*window\.__shopeeAdminSkeletonBound/',
            $response->getContent(),
        );
    }

    public function test_warm_spa_reuses_only_matching_feedback_capability_and_keeps_real_authorized_page(): void
    {
        $this->actingAsVerifiedAdmin($this->admin);
        $full = $this->get('/admin/import-batches')
            ->assertOk()
            ->assertSee('data-archetype="status"', false)
            ->assertSee('data-archetype="error"', false)
            ->assertSee('window.__shopeeAdminSkeletonBound', false)
            ->assertDontSee('id="admin-spa-skeleton-shortcuts"', false)
            ->assertDontSee('data-archetype="dashboard"', false)
            ->assertSee('Lịch sử Import');
        $fullHtml = $full->getContent();
        $this->assertSame(1, preg_match('/data-admin-skeleton-version="([a-f0-9]{64})" data-admin-skeleton-instance="([a-f0-9]{32})"/', $fullHtml, $capability));

        $warm = $this->get('/admin/import-batches', [
            'X-Livewire-Navigate' => '1',
            'X-Admin-Skeleton-Capability' => $capability[1].':'.$capability[2],
        ])->assertOk()
            ->assertSee('x-persist="admin-skeleton-'.$capability[2].'"', false)
            ->assertDontSee('id="admin-spa-skeleton-shortcuts"', false)
            ->assertDontSee('data-archetype="dashboard"', false)
            ->assertDontSee('data-archetype="status"', false)
            ->assertDontSee('data-archetype="error"', false)
            ->assertDontSee('window.__shopeeAdminSkeletonBound', false)
            ->assertSee('Lịch sử Import');

        $this->assertLessThan(700_000, strlen($fullHtml), 'Cold Import must not ship the obsolete route-proxy registry.');
        $this->assertGreaterThan(45_000, strlen($fullHtml) - strlen($warm->getContent()), 'Warm request still omits the versioned controller.');
        $this->assertStringContainsString('no-store', (string) $warm->headers->get('Cache-Control'));
        $normalizeCsp = static fn (?string $csp): string => (string) preg_replace("/'nonce-[^']+'/", "'nonce-{nonce}'", (string) $csp);
        $this->assertSame(
            $normalizeCsp($full->headers->get('Content-Security-Policy')),
            $normalizeCsp($warm->headers->get('Content-Security-Policy')),
        );
    }

    public function test_skeleton_full_fallback_on_direct_missing_stale_or_malformed_capability(): void
    {
        $this->actingAsVerifiedAdmin($this->admin);
        $initial = $this->get('/admin/import-batches')->assertOk()->getContent();
        $this->assertSame(1, preg_match('/data-admin-skeleton-version="([a-f0-9]{64})" data-admin-skeleton-instance="([a-f0-9]{32})"/', $initial, $capability));

        $valid = $capability[1].':'.$capability[2];
        foreach ([
            ['X-Admin-Skeleton-Capability' => $valid],
            ['X-Livewire-Navigate' => '1'],
            ['X-Livewire-Navigate' => '1', 'X-Admin-Skeleton-Capability' => str_repeat('0', 64).':'.$capability[2]],
            ['X-Livewire-Navigate' => '1', 'X-Admin-Skeleton-Capability' => $capability[1].':invalid'],
        ] as $headers) {
            $html = $this->get('/admin/import-batches', $headers)
                ->assertOk()
                ->assertSee('data-archetype="status"', false)
                ->assertSee('data-archetype="error"', false)
                ->assertDontSee('data-archetype="dashboard"', false)
                ->assertDontSee('id="admin-spa-skeleton-shortcuts"', false)
                ->assertSee('window.__shopeeAdminSkeletonBound', false)
                ->getContent();

            $this->assertSame(1, preg_match('/data-admin-skeleton-version="([a-f0-9]{64})" data-admin-skeleton-instance="([a-f0-9]{32})"/', $html, $fallback));
            $this->assertSame($capability[1], $fallback[1]);
            $this->assertNotSame($capability[2], $fallback[2]);
        }
    }

    public function test_skeleton_capability_never_bypasses_authentication_or_panel_authorization(): void
    {
        $headers = [
            'X-Livewire-Navigate' => '1',
            'X-Admin-Skeleton-Capability' => str_repeat('a', 64).':'.str_repeat('b', 32),
        ];

        $this->get('/admin/login', $headers)
            ->assertOk()
            ->assertDontSee('id="admin-spa-skeleton-templates"', false)
            ->assertDontSee('id="admin-spa-skeleton-shortcuts"', false);

        $member = User::factory()->create(['is_admin' => false]);
        $this->actingAsVerifiedAdmin($member)->get('/admin/import-batches', $headers)->assertForbidden();

        $this->actingAsVerifiedAdmin($this->admin)->withSession(['admin.authentication' => null])
            ->get('/admin/import-batches', $headers)
            ->assertRedirect('/admin/login');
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
            '#admin-navigation-status',
            '.fi-ta-content-ctn[data-admin-ta-skel="visible"]',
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

    public function test_admin_navigation_feedback_is_route_agnostic_except_real_settings_pane(): void
    {
        $this->actingAsVerifiedAdmin($this->admin);

        foreach (['/admin', '/admin/withdrawals', '/admin/analytics', '/admin/manage-settings/general'] as $path) {
            $this->get($path)
                ->assertOk()
                ->assertSee('data-archetype="status"', false)
                ->assertSee('data-archetype="error"', false)
                ->assertSee('authorizedDestinationLabel', false)
                ->assertSee("path === '/admin/manage-settings'", false)
                ->assertDontSee('RESOURCE_SLUGS', false)
                ->assertDontSee('SLUG_ARCHETYPES', false)
                ->assertDontSee('configureFinancialColumns', false)
                ->assertDontSee('data-archetype="dashboard"', false)
                ->assertDontSee('id="admin-spa-skeleton-shortcuts"', false);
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
