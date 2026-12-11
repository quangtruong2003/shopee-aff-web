<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;

class ProductSeoSnapshotFactory extends Factory
{
    public function definition(): array
    {
        return ['item_id' => (string) fake()->unique()->numberBetween(100000, 99999999), 'shop_id' => '123456', 'slug' => 'test-product', 'name' => 'Sản phẩm kiểm thử', 'price_points' => [now()->subDays(2)->toDateString() => 200000, now()->subDay()->toDateString() => 180000], 'observed_at' => now()];
    }
}
