<?php

namespace Database\Factories;

use App\Models\Article;
use Illuminate\Database\Eloquent\Factories\Factory;

class ArticleRevisionFactory extends Factory
{
    public function definition(): array
    {
        return ['article_id' => Article::factory(), 'snapshot' => ['title' => fake()->sentence(), 'body' => fake()->paragraph()]];
    }
}
