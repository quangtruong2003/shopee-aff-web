<?php

namespace Database\Factories;

use App\Models\Article;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Article> */
class ArticleFactory extends Factory
{
    public function definition(): array
    {
        return [
            'title' => fake()->sentence(),
            'slug' => fake()->unique()->slug(),
            'summary' => fake()->paragraph(),
            'body' => fake()->paragraphs(3, true),
            'status' => 'draft',
            'reviewed' => false,
        ];
    }

    public function published(): static
    {
        return $this->state(fn (): array => ['status' => 'published', 'reviewed' => true, 'published_at' => now()->subMinute()]);
    }
}
