<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\TelegramRuntime;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class RequireTelegramMiniAppSession
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(TelegramRuntime::enabled('mini_app_enabled'), 503, 'Mini App đang bảo trì.');
        $token = $request->bearerToken();
        abort_unless(is_string($token) && preg_match('/\A[a-f0-9]{64}\z/', $token), 401);

        $session = DB::table('telegram_mini_app_sessions')->where('token_hash', hash('sha256', $token))
            ->whereNull('revoked_at')->where('expires_at', '>', now())->first();
        abort_if($session === null, 401);

        $user = User::query()->whereKey($session->user_id)->where('telegram_id', $session->telegram_id)->whereNull('merged_into_user_id')->first();
        abort_if($user === null || $user->merged_into_user_id !== null, 401);

        // Deliberately do not authenticate the web or admin guard.
        $request->attributes->set('telegram_mini_user', $user);
        $request->attributes->set('telegram_mini_session_id', $session->id);

        return $next($request);
    }
}
