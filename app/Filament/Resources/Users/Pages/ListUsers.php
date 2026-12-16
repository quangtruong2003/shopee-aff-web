<?php

namespace App\Filament\Resources\Users\Pages;

use App\Filament\Resources\Pages\AdminListRecords;
use App\Filament\Resources\Users\UserResource;

class ListUsers extends AdminListRecords
{
    protected static string $resource = UserResource::class;
}
