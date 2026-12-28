<?php

namespace App\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class SeoSearchInsights
{
    private const SNAPSHOT = 'seo.search-insights.snapshot.v1';

    public function __construct(private GoogleSeoReporting $google, private SeoManager $seo) {}

    public function report(): array
    {
        $native = $this->google->report('gsc');
        $data = $native['data'];
        if (isset($data['daily'], $data['query_pages']) && $native['status'] === 'ok') {
            return ['source' => 'google_api', 'data' => $data, 'overlaps' => $this->overlaps($data['query_pages'])];
        }

        $snapshot = Cache::get(self::SNAPSHOT);
        if (($snapshot['property'] ?? null) !== rtrim($this->seo->origin(), '/').'/') {
            $snapshot = null;
        }
        if ($snapshot !== null && (! $data || ($snapshot['to'] ?? '') >= ($data['to'] ?? ''))) {
            return ['source' => 'manual_google_snapshot', 'data' => $snapshot, 'overlaps' => $this->overlaps($snapshot['query_pages'])];
        }
        if (isset($data['daily'], $data['query_pages'])) {
            return ['source' => 'google_api_stale', 'data' => $data, 'overlaps' => $this->overlaps($data['query_pages'])];
        }

        return ['source' => null, 'data' => null, 'overlaps' => []];
    }

    public function import(array $input): void
    {
        $origin = rtrim($this->seo->origin(), '/');
        $rules = [
            'property' => ['required', 'string', 'in:'.$origin.'/'],
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from', 'before_or_equal:today'],
            'daily' => ['present', 'array', 'max:31'],
            'daily.*.date' => ['required', 'date_format:Y-m-d', 'distinct', 'after_or_equal:from', 'before_or_equal:to'],
            'query_pages' => ['present', 'array', 'max:250'],
            'query_pages.*.query' => ['required', 'string', 'max:300'],
            'query_pages.*.page' => ['required', 'url:https', 'max:2048', 'starts_with:'.$origin.'/'],
        ];
        foreach (['daily', 'query_pages'] as $group) {
            $rules[$group.'.*.clicks'] = ['required', 'integer', 'min:0'];
            $rules[$group.'.*.impressions'] = ['required', 'integer', 'min:0'];
            $rules[$group.'.*.position'] = ['present', 'nullable', 'numeric', 'min:1'];
            $rules[$group.'.*.ctr'] = ['present', 'nullable', 'numeric', 'between:0,100'];
        }
        $data = Validator::make($input, $rules)->validate();
        if (Carbon::parse($data['from'])->diffInDays(Carbon::parse($data['to'])) > 30) {
            throw ValidationException::withMessages(['to' => 'Maximum report window is 31 days.']);
        }
        foreach (array_merge($data['daily'], $data['query_pages']) as $row) {
            if ($row['clicks'] > $row['impressions']) {
                throw ValidationException::withMessages(['clicks' => 'Clicks exceed impressions.']);
            }
        }
        // Keep only the validated aggregate fields, not arbitrary nested input.
        $data['daily'] = collect($data['daily'])->map(fn (array $row): array => array_intersect_key($row, array_flip(['date', 'clicks', 'impressions', 'position', 'ctr'])))->sortBy('date')->values()->all();
        $data['query_pages'] = collect($data['query_pages'])->map(fn (array $row): array => array_intersect_key($row, array_flip(['query', 'page', 'clicks', 'impressions', 'position', 'ctr'])))->values()->all();
        $existing = Cache::get(self::SNAPSHOT);
        if ($existing && $existing['to'] > $data['to']) {
            throw ValidationException::withMessages(['to' => 'An older snapshot cannot replace a newer one.']);
        }
        $data['synced_at'] = now()->toIso8601String();
        Cache::put(self::SNAPSHOT, $data, now()->addDays(14));
    }

    public function overlaps(array $rows): array
    {
        return collect($rows)->filter(fn (array $row): bool => ($row['impressions'] ?? 0) >= 5)
            ->groupBy('query')->map(function ($pages, string $query): ?array {
                $pages = $pages->unique('page')->sortByDesc('impressions')->values();
                if ($pages->count() < 2) {
                    return null;
                }

                return ['query' => $query, 'pages' => $pages->take(5)->all(), 'impressions' => $pages->sum('impressions')];
            })->filter()->sortByDesc('impressions')->take(20)->values()->all();
    }
}
