<?php

namespace App\Http\Controllers;

use App\Services\SeoConversionTracker;
use App\Services\SeoManager;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class SeoConversionController extends Controller
{
    public function status(Request $request, SeoManager $seo, SeoConversionTracker $tracker): JsonResponse
    {
        abort_unless($seo->isProductionHost($request), 404);
        $consent = $tracker->currentConsent($request);

        return response()->json(['expires_at' => $consent ? CarbonImmutable::parse($consent->expires_at)->timestamp : null])->header('Cache-Control', 'private, no-store');
    }

    public function consent(Request $request, SeoManager $seo, SeoConversionTracker $tracker): Response
    {
        abort_unless($seo->isProductionHost($request), 404);
        $input = $request->validate([
            'granted' => ['required', 'boolean'],
            'client_id' => ['required_if:granted,true', 'nullable', 'string', 'regex:/^[0-9]{1,20}\.[0-9]{1,20}$/D'],
            'session_id' => ['nullable', 'string', 'regex:/^[1-9][0-9]{9}$/D'],
            'expires_at' => ['nullable', 'integer', 'min:1'],
        ]);
        $deadline = null;
        if ($request->boolean('granted')) {
            abort_unless($seo->analyticsId($request) && ! $request->user()?->is_admin, 404);
            abort_if($request->cookie('seo_analytics_optout') === '1', 409);
            $deadline = $tracker->grant($request, $input['client_id'], $input['session_id'] ?? null, $input['expires_at'] ?? null);
        } else {
            $tracker->revoke($request);
        }

        return response()->noContent()->header('Cache-Control', 'private, no-store')->header('X-Analytics-Expires-At', (string) ($deadline ?? 0));
    }

    public function click(Request $request, SeoManager $seo, SeoConversionTracker $tracker): Response
    {
        abort_unless($seo->analyticsId($request), 404);
        $input = $request->validate(['link_id' => ['required', 'integer', 'min:1']]);
        $tracker->click($request, (int) $input['link_id']);

        return response()->noContent()->header('Cache-Control', 'private, no-store');
    }
}
