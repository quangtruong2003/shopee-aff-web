<?php

namespace App\Filament\Resources\AffiliateAccounts\Tables;

use App\Filament\Resources\AffiliateAccounts\AffiliateAccountResource;
use App\Filament\Support\AdminTable;
use App\Models\AffiliateAccount;
use Filament\Actions\Action;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Throwable;

class AffiliateAccountsTable
{
    public static function configure(Table $table): Table
    {
        $table = $table
            ->defaultSort('is_active', 'desc')
            ->searchPlaceholder('Tìm tên tài khoản, Shopee Affiliate ID hoặc Sub ID...')
            ->columns([
                TextColumn::make('name')
                    ->label('Tên tài khoản')
                    ->weight('medium')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('affiliate_id')
                    ->label('Shopee Affiliate ID')
                    ->copyable()
                    ->searchable(),
                TextColumn::make('default_sub1')
                    ->label('Sub1 mặc định')
                    ->placeholder('—')
                    ->searchable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('default_sub2')
                    ->label('Sub2 mặc định')
                    ->placeholder('—')
                    ->searchable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('default_sub3')
                    ->label('Sub3 mặc định')
                    ->placeholder('—')
                    ->searchable()
                    ->toggleable(isToggledHiddenByDefault: true),
                IconColumn::make('is_active')
                    ->label('Đang kích hoạt')
                    ->boolean()
                    ->sortable(),
                TextColumn::make('created_at')
                    ->label('Ngày tạo')
                    ->dateTime('d/m/Y H:i')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('updated_at')
                    ->label('Cập nhật lúc')
                    ->dateTime('d/m/Y H:i')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                //
            ])
            ->recordActions([
                Action::make('activate')
                    ->label('Kích hoạt')
                    ->icon(Heroicon::OutlinedCheckCircle)
                    ->color('success')
                    ->visible(fn (AffiliateAccount $record): bool => ! $record->is_active && AffiliateAccountResource::canEdit($record))
                    ->requiresConfirmation()
                    ->modalHeading('Kích hoạt tài khoản Affiliate này?')
                    ->modalDescription(fn (AffiliateAccount $record): string => "Hệ thống sẽ chuyển tài khoản Shopee Affiliate đang hoạt động sang \"{$record->name}\" ({$record->affiliate_id}) và tự động tắt tài khoản đang kích hoạt trước đó.")
                    ->modalSubmitActionLabel('Xác nhận kích hoạt')
                    ->action(function (AffiliateAccount $record, Action $action): void {
                        abort_unless(AffiliateAccountResource::canEdit($record), 403);

                        try {
                            $record->update(['is_active' => true]);
                        } catch (Throwable $e) {
                            report($e);
                            Notification::make()
                                ->title('Không thể kích hoạt tài khoản. Vui lòng thử lại sau.')
                                ->danger()
                                ->send();
                            $action->halt();
                        }

                        Notification::make()
                            ->title("Đã kích hoạt tài khoản \"{$record->name}\"")
                            ->success()
                            ->send();
                    }),
                EditAction::make(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ]);

        return AdminTable::applyEmptyState(
            $table,
            'Chưa có tài khoản Affiliate nào',
            'Tạo tài khoản Shopee Affiliate và bật kích hoạt để hệ thống tạo đường dẫn hoàn tiền cho thành viên.',
            Heroicon::OutlinedKey,
            [
                Action::make('createAffiliateAccount')
                    ->label('Tạo tài khoản Affiliate')
                    ->icon(Heroicon::OutlinedPlus)
                    ->url(fn (): string => AffiliateAccountResource::getUrl('create'))
                    ->visible(fn (): bool => AffiliateAccountResource::canCreate()),
            ],
        );
    }
}
