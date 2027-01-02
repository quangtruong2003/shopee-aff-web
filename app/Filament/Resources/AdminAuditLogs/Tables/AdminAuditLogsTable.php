<?php

namespace App\Filament\Resources\AdminAuditLogs\Tables;

use App\Filament\Resources\AdminAuditLogs\Schemas\AdminAuditLogInfolist;
use App\Filament\Support\AdminLoadingRegion;
use App\Filament\Support\AdminTable;
use App\Filament\Support\AdminTableLayout;
use App\Models\AdminAuditLog;
use App\Models\User;
use Carbon\Carbon;
use Closure;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Support\Enums\IconPosition;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\Column;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\Indicator;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class AdminAuditLogsTable
{
    private const LAYOUT_OWNER = 'admin-audit-logs';

    /** @var array<string, array{label: string, color: string}> */
    private const ACTION_PRESENTATION = [
        'withdrawal.approved' => ['label' => 'Duyệt lệnh rút', 'color' => 'success'],
        'withdrawal.rejected' => ['label' => 'Từ chối lệnh rút', 'color' => 'danger'],
        'wallet.adjusted' => ['label' => 'Điều chỉnh ví', 'color' => 'warning'],
        'cashback_orders.bulk_unlocked' => ['label' => 'Mở khóa hoàn tiền hàng loạt', 'color' => 'success'],
        'cashback_order.unlocked' => ['label' => 'Mở khóa tiền hoàn', 'color' => 'success'],
        'cashback_orders.historical_reconciled' => ['label' => 'Đối soát đơn lịch sử', 'color' => 'info'],
        'cashback_orders.report_imported' => ['label' => 'Nhập báo cáo đơn hàng', 'color' => 'info'],
        'cashback_orders.attribution_approved' => ['label' => 'Duyệt ghi nhận đơn hoàn tiền', 'color' => 'success'],
        'referral.commission_reversed' => ['label' => 'Hoàn tác hoa hồng giới thiệu', 'color' => 'danger'],
        'referral.referrer_frozen' => ['label' => 'Đóng băng người giới thiệu', 'color' => 'warning'],
        'referral.referrer_unfrozen' => ['label' => 'Gỡ đóng băng người giới thiệu', 'color' => 'info'],
        'referral.approved' => ['label' => 'Duyệt lượt giới thiệu', 'color' => 'success'],
        'referral.rejected_fraud' => ['label' => 'Từ chối lượt giới thiệu do gian lận', 'color' => 'danger'],
        'referral.tier_overridden' => ['label' => 'Điều chỉnh hạng giới thiệu', 'color' => 'warning'],
        'referral.matured_released' => ['label' => 'Mở khóa hoa hồng đủ hạn', 'color' => 'success'],
        'vip.approved' => ['label' => 'Duyệt VIP', 'color' => 'success'],
        'vip.rejected' => ['label' => 'Từ chối VIP', 'color' => 'danger'],
        'vip.trial_granted' => ['label' => 'Cấp VIP dùng thử', 'color' => 'success'],
        'settings.updated' => ['label' => 'Cập nhật cài đặt', 'color' => 'info'],
        'settings.reset' => ['label' => 'Đặt lại cài đặt', 'color' => 'warning'],
        'passkey.registered' => ['label' => 'Đăng ký passkey', 'color' => 'info'],
        'passkey.renamed' => ['label' => 'Đổi tên passkey', 'color' => 'info'],
        'passkey.revoked' => ['label' => 'Thu hồi passkey', 'color' => 'danger'],
        'passkey.policy_changed' => ['label' => 'Đổi chính sách passkey', 'color' => 'warning'],
        'cloudflare_access.changed' => ['label' => 'Đổi cấu hình Cloudflare Access', 'color' => 'warning'],
        'auth.google_claim' => ['label' => 'Xác minh email Google', 'color' => 'info'],
        'integration.openrouter_updated' => ['label' => 'Cập nhật OpenRouter', 'color' => 'info'],
        'integration.openrouter_cleared' => ['label' => 'Xóa cấu hình OpenRouter', 'color' => 'warning'],
        'affiliate_account.deleted' => ['label' => 'Xóa tài khoản Affiliate', 'color' => 'danger'],
        'affiliate_account.updated' => ['label' => 'Cập nhật tài khoản Affiliate', 'color' => 'info'],
        'affiliate_account.activated' => ['label' => 'Kích hoạt tài khoản Affiliate', 'color' => 'info'],
        'affiliate_account.deactivated' => ['label' => 'Tắt tài khoản Affiliate', 'color' => 'warning'],
        'flash_campaign.created' => ['label' => 'Tạo chiến dịch Flash', 'color' => 'info'],
        'flash_campaign.updated' => ['label' => 'Cập nhật chiến dịch Flash', 'color' => 'warning'],
        'flash_campaign.deleted' => ['label' => 'Xóa chiến dịch Flash', 'color' => 'danger'],
        'mission.created' => ['label' => 'Tạo nhiệm vụ', 'color' => 'info'],
        'mission.updated' => ['label' => 'Cập nhật nhiệm vụ', 'color' => 'info'],
        'mission.deleted' => ['label' => 'Xóa nhiệm vụ', 'color' => 'danger'],
        'promo_code.created' => ['label' => 'Tạo mã khuyến mãi', 'color' => 'info'],
        'promo_code.updated' => ['label' => 'Cập nhật mã khuyến mãi', 'color' => 'info'],
        'promo_code.deleted' => ['label' => 'Xóa mã khuyến mãi', 'color' => 'danger'],
        'vip_plan.created' => ['label' => 'Tạo gói VIP', 'color' => 'info'],
        'vip_plan.updated' => ['label' => 'Cập nhật gói VIP', 'color' => 'info'],
        'vip_plan.deleted' => ['label' => 'Xóa gói VIP', 'color' => 'danger'],
        'user.updated' => ['label' => 'Cập nhật thành viên', 'color' => 'info'],
    ];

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
            'action' => [
                'label' => 'Hành động',
                'width' => 'long',
                'align' => 'start',
                'sortable' => true,
                'variant' => 'lines',
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->formatStateUsing(static fn (string $state): string => self::actionLabel($state))
                    ->description(static fn (AdminAuditLog $record): string => $record->action)
                    ->badge()
                    ->weight('semibold')
                    ->color(static fn (string $state): string => self::actionColor($state))
                    ->searchable(),
            ],
            'admin.name' => [
                'label' => 'Quản trị viên',
                'width' => 'medium',
                'align' => 'start',
                'sortable' => false,
                'variant' => 'text',
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->state(static fn (AdminAuditLog $record): string => $record->admin_id === null
                        ? 'Không ghi nhận'
                        : AdminTable::memberLabel($record->admin, $record->admin_id))
                    ->searchable(),
            ],
            'created_at' => [
                'label' => 'Thời gian',
                'width' => 'medium',
                'align' => 'start',
                'sortable' => true,
                'variant' => 'text',
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->dateTime('d/m/Y H:i:s'),
            ],
            'subject_type' => [
                'label' => 'Đối tượng',
                'width' => 'medium',
                'align' => 'start',
                'sortable' => false,
                'variant' => 'text',
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->formatStateUsing(static fn (?string $state, AdminAuditLog $record): string => self::formatSubject($state, $record->subject_id))
                    ->placeholder('—')
                    ->searchable(['subject_type', 'subject_id']),
            ],
            'diff_preview' => [
                'label' => 'Thay đổi',
                'width' => 'long',
                'align' => 'start',
                'sortable' => false,
                'variant' => 'text',
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->state(static fn (AdminAuditLog $record): string => self::summarizeDiff($record))
                    ->limit(52)
                    ->tooltip(static fn (AdminAuditLog $record): ?string => self::summarizeDiff($record))
                    ->placeholder('—'),
            ],
            'reason' => [
                'label' => 'Lý do',
                'width' => 'long',
                'align' => 'start',
                'sortable' => false,
                'variant' => 'text',
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->limit(45)
                    ->tooltip(static fn (AdminAuditLog $record): ?string => $record->reason)
                    ->placeholder('—')
                    ->searchable(),
            ],
            'ip_address' => [
                'label' => 'IP',
                'width' => 'short',
                'align' => 'start',
                'sortable' => false,
                'variant' => 'text',
                'toggleable' => true,
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->placeholder('—')
                    ->searchable(),
            ],
            'id' => [
                'label' => 'Mã',
                'width' => 'short',
                'align' => 'start',
                'sortable' => true,
                'variant' => 'copy',
                'column' => static fn (string $name, string $label): TextColumn => TextColumn::make($name)
                    ->label($label)
                    ->formatStateUsing(static fn (int $state): string => "#{$state}")
                    ->icon(Heroicon::OutlinedDocumentDuplicate)
                    ->iconPosition(IconPosition::After)
                    ->copyable()
                    ->copyableState(static fn (AdminAuditLog $record): string => (string) $record->id)
                    ->copyMessage('Đã sao chép mã nhật ký')
                    ->disabledClick()
                    ->searchable(),
            ],
        ];
    }

    public static function configure(Table $table): Table
    {
        $table = $table
            ->defaultSort('id', 'desc')
            ->deferFilters(true)
            ->searchPlaceholder('Tìm nhật ký')
            ->columns(AdminTableLayout::columns(self::columnDefinitions()))
            ->extraAttributes(AdminTableLayout::readyAttributes(self::LAYOUT_OWNER), merge: true)
            ->filters([
                SelectFilter::make('action')
                    ->label('Hành động')
                    ->options(static fn (): array => AdminAuditLog::query()
                        ->distinct()
                        ->orderBy('action')
                        ->pluck('action')
                        ->mapWithKeys(static fn (string $action): array => [$action => self::actionLabel($action).' · '.$action])
                        ->all())
                    ->searchable(),
                SelectFilter::make('admin_id')
                    ->label('Quản trị viên')
                    ->options(static fn (): array => User::query()
                        ->where('is_admin', true)
                        ->orderBy('name')
                        ->get(['id', 'name'])
                        ->mapWithKeys(static fn (User $admin): array => [$admin->id => AdminTable::memberLabel($admin)])
                        ->all())
                    ->searchable(),
                Filter::make('created_at')
                    ->label('Khoảng ngày ghi nhận')
                    ->schema([
                        DatePicker::make('from')->label('Từ ngày'),
                        DatePicker::make('until')->label('Đến ngày'),
                    ])
                    ->query(static function (Builder $query, array $data): Builder {
                        return $query
                            ->when(
                                filled($data['from'] ?? null),
                                static fn (Builder $q): Builder => $q->whereDate('created_at', '>=', (string) $data['from']),
                            )
                            ->when(
                                filled($data['until'] ?? null),
                                static fn (Builder $q): Builder => $q->whereDate('created_at', '<=', (string) $data['until']),
                            );
                    })
                    ->indicateUsing(static function (array $data): array {
                        $indicators = [];

                        if (filled($data['from'] ?? null)) {
                            $indicators[] = Indicator::make('Từ '.Carbon::parse((string) $data['from'])->format('d/m/Y'))
                                ->removeField('from');
                        }

                        if (filled($data['until'] ?? null)) {
                            $indicators[] = Indicator::make('Đến '.Carbon::parse((string) $data['until'])->format('d/m/Y'))
                                ->removeField('until');
                        }

                        return $indicators;
                    }),
            ])
            ->recordActions([
                ViewAction::make()
                    ->extraAttributes(static fn (): array => AdminAuditLogInfolist::loadingRegion()->navigationAttributes(), merge: true),
            ]);

        return AdminTable::applyEmptyState(
            $table,
            heading: 'Chưa có nhật ký kiểm toán nào',
            description: 'Mọi thay đổi cài đặt, duyệt rút tiền, xử lý VIP, đóng băng chống gian lận và thao tác nhạy cảm của Admin đều được lưu bất biến tại đây.',
            icon: Heroicon::OutlinedClipboardDocumentList,
        );
    }

    public static function actionLabel(string $action): string
    {
        return self::ACTION_PRESENTATION[$action]['label'] ?? 'Sự kiện chưa phân loại';
    }

    public static function actionColor(string $action): string
    {
        return self::ACTION_PRESENTATION[$action]['color'] ?? 'gray';
    }

    public static function formatSubject(?string $subjectType, mixed $subjectId): string
    {
        if (blank($subjectType) && blank($subjectId)) {
            return '—';
        }

        $short = filled($subjectType) ? class_basename((string) $subjectType) : 'Bản ghi';

        return filled($subjectId) ? "{$short} #{$subjectId}" : $short;
    }

    private static function summarizeDiff(AdminAuditLog $record): string
    {
        $old = is_array($record->old_values_json) ? $record->old_values_json : [];
        $new = is_array($record->new_values_json) ? $record->new_values_json : [];
        $keys = array_values(array_unique([...array_keys($old), ...array_keys($new)]));

        if ($keys === []) {
            return '—';
        }

        $displayKeys = array_values(array_filter($keys, static fn (int|string $k): bool => $k !== 'section'));
        if ($displayKeys === [] && isset($new['section'])) {
            return 'section: '.(string) $new['section'];
        }

        $shown = array_slice($displayKeys, 0, 4);
        $extra = count($displayKeys) - count($shown);
        $summary = implode(', ', array_map('strval', $shown));

        return $extra > 0 ? "{$summary} (+{$extra} trường)" : $summary;
    }
}
