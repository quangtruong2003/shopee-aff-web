<?php

namespace App\Http\Controllers;

use App\Models\AppSetting;
use App\Models\Article;
use App\Models\ArticleCategory;
use App\Services\SeoManager;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Str;
use Illuminate\View\View;

class ArticleController extends Controller
{
    public function index(Request $request): View
    {
        $pageNumber = $this->validatePageOrAbort($request);
        $articles = Article::query()
            ->publiclyVisible()
            ->with('category')
            ->latest('published_at')
            ->paginate(AppSetting::current()->effectiveArticlesPerPage());
        $categories = ArticleCategory::query()
            ->whereHas('articles', fn ($query) => $query->publiclyVisible())
            ->orderBy('name')
            ->get();

        abort_if($pageNumber > $articles->lastPage(), 404);

        $this->attachSeoListAttributes($request, $articles);

        return view('articles.index', compact('articles', 'categories'));
    }

    public function category(Request $request, string $slug): View
    {
        $pageNumber = $this->validatePageOrAbort($request);
        $category = ArticleCategory::query()->where('slug', $slug)->firstOrFail();
        $articles = $category->articles()
            ->publiclyVisible()
            ->with('category')
            ->latest('published_at')
            ->paginate(AppSetting::current()->effectiveArticlesPerPage());

        abort_if($articles->total() === 0 || $pageNumber > $articles->lastPage(), 404);

        $request->attributes->set('seo_article_category', $category);
        $this->attachSeoListAttributes($request, $articles);
        $categories = ArticleCategory::query()
            ->whereHas('articles', fn ($query) => $query->publiclyVisible())
            ->orderBy('name')
            ->get();

        return view('articles.index', compact('articles', 'categories', 'category'));
    }

    public function show(Request $request, string $slug): View|RedirectResponse
    {
        $article = Article::query()->publiclyVisible()->with('category')->where('slug', $slug)->first();
        if (! $article) {
            $legacySlug = config('seo.legacy_article_slugs.'.$slug);
            if (! is_string($legacySlug) || $legacySlug === '') {
                $extraMap = AppSetting::current()->extra('seo_legacy_article_slugs', []);
                $legacySlug = is_array($extraMap) ? ($extraMap[$slug] ?? null) : null;
            }
            if (is_string($legacySlug) && Article::query()->publiclyVisible()->where('slug', $legacySlug)->exists()) {
                return redirect()->route('articles.show', ['slug' => $legacySlug], 301);
            }
            abort(404);
        }

        $sameCategory = Article::query()
            ->publiclyVisible()
            ->whereKeyNot($article->getKey())
            ->when($article->article_category_id, fn ($query) => $query->where('article_category_id', $article->article_category_id))
            ->latest('published_at')
            ->limit(4)
            ->get();

        $related = $sameCategory;
        if ($related->count() < 4) {
            $excludedIds = $related->pluck('id')->push($article->getKey())->all();
            $fallback = Article::query()
                ->publiclyVisible()
                ->whereNotIn('id', $excludedIds)
                ->latest('published_at')
                ->limit(4 - $related->count())
                ->get();
            $related = $related->concat($fallback)->values();
        }

        $rawHtml = Str::markdown($article->body, ['html_input' => 'strip', 'allow_unsafe_links' => false]);
        ['html' => $renderedBody, 'toc' => $toc] = $this->prepareArticleBody($rawHtml);
        $words = preg_split('/\s+/u', trim(strip_tags($renderedBody)), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $readingMinutes = max(1, (int) ceil(count($words) / 200));

        $request->attributes->set('seo_article', $article);

        return view('articles.show', compact('article', 'related', 'renderedBody', 'toc', 'readingMinutes'));
    }

    private function validatePageOrAbort(Request $request): int
    {
        $rawPage = $request->query('page');
        if ($rawPage === null) {
            return 1;
        }
        if (! is_scalar($rawPage) || preg_match('/^(?:[1-9][0-9]{0,3}|10000)$/D', (string) $rawPage) !== 1) {
            abort(404);
        }

        return (int) $rawPage;
    }

    private function attachSeoListAttributes(Request $request, LengthAwarePaginator $articles): void
    {
        $request->attributes->set('seo.pagination', [
            'prev' => $articles->previousPageUrl(),
            'next' => $articles->nextPageUrl(),
        ]);

        $origin = app(SeoManager::class)->origin();
        $request->attributes->set('seo.items', $articles->getCollection()->take(12)->map(
            static fn (Article $item): array => [
                'name' => $item->title,
                'url' => $origin.'/huong-dan/'.rawurlencode($item->slug),
            ],
        )->values()->all());
    }

    /**
     * Safely demotes Markdown H1 tags to H2, assigns deterministic heading IDs for ToC links,
     * and wraps tables so wide tables scroll independently without scrolling the entire article body.
     *
     * @return array{html: string, toc: list<array{id: string, text: string, level: int}>}
     */
    private function prepareArticleBody(string $html): array
    {
        $html = preg_replace('/<h1(\b[^>]*)>/i', '<h2$1>', $html) ?? $html;
        $html = preg_replace('/<\/h1>/i', '</h2>', $html) ?? $html;

        $toc = [];
        $usedIds = [];

        $html = preg_replace_callback('/<h([23])(\b[^>]*)>(.*?)<\/h\1>/is', static function (array $matches) use (&$toc, &$usedIds): string {
            $level = (int) $matches[1];
            $attrs = $matches[2];
            $inner = $matches[3];
            $text = trim(html_entity_decode(strip_tags($inner), ENT_QUOTES | ENT_HTML5, 'UTF-8'));

            if ($text === '') {
                return $matches[0];
            }

            $base = Str::slug($text, '-') ?: 'muc';
            $id = $base;
            $suffix = 2;
            while (isset($usedIds[$id])) {
                $id = $base.'-'.$suffix;
                $suffix++;
            }
            $usedIds[$id] = true;

            $toc[] = [
                'id' => $id,
                'text' => $text,
                'level' => $level,
            ];

            if (preg_match('/\bid\s*=/i', $attrs) === 1) {
                $attrs = preg_replace('/\bid\s*=\s*(["\']).*?\1/i', 'id="'.e($id).'"', $attrs) ?? $attrs;
            } else {
                $attrs .= ' id="'.e($id).'"';
            }

            return '<h'.$level.$attrs.'>'.$inner.'</h'.$level.'>';
        }, $html) ?? $html;

        $html = preg_replace('/<table(\b[^>]*)>.*?<\/table>/is', '<div class="my-4 overflow-x-auto rounded-lg border border-[var(--border)]">$0</div>', $html) ?? $html;

        return [
            'html' => $html,
            'toc' => $toc,
        ];
    }
}
