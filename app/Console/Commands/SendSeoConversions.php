<?php

namespace App\Console\Commands;

use App\Services\SeoConversionTracker;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

class SendSeoConversions extends Command
{
    protected $signature = 'seo:send-conversions {--validate : Validate the Measurement Protocol payload without recording events}';

    protected $description = 'Collect verified order milestones and deliver consented GA4 conversions';

    public function handle(SeoConversionTracker $tracker): int
    {
        if (! app()->environment('production') || ! config('seo.ga4_enabled')) {
            if ($this->option('validate')) {
                $this->error('GA4 is disabled or environment is not production.');

                return self::FAILURE;
            }

            return self::SUCCESS;
        }
        if ($this->option('validate')) {
            return $this->validateProtocol();
        }
        $lock = Cache::lock('seo:send-conversions', 300);
        if (! $lock->get()) {
            return self::SUCCESS;
        }
        try {
            DB::table('seo_analytics_consents')->where('expires_at', '<=', now())->whereNotNull('client_id')->update(['client_id' => null, 'updated_at' => now()]);
            $tracker->syncOrders();
            DB::table('seo_conversion_events')->where('state', 'pending')->where('occurred_at', '<', now()->subHours(71))->update(['state' => 'expired', 'updated_at' => now()]);
            DB::table('seo_conversion_events')->where('state', 'sending')->where('updated_at', '<', now()->subMinutes(10))->update(['state' => 'unknown', 'updated_at' => now()]);
            $secretFile = config('seo.ga4_api_secret_file');
            $secret = is_string($secretFile) && is_file($secretFile) && is_readable($secretFile) ? trim((string) file_get_contents($secretFile)) : null;
            $measurement = config('seo.ga4_measurement_id');
            if (! is_string($secret) || $secret === '' || ! is_string($measurement) || ! preg_match('/^G-[A-Z0-9]{4,20}$/D', $measurement)) {
                $this->warn('GA4 Measurement Protocol chưa được cấu hình; sự kiện chỉ lưu nội bộ.');

                return self::SUCCESS;
            }
            $events = DB::table('seo_conversion_events')->where('state', 'pending')->orderBy('id')->limit(30)->get();
            $accepted = 0;
            foreach ($events as $event) {
                $consent = DB::table('seo_analytics_consents')->where('id', $event->consent_id)->whereNotNull('client_id')->where('expires_at', '>', now())->first();
                if (! $consent || ! in_array($event->event_name, SeoConversionTracker::EVENTS, true)) {
                    $this->state($event->id, 'revoked');

                    continue;
                }
                // Mark before sending. Ambiguous delivery is never blindly retried.
                if (! DB::table('seo_conversion_events')->where('id', $event->id)->where('state', 'pending')->update(['state' => 'sending', 'updated_at' => now()])) {
                    continue;
                }
                try {
                    $time = CarbonImmutable::parse($event->occurred_at);
                    $response = $this->googleRequest(10)->post('https://www.google-analytics.com/mp/collect?'.http_build_query(['measurement_id' => $measurement, 'api_secret' => $secret]), [
                        'client_id' => Crypt::decryptString($consent->client_id),
                        'timestamp_micros' => (int) $time->format('Uu'),
                        'consent' => ['ad_user_data' => 'DENIED', 'ad_personalization' => 'DENIED'],
                        'events' => [['name' => $event->event_name, 'params' => ['engagement_time_msec' => 1]]],
                    ]);
                    if ($response->successful()) {
                        $this->state($event->id, 'accepted');
                        $accepted++;
                    } else {
                        $this->state($event->id, 'failed');
                    }
                } catch (Throwable) {
                    $this->state($event->id, 'unknown');
                }
            }
            $this->info("GA4 tiếp nhận {$accepted} sự kiện; cần đối chiếu báo cáo.");

            return self::SUCCESS;
        } finally {
            $lock->release();
        }
    }

    private function validateProtocol(): int
    {
        $file = config('seo.ga4_api_secret_file');
        $secret = is_string($file) && is_file($file) && is_readable($file) ? trim((string) file_get_contents($file)) : '';
        $measurement = config('seo.ga4_measurement_id');
        if ($secret === '' || ! is_string($measurement) || ! preg_match('/^G-[A-Z0-9]{4,20}$/D', $measurement)) {
            $this->error('Measurement Protocol chưa được cấu hình.');

            return self::FAILURE;
        }
        try {
            $response = $this->googleRequest(15)->post('https://www.google-analytics.com/debug/mp/collect?'.http_build_query(['measurement_id' => $measurement, 'api_secret' => $secret]), [
                'client_id' => '123456789.123456789',
                'validation_behavior' => 'ENFORCE_RECOMMENDATIONS',
                'consent' => ['ad_user_data' => 'DENIED', 'ad_personalization' => 'DENIED'],
                'events' => array_map(fn (string $name): array => ['name' => $name, 'params' => ['engagement_time_msec' => 1]], SeoConversionTracker::EVENTS),
            ]);
            if (! $response->successful() || $response->json('validationMessages') !== []) {
                $this->error('GA4 validation chưa đạt.');

                return self::FAILURE;
            }
            $this->info('GA4 debug validation PASS (5 events; no events recorded).');

            return self::SUCCESS;
        } catch (Throwable) {
            $this->error('Không kết nối được GA4 validation.');

            return self::FAILURE;
        }
    }

    private function googleRequest(int $timeout): PendingRequest
    {
        $request = Http::connectTimeout(5)->timeout($timeout)->withoutRedirecting();
        if (config('seo.ga4_dns_over_https')) {
            if (! defined('CURLOPT_DOH_URL')) {
                throw new RuntimeException('GA4 DNS-over-HTTPS requires libcurl support.');
            }

            $request->withOptions(['curl' => [CURLOPT_DOH_URL => 'https://dns.google/dns-query']]);
        }

        return $request;
    }

    private function state(int $id, string $state): void
    {
        DB::table('seo_conversion_events')->where('id', $id)->update(['state' => $state, 'updated_at' => now()]);
    }
}
