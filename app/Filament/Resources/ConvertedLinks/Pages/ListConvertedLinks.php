<?php

namespace App\Filament\Resources\ConvertedLinks\Pages;

use App\Filament\Resources\ConvertedLinks\ConvertedLinkResource;
use App\Filament\Resources\Pages\AdminListRecords;

class ListConvertedLinks extends AdminListRecords
{
    protected static string $resource = ConvertedLinkResource::class;
}
