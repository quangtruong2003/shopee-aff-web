<?php

namespace App\Services;

use App\Models\AppSetting;
use Firebase\JWT\JWT;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

class GoogleSeoReporting
{
    private const TOKEN_URL = 'https://oauth2.googleapis.com/token';

    public function configured(string $source): bool
    {
        $settings = AppSetting::current();
        $origin = $settings->effectiveSeoOrigin();

        return $settings->isSeoGoogleReportingEnabled()
            && is_readable((string) config('seo.google_reporting_credential_file'))
            && match ($source) {
                'gsc' => in_array($settings->effectiveSeoGscProperty(), ['sc-domain:'.parse_url($origin, PHP_URL_HOST), $origin.'/'], true),
                'ga4' => preg_match('/^[1-9][0-9]{0,19}$/D', (string) ($settings->effectiveSeoGa4PropertyId() ?? '')) === 1,
                default => false,
            };
    }

    public function report(string $source): array
    {
        if (! $this->configured($source)) {
            return ['status' => 'unconfigured', 'data' => null];
        }

        $key = $this->cacheKey($source);

        return ['status' => Cache::get($key.'.status', 'pending'), 'data' => Cache::get($key.'.data')];
    }

    public function sync(string $source): bool
    {
        if (! $this->configured($source)) {
            return false;
        }

        $key = $this->cacheKey($source);
        try {
            $token = $this->token($source);
            $end = now('America/Los_Angeles')->subDays(3);
            $start = $end->copy()->subDays(27)->toDateString();
            $end = $end->toDateString();
            $data = match ($source) {
                'gsc' => $this->searchConsole($token, $start, $end),
                'ga4' => $this->analytics($token, $start, $end),
            };
            Cache::put($key.'.data', $data + ['from' => $start, 'to' => $end, 'synced_at' => now()->toIso8601String()], now()->addDays(7));
            Cache::put($key.'.status', 'ok', now()->addDays(7));

            return true;
        } catch (Throwable) {
            // Never log provider bodies, access tokens or credential material.
            Cache::put($key.'.status', 'error', now()->addDays(7));

            return false;
        }
    }

    private function cacheKey(string $source): string
    {
        $settings = AppSetting::current();
        $property = $source === 'gsc' ? $settings->effectiveSeoGscProperty() : ($settings->effectiveSeoGa4PropertyId() ?? '');

        return 'seo.google-report.v1.'.$source.'.'.hash('sha256', (string) $property);
    }

    private function token(string $source): string
    {
        $credentials = json_decode((string) file_get_contents(config('seo.google_reporting_credential_file')), true, flags: JSON_THROW_ON_ERROR);
        if (($credentials['type'] ?? null) !== 'service_account' || ! is_string($credentials['private_key'] ?? null) || ! filter_var($credentials['client_email'] ?? '', FILTER_VALIDATE_EMAIL)) {
            throw new RuntimeException('Invalid reporting credential.');
        }

        $now = now()->timestamp;
        $scope = $source === 'gsc' ? 'https://www.googleapis.com/auth/webmasters.readonly' : 'https://www.googleapis.com/auth/analytics.readonly';
        $assertion = JWT::encode([
            'iss' => $credentials['client_email'],
            'scope' => $scope,
            'aud' => self::TOKEN_URL,
            'iat' => $now,
            'exp' => $now + 300,
        ], $credentials['private_key'], 'RS256');

        $response = Http::asForm()->acceptJson()->withoutRedirecting()->connectTimeout(3)->timeout(10)->post(self::TOKEN_URL, [
            'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
            'assertion' => $assertion,
        ]);
        $token = $response->json('access_token');
        if (! $response->successful() || ! is_string($token) || $token === '') {
            throw new RuntimeException('Reporting authorization failed.');
        }

        return $token;
    }

    private function post(string $token, string $url, array $body): array
    {
        $response = Http::withToken($token)->acceptJson()->withoutRedirecting()->connectTimeout(3)->timeout(15)->post($url, $body);
        $json = $response->json();
        if (! $response->successful() || ! is_array($json)) {
            throw new RuntimeException('Reporting request failed.');
        }

        return $json;
    }

    private function searchConsole(string $token, string $start, string $end): array
    {
        $settings = AppSetting::current();
        $property = $settings->effectiveSeoGscProperty();
        $baseOrigin = $settings->effectiveSeoOrigin();
        $url = 'https://www.googleapis.com/webmasters/v3/sites/'.rawurlencode($property).'/searchAnalytics/query';
        $period = ['startDate' => $start, 'endDate' => $end, 'type' => 'web', 'dataState' => 'final'];
        $totals = $this->post($token, $url, $period)['rows'][0] ?? [];
        $queries = $this->post($token, $url, $period + ['dimensions' => ['query'], 'rowLimit' => 250])['rows'] ?? [];
        $rows = [];
        foreach ($queries as $row) {
            if (is_string($row['keys'][0] ?? null)) {
                $rows[] = ['query' => mb_substr($row['keys'][0], 0, 300)] + $this->metrics($row);
            }
        }

        $daily = [];
        foreach ($this->post($token, $url, $period + ['dimensions' => ['date'], 'rowLimit' => 31])['rows'] ?? [] as $row) {
            if (is_string($row['keys'][0] ?? null)) {
                $daily[] = ['date' => $row['keys'][0]] + $this->metrics($row);
            }
        }
        usort($daily, fn (array $a, array $b): int => strcmp($a['date'], $b['date']));
        $queryPages = [];
        $origin = $baseOrigin.'/';
        foreach ($this->post($token, $url, $period + ['dimensions' => ['query', 'page'], 'rowLimit' => 250])['rows'] ?? [] as $row) {
            if (is_string($row['keys'][0] ?? null) && is_string($row['keys'][1] ?? null) && str_starts_with($row['keys'][1], $origin)) {
                $queryPages[] = ['query' => mb_substr($row['keys'][0], 0, 300), 'page' => $row['keys'][1]] + $this->metrics($row);
            }
        }

        $inspections = [];
        foreach (SeoHealthMonitor::CORE_PATHS as $path) {
            $inspectionUrl = $baseOrigin.$path;
            try {
                $index = $this->post($token, 'https://searchconsole.googleapis.com/v1/urlInspection/index:inspect', [
                    'inspectionUrl' => $inspectionUrl,
                    'siteUrl' => $property,
                    'languageCode' => 'vi-VN',
                ])['inspectionResult']['indexStatusResult'] ?? [];
                $inspections[$path] = array_intersect_key($index, array_flip(['verdict', 'coverageState', 'robotsTxtState', 'indexingState', 'pageFetchState', 'lastCrawlTime', 'googleCanonical', 'userCanonical']));
            } catch (Throwable) {
                // Unavailable inspection is not a negative index verdict.
                $inspections[$path] = null;
            }
        }

        return ['totals' => $this->metrics($totals), 'queries' => $rows, 'daily' => $daily, 'query_pages' => $queryPages, 'inspection' => $inspections['/'], 'inspections' => $inspections];
    }

    private function metrics(array $row): array
    {
        return [
            'clicks' => max(0, (int) ($row['clicks'] ?? 0)),
            'impressions' => max(0, (int) ($row['impressions'] ?? 0)),
            'ctr' => isset($row['ctr']) ? round((float) $row['ctr'] * 100, 2) : null,
            'position' => isset($row['position']) && (float) $row['position'] >= 1 ? round((float) $row['position'], 2) : null,
        ];
    }

    private function analytics(string $token, string $start, string $end): array
    {
        $property = (string) (AppSetting::current()->effectiveSeoGa4PropertyId() ?? '');
        $json = $this->post($token, 'https://analyticsdata.googleapis.com/v1beta/properties/'.$property.':runReport', [
            'dateRanges' => [['startDate' => $start, 'endDate' => $end]],
            'metrics' => [['name' => 'sessions'], ['name' => 'activeUsers'], ['name' => 'engagedSessions']],
            'dimensionFilter' => ['filter' => ['fieldName' => 'sessionDefaultChannelGroup', 'stringFilter' => ['matchType' => 'EXACT', 'value' => 'Organic Search']]],
        ]);
        $values = $json['rows'][0]['metricValues'] ?? [];

        return [
            'sessions' => isset($values[0]['value']) ? max(0, (int) $values[0]['value']) : null,
            'active_users' => isset($values[1]['value']) ? max(0, (int) $values[1]['value']) : null,
            'engaged_sessions' => isset($values[2]['value']) ? max(0, (int) $values[2]['value']) : null,
            'thresholded' => (bool) ($json['metadata']['subjectToThresholding'] ?? false),
        ];
    }
}
