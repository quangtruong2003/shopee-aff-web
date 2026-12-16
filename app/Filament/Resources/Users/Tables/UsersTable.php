<?php

namespace App\Filament\Resources\Users\Tables;

use App\Filament\Resources\Users\UserResource;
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
        return $table
            ->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('id')
                    ->label('Mã')
                    ->formatStateUsing(fn (int $state): string => "u{$state}")
                    ->searchable()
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

                TextColumn::make('providers')
                    ->label('Liên kết')
                    ->state(static function (User $record): string {
                        $items = [];
                        if (filled($record->telegram_id)) {
                            $items[] = 'Telegram';
                        }
                        if (filled($record->google_id)) {
                            $items[] = 'Google';
                        }

                        return $items !== [] ? implode(' · ', $items) : 'Email';
                    })
                    ->badge()
                    ->color(fn (User $record): string => filled($record->telegram_id) && filled($record->google_id)
                        ? 'success'
                        : (filled($record->telegram_id) ? 'info' : 'gray'))
                    ->toggleable(),

                IconColumn::make('email_verified_at')
                    ->label('Email X.M')
                    ->state(fn (User $record): bool => $record->email_verified_at !== null)
                    ->boolean()
                    ->trueColor('success')
                    ->falseColor('gray')
                    ->toggleable(),

                TextColumn::make('merged_into_user_id')
                    ->label('Hợp nhất')
                    ->badge()
                    ->formatStateUsing(fn (?int $state): string => $state !== null ? "Đã gộp → u{$state}" : 'Đang hoạt động')
                    ->color(fn (?int $state): string => $state !== null ? 'warning' : 'gray')
                    ->toggleable(),

                TextColumn::make('telegram_username')
                    ->label('Telegram')
                    ->formatStateUsing(fn (?string $state): ?string => filled($state) ? '@'.ltrim($state, '@') : null)
                    ->description(fn (User $record): ?string => $record->telegram_id ? "ID: {$record->telegram_id}" : null)
                    ->placeholder('—')
                    ->searchable(['telegram_username', 'telegram_id'])
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('pending_balance')
                    ->label('Ví Chờ duyệt')
                    ->formatStateUsing(fn (int $state): string => number_format($state, 0, ',', '.').' đ')
                    ->alignEnd()
                    ->sortable(),

                TextColumn::make('available_balance')
                    ->label('Ví Khả dụng')
                    ->formatStateUsing(fn (int $state): string => number_format($state, 0, ',', '.').' đ')
                    ->color(fn (int $state): string => $state < 0 ? 'danger' : ($state > 0 ? 'success' : 'gray'))
                    ->weight('bold')
                    ->alignEnd()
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
                TernaryFilter::make('merged_account')
                    ->label('Đã hợp nhất')
                    ->queries(
                        true: fn (Builder $query): Builder => $query->whereNotNull('merged_into_user_id'),
                        false: fn (Builder $query): Builder => $query->whereNull('merged_into_user_id'),
                    ),
                TernaryFilter::make('vip_rate')
                    ->label('Tỷ lệ hoàn VIP')
                    ->queries(
                        true: fn (Builder $query): Builder => $query->whereNotNull('custom_cashback_rate'),
                        false: fn (Builder $query): Builder => $query->whereNull('custom_cashback_rate'),
                    ),
            ])
            ->emptyStateHeading('Chưa có thành viên nào')
            ->emptyStateDescription('Danh sách tài khoản thành viên và số dư ví sẽ hiển thị tại đây.')
            ->emptyStateIcon(Heroicon::OutlinedUsers)
            ->recordActions([
                UserResource::makeAdjustWalletAction()
                    ->visible(fn (User $record): bool => $record->merged_into_user_id === null),
                EditAction::make(),
            ]);
    }
}
