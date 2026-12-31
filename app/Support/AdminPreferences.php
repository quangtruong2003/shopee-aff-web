<?php

namespace App\Support;

use App\Filament\Pages\AdminSettings;
use App\Filament\Pages\OperationsDashboard;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Support\Contracts\ScalableIcon;
use Filament\Support\Enums\IconSize;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Blade;
use Throwable;

final class AdminPreferences
{
    public function __construct(
        public readonly int $adminId,
        public readonly string $storageKey,
        public readonly string $returnKey,
        public readonly string $noticeKey,
    ) {}

    public static function make(): self
    {
        $adminId = (int) (Filament::auth()->id() ?? 0);
        $panelId = Filament::getCurrentPanel()?->getId() ?? 'admin';

        return new self(
            adminId: $adminId,
            storageKey: "shopeeAdminPrefs:v1:{$panelId}:{$adminId}",
            returnKey: "shopeeAdminReturn:v1:{$panelId}:{$adminId}",
            noticeKey: "shopeeAdminUiNotice:v1:{$panelId}:{$adminId}",
        );
    }

    /**
     * @return array<string, mixed>
     */
    public static function build(): array
    {
        $prefs = self::make();
        $admin = Filament::auth()->user();
        $entries = self::navigationEntries();
        $currentPath = self::normalizePath('/'.ltrim(request()->path(), '/'));
        $panelPath = self::normalizePath((string) (parse_url((string) Filament::getUrl(), PHP_URL_PATH) ?: '/admin'));
        $activeKey = self::resolveActiveKey($currentPath, $entries);
        $pinKey = self::resolvePinKey($currentPath, $entries);
        $groupLabels = [];
        $activeGroupLabel = null;

        try {
            foreach (Filament::getNavigation() as $group) {
                $label = self::stringify($group->getLabel());
                if ($label !== null && $label !== '') {
                    $groupLabels[] = $label;
                }
                try {
                    if ($group->isActive()) {
                        $activeGroupLabel = $label !== '' ? $label : null;
                    }
                } catch (Throwable) {
                    // Navigation activity resolves URLs lazily; ignore failures for early boot metadata.
                }
            }
        } catch (Throwable) {
            // Keep shell boot usable even if a resource navigation item fails to resolve.
        }

        $resourceSlugs = [];
        try {
            foreach (Filament::getResources() as $resource) {
                if (method_exists($resource, 'getSlug')) {
                    $slug = (string) $resource::getSlug();
                    if ($slug !== '') {
                        $resourceSlugs[] = $slug;
                    }
                }
            }
        } catch (Throwable) {
            // Optional metadata for client-side table preference validation.
        }

        $adminName = trim((string) ($admin?->name ?? 'Quản trị viên'));
        $entryKeys = array_column($entries, 'key');
        $defaultPinned = array_values(array_intersect(['withdrawals', 'cashback-orders'], $entryKeys));

        return [
            'adminId' => $prefs->adminId,
            'adminName' => $adminName !== '' ? $adminName : 'Quản trị viên',
            'adminEmail' => (string) ($admin?->email ?? ''),
            'adminInitials' => self::initials($adminName !== '' ? $adminName : 'Quản trị viên'),
            'storageKey' => $prefs->storageKey,
            'returnKey' => $prefs->returnKey,
            'noticeKey' => $prefs->noticeKey,
            'panelPath' => $panelPath,
            'overviewUrl' => OperationsDashboard::getUrl(),
            'settingsUrl' => AdminSettings::getUrl(),
            'loginEntry' => (bool) session()->pull('admin.login_entry', false),
            'activeKey' => $activeKey,
            'pinKey' => $pinKey,
            'activeGroupLabel' => $activeGroupLabel,
            'groupLabels' => array_values(array_unique($groupLabels)),
            'defaultPinned' => $defaultPinned,
            'entries' => $entries,
            'startPages' => array_map(
                static fn (array $entry): array => [
                    'key' => $entry['key'],
                    'label' => $entry['label'],
                    'url' => $entry['url'],
                ],
                $entries,
            ),
            'tableKeys' => array_values(array_unique($resourceSlugs)),
        ];
    }

    /**
     * @return list<array{key: string, label: string, url: string, path: string, groupLabel: ?string, iconHtml: string}>
     */
    public static function navigationEntries(): array
    {
        $entries = [];
        $seen = [];

        $add = static function (
            string $key,
            string $label,
            string $url,
            ?string $groupLabel,
            mixed $icon,
        ) use (&$entries, &$seen): void {
            if ($key === '' || isset($seen[$key])) {
                return;
            }

            $seen[$key] = true;
            $path = self::normalizePath((string) (parse_url($url, PHP_URL_PATH) ?: '/'));

            $entries[] = [
                'key' => $key,
                'label' => $label,
                'url' => $url,
                'path' => $path,
                'groupLabel' => $groupLabel,
                'iconHtml' => self::renderIconHtml($icon),
            ];
        };

        try {
            foreach (Filament::getNavigation() as $group) {
                $groupLabel = self::stringify($group->getLabel());
                $groupLabel = $groupLabel !== '' ? $groupLabel : null;

                foreach ($group->getItems() as $item) {
                    foreach ([$item, ...$item->getChildItems()] as $entry) {
                        $url = $entry->getUrl();
                        if (! is_string($url) || $url === '') {
                            continue;
                        }

                        $path = self::normalizePath((string) (parse_url($url, PHP_URL_PATH) ?: '/'));
                        $key = self::keyFromPath($path);
                        $label = self::stringify($entry->getLabel());
                        if ($key === 'overview' && $label === '') {
                            $label = 'Tổng quan';
                        }

                        try {
                            $icon = $entry->getIcon();
                        } catch (Throwable) {
                            $icon = null;
                        }

                        $add(
                            $key,
                            $label !== '' ? $label : $key,
                            $url,
                            $groupLabel,
                            $icon,
                        );
                    }
                }
            }
        } catch (Throwable) {
            // Fall through to ensure the overview entry is always available.
        }

        if (! isset($seen['overview'])) {
            $add(
                'overview',
                'Tổng quan',
                OperationsDashboard::getUrl(),
                null,
                Heroicon::OutlinedHome,
            );
        }

        if (! isset($seen['admin-settings']) && AdminSettings::canAccess()) {
            $add(
                'admin-settings',
                'Cài đặt admin',
                AdminSettings::getUrl(),
                null,
                Heroicon::OutlinedAdjustmentsHorizontal,
            );
        }

        return $entries;
    }

    /**
     * @return list<array{key: string, label: string, url: string}>
     */
    public static function startablePages(): array
    {
        return array_map(
            static fn (array $entry): array => [
                'key' => $entry['key'],
                'label' => $entry['label'],
                'url' => $entry['url'],
            ],
            self::navigationEntries(),
        );
    }

    public static function safeIntendedAdminUrl(mixed $url, Request $request): ?string
    {
        if (! is_string($url) || $url === '' || str_contains($url, '\\') || preg_match('/[\x00-\x20]/', $url) === 1) {
            return null;
        }

        $parts = parse_url($url);
        if (! is_array($parts) || isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }

        $path = $parts['path'] ?? '';
        if ($path === '' || ! str_starts_with($path, '/') || str_starts_with($path, '//')) {
            return null;
        }

        $panelPath = self::normalizePath((string) (parse_url((string) Filament::getUrl(), PHP_URL_PATH) ?: '/admin'));
        $normalizedPath = self::normalizePath($path);
        if ($normalizedPath !== $panelPath && ! str_starts_with($normalizedPath, $panelPath.'/')) {
            return null;
        }

        if (
            $normalizedPath === $panelPath.'/login'
            || str_starts_with($normalizedPath, $panelPath.'/login/')
            || $normalizedPath === $panelPath.'/logout'
        ) {
            return null;
        }

        $allowedSchemes = ['http', 'https'];
        if (isset($parts['scheme']) || isset($parts['host'])) {
            if (! isset($parts['scheme'], $parts['host'])) {
                return null;
            }

            $scheme = strtolower((string) $parts['scheme']);
            if (! in_array($scheme, $allowedSchemes, true) || $scheme !== strtolower($request->getScheme())) {
                return null;
            }
            if (strtolower((string) $parts['host']) !== strtolower($request->getHost())) {
                return null;
            }
            $port = $parts['port'] ?? null;
            if ($port !== null && (int) $port !== (int) $request->getPort()) {
                return null;
            }
        }

        $query = isset($parts['query']) && is_string($parts['query']) && $parts['query'] !== ''
            ? '?'.$parts['query']
            : '';

        return rtrim($request->getSchemeAndHttpHost(), '/').$path.$query;
    }

    private static function resolveActiveKey(string $path, array $entries): ?string
    {
        foreach ($entries as $entry) {
            if ($entry['path'] === $path) {
                return $entry['key'];
            }
        }

        $best = null;
        $bestLength = 0;
        foreach ($entries as $entry) {
            if ($entry['key'] === 'overview') {
                continue;
            }
            if (str_starts_with($path, $entry['path'].'/') && strlen($entry['path']) > $bestLength) {
                $best = $entry['key'];
                $bestLength = strlen($entry['path']);
            }
        }

        return $best;
    }

    private static function resolvePinKey(string $path, array $entries): ?string
    {
        foreach ($entries as $entry) {
            if ($entry['path'] === $path) {
                return $entry['key'];
            }
        }

        $panelPath = self::normalizePath((string) (parse_url((string) Filament::getUrl(), PHP_URL_PATH) ?: '/admin'));
        $settingsPath = $panelPath.'/manage-settings';
        if ($path === $settingsPath || str_starts_with($path, $settingsPath.'/')) {
            foreach ($entries as $entry) {
                if ($entry['key'] === 'manage-settings') {
                    return $entry['key'];
                }
            }
        }

        return null;
    }

    private static function keyFromPath(string $path): string
    {
        $panelPath = self::normalizePath((string) (parse_url((string) Filament::getUrl(), PHP_URL_PATH) ?: '/admin'));
        $relative = $path;

        if ($path === $panelPath) {
            return 'overview';
        }

        if (str_starts_with($path, $panelPath.'/')) {
            $relative = substr($path, strlen($panelPath) + 1);
        }

        $relative = trim($relative, '/');
        if ($relative === '') {
            return 'overview';
        }

        return str_replace('/', '-', $relative);
    }

    private static function normalizePath(string $path): string
    {
        $path = '/'.ltrim($path, '/');

        return $path === '/' ? '/' : rtrim($path, '/');
    }

    private static function stringify(mixed $value): string
    {
        if ($value === null) {
            return '';
        }

        if ($value instanceof Htmlable) {
            $value = $value->toHtml();
        }

        $text = trim(html_entity_decode(strip_tags((string) $value), ENT_QUOTES | ENT_HTML5, 'UTF-8'));

        return preg_replace('/\s+/u', ' ', $text) ?? $text;
    }

    private static function renderIconHtml(mixed $icon): string
    {
        $iconName = match (true) {
            $icon instanceof ScalableIcon => $icon->getIconForSize(IconSize::Medium),
            $icon instanceof BackedEnum => (string) $icon->value,
            is_string($icon) => $icon,
            default => null,
        };

        if ($iconName === null || $iconName === '') {
            return '';
        }

        try {
            return Blade::render(
                '<x-filament::icon :icon="$icon" class="admin-pin-icon" aria-hidden="true" />',
                ['icon' => $iconName],
            );
        } catch (Throwable) {
            return '';
        }
    }

    private static function initials(string $name): string
    {
        $parts = preg_split('/\s+/u', trim($name)) ?: [];
        $letters = '';

        foreach ($parts as $part) {
            if ($part === '') {
                continue;
            }
            $letters .= mb_substr($part, 0, 1);
        }

        if ($letters === '') {
            return 'QT';
        }

        return mb_strtoupper(mb_substr($letters, -2));
    }
}
