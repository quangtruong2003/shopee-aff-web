<?php

namespace App\Filament\Pages;

use App\Services\CloudflareAdminAccess;
use Filament\Facades\Filament;
use Filament\Pages\Page;

class AdminPasskeys extends Page
{
    protected string $view = 'filament.pages.admin-passkeys';

    protected static ?string $slug = 'passkeys';

    protected static ?string $title = 'Bảo mật tài khoản';

    protected static ?string $navigationLabel = 'Bảo mật';

    protected static string|\UnitEnum|null $navigationGroup = 'Cấu hình hệ thống';

    public static function canAccess(): bool
    {
        return (bool) Filament::auth()->user()?->is_admin;
    }

    protected function getViewData(): array
    {
        $user = Filament::auth()->user();
        $access = app(CloudflareAdminAccess::class);

        return [
            'passkeys' => Filament::auth()->user()->passkeys()->orderByDesc('last_used_at')->orderBy('id')->get(['id', 'name', 'last_used_at', 'created_at']),
            'passkeySession' => session()->has('admin.authentication.passkey'),
            'passkeysEnabled' => Filament::auth()->user()->adminPasskeysEnabled(),
            'passkeysDisabled' => $user->admin_passkey_disabled_at !== null,
            'accessManageable' => $access->canManage($user),
            'accessEnabled' => $access->enabled($user),
        ];
    }
}
