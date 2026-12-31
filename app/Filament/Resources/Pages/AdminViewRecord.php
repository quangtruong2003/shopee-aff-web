<?php

namespace App\Filament\Resources\Pages;

use Filament\Resources\Pages\ViewRecord;
use Illuminate\Contracts\Support\Htmlable;
use Throwable;

abstract class AdminViewRecord extends ViewRecord
{
    public function getTitle(): string|Htmlable
    {
        try {
            $identifier = trim($this->adminRecordIdentifier());
            $label = trim((string) static::getResource()::getModelLabel());
        } catch (Throwable) {
            return parent::getTitle();
        }

        return $identifier !== '' && $label !== ''
            ? "{$label} · {$identifier}"
            : parent::getTitle();
    }

    public function getSubheading(): string|Htmlable|null
    {
        try {
            return $this->adminRecordSubheading();
        } catch (Throwable) {
            return null;
        }
    }

    protected function adminRecordIdentifier(): string
    {
        return '#'.$this->getRecord()->getKey();
    }

    protected function adminRecordSubheading(): ?string
    {
        return null;
    }
}
