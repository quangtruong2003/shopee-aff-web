<?php

namespace Tests\Feature;

use App\Models\AppSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as LaravelRoute;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class FrontendSkeletonCoverageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        AppSetting::clearCache();
        AppSetting::create(AppSetting::defaults());
    }

    public function test_every_customer_html_get_route_in_web_php_is_covered_by_spa_router_and_skeleton_variants(): void
    {
        $nonHtmlOrNativeGetUris = [
            'analytics/consent/status',
            'sitemap.xml',
            'indexnow-key.txt',
            'robots.txt',
            'sitemap-{group}.xml',
            'rss.xml',
            'quyen-rieng-tu/xuat/{format}',
            'product-history/{itemId}',
            'deals',
            'lich-su-gia-shopee',
            'lich-su-gia-shopee/{slug}-{itemId}',
            'ma-giam-gia-shopee',
            'ma-giam-gia-shopee/{slug}',
            'san-deal-shopee',
            'check-gia-shopee',
            'check-hoan-tien-shopee',
            'deals/go',
            'go/{code}',
            'vouchers',
            'r/{code}',
            'auth/google/redirect',
            'auth/google/callback',
            'auth/telegram/callback',
            'auth/telegram/magic/{token}',
            'reset-password/{token}',
            'recent-links',
            'orders/export',
            'wallet/withdraw/form',
            'wallet/withdraw/google/{key}',
            'wallet/export',
            'profile/bank',
        ];

        $webGetRoutes = $this->customerWebGetRoutes();
        $registeredUris = array_map(
            static fn (LaravelRoute $route): string => $route->uri(),
            $webGetRoutes,
        );

        foreach ($nonHtmlOrNativeGetUris as $excludedUri) {
            $this->assertContains(
                $excludedUri,
                $registeredUris,
                "Excluded route [{$excludedUri}] no longer exists in routes/web.php; update the coverage allowlist.",
            );
        }

        $appJs = (string) file_get_contents(resource_path('js/app.js'));
        [$staticRoutes, $regexRules] = $this->parseAppJsPageRoutes($appJs);

        $member = User::factory()->acceptedTerms()->create(['is_admin' => false]);
        $homeHtml = $this->actingAs($member)->get(route('converter.index'))->assertOk()->getContent();
        $renderedVariants = $this->extractRenderedVariants((string) $homeHtml);

        foreach ($webGetRoutes as $route) {
            $uri = $route->uri();
            if (in_array($uri, $nonHtmlOrNativeGetUris, true)) {
                foreach ($this->samplePathsForUri($uri) as $excludedSamplePath) {
                    $this->assertNull(
                        $this->resolveJsVariant($excludedSamplePath, $staticRoutes, $regexRules),
                        "Non-HTML/native route [{$uri}] (sample {$excludedSamplePath}) must NOT be intercepted by SPA pageRoute().",
                    );
                }

                continue;
            }

            foreach ($this->samplePathsForUri($uri) as $samplePath) {
                $resolvedType = $this->resolveJsVariant($samplePath, $staticRoutes, $regexRules);

                $this->assertNotNull(
                    $resolvedType,
                    "Customer HTML GET route [{$uri}] (sample {$samplePath}) is missing from pageRoutes / pageRoute() in resources/js/app.js.",
                );

                $templateVariant = $resolvedType === 'voucher-category' ? 'vouchers' : $resolvedType;

                $this->assertContains(
                    $templateVariant,
                    $renderedVariants,
                    "Customer route [{$uri}] resolves to variant [{$resolvedType}], but data-page-variant=\"{$templateVariant}\" is missing from page-navigation-skeleton.blade.php.",
                );
            }
        }
    }

    public function test_authenticated_home_renders_all_four_new_anatomical_sub_route_skeletons_while_guest_hides_private_variants(): void
    {
        $privateVariants = [
            'orders',
            'order-detail',
            'wallet',
            'wallet-withdraw',
            'wallet-withdrawal-detail',
            'wallet-transaction-detail',
            'profile',
            'growth',
        ];

        $guestHtml = (string) $this->get(route('converter.index'))->assertOk()->getContent();
        $guestVariants = $this->extractRenderedVariants($guestHtml);

        $this->assertContains('referrals', $guestVariants, 'Guest home page should include public /moi-ban skeleton variant.');

        foreach ($privateVariants as $variant) {
            $this->assertNotContains(
                $variant,
                $guestVariants,
                "Guest home page must not leak private skeleton variant [{$variant}].",
            );
        }

        $member = User::factory()->acceptedTerms()->create(['is_admin' => false]);
        $memberHtml = (string) $this->actingAs($member)->get(route('converter.index'))->assertOk()->getContent();
        $memberVariants = $this->extractRenderedVariants($memberHtml);

        foreach ($privateVariants as $variant) {
            $this->assertContains(
                $variant,
                $memberVariants,
                "Authenticated home page must render private skeleton variant [{$variant}].",
            );
        }

        $this->assertStringContainsString('data-page-variant="order-detail"', $memberHtml);
        $this->assertStringContainsString('Tiến độ hoàn tiền', $memberHtml);
        $this->assertStringContainsString('data-page-variant="wallet-withdraw"', $memberHtml);
        $this->assertStringContainsString('Tóm tắt lệnh rút', $memberHtml);
        $this->assertStringContainsString('data-page-variant="wallet-withdrawal-detail"', $memberHtml);
        $this->assertStringContainsString('Mã lệnh rút', $memberHtml);
        $this->assertStringContainsString('data-page-variant="wallet-transaction-detail"', $memberHtml);
        $this->assertStringContainsString('Số dư trước', $memberHtml);
    }

    public function test_frontend_shimmer_css_and_smart_threshold_constants_enforce_accessibility_and_anti_flash_contract(): void
    {
        $appCss = (string) file_get_contents(resource_path('css/app.css'));
        $appJs = (string) file_get_contents(resource_path('js/app.js'));

        $this->assertStringContainsString('--skeleton-base:', $appCss);
        $this->assertStringContainsString('--skeleton-soft:', $appCss);
        $this->assertStringContainsString('--skeleton-sheen:', $appCss);
        $this->assertStringContainsString('@keyframes shimmer-sweep', $appCss);
        $this->assertStringContainsString('translateX(-100%)', $appCss);
        $this->assertStringContainsString('translateX(100%)', $appCss);
        $this->assertStringNotContainsString('filter: blur(13px)', $appCss);
        $this->assertStringContainsString('@media (prefers-reduced-motion: reduce)', $appCss);
        $this->assertStringContainsString('.shimmer::after, .shimmer-soft::after { display: none; animation: none; }', $appCss);

        $this->assertStringContainsString('const PAGE_SKELETON_DELAY_MS = 0;', $appJs);
        $this->assertStringContainsString('const SKELETON_MIN_SHOW_MS = 180;', $appJs);
        $this->assertStringContainsString('const SKELETON_FADE_MS = 150;', $appJs);
        $this->assertStringContainsString('/^\/(orders|wallet|profile|nhiem-vu)(\/|$)/', $appJs);
    }

    /**
     * @return list<LaravelRoute>
     */
    private function customerWebGetRoutes(): array
    {
        $routes = [];

        foreach (Route::getRoutes()->getRoutes() as $route) {
            if (! in_array('GET', $route->methods(), true)) {
                continue;
            }

            $uri = $route->uri();
            if (preg_match('#^(admin|livewire(?:-[a-z0-9]+)?|filament|api|up|storage|sanctum|_boost|_ignition|telescope|horizon)(/|$)#', $uri) === 1) {
                continue;
            }

            $middleware = $route->gatherMiddleware();
            if (! in_array('web', $middleware, true)) {
                continue;
            }

            $routes[] = $route;
        }

        return $routes;
    }

    /**
     * @return array{0: array<string, string>, 1: list<array{pattern: string, type: string}>}
     */
    private function parseAppJsPageRoutes(string $appJs): array
    {
        $this->assertSame(
            1,
            preg_match('/const pageRoutes = \{(.*?)\};/s', $appJs, $routesMatch),
            'Could not locate pageRoutes object in resources/js/app.js.',
        );

        $staticRoutes = [];
        preg_match_all("/'([^']+)'\s*:\s*\{[^}]*type:\s*'([^']+)'/", $routesMatch[1], $entries, PREG_SET_ORDER);
        foreach ($entries as $entry) {
            $staticRoutes[$entry[1]] = $entry[2];
        }

        $this->assertSame(
            1,
            preg_match('/function pageRoute\(path\)\s*\{(.*?)\n\}/s', $appJs, $fnMatch),
            'Could not locate pageRoute(path) function in resources/js/app.js.',
        );

        $regexRules = [];
        $lines = explode("\n", $fnMatch[1]);
        foreach ($lines as $line) {
            if (preg_match('#if\s*\((/.+/[a-z]*)\.test\(path\)\)\s*return\s*\{[^}]*type:\s*\'([^\']+)\'#', $line, $rule) === 1) {
                $regexRules[] = [
                    'pattern' => $rule[1],
                    'type' => $rule[2],
                ];
            } elseif (preg_match('#if\s*\((/.+/[a-z]*)\.test\(path\)\)\s*return\s*pageRoutes\[#', $line, $legalRule) === 1) {
                $regexRules[] = [
                    'pattern' => '#^/phap-ly/privacy/[^/]+$#',
                    'type' => $staticRoutes['/chinh-sach-bao-mat'] ?? 'legal-privacy',
                ];
                $regexRules[] = [
                    'pattern' => '#^/phap-ly/terms/[^/]+$#',
                    'type' => $staticRoutes['/dieu-khoan-su-dung'] ?? 'legal-terms',
                ];
            }
        }

        return [$staticRoutes, $regexRules];
    }

    /**
     * @param  array<string, string>  $staticRoutes
     * @param  list<array{pattern: string, type: string}>  $regexRules
     */
    private function resolveJsVariant(string $path, array $staticRoutes, array $regexRules): ?string
    {
        if (array_key_exists($path, $staticRoutes)) {
            return $staticRoutes[$path];
        }

        foreach ($regexRules as $rule) {
            if (preg_match($rule['pattern'], $path) === 1) {
                return $rule['type'];
            }
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private function samplePathsForUri(string $uri): array
    {
        if ($uri === '/') {
            return ['/'];
        }

        if ($uri === 'phap-ly/{kind}/{version}') {
            return ['/phap-ly/privacy/1.0', '/phap-ly/terms/1.0'];
        }

        $sample = '/'.ltrim($uri, '/');
        $sample = str_replace(
            ['{slug}', '{itemId}', '{reference}', '{id}', '{group}', '{format}', '{token}', '{key}', '{code}'],
            ['sample-topic', '45364504028', '00000000-0000-4000-8000-000000000000', '123', 'pages', 'json', 'sample-link', '00000000-0000-4000-8000-000000000000', 'AB12CD34'],
            $sample,
        );

        return [$sample];
    }

    /**
     * @return list<string>
     */
    private function extractRenderedVariants(string $html): array
    {
        $this->assertSame(
            1,
            preg_match('/<template id="page-navigation-template">(.*?)<\/template>/s', $html, $templateMatch),
            'Rendered page is missing #page-navigation-template.',
        );

        preg_match_all('/data-page-variant="([^"]+)"/', $templateMatch[1], $matches);

        return array_values(array_unique($matches[1]));
    }
}
