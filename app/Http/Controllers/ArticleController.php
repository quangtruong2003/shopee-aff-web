<?php

namespace App\Http\Controllers;

use App\Models\AppSetting;
use App\Models\Article;
use App\Models\ArticleCategory;
use Illuminate\Http\Request;
use Illuminate\View\View;

class ArticleController extends Controller
{
    public function index(Request $request): View
    {
        $page = $request->validate(['page' => ['nullable', 'integer', 'min:1', 'max:10000']]);
        $articles = Article::query()->publiclyVisible()->with('category')->latest('published_at')->paginate(AppSetting::current()->effectiveArticlesPerPage());
        $categories = ArticleCategory::query()->whereHas('articles', fn ($query) => $query->publiclyVisible())->orderBy('name')->get();
        abort_if((int) ($page['page'] ?? 1) > $articles->lastPage(), 404);

        return view('articles.index', compact('articles', 'categories'));
    }

    public function category(Request $request, string $slug): View
    {
        $request->validate(['page' => ['nullable', 'integer', 'min:1', 'max:10000']]);
        $category = ArticleCategory::query()->where('slug', $slug)->firstOrFail();
        $articles = $category->articles()->publiclyVisible()->with('category')->latest('published_at')->paginate(AppSetting::current()->effectiveArticlesPerPage());
        abort_if($articles->total() === 0 || $articles->currentPage() > $articles->lastPage(), 404);
        $request->attributes->set('seo_article_category', $category);
        $categories = ArticleCategory::query()->whereHas('articles', fn ($query) => $query->publiclyVisible())->orderBy('name')->get();

        return view('articles.index', compact('articles', 'categories', 'category'));
    }

    public function show(Request $request, string $slug): View
    {
        $article = Article::query()->publiclyVisible()->with('category')->where('slug', $slug)->firstOrFail();
        $related = Article::query()->publiclyVisible()->whereKeyNot($article->getKey())->when($article->article_category_id, fn ($query) => $query->where('article_category_id', $article->article_category_id))->latest('published_at')->limit(3)->get();
        $request->attributes->set('seo_article', $article);

        return view('articles.show', compact('article', 'related'));
    }
}
