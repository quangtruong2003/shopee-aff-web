<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Product extends Model
{
    use HasFactory;

    public const ID_RULE = 'integer|min:1|regex:/\A[1-9][0-9]*\z/';

    protected $fillable = [
        'country', 'item_id', 'shop_id', 'product_name', 'image_url', 'price_vnd',
        'rating', 'sales', 'shop_name', 'commission_rate', 'commission_vnd',
        'source', 'last_synced_at',
    ];

    public static function fieldRules(): array
    {
        return [
            'shop_id' => 'nullable|'.self::ID_RULE,
            'product_name' => 'nullable|string|max:500',
            'image_url' => 'nullable|url:https,http|max:500',
            'price_vnd' => 'nullable|integer|min:0',
            'rating' => 'nullable|numeric|between:0,5',
            'sales' => 'nullable|integer|between:0,4294967295',
            'shop_name' => 'nullable|string|max:255',
            'commission_rate' => 'nullable|numeric|between:0,100',
            'commission_vnd' => 'nullable|integer|min:0',
        ];
    }

    protected function casts(): array
    {
        return [
            'item_id' => 'integer',
            'shop_id' => 'integer',
            'price_vnd' => 'integer',
            'sales' => 'integer',
            'rating' => 'float',
            'commission_rate' => 'float',
            'commission_vnd' => 'integer',
            'last_synced_at' => 'datetime',
        ];
    }
}
