<?php

namespace App\Filament\Pages;

use App\Filament\Resources\ConvertedLinks\ConvertedLinkResource;
use App\Filament\Resources\Users\UserResource;
use App\Filament\Resources\Withdrawals\WithdrawalResource;
use App\Support\AdminPreferences;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\View\View;

class AdminSettings extends Page
{
    protected static ?string $slug = 'admin-settings';

    protected static ?string $title = 'Cài đặt admin';

    protected static ?string $navigationLabel = 'Cài đặt admin';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedAdjustmentsHorizontal;

    protected string $view = 'filament.pages.admin-settings';

    public static function canAccess(): bool
    {
        return (bool) Filament::auth()->user()?->is_admin;
    }

    public static function shouldRegisterNavigation(): bool
    {
        return false;
    }

    public function getBreadcrumbs(): array
    {
        return [
            'Quản trị',
            $this->getTitle(),
        ];
    }

    public function getHeader(): ?View
    {
        return view('filament.pages.partials.admin-settings-header');
    }

    protected function getViewData(): array
    {
        $usersUrl = null;
        if (UserResource::canViewAny()) {
            $usersUrl = UserResource::getUrl('index');
        }

        $withdrawalsPendingUrl = null;
        if (WithdrawalResource::canViewAny()) {
            $withdrawalsPendingUrl = WithdrawalResource::getUrl('index', ['tab' => 'pending']);
        }

        return [
            'startPages' => AdminPreferences::startablePages(),
            'sampleTableUrl' => ConvertedLinkResource::getUrl(),
            'usersTableUrl' => $usersUrl,
            'withdrawalsPendingUrl' => $withdrawalsPendingUrl,
        ];
    }
}
