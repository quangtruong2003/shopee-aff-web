<?php

namespace App\Http\Middleware;

use Closure;
use Filament\Facades\Filament;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AdminSessionSecurity
{
    public function handle(Request $request, Closure $next): Response
    {
        $guard = Filament::auth();
        $user = $guard->user();
        $proof = $request->session()->get('admin.authentication');

        if (! $user || ! is_array($proof)
            || ($proof['id'] ?? null) !== $user->getAuthIdentifier()
            || ($proof['expires'] ?? 0) <= now()->timestamp
            || ! hash_equals(hash('sha256', (string) $user->getAuthPassword()), (string) ($proof['password'] ?? ''))
            || $guard->viaRemember()) {
            $guard->logout();
            $request->session()->forget('admin.authentication');

            return redirect()->guest(Filament::getLoginUrl());
        }

        return $next($request);
    }
}
