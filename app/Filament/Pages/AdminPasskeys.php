<?php

namespace App\Filament\Pages;

use App\Http\Middleware\AdminSessionSecurity;
use App\Services\CloudflareAdminAccess;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;

class AdminPasskeys extends Page
{
    protected string $view = 'filament.pages.admin-passkeys';

    protected static ?string $slug = 'passkeys';

    protected static ?string $title = 'Bảo mật tài khoản';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedShieldCheck;

    protected static ?string $navigationLabel = 'Bảo mật tài khoản';

    protected static string|\UnitEnum|null $navigationGroup = 'Cấu hình hệ thống';

    protected static ?int $navigationSort = 2;

    public static function canAccess(): bool
    {
        return (bool) Filament::auth()->user()?->is_admin;
    }

    protected function getViewData(): array
    {
        $user = Filament::auth()->user();
        $access = app(CloudflareAdminAccess::class);

        return [
            'passkeys' => $user->passkeys()->orderByDesc('last_used_at')->orderBy('id')->get(['id', 'name', 'last_used_at', 'created_at']),
            'currentPasskeyId' => session('admin.authentication.passkey'),
            'recentPasskey' => AdminSessionSecurity::hasRecentPasskey(session()->driver()),
            'passkeysEnabled' => $user->adminPasskeysEnabled(),
            'accessManageable' => $access->canManage($user),
            'accessEnabled' => $access->enabled($user),
        ];
    }
}
