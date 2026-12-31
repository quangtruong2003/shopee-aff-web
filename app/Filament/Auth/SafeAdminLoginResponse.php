<?php

namespace App\Filament\Auth;

use App\Support\AdminPreferences;
use Filament\Auth\Http\Responses\Contracts\LoginResponse;
use Filament\Facades\Filament;
use Illuminate\Http\RedirectResponse;
use Livewire\Features\SupportRedirects\Redirector;

class SafeAdminLoginResponse implements LoginResponse
{
    public function toResponse($request): RedirectResponse|Redirector
    {
        $intended = null;
        if (is_object($request) && method_exists($request, 'hasSession') && $request->hasSession()) {
            $intended = $request->session()->pull('url.intended');
        }

        $redirect = AdminPreferences::safeIntendedAdminUrl($intended, $request) ?? Filament::getUrl();

        return redirect()->to($redirect);
    }
}
