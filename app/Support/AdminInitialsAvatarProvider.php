<?php

namespace App\Support;

use Filament\AvatarProviders\Contracts\AvatarProvider;
use Illuminate\Database\Eloquent\Model;

class AdminInitialsAvatarProvider implements AvatarProvider
{
    public function get(Model $record): string
    {
        $name = trim((string) ($record->getAttribute('name') ?? 'Quản trị viên'));
        $parts = preg_split('/\s+/u', $name) ?: [];
        $letters = '';

        foreach ($parts as $part) {
            if ($part !== '') {
                $letters .= mb_substr($part, 0, 1);
            }
        }

        $initials = $letters !== '' ? mb_strtoupper(mb_substr($letters, -2)) : 'QT';
        $safe = htmlspecialchars($initials, ENT_QUOTES | ENT_XML1, 'UTF-8');
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 64 64"><rect width="64" height="64" rx="32" fill="#e5e7eb"/><text x="32" y="39" text-anchor="middle" font-family="Inter, system-ui, sans-serif" font-size="23" font-weight="600" fill="#374151">'.$safe.'</text></svg>';

        return 'data:image/svg+xml;base64,'.base64_encode($svg);
    }
}
