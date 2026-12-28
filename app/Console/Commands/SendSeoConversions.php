<?php

namespace App\Console\Commands;

use App\Models\AppSetting;
use App\Services\AdminNotificationService;
use App\Services\SeoConversionTracker;
use Carbon\CarbonImmutable;
use GuzzleHttp\TransferStats;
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
        $settings = AppSetting::current();
        if (! app()->environment('production') || ! $settings->isGa4Enabled()) {
            if ($this->option('validate')) {
                $this->error('GA4 is disabled or environment is not production.');

                return self::FAILURE;
            }

            return self::SUCCESS;
        }
        if ($this->option('validate')) {
            return $this->validateProtocol();
        }
        $lock = Cache::lock('seo:send-conversions', 600);
        if (! $lock->get()) {
            return self::SUCCESS;
        }
        try {
            DB::table('seo_analytics_consents')->where('expires_at', '<=', now())->whereNotNull('client_id')->update(['client_id' => null, 'session_id' => null, 'session_observed_at' => null, 'updated_at' => now()]);
            $tracker->syncOrders();
            DB::table('seo_conversion_events')->where('state', 'pending')->where('occurred_at', '<', now()->subHours(71))->update(['state' => 'expired', 'session_id' => null, 'updated_at' => now()]);
            DB::table('seo_conversion_events')->where('state', 'sending')->where('updated_at', '<', now()->subMinutes(10))->update(['state' => 'unknown', 'session_id' => null, 'updated_at' => now()]);
            $secretFile = config('seo.ga4_api_secret_file');
            $secret = is_string($secretFile) && is_file($secretFile) && is_readable($secretFile) ? trim((string) file_get_contents($secretFile)) : null;
            $measurement = $settings->effectiveGa4MeasurementId();
            if (! is_string($secret) || $secret === '' || ! is_string($measurement) || ! preg_match('/^G-[A-Z0-9]{4,20}$/D', $measurement)) {
                $this->warn('GA4 Measurement Protocol chưa được cấu hình; sự kiện chỉ lưu nội bộ.');
                $this->notifyFailure('GA4 Measurement Protocol chưa được cấu hình nên sự kiện chuyển đổi không thể gửi đi.');

                return self::FAILURE;
            }
            $events = DB::table('seo_conversion_events')->where('state', 'pending')->orderBy('id')->limit(30)->get();
            if ($events->isEmpty()) {
                return self::SUCCESS;
            }
            $transportError = null;
            try {
                $request = $this->googleRequest(10)->withOptions(['on_stats' => function (TransferStats $stats) use (&$transportError): void {
                    $transportError = ! $stats->hasResponse() && $stats->getHandlerStat('size_upload') !== null
                        && (float) $stats->getHandlerStat('size_upload') === 0.0 ? $stats->getHandlerErrorData() : null;
                }]);
            } catch (Throwable) {
                $this->error('GA4 DNS resolution failed; pending events retained.');
                $this->notifyFailure('Không phân giải được DNS GA4 (hoặc lỗi cấu hình DoH); sự kiện chờ được giữ lại.');

                return self::FAILURE;
            }
            $accepted = 0;
            $deliveryFailed = false;
            foreach ($events as $event) {
                $consent = DB::table('seo_analytics_consents')->where('id', $event->consent_id)->whereNotNull('client_id')->where('expires_at', '>', now())->first();
                if (! $consent || ! in_array($event->event_name, SeoConversionTracker::EVENTS, true)) {
                    DB::table('seo_conversion_events')->where('id', $event->id)->where('state', 'pending')->update(['state' => 'revoked', 'session_id' => null, 'updated_at' => now()]);

                    continue;
                }
                // Mark before sending. Ambiguous delivery is never blindly retried.
                if (! DB::table('seo_conversion_events')->where('id', $event->id)->where('state', 'pending')
                    ->whereExists(function ($query): void {
                        $query->selectRaw('1')->from('seo_analytics_consents')
                            ->whereColumn('seo_analytics_consents.id', 'seo_conversion_events.consent_id')
                            ->whereNotNull('client_id')->where('expires_at', '>', now());
                    })->update(['state' => 'sending', 'updated_at' => now()])) {
                    continue;
                }
                $transportError = null;
                try {
                    $time = CarbonImmutable::parse($event->occurred_at);
                    $params = ['engagement_time_msec' => 1];
                    if ($event->session_id !== null) {
                        $sessionId = (int) Crypt::decryptString($event->session_id);
                        if ($sessionId <= $time->timestamp && $sessionId > now()->subHours(24)->timestamp) {
                            $params['session_id'] = $sessionId;
                        }
                    }
                    $response = $request->post('https://www.google-analytics.com/mp/collect?'.http_build_query(['measurement_id' => $measurement, 'api_secret' => $secret]), [
                        'client_id' => Crypt::decryptString($consent->client_id),
                        'timestamp_micros' => (int) $time->format('Uu'),
                        'consent' => ['ad_user_data' => 'DENIED', 'ad_personalization' => 'DENIED'],
                        'events' => [['name' => $event->event_name, 'params' => $params]],
                    ]);
                    if ($response->successful()) {
                        $this->state($event->id, 'accepted');
                        $accepted++;
                    } else {
                        $this->state($event->id, $response->serverError() || in_array($response->status(), [408, 429], true) ? 'unknown' : 'failed');
                        $deliveryFailed = true;

                        break;
                    }
                } catch (Throwable) {
                    // Only DNS/proxy resolution or connection establishment errors prove no delivery.
                    $this->state($event->id, in_array($transportError, [5, 6, 7], true) ? 'pending' : 'unknown');
                    $deliveryFailed = true;

                    break;
                }
            }
            $this->info("GA4 tiếp nhận {$accepted} sự kiện; cần đối chiếu báo cáo.");

            if ($deliveryFailed) {
                $this->notifyFailure("Gửi sự kiện GA4 thất bại sau {$accepted} sự kiện thành công. Kiểm tra kết nối và nhật ký.");

                return self::FAILURE;
            }

            return self::SUCCESS;
        } finally {
            $lock->release();
        }
    }

    private function notifyFailure(string $detail): void
    {
        app(AdminNotificationService::class)->send(
            'Gửi sự kiện GA4 thất bại',
            $detail,
            'warning',
            deduplicationKey: 'scheduled-failed:seo:send-conversions',
        );
    }

    private function validateProtocol(): int
    {
        $file = config('seo.ga4_api_secret_file');
        $secret = is_string($file) && is_file($file) && is_readable($file) ? trim((string) file_get_contents($file)) : '';
        $measurement = AppSetting::current()->effectiveGa4MeasurementId();
        if ($secret === '' || ! is_string($measurement) || ! preg_match('/^G-[A-Z0-9]{4,20}$/D', $measurement)) {
            $this->error('Measurement Protocol chưa được cấu hình.');

            return self::FAILURE;
        }
        try {
            $response = $this->googleRequest(15)->post('https://www.google-analytics.com/debug/mp/collect?'.http_build_query(['measurement_id' => $measurement, 'api_secret' => $secret]), [
                'client_id' => '123456789.123456789',
                'validation_behavior' => 'ENFORCE_RECOMMENDATIONS',
                'consent' => ['ad_user_data' => 'DENIED', 'ad_personalization' => 'DENIED'],
                'events' => array_map(fn (string $name): array => ['name' => $name, 'params' => ['engagement_time_msec' => 1] + (in_array($name, ['sign_up', 'affiliate_link_created', 'affiliate_click'], true) ? ['session_id' => now()->timestamp] : [])], SeoConversionTracker::EVENTS),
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
        if (defined('CURLOPT_FRESH_CONNECT') && defined('CURLOPT_FORBID_REUSE')) {
            // A fresh connection avoids implicit replays of a stale pooled connection.
            $request->withOptions(['curl' => [CURLOPT_FRESH_CONNECT => true, CURLOPT_FORBID_REUSE => true]]);
        }
        if (AppSetting::current()->isGa4DnsOverHttpsEnabled()) {
            if (! defined('CURLOPT_RESOLVE')) {
                throw new RuntimeException('GA4 DNS-over-HTTPS requires libcurl support.');
            }

            // Guzzle permits explicit host resolution, but rejects CURLOPT_DOH_URL.
            // Resolve the fixed host over HTTPS without sending any event data or credentials.
            $dns = Http::connectTimeout(5)->timeout(10)->withoutRedirecting()
                ->get('https://dns.google/resolve', ['name' => 'www.google-analytics.com', 'type' => 'A']);
            $answers = $dns->json('Answer');
            $addresses = [];
            if ($dns->successful() && $dns->json('Status') === 0 && is_array($answers)) {
                foreach ($answers as $answer) {
                    $ip = $answer['data'] ?? null;
                    if (($answer['type'] ?? null) === 1 && is_string($ip)
                        && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                        $addresses[] = $ip;
                    }
                }
            }
            if ($addresses === []) {
                throw new RuntimeException('GA4 DNS-over-HTTPS returned no public IPv4 addresses.');
            }
            $request->withOptions(['curl' => [
                CURLOPT_FRESH_CONNECT => true,
                CURLOPT_FORBID_REUSE => true,
                CURLOPT_RESOLVE => ['www.google-analytics.com:443:'.implode(',', array_unique($addresses))],
            ]]);
        }

        return $request;
    }

    private function state(int $id, string $state): void
    {
        $values = ['state' => $state, 'updated_at' => now()];
        if ($state !== 'pending') {
            $values['session_id'] = null;
        }
        DB::table('seo_conversion_events')->where('id', $id)->where('state', 'sending')->update($values);
    }
}
