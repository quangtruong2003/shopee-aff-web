<?php

namespace App\Filament\Resources\ImportBatches\Pages;

use App\Filament\Resources\ImportBatches\ImportBatchResource;
use App\Filament\Resources\Pages\AdminViewRecord;

class ViewImportBatch extends AdminViewRecord
{
    protected static string $resource = ImportBatchResource::class;

    protected function adminRecordIdentifier(): string
    {
        $record = $this->getRecord();

        return filled($record->filename) ? (string) $record->filename : '#'.$record->getKey();
    }

    protected function adminRecordSubheading(): ?string
    {
        $record = $this->getRecord();
        $time = $record->created_at?->timezone('Asia/Ho_Chi_Minh')->format('d/m/Y H:i');

        return $time ? 'Import lúc '.$time : null;
    }
}
