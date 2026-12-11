<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['source', 'items', 'synced_at'])]
class VoucherFeed extends Model
{
    protected $primaryKey = 'source';

    public $incrementing = false;

    protected $keyType = 'string';

    protected function casts(): array
    {
        return ['items' => 'array', 'synced_at' => 'datetime'];
    }
}
