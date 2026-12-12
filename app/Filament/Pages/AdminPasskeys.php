<?php

namespace App\Filament\Pages;

use Filament\Facades\Filament;
use Filament\Pages\Page;

class AdminPasskeys extends Page
{
    protected string $view = 'filament.pages.admin-passkeys';

    protected static ?string $slug = 'passkeys';

    protected static ?string $title = 'Passkey quản trị';

    protected static ?string $navigationLabel = 'Passkey';

    public static function canAccess(): bool
    {
        return (bool) Filament::auth()->user()?->is_admin;
    }

    protected function getViewData(): array
    {
        return [
            'passkeys' => Filament::auth()->user()->passkeys()->orderByDesc('last_used_at')->orderBy('id')->get(['id', 'name', 'last_used_at', 'created_at']),
            'passkeySession' => session()->has('admin.authentication.passkey'),
        ];
    }
}
