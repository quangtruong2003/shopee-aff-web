<?php

namespace App\Filament\Resources\Pages;

use Filament\Resources\Pages\ListRecords;
use Livewire\Attributes\Url;

abstract class AdminListRecords extends ListRecords
{
    /**
     * @var array<string, mixed>|null
     */
    #[Url(as: 'filters', history: true)]
    public ?array $tableFilters = null;

    #[Url(as: 'sort', history: true)]
    public ?string $tableSort = null;

    #[Url(as: 'tab', history: true)]
    public ?string $activeTab = null;
}
