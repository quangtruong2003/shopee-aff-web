<?php

namespace App\Http\Middleware;

use App\Models\AppSetting;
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
            && $session->get('admin.authentication.authenticated_at', 0) > now()->subMinutes(5)->timestamp;
    }

    public static function record(Session $session, User $user, ?int $passkeyId = null): void
    {
        $session->put('admin.authentication', [
            'id' => $user->getAuthIdentifier(),
            'password' => hash('sha256', (string) $user->getAuthPassword()),
            'authenticated_at' => now()->timestamp,
            'last_activity_at' => now()->timestamp,
            'expires' => now()->addMinutes(AppSetting::current()->sessionLifetimeMinutes())->timestamp,
            'passkey' => $passkeyId,
            'passkey_version' => (int) $user->admin_passkey_version,
        ]);
    }

    public function handle(Request $request, Closure $next): Response
    {
        $guard = Filament::auth();
        $user = $guard->user();
        $proof = $request->session()->get('admin.authentication');
        $now = now()->timestamp;
        $lifetime = AppSetting::current()->sessionLifetimeMinutes() * 60;
        $lastActivity = is_array($proof) ? (int) ($proof['last_activity_at'] ?? 0) : 0;

        if (! $user || ! is_array($proof)
            || ($proof['id'] ?? null) !== $user->getAuthIdentifier()
            || ($lastActivity > 0 ? $lastActivity + $lifetime <= $now : ($proof['expires'] ?? 0) <= $now)
            || ! hash_equals(hash('sha256', (string) $user->getAuthPassword()), (string) ($proof['password'] ?? ''))
            || (isset($proof['passkey']) && ($user->admin_passkey_disabled_at !== null
                || (int) ($proof['passkey_version'] ?? 0) !== (int) $user->admin_passkey_version
                || ! $user->passkeys()->whereKey($proof['passkey'])->exists()))
            || $guard->viaRemember()) {
            $guard->logout();
            $request->session()->forget('admin.authentication');

            return redirect()->guest(Filament::getLoginUrl());
        }

        // Refresh inactivity only; recent Passkey authentication remains independent.
        $proof['last_activity_at'] = $now;
        $proof['expires'] = $now + $lifetime;
        $request->session()->put('admin.authentication', $proof);

        return $next($request);
    }
}
