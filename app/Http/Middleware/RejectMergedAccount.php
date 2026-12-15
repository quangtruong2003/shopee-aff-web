<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class RejectMergedAccount
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user()?->merged_into_user_id !== null) {
            // Avoid cycleRememberToken() saving an immutable merged User row during logout.
            $request->user()->setRememberToken(null);
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
            abort(401, 'Tài khoản đã hợp nhất. Vui lòng đăng nhập lại.');
        }

        return $next($request);
    }
}
