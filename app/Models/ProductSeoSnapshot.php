<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['item_id', 'shop_id', 'slug', 'name', 'price_points', 'observed_at'])]
class ProductSeoSnapshot extends Model
{
    use HasFactory;

    protected function casts(): array
    {
        return ['price_points' => 'array', 'observed_at' => 'datetime'];
    }

    public function scopePubliclyVisible(Builder $query): Builder
    {
        return $query->where('observed_at', '>=', now()->subDays(7));
    }

    public function publicSlug(): string
    {
        return $this->slug.'-'.$this->item_id;
    }
}
