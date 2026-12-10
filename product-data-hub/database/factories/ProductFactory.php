<?php

namespace Database\Factories;

use App\Models\Product;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Product> */
class ProductFactory extends Factory
{
    public function definition(): array
    {
        return [
            'country' => 'vn',
            'shop_id' => fake()->unique()->numberBetween(1, 1000000000),
            'item_id' => fake()->unique()->numberBetween(10000000000, 90000000000),
            'product_name' => fake()->words(4, true),
            'source' => 'manual',
            'last_synced_at' => now(),
        ];
    }
}
