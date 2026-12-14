<?php

namespace Tests\Feature;

use App\Services\GoogleSeoReporting;
use App\Services\SeoSearchInsights;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class SeoSearchInsightsTest extends TestCase
{
    private function snapshot(): array
    {
        return [
            'property' => 'https://hoantienshopee.online/',
            'from' => '2026-11-16',
            'to' => '2026-12-13',
            'daily' => [
                ['date' => '2026-12-13', 'clicks' => 1, 'impressions' => 10, 'ctr' => 10, 'position' => 8],
                ['date' => '2026-12-12', 'clicks' => 0, 'impressions' => 0, 'ctr' => null, 'position' => null],
            ],
            'query_pages' => [
                ['query' => 'check gia', 'page' => 'https://hoantienshopee.online/check-gia-shopee', 'clicks' => 1, 'impressions' => 12, 'ctr' => 8.33, 'position' => 7],
                ['query' => 'check gia', 'page' => 'https://hoantienshopee.online/lich-su-gia-shopee', 'clicks' => 0, 'impressions' => 6, 'ctr' => 0, 'position' => 15],
                ['query' => 'check gia', 'page' => 'https://hoantienshopee.online/', 'clicks' => 0, 'impressions' => 1, 'ctr' => 0, 'position' => 20],
            ],
        ];
    }

    public function test_import_is_labeled_and_detects_only_supported_overlap_signals(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 14));
        config(['seo.google_reporting_enabled' => false]);
        $insights = app(SeoSearchInsights::class);
        $this->assertNull($insights->report()['data']);
        $input = $this->snapshot();
        $input['daily'][0]['private_extra'] = 'never store';
        $insights->import($input);
        $report = $insights->report();
        $this->assertSame('manual_google_snapshot', $report['source']);
        $this->assertSame('2026-12-12', $report['data']['daily'][0]['date']);
        $this->assertNull($report['data']['daily'][0]['position']);
        $this->assertArrayNotHasKey('private_extra', $report['data']['daily'][1]);
        $this->assertCount(1, $report['overlaps']);
        $this->assertCount(2, $report['overlaps'][0]['pages']);
        $this->assertSame(18, $report['overlaps'][0]['impressions']);
    }

    public function test_foreign_property_and_foreign_page_are_rejected(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 14));
        config(['seo.google_reporting_enabled' => false]);
        $insights = app(SeoSearchInsights::class);
        $input = $this->snapshot();
        foreach (['property', 'page'] as $invalid) {
            $bad = $input;
            if ($invalid === 'property') {
                $bad['property'] = 'https://other.example/';
            } else {
                $bad['query_pages'][0]['page'] = 'https://hoantienshopee.online.evil.example/';
            }
            try {
                $insights->import($bad);
                $this->fail('Invalid property or page was accepted.');
            } catch (ValidationException) {
                $this->assertNull($insights->report()['data']);
            }
        }
    }

    public function test_live_google_data_is_preferred_when_available(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 14));
        $google = $this->mock(GoogleSeoReporting::class);
        $data = $this->snapshot() + ['synced_at' => now()->toIso8601String()];
        $google->shouldReceive('report')->with('gsc')->andReturn(['status' => 'ok', 'data' => $data]);
        $insights = app(SeoSearchInsights::class);
        $insights->import($this->snapshot());
        $this->assertSame('google_api', $insights->report()['source']);
    }
}
