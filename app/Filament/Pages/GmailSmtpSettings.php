<?php

namespace App\Filament\Pages;

use App\Filament\Auth\AdminStepUp;
use App\Http\Middleware\AdminSessionSecurity;
use App\Models\User;
use App\Services\GmailSmtp;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Carbon;
use UnitEnum;

class GmailSmtpSettings extends Page
{
    protected static string|UnitEnum|null $navigationGroup = 'Cài đặt & Hệ thống';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedEnvelope;

    protected static ?int $navigationSort = 2;

    protected static ?string $navigationLabel = 'Email SMTP';

    protected static ?string $title = 'Email SMTP';

    protected static ?string $slug = 'gmail-smtp';

    protected string $view = 'filament.pages.gmail-smtp-settings';

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);
    }

    public function getBreadcrumbs(): array
    {
        return [
            'Cài đặt & Hệ thống',
            $this->getTitle(),
        ];
    }

    public static function canAccess(): bool
    {
        return (bool) auth('admin')->user()?->is_admin;
    }

    /**
     * @return array{
     *     smtp: array{email: string, accepted_at: mixed, accepted_at_formatted: ?string}|null,
     *     hasStepUpProof: bool,
     *     hasPassword: bool,
     *     loginUrl: string
     * }
     */
    protected function getViewData(): array
    {
        abort_unless(static::canAccess(), 403);

        $admin = auth('admin')->user();
        $status = app(GmailSmtp::class)->status();
        if ($status !== null) {
            $status['accepted_at_formatted'] = filled($status['accepted_at'])
                ? Carbon::parse((string) $status['accepted_at'])->timezone('Asia/Ho_Chi_Minh')->format('H:i · d/m/Y')
                : null;
        }

        $hasStepUpProof = AdminSessionSecurity::hasRecentPasskey(session()->driver())
            || ($admin instanceof User && AdminStepUp::hasFreshProof($admin));

        return [
            'smtp' => $status,
            'hasStepUpProof' => $hasStepUpProof,
            'hasPassword' => $admin instanceof User && filled($admin->getAuthPassword()),
            'loginUrl' => Filament::getLoginUrl(),
        ];
    }
}
