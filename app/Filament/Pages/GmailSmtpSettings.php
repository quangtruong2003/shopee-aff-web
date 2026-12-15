<?php

namespace App\Filament\Pages;

use App\Services\GmailSmtp;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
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

    protected function getViewData(): array
    {
        abort_unless(static::canAccess(), 403);

        return ['smtp' => app(GmailSmtp::class)->status()];
    }
}
