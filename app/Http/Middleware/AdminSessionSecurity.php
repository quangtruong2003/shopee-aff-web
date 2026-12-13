<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Filament\Facades\Filament;
use Illuminate\Contracts\Session\Session;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AdminSessionSecurity
{
    public static function hasRecentPasskey(Session $session): bool
    {
        return $session->has('admin.authentication.passkey')
            && $session->get('admin.authentication.expires', 0) > now()->addMinutes(25)->timestamp;
    }

    public static function record(Session $session, User $user, ?int $passkeyId = null): void
    {
        $session->put('admin.authentication', [
            'id' => $user->getAuthIdentifier(),
            'password' => hash('sha256', (string) $user->getAuthPassword()),
            'expires' => now()->addMinutes(30)->timestamp,
            'passkey' => $passkeyId,
            'passkey_version' => (int) $user->admin_passkey_version,
        ]);
    }

    public function handle(Request $request, Closure $next): Response
    {
        $guard = Filament::auth();
        $user = $guard->user();
        $proof = $request->session()->get('admin.authentication');

        if (! $user || ! is_array($proof)
            || ($proof['id'] ?? null) !== $user->getAuthIdentifier()
            || ($proof['expires'] ?? 0) <= now()->timestamp
            || ! hash_equals(hash('sha256', (string) $user->getAuthPassword()), (string) ($proof['password'] ?? ''))
            || (isset($proof['passkey']) && ($user->admin_passkey_disabled_at !== null
                || (int) ($proof['passkey_version'] ?? 0) !== (int) $user->admin_passkey_version
                || ! $user->passkeys()->whereKey($proof['passkey'])->exists()))
            || $guard->viaRemember()) {
            $guard->logout();
            $request->session()->forget('admin.authentication');

            return redirect()->guest(Filament::getLoginUrl());
        }

        return $next($request);
    }
}
