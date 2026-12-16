<?php

namespace App\Filament\Resources\Users\Tables;

use App\Filament\Resources\Users\UserResource;
use App\Filament\Support\AdminTable;
use App\Models\User;
use Filament\Actions\EditAction;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class UsersTable
{
    public static function configure(Table $table): Table
    {
        $table = $table
            ->defaultSort('id', 'desc')
            ->searchPlaceholder('Tìm mã u42, họ tên, email, Telegram...')
            ->columns([
                TextColumn::make('id')
                    ->label('Mã')
                    ->formatStateUsing(fn (int $state): string => "u{$state}")
                    ->searchable(query: function (Builder $query, string $search): Builder {
                        $trimmed = trim($search);

                        if (preg_match('/^[uU]?(\d+)$/', $trimmed, $matches) === 1) {
                            return $query->where('id', (int) $matches[1]);
                        }

                        return $query->whereRaw('1 = 0');
                    })
                    ->sortable()
                    ->copyable(),

                TextColumn::make('name')
                    ->label('Họ tên')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('email')
                    ->label('Email')
                    ->placeholder('—')
                    ->searchable()
                    ->toggleable(),

                TextColumn::make('telegram_username')
                    ->label('Telegram')
                    ->formatStateUsing(fn (?string $state): ?string => filled($state) ? '@'.ltrim($state, '@') : null)
                    ->description(fn (User $record): ?string => $record->telegram_id ? "ID: {$record->telegram_id}" : null)
                    ->placeholder('—')
                    ->searchable(['telegram_username', 'telegram_id'])
                    ->toggleable(isToggledHiddenByDefault: true),

                AdminTable::vndColumn('pending_balance', 'Ví Chờ duyệt')
                    ->sortable(),

                AdminTable::vndColumn('available_balance', 'Ví Khả dụng')
                    ->color(fn (int $state): string => $state < 0 ? 'danger' : ($state > 0 ? 'success' : 'gray'))
                    ->weight('bold')
                    ->sortable(),

                TextColumn::make('custom_cashback_rate')
                    ->label('% VIP')
                    ->badge()
                    ->formatStateUsing(fn (?int $state): ?string => $state !== null ? "{$state}%" : null)
                    ->placeholder('Mặc định')
                    ->color('warning')
                    ->toggleable(isToggledHiddenByDefault: true),

                IconColumn::make('withdrawal_locked')
                    ->label('Khóa rút')
                    ->boolean()
                    ->trueColor('danger')
                    ->falseColor('gray')
                    ->toggleable(),

                IconColumn::make('is_admin')
                    ->label('Quản trị')
                    ->boolean()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                TernaryFilter::make('is_admin')
                    ->label('Quyền quản trị'),
                TernaryFilter::make('withdrawal_locked')
                    ->label('Khóa rút tiền'),
                TernaryFilter::make('vip_rate')
                    ->label('Tỷ lệ hoàn VIP')
                    ->queries(
                        true: fn (Builder $query): Builder => $query->whereNotNull('custom_cashback_rate'),
                        false: fn (Builder $query): Builder => $query->whereNull('custom_cashback_rate'),
                    ),
            ])
            ->recordActions([
                UserResource::makeAdjustWalletAction(),
                EditAction::make(),
            ]);

        return AdminTable::applyEmptyState(
            $table,
            heading: 'Chưa có thành viên nào',
            description: 'Danh sách tài khoản thành viên và số dư ví sẽ hiển thị tại đây.',
            icon: Heroicon::OutlinedUsers,
        );
    }
}
