@php($internalAnalytics = app(\App\Services\InternalAnalyticsService::class))
@if($internalAnalytics->eligible(request()))
    <meta name="internal-analytics-token" content="{{ $internalAnalytics->issueToken($internalAnalytics->requestBinding(request())) }}">
@endif
