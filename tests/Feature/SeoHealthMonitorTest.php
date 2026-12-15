<?php

namespace Tests\Feature;

use App\Services\SeoHealthMonitor;
use App\Services\SeoManager;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SeoHealthMonitorTest extends TestCase
{
    public function test_audit_reports_sitemap_and_metadata_findings_without_following_redirects(): void
    {
        $origin = 'https://hoantienshopee.online';
        $seo = $this->mock(SeoManager::class);
        $seo->shouldReceive('origin')->andReturn($origin);
        $seo->shouldReceive('sitemapGroups')->once()->andReturn(['pages' => [
            ['url' => $origin.'/', 'lastmod' => null],
            ['url' => $origin.'/check-gia-shopee', 'lastmod' => null],
            ['url' => $origin.'/check-hoan-tien-shopee', 'lastmod' => null],
        ]]);
        Http::preventStrayRequests();
        Http::fake([
            $origin.'/robots.txt' => Http::response("User-agent: *\nSitemap: {$origin}/sitemap.xml\n"),
            $origin.'/sitemap.xml' => Http::response('<sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"><sitemap><loc>'.$origin.'/sitemap-pages.xml</loc></sitemap></sitemapindex>'),
            $origin.'/sitemap-pages.xml' => Http::response('<urlset><url><loc>'.$origin.'/</loc></url><url><loc>'.$origin.'/check-gia-shopee</loc></url><url><loc>'.$origin.'/check-hoan-tien-shopee</loc></url></urlset>'),
            $origin.'/' => Http::response('<html><head><title>Trang chủ</title><meta name="description" content="Công cụ mua sắm"><link rel="canonical" href="'.$origin.'/"></head><body><h1>Trang chủ</h1></body></html>'),
            $origin.'/check-gia-shopee' => Http::response('<html><head><title>Tra cứu</title><link rel="canonical" href="'.$origin.'/"></head><body><h1>A</h1><h1>B</h1></body></html>', 200, ['X-Robots-Tag' => 'noindex']),
            $origin.'/check-hoan-tien-shopee' => Http::response('', 302, ['Location' => 'https://example.org/']),
        ]);
        $monitor = app(SeoHealthMonitor::class);
        $report = $monitor->audit();
        $this->assertSame(2, $report['issues']);
        $rows = collect($report['checks'])->keyBy('url');
        $this->assertSame([], $rows[$origin.'/']['issues']);
        $this->assertSame(['canonical_mismatch', 'unexpected_noindex', 'missing_metadata', 'h1_count'], $rows[$origin.'/check-gia-shopee']['issues']);
        $this->assertSame(['http_status'], $rows[$origin.'/check-hoan-tien-shopee']['issues']);
        $this->assertSame($report, $monitor->report());
        Http::assertSentCount(6);
    }

    public function test_audit_ignores_h1_elements_inside_template_tags(): void
    {
        $origin = 'https://hoantienshopee.online';
        $seo = $this->mock(SeoManager::class);
        $seo->shouldReceive('origin')->andReturn($origin);
        $seo->shouldReceive('sitemapGroups')->once()->andReturn(['pages' => [
            ['url' => $origin.'/', 'lastmod' => null],
            ['url' => $origin.'/huong-dan', 'lastmod' => null],
        ]]);
        Http::preventStrayRequests();
        Http::fake([
            $origin.'/robots.txt' => Http::response("User-agent: *\nSitemap: {$origin}/sitemap.xml\n"),
            $origin.'/sitemap.xml' => Http::response('<sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"><sitemap><loc>'.$origin.'/sitemap-pages.xml</loc></sitemap></sitemapindex>'),
            $origin.'/sitemap-pages.xml' => Http::response('<urlset><url><loc>'.$origin.'/</loc></url><url><loc>'.$origin.'/huong-dan</loc></url></urlset>'),
            $origin.'/' => Http::response('<html><head><title>Trang chủ</title><meta name="description" content="Mô tả trang chủ"><link rel="canonical" href="'.$origin.'/"></head><body><main><h1>Trang chủ</h1></main><template id="page-navigation-template"><h1>Skeleton 1</h1><h1>Skeleton 2</h1></template></body></html>'),
            $origin.'/huong-dan' => Http::response('<html><head><title>Hướng dẫn</title><meta name="description" content="Mô tả hướng dẫn"><link rel="canonical" href="'.$origin.'/huong-dan"></head><body><main><h1>Một</h1><h1>Hai</h1></main><template><h1>Bỏ qua</h1></template></body></html>'),
        ]);

        $report = app(SeoHealthMonitor::class)->audit();
        $rows = collect($report['checks'])->keyBy('url');

        $this->assertSame(1, $report['issues']);
        $this->assertSame([], $rows[$origin.'/']['issues']);
        $this->assertSame(['h1_count'], $rows[$origin.'/huong-dan']['issues']);
    }
}
