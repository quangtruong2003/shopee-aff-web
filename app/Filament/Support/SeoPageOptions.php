<?php

namespace App\Filament\Support;

final class SeoPageOptions
{
    /**
     * @return array<string, string>
     */
    public static function pageKeyOptions(): array
    {
        return collect(config('seo.pages', []))
            ->filter(static fn (mixed $page): bool => is_array($page) && isset($page['title'], $page['path']))
            ->mapWithKeys(static fn (array $page, string $routeName): array => [
                $routeName => "{$page['path']} — ".self::shortTitle((string) $page['title']),
            ])
            ->all();
    }

    public static function pageKeyLabel(string $routeName): string
    {
        // Route names are literal keys (including dots) inside the configured pages array.
        $page = config('seo.pages', [])[$routeName] ?? null;
        if (is_array($page) && filled($page['title'] ?? null)) {
            return self::shortTitle((string) $page['title']);
        }

        return 'Chưa ánh xạ ('.$routeName.')';
    }

    public static function pagePath(string $routeName): ?string
    {
        // Route names are literal keys (including dots) inside the configured pages array.
        $page = config('seo.pages', [])[$routeName] ?? null;

        return is_array($page) && filled($page['path'] ?? null) ? (string) $page['path'] : null;
    }

    public static function shortTitle(string $title): string
    {
        $parts = preg_split('/\s+[–—-]\s+/u', $title, 2);

        return trim((string) ($parts[0] ?? $title));
    }
}
