<?php

namespace App\Filament\Resources\ConvertedLinks\Pages;

use App\Filament\Resources\ConvertedLinks\ConvertedLinkResource;
use App\Filament\Resources\Pages\AdminViewRecord;

class ViewConvertedLink extends AdminViewRecord
{
    protected static string $resource = ConvertedLinkResource::class;

    protected function adminRecordIdentifier(): string
    {
        $record = $this->getRecord();

        return filled($record->short_code) ? (string) $record->short_code : '#'.$record->getKey();
    }

    protected function adminRecordSubheading(): ?string
    {
        $record = $this->getRecord();
        $time = $record->created_at?->timezone('Asia/Ho_Chi_Minh')->format('d/m/Y H:i');

        return trim(($record->shortlinkProviderLabel() ?? 'Link đã đổi').($time ? ' · '.$time : ''));
    }
}
