<?php

namespace App\Services;

use App\Http\Controllers\DealsController;
use App\Models\AppSetting;
use App\Models\Article;
use App\Models\ArticleCategory;
use App\Models\ProductSeoSnapshot;
use App\Models\SeoMetadata;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

class SeoManager
{
    /** @var list<string> */
    private const PAGINATED_ROUTES = [
        'articles.index',
        'articles.category',
        'seo.price.index',
    ];

    /** @var list<string> */
    private const SITEMAP_GROUPS = [
        'pages',
        'articles',
        'products',
        'vouchers',
        'categories',
    ];

    private const SITEMAP_CACHE_MINUTES = 10;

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
            if ($key === 'page' && in_array($route, self::PAGINATED_ROUTES, true) && is_scalar($value)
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
        $base = $this->canonicalBase($request);
        if ($base === null) {
            return null;
        }

        $pageNumber = $this->pageNumber($request);
        if ($pageNumber > 1) {
            return $base.'?page='.$pageNumber;
        }

        return $base;
    }

    private function canonicalBase(Request $request): ?string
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

            return $url.'/'.rawurlencode((string) $request->route('slug'));
        }

        if ($route === 'articles.category') {
            $category = $request->attributes->get('seo_article_category');

            return $category instanceof ArticleCategory ? $url.'/'.rawurlencode($category->slug) : null;
        }

        return $url;
    }

    private function pageNumber(Request $request): int
    {
        $route = $request->route()?->getName();
        if (! in_array($route, self::PAGINATED_ROUTES, true)) {
            return 1;
        }

        $number = $request->query->all()['page'] ?? null;
        if (is_scalar($number) && preg_match('/^(?:[1-9][0-9]{0,3}|10000)$/D', (string) $number)) {
            return (int) $number;
        }

        return 1;
    }

    /**
     * @return array{prev:?string,next:?string}
     */
    private function paginationLinks(Request $request, ?string $canonicalBase, bool $indexable): array
    {
        $route = $request->route()?->getName();
        if (! $indexable || $canonicalBase === null || ! in_array($route, self::PAGINATED_ROUTES, true)) {
            return ['prev' => null, 'next' => null];
        }

        $raw = $request->attributes->get('seo.pagination');
        $prev = is_array($raw) && is_string($raw['prev'] ?? null)
            ? $this->normalizePaginationUrl($raw['prev'], $canonicalBase)
            : null;
        $next = is_array($raw) && is_string($raw['next'] ?? null)
            ? $this->normalizePaginationUrl($raw['next'], $canonicalBase)
            : null;

        $pageNumber = $this->pageNumber($request);
        if ($prev === null && $pageNumber > 1) {
            $prev = $pageNumber === 2 ? $canonicalBase : $canonicalBase.'?page='.($pageNumber - 1);
        }

        return ['prev' => $prev, 'next' => $next];
    }

    private function normalizePaginationUrl(string $url, string $canonicalBase): ?string
    {
        $trimmed = trim($url);
        if ($trimmed === '') {
            return null;
        }

        $query = parse_url($trimmed, PHP_URL_QUERY);
        $params = [];
        if (is_string($query) && $query !== '') {
            parse_str($query, $params);
        }

        $page = $params['page'] ?? null;
        if (is_scalar($page) && preg_match('/^(?:[1-9][0-9]{0,3}|10000)$/D', (string) $page)) {
            $num = (int) $page;

            return $num > 1 ? $canonicalBase.'?page='.$num : $canonicalBase;
        }

        return $canonicalBase;
    }

    /**
     * @return array<string, mixed>
     */
    private function publisher(string $brand): array
    {
        $settings = $this->safeSettings();
        $contactEmail = $settings !== null ? $settings->effectiveContactEmail() : (string) config('seo.identity.email');
        $sameAs = $this->organizationSameAs();
        $organization = [
            '@type' => 'Organization',
            '@id' => $this->origin().'/#organization',
            'name' => $brand,
            'url' => $this->origin().'/',
            'logo' => [
                '@type' => 'ImageObject',
                '@id' => $this->origin().'/#logo',
                'url' => $this->origin().'/brand/logo-512.png',
                'width' => 512,
                'height' => 512,
            ],
            'email' => $contactEmail,
            'contactPoint' => [
                '@type' => 'ContactPoint',
                'contactType' => 'customer support',
                'email' => $contactEmail,
                'url' => $this->origin().'/lien-he',
                'availableLanguage' => ['vi'],
            ],
        ];

        if ($sameAs !== []) {
            $organization['sameAs'] = $sameAs;
        }

        return $organization;
    }

    /**
     * @return list<string>
     */
    private function organizationSameAs(): array
    {
        $links = [];
        $settings = $this->safeSettings();
        $zalo = $settings !== null ? $settings->effectiveContactZaloNumber() : trim((string) config('seo.identity.zalo_number', ''));
        if ($zalo !== '') {
            $links[] = 'https://zalo.me/'.$zalo;
        }

        $telegram = $this->safeTelegramUsername();
        if ($telegram !== null) {
            $links[] = 'https://t.me/'.$telegram;
        }

        return $links;
    }

    private function brandFree(?string $value): string
    {
        if ($value === null) {
            return '';
        }
        $clean = preg_replace('/\bShopee\b/iu', '', $value) ?? $value;
        $clean = preg_replace('/\s{2,}/u', ' ', $clean) ?? $clean;

        return trim($clean, " \t\n\r\0\x0B-–—|");

    }

    private function safeSettings(): ?AppSetting
    {
        try {
            return AppSetting::current();
        } catch (Throwable) {
            return null;
        }
    }

    private function safeTelegramUsername(): ?string
    {
        $settings = $this->safeSettings();
        if ($settings === null) {
            return null;
        }

        $username = $settings->effectiveTelegramBotUsername();

        return is_string($username) && $username !== '' ? $username : null;
    }

    /**
     * @return array<string, string>
     */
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

    /**
     * @param  list<array{name:string,url:string}>  $items
     * @return array<string, mixed>
     */
    private function breadcrumbList(array $items): array
    {
        $elements = [];
        foreach ($items as $index => $item) {
            $elements[] = [
                '@type' => 'ListItem',
                'position' => $index + 1,
                'name' => $item['name'],
                'item' => $item['url'],
            ];
        }

        return [
            '@type' => 'BreadcrumbList',
            'itemListElement' => $elements,
        ];
    }

    /**
     * @param  list<array{0:string,1:string}>  $pairs
     * @return array<string, mixed>
     */
    private function faqPage(array $pairs): array
    {
        $entities = [];
        foreach ($pairs as [$question, $answer]) {
            $entities[] = [
                '@type' => 'Question',
                'name' => $question,
                'acceptedAnswer' => [
                    '@type' => 'Answer',
                    'text' => $answer,
                ],
            ];
        }

        return [
            '@type' => 'FAQPage',
            'mainEntity' => $entities,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function webApplication(string $name, string $url, string $description): array
    {
        return [
            '@type' => 'WebApplication',
            '@id' => rtrim($url, '/').'/#webapp',
            'name' => $name,
            'url' => $url,
            'description' => $description,
            'applicationCategory' => 'ShoppingApplication',
            'operatingSystem' => 'Web',
            'inLanguage' => 'vi-VN',
            'offers' => [
                '@type' => 'Offer',
                'price' => '0',
                'priceCurrency' => 'VND',
            ],
            'publisher' => ['@id' => $this->origin().'/#organization'],
        ];
    }

    /**
     * @param  list<array{name:string,url?:?string}>  $items
     * @return array<string, mixed>
     */
    private function collectionPage(string $url, string $name, string $description, array $items = []): array
    {
        $node = [
            '@type' => 'CollectionPage',
            '@id' => rtrim($url, '/').'/#collection',
            'url' => $url,
            'name' => $name,
            'description' => $description,
            'inLanguage' => 'vi-VN',
            'isPartOf' => ['@id' => $this->origin().'/#website'],
        ];

        if ($items !== []) {
            $elements = [];
            foreach (array_slice($items, 0, 20) as $index => $item) {
                $listItem = [
                    '@type' => 'ListItem',
                    'position' => $index + 1,
                    'name' => $item['name'],
                ];
                if (! empty($item['url'])) {
                    $listItem['url'] = $item['url'];
                }
                $elements[] = $listItem;
            }
            $node['mainEntity'] = [
                '@type' => 'ItemList',
                'name' => $name,
                'numberOfItems' => count($elements),
                'itemListElement' => $elements,
            ];
        }

        return $node;
    }

    /**
     * @return list<array{name:string,url?:?string}>
     */
    private function resolveCollectionItems(Request $request, string $route, ?ArticleCategory $category = null): array
    {
        $provided = $request->attributes->get('seo.items');
        if (is_array($provided) && $provided !== []) {
            $normalized = [];
            foreach ($provided as $item) {
                if (! is_array($item) || ! is_string($item['name'] ?? null) || trim($item['name']) === '') {
                    continue;
                }
                $entry = ['name' => trim($item['name'])];
                if (is_string($item['url'] ?? null) && trim($item['url']) !== '') {
                    $entry['url'] = trim($item['url']);
                }
                $normalized[] = $entry;
            }
            if ($normalized !== []) {
                return $normalized;
            }
        }

        if ($route === 'articles.index') {
            return Article::query()
                ->publiclyVisible()
                ->latest('published_at')
                ->limit(10)
                ->get(['title', 'slug'])
                ->map(fn (Article $item): array => [
                    'name' => $item->title,
                    'url' => $this->origin().'/huong-dan/'.rawurlencode($item->slug),
                ])
                ->all();
        }

        if ($route === 'articles.category' && $category instanceof ArticleCategory) {
            return $category->articles()
                ->publiclyVisible()
                ->latest('published_at')
                ->limit(10)
                ->get(['title', 'slug'])
                ->map(fn (Article $item): array => [
                    'name' => $item->title,
                    'url' => $this->origin().'/huong-dan/'.rawurlencode($item->slug),
                ])
                ->all();
        }

        if ($route === 'seo.price.index') {
            return ProductSeoSnapshot::query()
                ->publiclyVisible()
                ->orderBy('id')
                ->limit(25)
                ->get()
                ->filter(fn (ProductSeoSnapshot $item): bool => $item->isEligibleForSeo())
                ->take(10)
                ->values()
                ->map(fn (ProductSeoSnapshot $item): array => [
                    'name' => $this->brandFree($item->name),
                    'url' => $this->origin().'/lich-su-gia-san-pham/'.$item->publicSlug(),
                ])
                ->all();
        }

        if ($route === 'vouchers.index') {
            $items = [];
            foreach (config('seo.voucher_categories', []) as $slug => $topic) {
                $items[] = [
                    'name' => $topic['title'],
                    'url' => $this->origin().'/ma-giam-gia/'.rawurlencode($slug),
                ];
            }

            return $items;
        }

        if ($route === 'deals.index') {
            return array_map(
                static fn (array $item): array => ['name' => $item['label']],
                array_slice(DealsController::CATEGORIES, 0, 12),
            );
        }

        return [];
    }

    /**
     * @return array<string, mixed>
     */
    public function metadata(Request $request, string $brand, string $fallbackTitle, string $fallbackDescription): array
    {
        $route = (string) ($request->route()?->getName() ?? '');
        $page = config('seo.pages')[$route] ?? null;
        $indexable = $this->isIndexable($request);
        $canonicalBase = $this->canonicalBase($request);
        $canonical = $this->canonical($request);
        $pageNumber = $this->pageNumber($request);
        $article = $request->attributes->get('seo_article');
        $product = $request->attributes->get('seo_product');
        $category = $request->attributes->get('seo_article_category');
        $landing = $request->attributes->get('seo_voucher_landing');
        $override = isset($page['title']) ? $this->override($request) : null;

        $title = $article instanceof Article
            ? ($article->seo_title ?: $article->title)
            : ($product instanceof ProductSeoSnapshot
                ? 'Lịch sử giá '.Str::limit($this->brandFree($product->name), 100, '')
                : ($page['title'] ?? $fallbackTitle));

        if ($category instanceof ArticleCategory) {
            $title = $category->name.' | Hướng dẫn hoàn tiền mua sắm';
        }
        if (is_array($landing)) {
            $title = $landing['seo_title'] ?? $landing['title'];
        }

        $description = $article instanceof Article
            ? ($article->seo_description ?: Str::limit($article->summary, 160, ''))
            : ($product instanceof ProductSeoSnapshot
                ? 'Xem các mốc lịch sử giá thực tế của '.Str::limit($this->brandFree($product->name), 100, '').'. Giá trên sàn đối tác có thể thay đổi.'
                : ($page['description'] ?? $fallbackDescription));

        $finalTitle = $override?->title ?: $title;
        $finalDescription = $override?->description
            ?: ($landing['description']
                ?? ($category instanceof ArticleCategory
                    ? ($category->description ?: $category->name.' – Hướng dẫn mua sắm và hoàn tiền mua sắm.')
                    : $description));

        if ($pageNumber > 1 && in_array($route, self::PAGINATED_ROUTES, true)) {
            $finalTitle .= ' – Trang '.$pageNumber;
            $finalDescription .= ' (Trang '.$pageNumber.')';
        }

        $ogImage = $this->origin().'/brand/og-default.png';
        $schema = $indexable
            ? $this->buildSchema(
                request: $request,
                route: $route,
                brand: $brand,
                canonical: $canonical ?? $this->origin().'/',
                title: $finalTitle,
                description: $finalDescription,
                ogImage: $ogImage,
                article: $article instanceof Article ? $article : null,
                product: $product instanceof ProductSeoSnapshot ? $product : null,
                category: $category instanceof ArticleCategory ? $category : null,
                landing: is_array($landing) ? $landing : null,
            )
            : [];

        $pagination = $this->paginationLinks($request, $canonicalBase, $indexable);

        return [
            'title' => $finalTitle,
            'description' => $finalDescription,
            'type' => $article instanceof Article ? 'article' : 'website',
            'canonical' => $canonical,
            'hreflang' => $indexable ? $canonical : null,
            'prev' => $pagination['prev'],
            'next' => $pagination['next'],
            'robots' => $indexable ? 'index, follow, max-image-preview:large' : 'noindex, follow',
            'image' => $ogImage,
            'image_width' => 1200,
            'image_height' => 630,
            'image_alt' => $finalTitle,
            'twitter_card' => 'summary_large_image',
            'article' => $article instanceof Article ? [
                'published_time' => $article->published_at->toIso8601String(),
                'modified_time' => $article->updated_at->toIso8601String(),
                'section' => $article->category?->name,
            ] : null,
            'schema' => $schema,
        ];
    }

    /**
     * @param  array<string, string>|null  $landing
     * @return array<string, mixed>
     */
    private function buildSchema(
        Request $request,
        string $route,
        string $brand,
        string $canonical,
        string $title,
        string $description,
        string $ogImage,
        ?Article $article,
        ?ProductSeoSnapshot $product,
        ?ArticleCategory $category,
        ?array $landing,
    ): array {
        $settings = $this->safeSettings();
        $siteName = $settings !== null ? $settings->effectiveSeoSiteName() : (string) config('seo.site_name', $brand);
        $homeUrl = $this->origin().'/';
        $graph = [];

        if ($route === 'converter.index') {
            $settings = $this->safeSettings();
            $firstMin = number_format((int) ($settings?->first_withdrawal_min_vnd ?? 50000), 0, ',', '.').'đ';
            $nextMin = number_format((int) ($settings?->subsequent_withdrawal_min_vnd ?? 10000), 0, ',', '.').'đ';

            $graph = [
                $this->publisher($siteName),
                [
                    '@type' => 'WebSite',
                    '@id' => $this->origin().'/#website',
                    'name' => $siteName,
                    'url' => $homeUrl,
                    'inLanguage' => 'vi-VN',
                    'publisher' => ['@id' => $this->origin().'/#organization'],
                    'potentialAction' => [
                        '@type' => 'SearchAction',
                        'target' => [
                            '@type' => 'EntryPoint',
                            'urlTemplate' => $this->origin().'/san-deal?q={search_term_string}',
                        ],
                        'query-input' => 'required name=search_term_string',
                    ],
                ],
                $this->webApplication($siteName, $homeUrl, $description),
                [
                    '@type' => 'HowTo',
                    'name' => '3 bước nhận hoàn tiền mua sắm',
                    'description' => 'Dán link sản phẩm, mua qua link vừa tạo và nhận tiền hoàn về tài khoản ngân hàng.',
                    'inLanguage' => 'vi-VN',
                    'step' => [
                        [
                            '@type' => 'HowToStep',
                            'position' => 1,
                            'name' => 'Dán link sản phẩm',
                            'text' => 'Sao chép link sản phẩm từ sàn đối tác và dán vào ô trên.',
                        ],
                        [
                            '@type' => 'HowToStep',
                            'position' => 2,
                            'name' => 'Mở link & đặt đơn',
                            'text' => 'Đặt mua trong cùng phiên, vẫn áp dụng voucher bình thường.',
                        ],
                        [
                            '@type' => 'HowToStep',
                            'position' => 3,
                            'name' => 'Nhận tiền vào ví',
                            'text' => "Đối soát xong rút về ngân hàng từ {$firstMin} (lần sau {$nextMin}).",
                        ],
                    ],
                ],
                $this->faqPage([
                    ['Khi nào cần đăng nhập?', 'Đăng nhập trước khi tạo link để gắn mã theo dõi của bạn. Link tạo khi chưa đăng nhập sẽ không ghi nhận tiền vào ví.'],
                    ['Có dùng được voucher mua sắm không?', 'Có. Bạn vẫn áp dụng bình thường mọi voucher giảm giá, freeship và xu thưởng đủ điều kiện khi đặt hàng.'],
                    ['Khi nào đơn xuất hiện?', 'Đơn hiển thị sau khi hệ thống nhận báo cáo đối soát từ sàn đối tác. Mục Đơn hàng hiển thị mốc cập nhật gần nhất.'],
                    ['Có thể rút từ bao nhiêu?', "Từ {$firstMin} cho lần rút đầu tiên và {$nextMin} cho các lần sau; phí và số tiền thực nhận hiển thị rõ trước khi xác nhận."],
                ]),
            ];
        } elseif ($route === 'seo.about' || $route === 'seo.contact') {
            $isAbout = $route === 'seo.about';
            $graph = [
                $this->publisher($brand),
                [
                    '@type' => $isAbout ? 'AboutPage' : 'ContactPage',
                    'url' => $canonical,
                    'name' => $title,
                    'description' => $description,
                    'mainEntity' => ['@id' => $this->origin().'/#organization'],
                    'inLanguage' => 'vi-VN',
                ],
                ...($isAbout ? [$this->editorialAuthor()] : []),
                $this->breadcrumbList([
                    ['name' => 'Trang chủ', 'url' => $homeUrl],
                    ['name' => $isAbout ? 'Giới thiệu' : 'Liên hệ hỗ trợ', 'url' => $canonical],
                ]),
            ];
        } elseif ($route === 'seo.cashback-policy') {
            $graph = [
                [
                    '@type' => 'WebPage',
                    'url' => $canonical,
                    'name' => $title,
                    'description' => $description,
                    'inLanguage' => 'vi-VN',
                    'isPartOf' => ['@id' => $this->origin().'/#website'],
                ],
                $this->breadcrumbList([
                    ['name' => 'Trang chủ', 'url' => $homeUrl],
                    ['name' => 'Điều kiện hoàn tiền', 'url' => $canonical],
                ]),
            ];
        } elseif ($article instanceof Article) {
            $plainText = trim(preg_replace('/[#*_`>\[\]()-]+/u', ' ', strip_tags((string) $article->body)) ?? '');
            $words = $plainText !== '' ? preg_split('/\s+/u', $plainText, -1, PREG_SPLIT_NO_EMPTY) : [];
            $articleNode = [
                '@type' => 'Article',
                'headline' => $article->title,
                'description' => $article->summary,
                'image' => [
                    '@type' => 'ImageObject',
                    'url' => $ogImage,
                    'width' => 1200,
                    'height' => 630,
                ],
                'datePublished' => $article->published_at->toIso8601String(),
                'dateModified' => $article->updated_at->toIso8601String(),
                'mainEntityOfPage' => [
                    '@type' => 'WebPage',
                    '@id' => $canonical,
                ],
                'inLanguage' => 'vi-VN',
                'publisher' => $this->publisher($brand),
                'author' => $article->publicAuthorName() === ($settings !== null ? $settings->effectiveContactAuthorName() : config('seo.identity.author'))
                    ? $this->editorialAuthor()
                    : ['@type' => 'Person', 'name' => $article->publicAuthorName()],
            ];
            if ($article->category instanceof ArticleCategory) {
                $articleNode['articleSection'] = $article->category->name;
            }
            if (is_array($words) && count($words) > 0) {
                $articleNode['wordCount'] = count($words);
            }

            $crumbs = [
                ['name' => 'Trang chủ', 'url' => $homeUrl],
                ['name' => 'Hướng dẫn', 'url' => $this->origin().'/huong-dan'],
            ];
            if ($article->category instanceof ArticleCategory) {
                $crumbs[] = [
                    'name' => $article->category->name,
                    'url' => $this->origin().'/huong-dan/danh-muc/'.rawurlencode($article->category->slug),
                ];
            }
            $crumbs[] = ['name' => $article->title, 'url' => $canonical];

            $graph = [
                $articleNode,
                $this->breadcrumbList($crumbs),
            ];
        } elseif ($product instanceof ProductSeoSnapshot) {
            $prices = array_values(array_map('intval', $product->price_points ?? []));
            $productName = $this->brandFree($product->name);
            $productNode = [
                '@type' => 'Product',
                '@id' => $canonical.'#product',
                'name' => $productName,
                'sku' => (string) $product->item_id,
                'url' => $canonical,
                'image' => $ogImage,
            ];
            if ($prices !== []) {
                $productNode['offers'] = [
                    '@type' => 'AggregateOffer',
                    'priceCurrency' => 'VND',
                    'lowPrice' => min($prices),
                    'highPrice' => max($prices),
                    'offerCount' => count($prices),
                ];
            }

            $graph = [
                [
                    '@type' => 'WebPage',
                    '@id' => $canonical.'#webpage',
                    'name' => 'Lịch sử giá '.$productName,
                    'description' => $description,
                    'url' => $canonical,
                    'inLanguage' => 'vi-VN',
                    'mainEntity' => ['@id' => $canonical.'#product'],
                ],
                $productNode,
                $this->breadcrumbList([
                    ['name' => 'Trang chủ', 'url' => $homeUrl],
                    ['name' => 'Lịch sử giá sản phẩm', 'url' => $this->origin().'/lich-su-gia-san-pham'],
                    ['name' => $productName, 'url' => $canonical],
                ]),
            ];
        } elseif ($route === 'seo.price.index') {
            $graph = [
                $this->collectionPage($canonical, $title, $description, $this->resolveCollectionItems($request, $route)),
                $this->breadcrumbList([
                    ['name' => 'Trang chủ', 'url' => $homeUrl],
                    ['name' => 'Lịch sử giá sản phẩm', 'url' => $canonical],
                ]),
                $this->faqPage([
                    ['Cách kiểm tra lịch sử giá sản phẩm trước khi mua?', 'Sao chép liên kết sản phẩm, mở công cụ tạo link hoặc check giá và dán liên kết để so sánh các mốc giá ghi nhận cùng shop và phân loại trước khi thanh toán.'],
                    ['Lịch sử giá có phải giá bán hiện tại không?', 'Không. Lịch sử giá chỉ phản ánh các mốc dữ liệu đã ghi nhận; không thể suy ra giá cho những ngày thiếu dữ liệu và có thể khác theo phân loại, voucher hoặc phí vận chuyển.'],
                ]),
            ];
        } elseif ($route === 'seo.check-price' || $route === 'seo.check-cashback') {
            $isCashback = $route === 'seo.check-cashback';
            $faqs = $isCashback
                ? [
                    ['Cách kiểm tra tiền hoàn mua sắm trước khi đặt hàng?', 'Sao chép link của đúng sản phẩm và dán vào công cụ Check hoàn tiền. Hệ thống ước tính tiền hoàn dự kiến từ dữ liệu ưu đãi hiện có mà không cần đăng nhập.'],
                    ['Tiền hoàn dự kiến có được đảm bảo không?', 'Không. Đơn hàng cần đáp ứng điều kiện của chương trình, được ghi nhận đúng nguồn giới thiệu sau khi bạn đăng nhập tạo link và hoàn tất đối soát từ sàn đối tác.'],
                ]
                : [
                    ['Cách check giá sản phẩm bằng link sản phẩm?', 'Mở đúng sản phẩm, sao chép đường dẫn chia sẻ hoặc link rút gọn rồi dán vào công cụ Check giá để đối chiếu giá ghi nhận mới nhất trước khi đặt hàng.'],
                    ['Giá hiện tại và lịch sử giá khác nhau thế nào?', 'Giá ghi nhận là mức giá từ nguồn dữ liệu gần nhất, còn lịch sử giá là tập hợp các mốc quan sát theo thời gian giúp so sánh mức giảm và tránh giảm giá ảo.'],
                ];

            $graph = [
                $this->webApplication($isCashback ? 'Check hoàn tiền mua sắm' : 'Check giá sản phẩm', $canonical, $description),
                $this->breadcrumbList([
                    ['name' => 'Trang chủ', 'url' => $homeUrl],
                    ['name' => $isCashback ? 'Check hoàn tiền mua sắm' : 'Check giá sản phẩm', 'url' => $canonical],
                ]),
                $this->faqPage($faqs),
            ];
        } elseif ($route === 'vouchers.index') {
            $graph = [
                $this->collectionPage($canonical, $title, $description, $this->resolveCollectionItems($request, $route)),
                $this->breadcrumbList([
                    ['name' => 'Trang chủ', 'url' => $homeUrl],
                    ['name' => 'Mã giảm giá', 'url' => $canonical],
                ]),
                $this->faqPage([
                    ['Làm sao dùng mã giảm giá cùng hoàn tiền?', 'Hãy tạo link hoàn tiền sau khi đăng nhập rồi mở trang mua hàng đặt đơn trong cùng phiên và áp dụng voucher đủ điều kiện tại bước thanh toán.'],
                    ['Vì sao mã giảm giá không áp dụng được?', 'Mã có thể đã hết lượt sử dụng, chưa đến khung giờ hiệu lực, chưa đạt giá trị đơn tối thiểu hoặc giới hạn theo ngành hàng, tài khoản và phương thức thanh toán.'],
                    ['Sao chép voucher trên web có tự ghi nhận hoàn tiền không?', 'Không. Sao chép mã chỉ hỗ trợ áp dụng giảm giá; bạn cần mở sản phẩm qua link hoàn tiền được tạo sau khi đăng nhập để đơn đủ điều kiện được ghi nhận.'],
                ]),
            ];
        } elseif ($route === 'vouchers.category' && is_array($landing)) {
            $graph = [
                $this->collectionPage($canonical, $title, $description, $this->resolveCollectionItems($request, $route)),
                $this->breadcrumbList([
                    ['name' => 'Trang chủ', 'url' => $homeUrl],
                    ['name' => 'Mã giảm giá', 'url' => $this->origin().'/ma-giam-gia'],
                    ['name' => $landing['title'], 'url' => $canonical],
                ]),
            ];
        } elseif ($route === 'articles.index') {
            $graph = [
                $this->collectionPage($canonical, $title, $description, $this->resolveCollectionItems($request, $route)),
                $this->breadcrumbList([
                    ['name' => 'Trang chủ', 'url' => $homeUrl],
                    ['name' => 'Hướng dẫn', 'url' => $canonical],
                ]),
            ];
        } elseif ($route === 'articles.category' && $category instanceof ArticleCategory) {
            $graph = [
                $this->collectionPage($canonical, $title, $description, $this->resolveCollectionItems($request, $route, $category)),
                $this->breadcrumbList([
                    ['name' => 'Trang chủ', 'url' => $homeUrl],
                    ['name' => 'Hướng dẫn', 'url' => $this->origin().'/huong-dan'],
                    ['name' => $category->name, 'url' => $canonical],
                ]),
            ];
        } elseif ($route === 'deals.index') {
            $graph = [
                $this->collectionPage($canonical, $title, $description, $this->resolveCollectionItems($request, $route)),
                $this->breadcrumbList([
                    ['name' => 'Trang chủ', 'url' => $homeUrl],
                    ['name' => 'Săn deal', 'url' => $canonical],
                ]),
            ];
        }

        if ($graph === []) {
            return [];
        }

        return [
            '@context' => 'https://schema.org',
            '@graph' => $graph,
        ];
    }

    /**
     * @param  list<string>|null  $excluded
     * @return list<array{url:string,lastmod:?string}>
     */
    public function sitemapGroupEntries(string $group, ?array $excluded = null): array
    {
        if (! in_array($group, self::SITEMAP_GROUPS, true)) {
            return [];
        }

        $excluded ??= SeoMetadata::query()->where('noindex', true)->pluck('route_name')->all();
        sort($excluded);
        $fingerprint = $this->sitemapGroupFingerprint($group);
        $cacheKey = 'seo.sitemap.v2.'.$group.'.'.sha1($this->origin().'|'.json_encode($excluded).'|'.$fingerprint);

        return Cache::remember($cacheKey, now()->addMinutes(self::SITEMAP_CACHE_MINUTES), fn (): array => $this->buildSitemapGroupEntries($group, $excluded));
    }

    private function sitemapGroupFingerprint(string $group): string
    {
        return match ($group) {
            'articles' => implode('|', [
                (string) Article::query()->publiclyVisible()->max('updated_at'),
                (string) Article::query()->publiclyVisible()->count(),
            ]),
            'products' => implode('|', [
                (string) ProductSeoSnapshot::query()->publiclyVisible()->max('updated_at'),
                (string) ProductSeoSnapshot::query()->publiclyVisible()->count(),
            ]),
            'categories' => implode('|', [
                (string) ArticleCategory::query()->max('updated_at'),
                (string) ArticleCategory::query()->count(),
                (string) Article::query()->publiclyVisible()->max('updated_at'),
            ]),
            'vouchers' => implode('|', [
                (string) DB::table('voucher_feeds')->max('synced_at'),
                (string) DB::table('voucher_feeds')->count(),
            ]),
            default => 'static',
        };
    }

    /**
     * @param  list<string>  $excluded
     * @return list<array{url:string,lastmod:?string}>
     */
    private function buildSitemapGroupEntries(string $group, array $excluded): array
    {
        if ($group === 'pages') {
            $pages = array_filter(
                config('seo.pages'),
                fn (string $route): bool => ! in_array(
                    $route,
                    ['articles.show', 'articles.category', 'seo.price.show', 'vouchers.category', 'seo.privacy', 'seo.terms', ...$excluded],
                    true,
                ),
                ARRAY_FILTER_USE_KEY,
            );

            return array_values(array_map(
                fn (array $page): array => ['url' => $this->origin().$page['path'], 'lastmod' => null],
                $pages,
            ));
        }

        if ($group === 'articles') {
            if (in_array('articles.show', $excluded, true)) {
                return [];
            }

            $entries = [];
            foreach (Article::query()->publiclyVisible()->orderBy('id')->limit(50000)->get(['slug', 'updated_at']) as $article) {
                $entries[] = [
                    'url' => $this->origin().'/huong-dan/'.rawurlencode($article->slug),
                    'lastmod' => $article->updated_at->toAtomString(),
                ];
            }

            return $entries;
        }

        if ($group === 'products') {
            if (in_array('seo.price.show', $excluded, true)) {
                return [];
            }

            $entries = [];
            foreach (ProductSeoSnapshot::query()->publiclyVisible()->orderBy('id')->limit(50000)->cursor() as $product) {
                if (! $product->isEligibleForSeo()) {
                    continue;
                }
                $entries[] = [
                    'url' => $this->origin().'/lich-su-gia-san-pham/'.$product->publicSlug(),
                    'lastmod' => $product->updated_at->toAtomString(),
                ];
            }

            return $entries;
        }

        if ($group === 'categories') {
            if (in_array('articles.category', $excluded, true)) {
                return [];
            }

            $entries = [];
            $categories = ArticleCategory::query()
                ->whereHas('articles', fn ($query) => $query->publiclyVisible())
                ->withMax(['articles as latest_article_updated_at' => fn ($query) => $query->publiclyVisible()], 'updated_at')
                ->orderBy('id')
                ->limit(50000)
                ->get(['id', 'slug', 'updated_at']);

            foreach ($categories as $category) {
                $latest = $category->getAttribute('latest_article_updated_at');
                $lastmod = is_string($latest) && $latest !== ''
                    ? Carbon::parse($latest)->toAtomString()
                    : $category->updated_at?->toAtomString();
                $entries[] = [
                    'url' => $this->origin().'/huong-dan/danh-muc/'.rawurlencode($category->slug),
                    'lastmod' => $lastmod,
                ];
            }

            return $entries;
        }

        if (in_array('vouchers.category', $excluded, true)) {
            return [];
        }

        $snapshot = app(VoucherCatalog::class)->snapshot(app(VoucherSyncService::class));
        $eligible = $snapshot['items']
            ->filter(fn (array $item): bool => $item['status'] === 'active')
            ->countBy('category')
            ->filter(fn (int $count): bool => $count >= 1)
            ->keys()
            ->all();

        $latestSync = null;
        foreach ($snapshot['sources'] as $source) {
            if (($source['too_old'] ?? false) || ! isset($source['time'])) {
                continue;
            }
            if ($latestSync === null || $source['time']->gt($latestSync)) {
                $latestSync = $source['time'];
            }
        }
        $lastmod = $latestSync?->toAtomString();

        $entries = [];
        foreach (config('seo.voucher_categories', []) as $slug => $landing) {
            if (in_array($landing['category'], $eligible, true)) {
                $entries[] = [
                    'url' => $this->origin().'/ma-giam-gia/'.$slug,
                    'lastmod' => $lastmod,
                ];
            }
        }

        return $entries;
    }

    /** @return array<string, list<array{url:string,lastmod:?string}>> */
    public function sitemapGroups(): array
    {
        $excluded = SeoMetadata::query()->where('noindex', true)->pluck('route_name')->all();
        $groups = [];
        foreach (self::SITEMAP_GROUPS as $group) {
            $entries = $this->sitemapGroupEntries($group, $excluded);
            if ($entries !== []) {
                $groups[$group] = $entries;
            }
        }

        return $groups;
    }

    /** @return list<string> */
    public function sitemapUrls(): array
    {
        return array_values(array_merge(...array_values(array_map(fn (array $entries): array => array_column($entries, 'url'), $this->sitemapGroups()))));
    }
}
