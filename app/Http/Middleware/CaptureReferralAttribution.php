<?php

namespace App\Http\Middleware;

use App\Models\AppSetting;
use App\Services\ReferralService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class CaptureReferralAttribution
{
    public function __construct(private ReferralService $referralService) {}

    public function handle(Request $request, Closure $next): Response
    {
        try {
            if (! AppSetting::current()->isReferralEnabled()) {
                return $next($request);
            }

            $rawRef = $request->isMethod('GET') ? $request->query('ref') : null;
            $hasQueryRef = is_string($rawRef) && trim($rawRef) !== '';
            $isReferralOrRegister = $hasQueryRef
                || $request->is('r/*')
                || $request->is('register')
                || $request->routeIs('register*');

            if ($isReferralOrRegister && ! $this->referralService->isBotOrPrefetchRequest($request)) {
                $this->referralService->ensureDeviceCookie($request);
            }

            if ($hasQueryRef) {
                $existing = $this->referralService->currentAttributionPayload($request);
                $landingPath = '/'.ltrim($request->path(), '/');
                $payload = $this->referralService->captureClick($rawRef, $request, $landingPath);

                if ($payload !== null) {
                    $isUnchangedFirstTouch = $existing !== null
                        && $existing['referrer_id'] === $payload['referrer_id']
                        && $existing['code'] === $payload['code']
                        && $existing['click_id'] === $payload['click_id']
                        && $existing['expires_at'] === $payload['expires_at'];

                    if ($request->hasSession()) {
                        $request->session()->put(ReferralService::SESSION_KEY, $payload);
                    }

                    if (! $isUnchangedFirstTouch) {
                        $minutes = max(1, (int) ceil(($payload['expires_at'] - now()->timestamp) / 60));
                        $encoded = json_encode($payload, JSON_THROW_ON_ERROR);

                        Cookie::queue(cookie(
                            name: ReferralService::ATTR_COOKIE,
                            value: $encoded,
                            minutes: $minutes,
                            path: '/',
                            domain: config('session.domain'),
                            secure: (bool) (config('session.secure') ?? $request->isSecure()),
                            httpOnly: true,
                            raw: false,
                            sameSite: 'lax',
                        ));
                    }
                }
            }
        } catch (Throwable) {
            // Never block or crash normal storefront browsing on invalid referral input or storage issues.
        }

        return $next($request);
    }
}
