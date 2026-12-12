<?php

namespace App\Http\Controllers;

use App\Services\InternalAnalyticsService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

class InternalAnalyticsController extends Controller
{
    public function store(Request $request, InternalAnalyticsService $analytics): Response
    {
        abort_if(in_array($request->header('Sec-Fetch-Site'), ['cross-site', 'same-site'], true), 403);
        $data = $request->validate(['metric' => ['required', Rule::in(['page_view', 'affiliate_click'])], 'dimension' => ['required', 'string', Rule::in(array_unique([...array_values(InternalAnalyticsService::PAGES), ...InternalAnalyticsService::CLICKS]))]]);
        $allowed = $data['metric'] === 'page_view' ? array_values(InternalAnalyticsService::PAGES) : InternalAnalyticsService::CLICKS;
        abort_unless(in_array($data['dimension'], $allowed, true), 422);
        $analytics->record($request, $data['metric'], $data['dimension']);

        return response()->noContent()->header('Cache-Control', 'private, no-store');
    }
}
