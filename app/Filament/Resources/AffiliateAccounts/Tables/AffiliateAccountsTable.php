<?php

namespace App\Filament\Resources\AffiliateAccounts\Tables;

use App\Filament\Auth\AdminStepUp;
use App\Filament\Resources\AffiliateAccounts\AffiliateAccountResource;
use App\Filament\Resources\AffiliateAccounts\Schemas\AffiliateAccountForm;
use App\Filament\Support\AdminLoadingRegion;
use App\Filament\Support\AdminTable;
use App\Filament\Support\AdminTableLayout;
use App\Models\AffiliateAccount;
use App\Models\User;
use App\Services\AdminAuditLogService;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\EditAction;
use Filament\Notifications\Notification;
use Filament\Support\Enums\IconPosition;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\Column;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Collection;
use Throwable;

class AffiliateAccountsTable
{
    private const LAYOUT_OWNER = 'affiliate-accounts';

    public static function loadingRegion(): AdminLoadingRegion
    {
        return AdminTableLayout::loadingRegion(
            self::columnDefinitions(),
            toolbar: ['long', 'control', 'control'],
            preferencesKey: self::LAYOUT_OWNER,
            afterActions: true,
        );
    }

    /**
     * @return array<string, array{width: 'short'|'medium'|'long', align: 'start'|'end', label: string, sortable: bool, variant: 'text'|'badge'|'copy'|'lines'|'icon'|'image'|'toggle', toggleable?: bool, hiddenByDefault?: true, column: Closure(string, string): Column}>
     */
    private static function columnDefinitions(): array
    {
        return [
            'name' => [
                'label' => 'Tên tài khoản',
                'width' => 'long',
                'align' => 'start',
                'sortable' => true,
                'variant' => 'text',
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->weight('medium')
                    ->searchable(),
            ],
            'affiliate_id' => [
                'label' => 'Shopee Affiliate ID',
                'width' => 'medium',
                'align' => 'start',
                'sortable' => false,
                'variant' => 'copy',
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->icon(Heroicon::OutlinedDocumentDuplicate)
                    ->iconPosition(IconPosition::After)
                    ->copyable()
                    ->disabledClick()
                    ->searchable(),
            ],
            'default_sub1' => [
                'label' => 'Sub1 mặc định',
                'width' => 'short',
                'align' => 'start',
                'sortable' => false,
                'variant' => 'text',
                'hiddenByDefault' => true,
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->placeholder('—')
                    ->searchable(),
            ],
            'default_sub2' => [
                'label' => 'Sub2 mặc định',
                'width' => 'short',
                'align' => 'start',
                'sortable' => false,
                'variant' => 'text',
                'hiddenByDefault' => true,
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->placeholder('—')
                    ->searchable(),
            ],
            'default_sub3' => [
                'label' => 'Sub3 mặc định',
                'width' => 'short',
                'align' => 'start',
                'sortable' => false,
                'variant' => 'text',
                'hiddenByDefault' => true,
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->placeholder('—')
                    ->searchable(),
            ],
            'is_active' => [
                'label' => 'Đang kích hoạt',
                'width' => 'short',
                'align' => 'start',
                'sortable' => true,
                'variant' => 'icon',
                'column' => static fn (string $name, string $label): IconColumn => IconColumn::make($name)
                    ->label($label)
                    ->boolean(),
            ],
            'created_at' => [
                'label' => 'Ngày tạo',
                'width' => 'medium',
                'align' => 'start',
                'sortable' => true,
                'variant' => 'text',
                'hiddenByDefault' => true,
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->dateTime('d/m/Y H:i'),
            ],
            'updated_at' => [
                'label' => 'Cập nhật lúc',
                'width' => 'medium',
                'align' => 'start',
                'sortable' => true,
                'variant' => 'text',
                'hiddenByDefault' => true,
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->dateTime('d/m/Y H:i'),
            ],
        ];
    }

    public static function configure(Table $table): Table
    {
        $table = $table
            ->defaultSort('is_active', 'desc')
            ->extraRecordLinkAttributes(static fn (): array => AffiliateAccountForm::loadingRegion('edit')->navigationAttributes(), merge: true)
            ->searchPlaceholder('Tìm tên tài khoản, Shopee Affiliate ID hoặc Sub ID...')
            ->columns(AdminTableLayout::columns(self::columnDefinitions()))
            ->extraAttributes(AdminTableLayout::readyAttributes(self::LAYOUT_OWNER), merge: true)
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
                    ->modalDescription(function (AffiliateAccount $record): string {
                        $description = "Hệ thống sẽ chuyển tài khoản Shopee Affiliate đang hoạt động sang \"{$record->name}\" ({$record->affiliate_id}) và tự động tắt tài khoản đang kích hoạt trước đó.";

                        return $description.(AdminStepUp::operationalGraceNotice() ? ' '.AdminStepUp::operationalGraceNotice() : '');
                    })
                    ->modalSubmitActionLabel('Xác nhận kích hoạt')
                    ->schema([
                        AdminStepUp::operationalPasswordField(),
                    ])
                    ->action(function (AffiliateAccount $record, array $data, Action $action): void {
                        abort_unless(AffiliateAccountResource::canEdit($record), 403);

                        /** @var User|null $admin */
                        $admin = auth('admin')->user() ?? auth()->user();
                        abort_unless($admin instanceof User && $admin->is_admin, 403);
                        AdminStepUp::confirmOperation($admin, $data['confirmation_password'] ?? null);

                        $previousActive = AffiliateAccount::query()
                            ->where('is_active', true)
                            ->whereKeyNot($record->getKey())
                            ->first();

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

                        app(AdminAuditLogService::class)->record(
                            action: 'affiliate_account.activated',
                            admin: $admin,
                            subject: $record,
                            oldValues: ['is_active' => false],
                            newValues: ['is_active' => true],
                            reason: "Kích hoạt tài khoản Affiliate {$record->name}",
                        );

                        if ($previousActive instanceof AffiliateAccount && ! $previousActive->fresh()?->is_active) {
                            app(AdminAuditLogService::class)->record(
                                action: 'affiliate_account.deactivated',
                                admin: $admin,
                                subject: $previousActive,
                                oldValues: ['is_active' => true],
                                newValues: ['is_active' => false],
                                reason: "Tự động tắt khi kích hoạt tài khoản Affiliate {$record->name}",
                            );
                        }

                        Notification::make()
                            ->title("Đã kích hoạt tài khoản \"{$record->name}\"")
                            ->success()
                            ->send();
                    }),
                EditAction::make()
                    ->extraAttributes(static fn (): array => AffiliateAccountForm::loadingRegion('edit')->navigationAttributes(), merge: true),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    BulkAction::make('delete')
                        ->label('Xóa')
                        ->icon(Heroicon::OutlinedTrash)
                        ->color('danger')
                        ->requiresConfirmation()
                        ->modalHeading('Xóa các tài khoản Affiliate đã chọn?')
                        ->modalDescription(fn (): ?string => AdminStepUp::operationalGraceNotice())
                        ->schema([
                            AdminStepUp::operationalPasswordField(),
                        ])
                        ->deselectRecordsAfterCompletion()
                        ->action(function (Collection $records, array $data, Action $action): void {
                            /** @var User|null $admin */
                            $admin = auth('admin')->user() ?? auth()->user();
                            abort_unless($admin instanceof User && $admin->is_admin, 403);

                            $active = $records->first(static fn (AffiliateAccount $record): bool => (bool) $record->is_active);
                            if ($active instanceof AffiliateAccount) {
                                Notification::make()
                                    ->title('Không thể xóa tài khoản Affiliate đang kích hoạt')
                                    ->body("Tài khoản \"{$active->name}\" đang kích hoạt. Hãy tắt trạng thái kích hoạt thay vì xóa.")
                                    ->danger()
                                    ->send();
                                $action->halt();

                                return;
                            }

                            AdminStepUp::confirmOperation($admin, $data['confirmation_password'] ?? null);

                            $deleted = 0;
                            foreach ($records as $record) {
                                if (! $record instanceof AffiliateAccount) {
                                    continue;
                                }

                                $snapshot = $record->only(AffiliateAccountResource::AUDITED_ATTRIBUTES);
                                $record->delete();
                                $deleted++;

                                app(AdminAuditLogService::class)->record(
                                    action: 'affiliate_account.deleted',
                                    admin: $admin,
                                    subject: $record,
                                    oldValues: $snapshot,
                                    newValues: null,
                                    reason: "Xóa tài khoản Affiliate {$record->name} ({$record->affiliate_id})",
                                );
                            }

                            Notification::make()
                                ->title("Đã xóa {$deleted} tài khoản Affiliate")
                                ->success()
                                ->send();
                        }),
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
                    ->extraAttributes(static fn (): array => AffiliateAccountForm::loadingRegion('create')->navigationAttributes(), merge: true)
                    ->visible(fn (): bool => AffiliateAccountResource::canCreate()),
            ],
        );
    }
}
