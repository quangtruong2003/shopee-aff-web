<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;

class SeoMetadataFactory extends Factory
{
    public function definition(): array
    {
        return ['route_name' => 'converter.index', 'title' => fake()->sentence(), 'noindex' => false];
    }
}
