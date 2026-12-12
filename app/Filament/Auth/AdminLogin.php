<?php

namespace App\Filament\Auth;

use Filament\Auth\Http\Responses\Contracts\LoginResponse;
use Filament\Auth\Pages\Login;
use Filament\Facades\Filament;
use Filament\Schemas\Components\Component;
use Filament\Support\Components\Attributes\Exposed;

class AdminLogin extends Login
{
    protected function getRememberFormComponent(): Component
    {
        return parent::getRememberFormComponent()->hidden()->dehydrated(false);
    }

    #[Exposed]
    public function authenticate(): ?LoginResponse
    {
        $response = parent::authenticate();

        if ($response !== null) {
            $user = Filament::auth()->user();
            session()->put('admin.authentication', [
                'id' => $user->getAuthIdentifier(),
                'password' => hash('sha256', (string) $user->getAuthPassword()),
                'expires' => now()->addMinutes(30)->timestamp,
            ]);
        }

        return $response;
    }
}
