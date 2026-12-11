<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['route_name', 'title', 'description', 'noindex'])]
class SeoMetadata extends Model
{
    use HasFactory;

    protected function casts(): array
    {
        return ['noindex' => 'boolean'];
    }
}
