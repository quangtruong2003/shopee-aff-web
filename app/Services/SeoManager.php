<?php

namespace App\Services;

use App\Models\AppSetting;
use App\Models\Article;
use App\Models\ArticleCategory;
use App\Models\ProductSeoSnapshot;
use App\Models\SeoMetadata;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Throwable;

class SeoManager
{
    public function origin(): string
    {
        $settings = $this->safeSettings();

        return $settings !== null ? $settings->effectiveSeoOrigin() : rtrim((string) config('seo.origin', 'https://hoantienshopee.online'), '/');
    }

    public function isProductionHost(Request $request): bool
    {
        return app()->environment('production')
            && $request->getHost() === parse_url($this->origin(), PHP_URL_HOST);
    }

    public function indexNowKey(): ?string
    {
        $settings = $this->safeSettings();
        $key = $settings !== null ? $settings->effectiveSeoIndexNowKey() : config('seo.indexnow_key');

        return is_string($key) && preg_match('/^[a-zA-Z0-9-]{8,128}$/D', $key) ? $key : null;
    }

    public function analyticsId(Request $request): ?string
    {
        $settings = $this->safeSettings();
        $enabled = $settings !== null ? $settings->isGa4Enabled() : (bool) config('seo.ga4_enabled');
        $id = $settings !== null ? $settings->effectiveGa4MeasurementId() : config('seo.ga4_measurement_id');

        return $this->isProductionHost($request) && $enabled && is_string($id) && preg_match('/^G-[A-Z0-9]{4,20}$/D', $id) ? $id : null;
    }

    public function override(Request $request): ?SeoMetadata
    {
        $route = $request->route()?->getName();
        if (! isset(config('seo.pages')[$route])) {
            return null;
        }
        if (! $request->attributes->has('seo_override')) {
            $request->attributes->set('seo_override', SeoMetadata::query()->where('route_name', $route)->first());
        }

        return $request->attributes->get('seo_override');
    }

    public function isIndexable(Request $request): bool
    {
        $route = $request->route()?->getName();
        if (! $this->isProductionHost($request) || ! isset(config('seo.pages')[$route]) || $request->user()
            || ! in_array($request->method(), ['GET', 'HEAD'], true)) {
            return false;
        }

        if ($route === 'articles.show' && ! $request->attributes->get('seo_article') instanceof Article) {
            return false;
        }

        if ($route === 'articles.category' && ! $request->attributes->get('seo_article_category') instanceof ArticleCategory) {
            return false;
        }

        if ($route === 'seo.price.show' && ! $request->attributes->get('seo_product') instanceof ProductSeoSnapshot) {
            return false;
        }
        if ($route === 'vouchers.category' && ! $request->attributes->get('seo_voucher_eligible')) {
            return false;
        }
        if ($this->override($request)?->noindex || in_array($route, ['seo.privacy', 'seo.terms'], true)) {
            return false;
        }

        foreach ($request->query() as $key => $value) {
            if (preg_match('/^utm_[a-z0-9_]+$/D', $key) || in_array($key, ['gclid', 'fbclid', 'msclkid'], true)) {
                continue;
            }
            if ($key === 'page' && in_array($route, ['vouchers.index', 'vouchers.category', 'articles.index', 'articles.category', 'seo.price.index'], true) && is_scalar($value)
                && preg_match('/^(?:[1-9][0-9]{0,3}|10000)$/D', (string) $value)) {
                continue;
            }
            if ($key === 'eager' && $route === 'deals.index' && $value === '1') {
                continue;
            }

            return false;
        }

        return true;
    }

    public function canonical(Request $request): ?string
    {
        $route = $request->route()?->getName();
        $page = config('seo.pages')[$route] ?? null;
        if (! $page) {
            return null;
        }

        $url = $this->origin().$page['path'];
        if ($route === 'articles.show') {
            $article = $request->attributes->get('seo_article');

            return $article instanceof Article ? $url.'/'.rawurlencode($article->slug) : null;
        }

        if ($route === 'seo.price.show') {
            $product = $request->attributes->get('seo_product');

            return $product instanceof ProductSeoSnapshot ? $url.'/'.$product->publicSlug() : null;
        }

        if ($route === 'vouchers.category') {
            if (! $request->attributes->get('seo_voucher_landing')) {
                return null;
            }
            $url .= '/'.rawurlencode($request->route('slug'));
        }

        if ($route === 'articles.category') {
            $category = $request->attributes->get('seo_article_category');
            if (! $category instanceof ArticleCategory) {
                return null;
            }
            $url .= '/'.rawurlencode($category->slug);
        }

        $number = $request->query->all()['page'] ?? null;
        if (in_array($route, ['vouchers.index', 'vouchers.category', 'articles.index', 'articles.category', 'seo.price.index'], true) && is_scalar($number) && preg_match('/^(?:[1-9][0-9]{0,3}|10000)$/D', (string) $number) && (int) $number > 1) {
            $url .= '?page='.(int) $number;
        }

        return $url;
    }

    private function publisher(string $brand): array
    {
        $settings = $this->safeSettings();
        $contactEmail = $settings !== null ? $settings->effectiveContactEmail() : (string) config('seo.identity.email');

        return [
            '@type' => 'Organization',
            '@id' => $this->origin().'/#organization',
            'name' => $brand,
            'url' => $this->origin().'/',
            'logo' => $this->origin().'/brand/logo-512.png',
            'email' => $contactEmail,
            'contactPoint' => [
                '@type' => 'ContactPoint',
                'contactType' => 'customer support',
                'email' => $contactEmail,
                'url' => $this->origin().'/lien-he',
                'availableLanguage' => 'vi',
            ],
        ];
    }

    private function editorialAuthor(): array
    {
        $settings = $this->safeSettings();
        $authorName = $settings !== null ? $settings->effectiveContactAuthorName() : (string) config('seo.identity.author');

        return [
            '@type' => 'Person',
            '@id' => $this->origin().'/gioi-thieu#nguoi-phu-trach',
            'name' => $authorName,
            'url' => $this->origin().'/gioi-thieu#nguoi-phu-trach',
            'jobTitle' => 'Người vận hành và phụ trách nội dung',
        ];
    }

    private function safeSettings(): ?AppSetting
    {
        try {
            return AppSetting::current();
        } catch (Throwable) {
            return null;
        }
    }

    public function metadata(Request $request, string $brand, string $fallbackTitle, string $fallbackDescription): array
    {
        $settings = $this->safeSettings();
        $siteName = $settings !== null ? $settings->effectiveSeoSiteName() : (string) config('seo.site_name', $brand);
        $defaultAuthor = $settings !== null ? $settings->effectiveContactAuthorName() : (string) config('seo.identity.author');
        $page = config('seo.pages')[$request->route()?->getName()] ?? null;
        $indexable = $this->isIndexable($request);
        $schema = [];
        $article = $request->attributes->get('seo_article');
        $product = $request->attributes->get('seo_product');
        $override = isset($page['title']) ? $this->override($request) : null;

        if ($indexable && $request->routeIs('converter.index')) {
            $schema = [
                '@context' => 'https://schema.org',
                '@graph' => [
                    $this->publisher($siteName),
                    ['@type' => 'WebSite', '@id' => $this->origin().'/#website', 'name' => $siteName, 'alternateName' => parse_url($this->origin(), PHP_URL_HOST), 'url' => $this->origin().'/', 'inLanguage' => 'vi-VN', 'publisher' => ['@id' => $this->origin().'/#organization']],
                ],
            ];
        }

        if ($indexable && $request->routeIs('seo.about', 'seo.contact')) {
            $schema = [
                '@context' => 'https://schema.org',
                '@graph' => [
                    $this->publisher($brand),
                    ['@type' => $request->routeIs('seo.about') ? 'AboutPage' : 'ContactPage', 'url' => $this->canonical($request), 'mainEntity' => ['@id' => $this->origin().'/#organization'], 'inLanguage' => 'vi-VN'],
                    ...($request->routeIs('seo.about') ? [$this->editorialAuthor()] : []),
                ],
            ];
        }

        if ($indexable && $article instanceof Article) {
            $schema = [
                '@context' => 'https://schema.org',
                '@type' => 'Article',
                'headline' => $article->title,
                'description' => $article->summary,
                'datePublished' => $article->published_at->toIso8601String(),
                'dateModified' => $article->updated_at->toIso8601String(),
                'mainEntityOfPage' => $this->canonical($request),
                'inLanguage' => 'vi-VN',
                'publisher' => ['@type' => 'Organization', '@id' => $this->origin().'/#organization', 'name' => $brand, 'url' => $this->origin().'/', 'logo' => $this->origin().'/brand/logo-512.png'],
                'author' => $article->publicAuthorName() === $defaultAuthor ? $this->editorialAuthor() : ['@type' => 'Person', 'name' => $article->publicAuthorName()],
            ];
        }

        if ($indexable && $product instanceof ProductSeoSnapshot) {
            $schema = ['@context' => 'https://schema.org', '@type' => 'WebPage', 'name' => 'Lịch sử giá '.$product->name, 'url' => $this->canonical($request), 'inLanguage' => 'vi-VN'];
        }
        if ($indexable && ($article instanceof Article || $product instanceof ProductSeoSnapshot)) {
            $isArticle = $article instanceof Article;
            $parent = $isArticle ? ['name' => 'Hướng dẫn', 'url' => $this->origin().'/huong-dan'] : ['name' => 'Lịch sử giá Shopee', 'url' => $this->origin().'/lich-su-gia-shopee'];
            $schema = [
                '@context' => 'https://schema.org',
                '@graph' => [
                    array_diff_key($schema, ['@context' => true]),
                    ['@type' => 'BreadcrumbList', 'itemListElement' => [
                        ['@type' => 'ListItem', 'position' => 1, 'name' => 'Trang chủ', 'item' => $this->origin().'/'],
                        ['@type' => 'ListItem', 'position' => 2, 'name' => $parent['name'], 'item' => $parent['url']],
                        ['@type' => 'ListItem', 'position' => 3, 'name' => $isArticle ? $article->title : $product->name, 'item' => $this->canonical($request)],
                    ]],
                ],
            ];
        }
        $title = $article instanceof Article ? ($article->seo_title ?: $article->title) : ($product instanceof ProductSeoSnapshot ? 'Lịch sử giá '.Str::limit($product->name, 100, '') : ($page['title'] ?? $fallbackTitle));
        $category = $request->attributes->get('seo_article_category');
        if ($category instanceof ArticleCategory) {
            $title = $category->name.' | Hướng dẫn hoàn tiền Shopee';
        }
        $landing = $request->attributes->get('seo_voucher_landing');
        if (is_array($landing)) {
            $title = $landing['title'];
        }
        $description = $article instanceof Article ? ($article->seo_description ?: Str::limit($article->summary, 160, '')) : ($product instanceof ProductSeoSnapshot ? 'Xem các mốc lịch sử giá thực tế của '.Str::limit($product->name, 100, '').'. Giá tại Shopee có thể thay đổi.' : ($page['description'] ?? $fallbackDescription));

        return [
            'title' => $override?->title ?: $title,
            'description' => $override?->description ?: ($landing['description'] ?? ($category instanceof ArticleCategory ? ($category->description ?: $category->name.' – Hướng dẫn mua sắm Shopee.') : $description)),
            'type' => $article instanceof Article ? 'article' : 'website',
            'canonical' => $this->canonical($request),
            'robots' => $indexable ? 'index, follow, max-image-preview:large' : 'noindex, follow',
            'image' => $this->origin().'/brand/logo-512.png',
            'schema' => $schema,
        ];
    }

    /** @return array<string, list<array{url:string,lastmod:?string}>> */
    public function sitemapGroups(): array
    {
        $excluded = SeoMetadata::query()->where('noindex', true)->pluck('route_name')->all();
        $pages = array_filter(config('seo.pages'), fn (string $route): bool => ! in_array($route, ['articles.show', 'articles.category', 'seo.price.show', 'vouchers.category', 'seo.privacy', 'seo.terms', ...$excluded], true), ARRAY_FILTER_USE_KEY);
        $groups = [
            'pages' => array_values(array_map(fn (array $page): array => ['url' => $this->origin().$page['path'], 'lastmod' => null], $pages)),
            'articles' => [],
            'products' => [],
            'vouchers' => [],
        ];
        if (! in_array('articles.show', $excluded, true)) {
            foreach (Article::query()->publiclyVisible()->orderBy('id')->limit(50000)->get(['slug', 'updated_at']) as $article) {
                $groups['articles'][] = ['url' => $this->origin().'/huong-dan/'.rawurlencode($article->slug), 'lastmod' => $article->updated_at->toAtomString()];
            }
        }
        if (! in_array('seo.price.show', $excluded, true)) {
            foreach (ProductSeoSnapshot::query()->publiclyVisible()->orderBy('id')->limit(50000)->cursor() as $product) {
                if (! $product->isEligibleForSeo()) {
                    continue;
                }
                $groups['products'][] = ['url' => $this->origin().'/lich-su-gia-shopee/'.$product->publicSlug(), 'lastmod' => $product->updated_at->toAtomString()];
            }
        }
        if (! in_array('articles.category', $excluded, true)) {
            foreach (ArticleCategory::query()->whereHas('articles', fn ($query) => $query->publiclyVisible())->orderBy('id')->limit(50000)->get(['slug', 'updated_at']) as $category) {
                $groups['categories'][] = ['url' => $this->origin().'/huong-dan/danh-muc/'.rawurlencode($category->slug), 'lastmod' => null];
            }
        }
        if (! in_array('vouchers.category', $excluded, true)) {
            $eligible = app(VoucherCatalog::class)->eligibleCategories(app(VoucherSyncService::class));
            foreach (config('seo.voucher_categories') as $slug => $landing) {
                if (in_array($landing['category'], $eligible, true)) {
                    $groups['vouchers'][] = ['url' => $this->origin().'/ma-giam-gia-shopee/'.$slug, 'lastmod' => null];
                }
            }
        }

        return array_filter($groups);
    }

    /** @return list<string> */
    public function sitemapUrls(): array
    {
        return array_values(array_merge(...array_values(array_map(fn (array $entries): array => array_column($entries, 'url'), $this->sitemapGroups()))));
    }
}
