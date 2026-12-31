<?php

namespace App\Filament\Resources\Pages;

use Filament\Resources\Pages\ManageRecords;
use Illuminate\Contracts\Support\Htmlable;
use Livewire\Attributes\Url;

abstract class AdminManageRecords extends ManageRecords
{
    #[Url(as: 'from', history: true)]
    public ?string $from = null;

    /**
     * @var array<string, mixed>|null
     */
    #[Url(as: 'filters', history: true)]
    public ?array $tableFilters = null;

    #[Url(as: 'sort', history: true)]
    public ?string $tableSort = null;

    #[Url(as: 'tab', history: true)]
    public ?string $activeTab = null;

    public function getTitle(): string|Htmlable
    {
        return static::$title ?? static::getResource()::getPluralModelLabel();
    }
}
