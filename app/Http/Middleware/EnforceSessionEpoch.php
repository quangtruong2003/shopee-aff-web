<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class EnforceSessionEpoch
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if ($user === null || ! $request->hasSession()) {
            return $next($request);
        }

        $session = $request->session();
        $userEpoch = (int) ($user->session_epoch ?? 0);
        $sessionEpoch = $session->get('auth_epoch');

        if ($sessionEpoch === null) {
            if ($userEpoch > 0) {
                return $this->logoutStaleSession($request);
            }
            $session->put('auth_epoch', 0);
        } elseif ($userEpoch > 0 && (int) $sessionEpoch !== $userEpoch) {
            return $this->logoutStaleSession($request);
        }

        return $next($request);
    }

    private function logoutStaleSession(Request $request): Response
    {
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Phiên đăng nhập đã hết hạn. Vui lòng đăng nhập lại.'], 401);
        }

        return redirect()->route('login')->with('info', 'Phiên đăng nhập đã hết hạn. Vui lòng đăng nhập lại.');
    }
}
