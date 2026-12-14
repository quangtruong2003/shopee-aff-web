<?php

namespace Tests\Feature;

use App\Services\GoogleSeoReporting;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class GoogleSeoReportingTest extends TestCase
{
    private ?string $credentialFile = null;

    protected function tearDown(): void
    {
        if ($this->credentialFile && is_file($this->credentialFile)) {
            unlink($this->credentialFile);
        }
        parent::tearDown();
    }

    public function test_missing_credentials_are_not_reported_as_zero_traffic(): void
    {
        Http::fake();
        config(['seo.google_reporting_enabled' => false]);
        $reporting = app(GoogleSeoReporting::class);
        $this->assertSame(['status' => 'unconfigured', 'data' => null], $reporting->report('gsc'));
        $this->assertFalse($reporting->sync('gsc'));
        Http::assertNothingSent();
    }

    public function test_reports_use_readonly_scopes_and_keep_last_success_on_failure(): void
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $this->assertNotFalse($key);
        $this->assertTrue(openssl_pkey_export($key, $privateKey));
        $this->credentialFile = tempnam(sys_get_temp_dir(), 'seo-report-');
        file_put_contents($this->credentialFile, json_encode([
            'type' => 'service_account',
            'client_email' => 'seo-test@example.test',
            'private_key' => $privateKey,
        ], JSON_THROW_ON_ERROR));
        config([
            'seo.google_reporting_enabled' => true,
            'seo.google_reporting_credential_file' => $this->credentialFile,
            'seo.gsc_property' => 'sc-domain:hoantienshopee.online',
            'seo.ga4_property_id' => '123456',
        ]);
        Http::preventStrayRequests();
        Http::fake([
            'https://oauth2.googleapis.com/token' => Http::sequence()->push(['access_token' => 'test-token'])->push(['access_token' => 'test-token'])->push(['error' => 'forbidden'], 403),
            'https://www.googleapis.com/webmasters/v3/sites/*' => fn ($request) => Http::response([
                'rows' => match ($request['dimensions'] ?? []) {
                    ['query'] => [['keys' => ['check giá Shopee'], 'clicks' => 2, 'impressions' => 10, 'ctr' => 0.2, 'position' => 7.2]],
                    ['date'] => [['keys' => [$request['endDate']], 'clicks' => 1, 'impressions' => 5, 'ctr' => 0.2, 'position' => 8]],
                    ['query', 'page'] => [['keys' => ['check giá Shopee', 'https://hoantienshopee.online/check-gia-shopee'], 'clicks' => 2, 'impressions' => 10, 'ctr' => 0.2, 'position' => 7.2]],
                    default => [['clicks' => 3, 'impressions' => 30, 'ctr' => 0.1, 'position' => 9.1]],
                },
            ]),
            'https://searchconsole.googleapis.com/v1/urlInspection/index:inspect' => Http::response([
                'inspectionResult' => ['indexStatusResult' => ['verdict' => 'PASS', 'coverageState' => 'Indexed']],
            ]),
            'https://analyticsdata.googleapis.com/v1beta/properties/123456:runReport' => Http::response([
                'rows' => [['metricValues' => [['value' => '6'], ['value' => '5'], ['value' => '4']]]],
            ]),
        ]);

        $reporting = app(GoogleSeoReporting::class);
        $this->assertTrue($reporting->sync('gsc'));
        $this->assertTrue($reporting->sync('ga4'));
        $gsc = $reporting->report('gsc');
        $this->assertSame('ok', $gsc['status']);
        $this->assertSame(3, $gsc['data']['totals']['clicks']);
        $this->assertSame('check giá Shopee', $gsc['data']['queries'][0]['query']);
        $this->assertSame('PASS', $gsc['data']['inspection']['verdict']);
        $this->assertSame($gsc['data']['to'], $gsc['data']['daily'][0]['date']);
        $this->assertSame('https://hoantienshopee.online/check-gia-shopee', $gsc['data']['query_pages'][0]['page']);
        $this->assertCount(7, $gsc['data']['inspections']);
        $this->assertSame('PASS', $gsc['data']['inspections']['/check-gia-shopee']['verdict']);
        Http::assertSent(fn ($request) => str_contains($request->url(), '/urlInspection/index:inspect') && $request['inspectionUrl'] === 'https://hoantienshopee.online/check-hoan-tien-shopee');
        $this->assertSame(6, $reporting->report('ga4')['data']['sessions']);
        Http::assertSent(fn ($request) => str_contains($request->url(), '/searchAnalytics/query') && $request->hasHeader('Authorization', 'Bearer test-token'));
        Http::assertSent(fn ($request) => str_contains($request->url(), ':runReport') && $request['dimensionFilter']['filter']['stringFilter']['value'] === 'Organic Search');
        $scopes = Http::recorded(fn ($request) => $request->url() === 'https://oauth2.googleapis.com/token')->map(function (array $exchange): string {
            $payload = explode('.', $exchange[0]['assertion'])[1];

            return json_decode(base64_decode(strtr($payload, '-_', '+/')), true, flags: JSON_THROW_ON_ERROR)['scope'];
        })->values()->all();
        $this->assertSame(['https://www.googleapis.com/auth/webmasters.readonly', 'https://www.googleapis.com/auth/analytics.readonly'], $scopes);

        $this->assertFalse($reporting->sync('gsc'));
        $this->assertSame('error', $reporting->report('gsc')['status']);
        $this->assertSame($gsc['data'], $reporting->report('gsc')['data']);
        config(['seo.gsc_property' => 'sc-domain:other.example']);
        $this->assertSame('unconfigured', $reporting->report('gsc')['status']);
    }
}
