<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'name',
    'affiliate_id',
    'default_sub1',
    'default_sub2',
    'default_sub3',
    'is_active',
])]
class AffiliateAccount extends Model
{
    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        // Keep a single active account so the public converter always has an unambiguous default.
        static::saved(function (self $account): void {
            if ($account->is_active) {
                static::whereKeyNot($account->getKey())
                    ->where('is_active', true)
                    ->update(['is_active' => false]);
            }
        });
    }

    public static function active(): ?self
    {
        return static::where('is_active', true)->latest('id')->first();
    }

    public function convertedLinks(): HasMany
    {
        return $this->hasMany(ConvertedLink::class);
    }
}
