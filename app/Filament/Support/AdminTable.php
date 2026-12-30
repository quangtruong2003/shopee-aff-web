<?php

namespace App\Filament\Support;

use App\Models\User;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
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

        Table::configureUsing(static function (Table $table): void {
            $table
                ->loadingSkeleton()
                ->stackedOnMobile()
                ->searchDebounce('350ms')
                ->deferFilters(false)
                ->scrollToTopOnPageChange();
        });
    }

    /**
     * Single money format for every admin table, infolist and card.
     *
     * @param  int|float|string|null  $amount
     */
    public static function money(mixed $amount, bool $signed = false): string
    {
        $value = (int) round((float) $amount);

        if ($value === 0 && $amount === null) {
            return '—';
        }

        $formatted = number_format(abs($value), 0, ',', '.').'đ';

        if (! $signed || $value === 0) {
            return $formatted;
        }

        return ($value < 0 ? '−' : '+').$formatted;
    }

    public static function moneyColumn(string $name, string $label): TextColumn
    {
        return TextColumn::make($name)
            ->label($label)
            ->alignEnd()
            ->formatStateUsing(static fn (mixed $state): string => self::money($state));
    }

    public static function vndColumn(string $name, string $label): TextColumn
    {
        return self::moneyColumn($name, $label)->numeric();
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
