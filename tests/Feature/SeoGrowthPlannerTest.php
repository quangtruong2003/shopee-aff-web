<?php

namespace Tests\Feature;

use App\Models\Article;
use App\Services\GoogleSeoReporting;
use App\Services\SeoGrowthPlanner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SeoGrowthPlannerTest extends TestCase
{
    use RefreshDatabase;

    public function test_opportunities_use_observed_impressions_and_never_invent_missing_metrics(): void
    {
        $google = $this->mock(GoogleSeoReporting::class);
        $google->shouldReceive('report')->with('gsc')->once()->andReturn(['status' => 'ok', 'data' => [
            'from' => '2026-11-14', 'to' => '2026-12-11',
            'queries' => [
                ['query' => 'check giá sản phẩm', 'impressions' => 30, 'position' => 12, 'ctr' => 1],
                ['query' => 'voucher mua sắm', 'impressions' => 2, 'position' => 2, 'ctr' => 0],
                ['query' => 'hoàn tiền', 'impressions' => 20, 'position' => null, 'ctr' => null],
            ],
        ]]);
        $rows = app(SeoGrowthPlanner::class)->opportunities()['rows'];
        $this->assertCount(1, $rows);
        $this->assertSame('check giá sản phẩm', $rows[0]['query']);
        $this->assertStringContainsString('liên kết nội bộ', $rows[0]['recommendation']);
    }

    public function test_priority_shortlist_is_bounded_and_maps_to_existing_landing_pages(): void
    {
        $rows = app(SeoGrowthPlanner::class)->priorityKeywords();
        $this->assertCount(50, $rows);
        $this->assertCount(50, array_unique(array_column($rows, 'term')));
        foreach ($rows as $row) {
            $this->assertArrayHasKey($row['route'], config('seo.pages'));
        }
    }

    public function test_editorial_queue_does_not_approve_or_publish_articles(): void
    {
        $draft = Article::factory()->create(['status' => 'draft', 'reviewed' => false, 'published_at' => null]);
        $old = Article::factory()->published()->create(['published_at' => now()->subDays(100), 'updated_at' => now()->subDays(95)]);
        $queue = app(SeoGrowthPlanner::class)->editorialQueue();
        $this->assertTrue($queue['drafts']->contains('id', $draft->id));
        $this->assertTrue($queue['review']->contains('id', $old->id));
        $this->assertFalse($draft->fresh()->reviewed);
        $this->assertNull($draft->fresh()->published_at);
    }
}
