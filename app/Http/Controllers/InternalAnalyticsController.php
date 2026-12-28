<?php

namespace App\Http\Controllers;

use App\Services\InternalAnalyticsService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rule;

class InternalAnalyticsController extends Controller
{
    private const PER_SESSION_LIMIT = 30;

    private const PER_IP_LIMIT = 600;

    public function store(Request $request, InternalAnalyticsService $analytics): Response
    {
        abort_unless($analytics->verifyToken($analytics->requestBinding($request), $request->header('X-Internal-Analytics-Token')), 403);
        $data = $request->validate(['metric' => ['required', Rule::in(['page_view', 'affiliate_click'])], 'dimension' => ['required', 'string', Rule::in(array_unique([...array_values(InternalAnalyticsService::PAGES), ...InternalAnalyticsService::CLICKS]))]]);
        $allowed = $data['metric'] === 'page_view' ? array_values(InternalAnalyticsService::PAGES) : InternalAnalyticsService::CLICKS;
        abort_unless(in_array($data['dimension'], $allowed, true), 422);

        $sessionKey = 'internal-analytics-session:'.sha1($request->ip().'|'.$request->session()->getId());
        $ipKey = 'internal-analytics-ip:'.sha1((string) $request->ip());
        if (RateLimiter::tooManyAttempts($sessionKey, self::PER_SESSION_LIMIT)
            || RateLimiter::tooManyAttempts($ipKey, self::PER_IP_LIMIT)) {
            Log::notice('Internal analytics rate limit exceeded.', [
                'ip' => $request->ip(),
                'metric' => $data['metric'],
                'dimension' => $data['dimension'],
            ]);

            return response()->noContent(429)->header('Cache-Control', 'private, no-store');
        }
        RateLimiter::hit($sessionKey, 60);
        RateLimiter::hit($ipKey, 60);

        $analytics->record($request, $data['metric'], $data['dimension']);

        return response()->noContent()->header('Cache-Control', 'private, no-store');
    }
}
