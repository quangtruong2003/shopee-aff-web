<?php

namespace App\Http\Middleware;

use App\Models\ApiKey;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

class RequireApiKey
{
    public function handle(Request $request, Closure $next, string $scope): Response
    {
        $plain = $request->header('X-API-Key', '');
        $key = preg_match('/\Ashub_[a-f0-9]{64}\z/', $plain)
            ? ApiKey::where('key_hash', hash('sha256', $plain))->where('is_active', true)->first()
            : null;

        if (! $key) {
            return $this->error('API Key không hợp lệ hoặc đã bị tắt.', 401);
        }

        $bucket = 'hub:api-key:'.$key->id;
        if (RateLimiter::increment($bucket, 60) > $key->rate_limit_per_minute) {
            return $this->error('Đã vượt giới hạn gọi API.', 429)
                ->header('Retry-After', max(1, RateLimiter::availableIn($bucket)));
        }

        if (! in_array($scope, $key->scopes, true)) {
            return $this->error('API Key thiếu quyền '.$scope.'.', 403);
        }

        try {
            return $next($request);
        } finally {
            $this->countUsage($key, $request);
        }
    }

    private function countUsage(ApiKey $key, Request $request): void
    {
        $now = now();
        $lookup = (int) $request->attributes->getBoolean('hub_lookup');
        $hit = (int) $request->attributes->getBoolean('hub_cache_hit');
        DB::transaction(function () use ($key, $now, $lookup, $hit): void {
            ApiKey::whereKey($key->id)->increment('total_requests', 1, ['last_used_at' => $now]);
            DB::table('hub_usage_daily')->upsert([
                'api_key_id' => $key->id,
                'day' => $now->toDateString(),
                'requests' => 1,
                'lookups' => $lookup,
                'cache_hits' => $hit,
            ], ['api_key_id', 'day'], [
                'requests' => DB::raw('requests + 1'),
                'lookups' => DB::raw('lookups + '.$lookup),
                'cache_hits' => DB::raw('cache_hits + '.$hit),
            ]);
        }, 3);
    }

    private function error(string $message, int $status): JsonResponse
    {
        return response()->json(['status' => 'error', 'message' => $message], $status);
    }
}
