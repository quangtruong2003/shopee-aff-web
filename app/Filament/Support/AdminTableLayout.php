<?php

namespace App\Filament\Support;

use Closure;
use Filament\Navigation\NavigationItem;
use Filament\Tables\Columns\Column;
use Filament\Tables\Columns\TextColumn;

/**
 * The same declarative table tracks construct native Filament columns and
 * describe the safe, static footprint of an authorized destination.
 *
 * @phpstan-type ColumnDefinition array{
 *     width: 'short'|'medium'|'long', align: 'start'|'end', label: string,
 *     sortable: bool, variant: 'text'|'badge'|'copy'|'lines'|'icon'|'image'|'toggle',
 *     toggleable?: bool, hiddenByDefault?: true, minRem?: float|int, column: Closure(string, string): Column
 * }
 */
final class AdminTableLayout
{
    /**
     * @param  array<string, ColumnDefinition>  $definitions
     * @param  bool|list<string>  $tabs
     * @param  bool|list<string>  $toolbar
     * @param  list<string>  $tabLabels
     * @param  list<bool>  $tabBadges
     */
    public static function loadingRegion(
        array $definitions,
        bool|array $tabs = false,
        bool|array $toolbar = false,
        ?string $preferencesKey = null,
        array $tabLabels = [],
        bool $afterActions = false,
        array $tabBadges = [],
        ?string $densityFamily = null,
    ): AdminLoadingRegion {
        $columns = [];

        // Do not construct actual columns, resolve records, evaluate action
        // visibility, or invoke any formatting/search/query closure here.
        foreach ($definitions as $name => $definition) {
            $shape = [
                'width' => $definition['width'],
                'align' => $definition['align'],
                'label' => $definition['label'],
                'sortable' => $definition['sortable'],
                'variant' => $definition['variant'],
            ];

            if (isset($definition['minRem'])) {
                $shape['minRem'] = $definition['minRem'];
            }

            if ($definition['hiddenByDefault'] ?? false) {
                $shape['preferenceKey'] = $name;
                $shape['hiddenByDefault'] = true;
            } elseif ($definition['toggleable'] ?? false) {
                $shape['preferenceKey'] = $name;
            }

            $columns[] = $shape;
        }

        return AdminLoadingRegion::table(
            $columns,
            tabs: $tabs,
            toolbar: $toolbar,
            preferencesKey: $preferencesKey,
            tabLabels: $tabLabels,
            afterActions: $afterActions,
            tabBadges: $tabBadges,
            densityFamily: $densityFamily,
        );
    }

    /**
     * @param  array<string, ColumnDefinition>  $definitions
     * @return list<Column>
     */
    public static function columns(array $definitions): array
    {
        $columns = [];

        foreach ($definitions as $name => $definition) {
            $attributes = [
                'data-admin-loading-width' => $definition['width'],
                'data-admin-loading-align' => $definition['align'],
                'data-admin-loading-variant' => $definition['variant'],
            ];

            if (isset($definition['minRem'])) {
                $attributes['data-admin-loading-min-track'] = (string) $definition['minRem'];
            }

            $column = ($definition['column'])($name, $definition['label']);

            if ($definition['sortable']) {
                $column->sortable();
            }

            if ($column instanceof TextColumn) {
                if ($definition['variant'] === 'copy') {
                    $column->copyable();
                } elseif ($definition['variant'] === 'badge') {
                    $column->badge();
                }
            }

            if ($definition['align'] === 'end') {
                $column->alignEnd();
            }

            if ($definition['hiddenByDefault'] ?? false) {
                $prefSlot = ['data-admin-loading-preference-column' => $name];
                $attributes += $prefSlot;
                $column
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->extraHeaderAttributes($prefSlot, merge: true);
            } elseif ($definition['toggleable'] ?? false) {
                $prefSlot = ['data-admin-loading-preference-column' => $name];
                $attributes += $prefSlot;
                $column
                    ->toggleable()
                    ->extraHeaderAttributes($prefSlot, merge: true);
            }

            $columns[] = $column->extraCellAttributes($attributes, merge: true);
        }

        return $columns;
    }

    /**
     * Attach a table's static loading region to its authorized sidebar items.
     * Compact references share one per-document registry; callers that own a
     * full raw-attribute contract can opt into the explicit encoding.
     *
     * @param  array<NavigationItem>  $items
     * @param  Closure(): AdminLoadingRegion  $region
     * @return array<NavigationItem>
     */
    public static function attachToNavigationItems(array $items, Closure $region, bool $full = false): array
    {
        return array_map(
            static function (NavigationItem $item) use ($region, $full): NavigationItem {
                return $item->extraAttributes(
                    static function () use ($item, $region, $full): array {
                        if ($full) {
                            return $region()->navigationAttributes();
                        }

                        $path = parse_url((string) $item->getUrl(), PHP_URL_PATH);

                        return is_string($path) && $path !== ''
                            ? AdminLoadingRegion::referenceAttributes($path)
                            : $region()->navigationAttributes();
                    },
                    merge: true,
                );
            },
            $items,
        );
    }

    /** @return array<string, string> */
    public static function readyAttributes(string $owner): array
    {
        return [
            'data-admin-loading-ready' => 'table',
            'data-admin-loading-owner' => $owner,
        ];
    }
}
