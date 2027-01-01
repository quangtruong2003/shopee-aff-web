<?php

namespace App\Filament\Support;

use App\Models\User;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\ViewAction;
use Filament\Support\Components\ComponentManager;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use WeakMap;

final class AdminTable
{
    /**
     * @var WeakMap<object, true>|null
     */
    private static ?WeakMap $configuredManagers = null;

    public static function configureDefaults(): void
    {
        $manager = ComponentManager::resolve();
        self::$configuredManagers ??= new WeakMap;

        if (isset(self::$configuredManagers[$manager])) {
            return;
        }

        self::$configuredManagers[$manager] = true;

        ViewAction::configureUsing(static fn (ViewAction $action): ViewAction => $action
            ->label('Xem chi tiết')
            ->extraAttributes(['data-admin-readonly-view' => 'true'], merge: true)
            ->stickyModalHeader()
            ->extraModalWindowAttributes([
                'autofocus' => true,
                'tabindex' => '-1',
                'data-admin-readonly-view-modal' => 'true',
            ], merge: true));

        Table::configureUsing(static function (Table $table): void {
            $table
                ->loadingSkeleton()
                ->stackedOnMobile()
                ->defaultSortOptionLabel('Mặc định')
                ->searchDebounce('350ms')
                ->deferFilters(false)
                ->filtersTriggerAction(static fn (Action $action): Action => $action
                    ->label(static fn (Table $table): string => $table->getActiveFiltersCount() > 0
                        ? 'Lọc ('.$table->getActiveFiltersCount().')'
                        : 'Lọc')
                    ->extraAttributes(
                        static fn (Table $table): array => ['data-filter-count' => (string) $table->getActiveFiltersCount()],
                        merge: true,
                    ))
                ->filtersRemoveAllAction(static fn (Action $action): Action => $action->link())
                ->scrollToTopOnPageChange()
                ->paginationPageOptions([5, 10, 25, 50])
                ->defaultPaginationPageOption(self::preferredPageSize())
                ->persistRecordsPerPageInSession(false)
                ->persistColumnsInSession(false);
        });
    }

    public static function preferredPageSize(): int
    {
        try {
            $raw = request()->cookie('shopee_admin_page_size');
            $value = is_numeric($raw) ? (int) $raw : 10;
        } catch (\Throwable) {
            return 10;
        }

        return in_array($value, [5, 10, 25, 50], true) ? $value : 10;
    }

    public static function vndColumn(string $name, string $label): TextColumn
    {
        return TextColumn::make($name)
            ->label($label)
            ->numeric()
            ->alignEnd()
            ->formatStateUsing(static fn (mixed $state): string => number_format((int) $state, 0, ',', '.').' đ');
    }

    public static function memberLabel(?User $user, ?int $fallbackId = null): string
    {
        if ($user !== null) {
            $name = trim((string) $user->name);

            return $name !== '' ? "{$name} (#{$user->id})" : "#{$user->id}";
        }

        return $fallbackId !== null ? "#{$fallbackId}" : '—';
    }

    public static function isFilteredOrSearched(Table $table): bool
    {
        return $table->hasSearch() || $table->isFiltered() || filled($table->getFilterIndicators());
    }

    /**
     * @param  array<Action|ActionGroup>  $primaryActions
     */
    public static function applyEmptyState(
        Table $table,
        string $heading,
        string $description,
        string|BackedEnum|null $icon = null,
        array $primaryActions = [],
    ): Table {
        $resetAction = Action::make('resetTableFilters')
            ->label('Xóa bộ lọc')
            ->icon(Heroicon::OutlinedArrowPath)
            ->color('gray')
            ->visible(static fn (Table $table): bool => self::isFilteredOrSearched($table))
            ->action(static function (object $livewire): void {
                if (method_exists($livewire, 'resetTableFiltersForm')) {
                    $livewire->resetTableFiltersForm();
                }

                if (method_exists($livewire, 'resetTableSearch')) {
                    $livewire->resetTableSearch();
                }

                if (method_exists($livewire, 'resetTableColumnSearches')) {
                    $livewire->resetTableColumnSearches();
                }
            });

        $scopedPrimaryActions = array_map(
            static fn (Action|ActionGroup $action): Action|ActionGroup => $action->hidden(
                static fn (Table $table): bool => self::isFilteredOrSearched($table),
            ),
            $primaryActions,
        );

        return $table
            ->emptyStateHeading(static fn (Table $table): string => self::isFilteredOrSearched($table)
                ? 'Không tìm thấy kết quả phù hợp'
                : $heading)
            ->emptyStateDescription(static fn (Table $table): string => self::isFilteredOrSearched($table)
                ? 'Thử thay đổi từ khóa hoặc xóa bộ lọc đang áp dụng.'
                : $description)
            ->emptyStateIcon(static fn (Table $table): string|BackedEnum|null => self::isFilteredOrSearched($table)
                ? Heroicon::OutlinedMagnifyingGlass
                : $icon)
            ->emptyStateActions([$resetAction, ...$scopedPrimaryActions]);
    }
}
