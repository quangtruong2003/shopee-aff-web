<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;

class SeoRedirectFactory extends Factory
{
    public function definition(): array
    {
        return ['source_path' => '/old-'.fake()->unique()->slug(), 'target_route' => 'converter.index'];
    }
}
