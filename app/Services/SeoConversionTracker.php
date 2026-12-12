<?php

namespace App\Services;

use App\Models\CashbackOrder;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class SeoConversionTracker
{
    public const COOKIE = 'seo_conversion_consent';

    public const EVENTS = ['sign_up', 'affiliate_link_created', 'affiliate_click', 'cashback_order_created', 'cashback_confirmed'];

    public function __construct(private SeoManager $seo) {}

    public function grant(Request $request, string $clientId, ?string $sessionId = null, ?int $expiresAt = null): ?int
    {
        $consent = $this->currentConsent($request);
        $deadline = min($expiresAt ?? now()->addDays(90)->timestamp, now()->addDays(90)->timestamp, $consent ? CarbonImmutable::parse($consent->expires_at)->timestamp : PHP_INT_MAX);
        if ($deadline <= now()->timestamp) {
            $this->revoke($request);

            return null;
        }
        $validSession = $sessionId !== null && (int) $sessionId <= now()->timestamp && (int) $sessionId >= now()->subHours(24)->timestamp;
        $session = [
            'session_id' => $validSession ? Crypt::encryptString($sessionId) : null,
            'session_observed_at' => $validSession ? now() : null,
        ];
        if ($consent && Crypt::decryptString($consent->client_id) === $clientId) {
            DB::table('seo_analytics_consents')->where('id', $consent->id)->whereNotNull('client_id')->update($session + ['expires_at' => CarbonImmutable::createFromTimestamp($deadline, config('app.timezone')), 'updated_at' => now()]);

            return $deadline;
        }
        if ($consent) {
            $this->revoke($request);
        }
        $id = (string) Str::uuid();
        DB::table('seo_analytics_consents')->insert([
            'id' => $id, 'client_id' => Crypt::encryptString($clientId), 'expires_at' => CarbonImmutable::createFromTimestamp($deadline, config('app.timezone')),
            'created_at' => now(), 'updated_at' => now(),
        ] + $session);
        Cookie::queue(self::COOKIE, $id, max(1, (int) ceil(($deadline - now()->timestamp) / 60)), '/', null, true, true, false, 'lax');

        return $deadline;
    }

    public function revoke(Request $request): void
    {
        $id = $request->cookie(self::COOKIE);
        if (is_string($id) && Str::isUuid($id)) {
            DB::table('seo_analytics_consents')->where('id', $id)->update(['client_id' => null, 'session_id' => null, 'session_observed_at' => null, 'expires_at' => now(), 'updated_at' => now()]);
            DB::table('seo_conversion_events')->where('consent_id', $id)->where('state', 'pending')->update(['state' => 'revoked', 'session_id' => null, 'updated_at' => now()]);
        }
        Cookie::queue(Cookie::forget(self::COOKIE, '/'));
    }

    public function currentConsent(Request $request): ?object
    {
        $id = $request->cookie(self::COOKIE);
        if ($request->cookie('seo_analytics_optout') === '1' || ! $this->seo->analyticsId($request) || ! is_string($id) || ! Str::isUuid($id)) {
            return null;
        }

        return DB::table('seo_analytics_consents')->where('id', $id)->whereNotNull('client_id')->where('expires_at', '>', now())->first();
    }

    public function capture(Request $request, string $event, int $entityId, ?int $linkId = null): void
    {
        // Analytics is best-effort; never change the business outcome on telemetry failure.
        try {
            $consent = $this->currentConsent($request);
            if (! $consent || $request->user()?->is_admin || ! in_array($event, ['sign_up', 'affiliate_link_created', 'affiliate_click'], true) || $entityId <= 0) {
                return;
            }
            $sessionId = $consent->session_id && $consent->session_observed_at && CarbonImmutable::parse($consent->session_observed_at)->gt(now()->subMinutes(30))
                ? $consent->session_id : null;
            $this->insert($event, (string) $entityId, $consent->id, $linkId, now(), $sessionId);
        } catch (Throwable) {
            Log::warning('SEO conversion capture failed.');
        }
    }

    public function click(Request $request, int $linkId): void
    {
        $consent = $this->currentConsent($request);
        if (! $consent || $request->user()?->is_admin) {
            return;
        }
        $ownsLink = DB::table('seo_conversion_events')->where('event_name', 'affiliate_link_created')->where('link_id', $linkId)->where('consent_id', $consent->id)->exists();
        if ($ownsLink) {
            $this->capture($request, 'affiliate_click', $linkId, $linkId);
        }
    }

    private function insert(string $event, string $subject, string $consentId, ?int $linkId, \DateTimeInterface $time, ?string $sessionId = null): void
    {
        DB::table('seo_conversion_events')->insertOrIgnore([
            'event_key' => hash_hmac('sha256', $event.':'.$subject, (string) config('app.key')),
            'event_name' => $event, 'consent_id' => $consentId, 'link_id' => $linkId,
            'occurred_at' => $time, 'session_id' => $sessionId, 'state' => 'pending', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function syncOrders(): void
    {
        // A business order can contain multiple item rows. Deduplicate by customer + order,
        // and only attribute orders linked to a conversion captured after opt-in.
        DB::table('cashback_orders as orders')
            ->join('seo_conversion_events as links', function ($join): void {
                $join->on('links.link_id', '=', 'orders.converted_link_id')->where('links.event_name', 'affiliate_link_created');
            })
            ->join('converted_links as converted', 'converted.id', '=', 'orders.converted_link_id')
            ->join('seo_analytics_consents as consent', 'consent.id', '=', 'links.consent_id')
            ->whereColumn('orders.user_id', 'converted.user_id')
            ->whereNotNull('orders.user_id')->whereNotNull('consent.client_id')->where('consent.expires_at', '>', now())
            ->where('orders.updated_at', '>=', now()->subDays(3))
            ->select('orders.id', 'orders.user_id', 'orders.order_id', 'orders.created_at', 'orders.payout_status', 'orders.unlocked_at', 'orders.unlocked_amount_vnd', 'links.consent_id')
            ->chunkById(200, function ($rows): void {
                foreach ($rows as $row) {
                    if ($row->order_id === '') {
                        continue;
                    }
                    $subject = $row->user_id.':'.$row->order_id;
                    $created = CarbonImmutable::parse($row->created_at);
                    if ($created->gte(now()->subHours(71))) {
                        $this->insert('cashback_order_created', $subject, $row->consent_id, null, $created);
                    }
                    if ($row->payout_status === CashbackOrder::PAYOUT_UNLOCKED && $row->unlocked_at && $row->unlocked_amount_vnd > 0) {
                        $unlocked = CarbonImmutable::parse($row->unlocked_at);
                        if ($unlocked->gte(now()->subHours(71))) {
                            $this->insert('cashback_confirmed', $subject, $row->consent_id, null, $unlocked);
                        }
                    }
                }
            }, 'orders.id', 'id');
    }
}
