<?php

namespace App\Services;

use App\Models\Article;

class SeoGrowthPlanner
{
    public function __construct(private GoogleSeoReporting $google) {}

    public function opportunities(): array
    {
        $report = $this->google->report('gsc');
        $data = $report['data'] ?? null;
        if (! $data) {
            return ['status' => $report['status'], 'period' => null, 'rows' => []];
        }

        $rows = collect($data['queries'] ?? [])->filter(fn (array $row): bool => ($row['impressions'] ?? 0) >= 10
            && is_numeric($row['position'] ?? null) && $row['position'] > 0)
            ->map(function (array $row): array {
                $position = (float) $row['position'];
                $ctr = $row['ctr'] ?? null;
                $recommendation = match (true) {
                    $position > 4 && $position <= 20 => 'Cải thiện nội dung, liên kết nội bộ và search intent',
                    $position <= 4 && $ctr !== null && $ctr < 3 => 'Rà soát title và description',
                    $position > 20 => 'Nghiên cứu nội dung chuyên sâu, không tạo trang trùng',
                    default => 'Theo dõi hiệu suất',
                };

                return $row + ['recommendation' => $recommendation];
            })->sortByDesc('impressions')->take(30)->values()->all();

        return ['status' => $report['status'], 'period' => [$data['from'], $data['to']], 'rows' => $rows];
    }

    public function priorityKeywords(): array
    {
        $clusters = config('seo-keywords', []);
        // The original curated cluster order reflects product relevance, not volume or difficulty.
        $rows = [];
        foreach ($clusters as $key => $cluster) {
            foreach (array_slice($cluster['terms'], 0, $key === 'brand' ? 2 : 6) as $term) {
                $rows[] = ['term' => $term, 'cluster' => $cluster['label'], 'route' => $cluster['route'], 'intent' => $cluster['intent']];
            }
        }

        return $rows;
    }

    public function editorialQueue(): array
    {
        // Suggestions only: neither this planner nor the scheduler approves articles.
        $drafts = Article::query()->whereIn('status', ['draft', 'in_review'])
            ->orderBy('created_at')->orderBy('id')->limit(20)->get(['id', 'title', 'slug', 'status', 'updated_at']);
        $review = Article::query()->publiclyVisible()->where('updated_at', '<', now()->subDays(90))
            ->orderBy('updated_at')->orderBy('id')->limit(10)->get(['id', 'title', 'slug', 'updated_at']);

        return ['drafts' => $drafts, 'review' => $review];
    }
}
