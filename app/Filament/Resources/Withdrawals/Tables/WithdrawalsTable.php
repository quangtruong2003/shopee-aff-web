<?php

namespace App\Filament\Resources\Withdrawals\Tables;

use App\Filament\Auth\AdminStepUp;
use App\Filament\Resources\Withdrawals\WithdrawalResource;
use App\Filament\Support\AdminTable;
use App\Models\AppSetting;
use App\Models\Referral;
use App\Models\User;
use App\Models\Withdrawal;
use App\Services\ReferralFraudService;
use App\Services\ReferralService;
use App\Support\VietnamBanks;
use DomainException;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Support\Enums\IconPosition;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Pagination\AbstractPaginator;
use Illuminate\Pagination\CursorPaginator;
use Illuminate\Support\Collection as SupportCollection;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use PDOException;
use RuntimeException;
use Throwable;
use WeakMap;

class WithdrawalsTable
{
    /**
     * @var WeakMap<object, array<int, array{score: int, level: string, badges: array<int, string>}>>|null
     */
    private static ?WeakMap $pageRiskSummaryCache = null;

    public static function configure(Table $table): Table
    {
        $table = $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with([
                'user:id,name,created_at,available_balance,bank_account_hash,referral_frozen,referral_frozen_reason,referral_tier,withdrawal_locked,referred_by_user_id',
                'user.activeVipSubscription.vipPlan:id,name,priority_withdrawal',
            ]))
            ->defaultSort('created_at', 'desc')
            ->searchDebounce('650ms')
            ->searchPlaceholder('Tìm lệnh rút')
            ->columns([
                TextColumn::make('transfer_code')
                    ->label('Mã CK')
                    ->searchable()
                    ->icon(Heroicon::OutlinedDocumentDuplicate)
                    ->iconPosition(IconPosition::After)
                    ->copyable()
                    ->disabledClick()
                    ->weight('bold')
                    ->extraCellAttributes(['class' => 'admin-ta-cell-code'])
                    ->extraAttributes(['class' => 'admin-transfer-code']),

                AdminTable::vndColumn('amount_vnd', 'Số tiền rút')
                    ->sortable(),

                AdminTable::vndColumn('net_amount_vnd', 'Thực chuyển')
                    ->color('success')
                    ->weight('bold')
                    ->sortable(),

                TextColumn::make('status')
                    ->label('Trạng thái')
                    ->badge()
                    ->formatStateUsing(fn (string $state, Withdrawal $record): string => $record->statusLabel())
                    ->color(fn (string $state): string => match ($state) {
                        Withdrawal::STATUS_PENDING => 'warning',
                        Withdrawal::STATUS_PAID => 'success',
                        Withdrawal::STATUS_REJECTED => 'danger',
                        default => 'gray',
                    }),

                TextColumn::make('risk_badges')
                    ->label('Cảnh báo rủi ro')
                    ->badge()
                    ->disabledClick()
                    ->getStateUsing(function (Withdrawal $record, TextColumn $column): string {
                        $summary = self::riskSummaryFor($record, $column->getTable());

                        return match ($summary['level']) {
                            'high' => "Rủi ro cao ({$summary['score']})",
                            'medium' => "Rủi ro TB ({$summary['score']})",
                            default => '—',
                        };
                    })
                    ->color(fn (Withdrawal $record, TextColumn $column): string => match (self::riskSummaryFor($record, $column->getTable())['level']) {
                        'high' => 'danger',
                        'medium' => 'warning',
                        default => 'gray',
                    })
                    ->description(function (Withdrawal $record, TextColumn $column): ?HtmlString {
                        $summary = self::riskSummaryFor($record, $column->getTable());
                        if ($summary['level'] === 'low' || $summary['badges'] === []) {
                            return null;
                        }

                        return self::renderRiskDisclosure($summary['badges']);
                    })
                    ->tooltip(function (Withdrawal $record, TextColumn $column): ?string {
                        $badges = self::riskSummaryFor($record, $column->getTable())['badges'];

                        return $badges !== [] ? implode("\n", $badges) : null;
                    }),

                TextColumn::make('user.name')
                    ->label('Thành viên')
                    ->formatStateUsing(fn (?string $state, Withdrawal $record): string => $record->user ? "{$record->user->name} (u{$record->user_id})" : "#{$record->user_id}")
                    ->description(fn (Withdrawal $record): ?HtmlString => self::hasPriorityVip($record)
                        ? new HtmlString('<span style="display:inline-flex;align-items:center;padding:0.1rem 0.45rem;border-radius:999px;font-size:0.7rem;font-weight:600;border:1px solid var(--shopee-warning-line);background:var(--shopee-warning-surface);color:var(--shopee-warning-ink);">VIP ưu tiên</span>')
                        : null)
                    ->searchable(),

                TextColumn::make('bank_code')
                    ->label('Ngân hàng thụ hưởng')
                    ->formatStateUsing(fn (string $state, Withdrawal $record): string => $record->bankName())
                    ->description(fn (Withdrawal $record): string => "{$record->bank_account_number} · {$record->bank_account_name}")
                    ->searchable(query: function (Builder $query, string $search): Builder {
                        return self::applyBankSearch($query, $search);
                    }),

                AdminTable::vndColumn('fee_vnd', 'Phí')
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('created_at')
                    ->label('Ngày tạo')
                    ->dateTime('d/m/Y H:i')
                    ->sortable(),

                TextColumn::make('processed_at')
                    ->label('Ngày xử lý')
                    ->dateTime('d/m/Y H:i')
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->label('Trạng thái')
                    ->options([
                        Withdrawal::STATUS_PENDING => 'Chờ duyệt',
                        Withdrawal::STATUS_PAID => 'Đã chuyển khoản',
                        Withdrawal::STATUS_REJECTED => 'Đã từ chối',
                    ]),
            ])
            ->recordActions([
                WithdrawalResource::makeVietQrApproveAction(),
                ActionGroup::make([
                    WithdrawalResource::makeRejectAction(),
                    self::makeToggleFreezeReferrerAction(),
                    ViewAction::make(),
                ])
                    ->label('Thao tác')
                    ->icon(Heroicon::OutlinedEllipsisHorizontal)
                    ->color('gray')
                    ->extraAttributes(['x-on:click.capture' => 'if ($event.detail > 0) $el.focus({ preventScroll: true })'], merge: true)
                    ->button(),
            ]);

        return AdminTable::applyEmptyState(
            $table,
            heading: 'Chưa có lệnh rút tiền nào',
            description: 'Các yêu cầu rút tiền từ thành viên sẽ hiển thị tại đây để đối soát và chuyển khoản VietQR.',
            icon: Heroicon::OutlinedBanknotes,
        );
    }

    private static function makeToggleFreezeReferrerAction(): Action
    {
        return Action::make('toggleFreezeReferrer')
            ->label(fn (Withdrawal $record): string => $record->user?->isReferralFrozen()
                ? 'Mở băng hoa hồng'
                : 'Đóng băng hoa hồng / tài khoản')
            ->icon(fn (Withdrawal $record): Heroicon => $record->user?->isReferralFrozen()
                ? Heroicon::OutlinedLockOpen
                : Heroicon::OutlinedShieldExclamation)
            ->color(fn (Withdrawal $record): string => $record->user?->isReferralFrozen() ? 'success' : 'warning')
            ->visible(fn (Withdrawal $record): bool => $record->user !== null)
            ->modalHeading(fn (Withdrawal $record): string => ($record->user?->isReferralFrozen()
                ? 'Mở băng hoa hồng / tài khoản'
                : 'Đóng băng hoa hồng / tài khoản').' — '.($record->user?->name ?? "u{$record->user_id}"))
            ->modalDescription(fn (Withdrawal $record): string => ($record->user?->isReferralFrozen()
                ? 'Khôi phục quyền nhận và mở khóa hoa hồng giới thiệu cho thành viên này.'
                : 'Đóng băng hoa hồng giới thiệu và tạm dừng mở khóa hoa hồng giới thiệu đến hạn của thành viên này để kiểm tra gian lận (không khóa quyền rút tiền hoàn đơn Shopee hợp lệ).')
                .(AdminStepUp::operationalGraceNotice() ? ' '.AdminStepUp::operationalGraceNotice() : ''))
            ->modalSubmitActionLabel(fn (Withdrawal $record): string => $record->user?->isReferralFrozen()
                ? 'Xác nhận mở băng'
                : 'Xác nhận đóng băng')
            ->schema([
                AdminStepUp::operationalPasswordField(),
                Textarea::make('reason')
                    ->label('Lý do đóng băng / mở băng (bắt buộc)')
                    ->placeholder('Ví dụ: Phát hiện trùng tài khoản ngân hàng với nhiều tài khoản được mời')
                    ->required()
                    ->minLength(3)
                    ->maxLength(255),
            ])
            ->action(function (Withdrawal $record, array $data, Action $action): void {
                /** @var User $admin */
                $admin = auth()->user();
                abort_unless($admin instanceof User && $admin->is_admin, 403);

                AdminStepUp::confirmOperation($admin, $data['confirmation_password'] ?? null);

                $targetUser = $record->user ?? User::query()->find($record->user_id);
                if (! $targetUser instanceof User) {
                    Notification::make()
                        ->title('Không tìm thấy tài khoản thành viên.')
                        ->danger()
                        ->send();

                    $action->halt();
                }

                $targetFrozen = ! $targetUser->isReferralFrozen();

                try {
                    app(ReferralService::class)->setReferrerFrozen(
                        $targetUser,
                        $targetFrozen,
                        $admin,
                        (string) $data['reason'],
                    );

                    $record->unsetRelation('user');
                    self::$pageRiskSummaryCache = null;

                    Notification::make()
                        ->title($targetFrozen
                            ? "Đã đóng băng hoa hồng / tài khoản {$targetUser->name}"
                            : "Đã mở băng hoa hồng / tài khoản {$targetUser->name}")
                        ->body('Trạng thái đóng băng đã được cập nhật và ghi nhận vào nhật ký kiểm toán.')
                        ->success()
                        ->send();
                } catch (PDOException $e) {
                    report($e);

                    Notification::make()
                        ->title('Không thể cập nhật trạng thái đóng băng. Vui lòng thử lại sau.')
                        ->danger()
                        ->send();

                    $action->halt();
                } catch (DomainException|RuntimeException|InvalidArgumentException|ValidationException $e) {
                    Notification::make()
                        ->title('Không thể cập nhật trạng thái đóng băng')
                        ->body($e->getMessage())
                        ->danger()
                        ->send();

                    $action->halt();
                } catch (Throwable $e) {
                    report($e);

                    Notification::make()
                        ->title('Không thể cập nhật trạng thái đóng băng. Vui lòng thử lại sau.')
                        ->danger()
                        ->send();

                    $action->halt();
                }
            });
    }

    /**
     * @param  array<int, string>  $badges
     */
    private static function renderRiskDisclosure(array $badges): HtmlString
    {
        $count = count($badges);
        $items = implode('', array_map(
            static fn (string $badge): string => '<li>'.e($badge).'</li>',
            $badges,
        ));

        return new HtmlString(
            '<details class="admin-risk-disclosure" data-risk-disclosure>'
            .'<summary class="admin-risk-disclosure__summary">Chi tiết rủi ro ('.$count.')</summary>'
            .'<ul class="admin-risk-disclosure__list">'.$items.'</ul>'
            .'</details>'
        );
    }

    private static function hasPriorityVip(Withdrawal $record): bool
    {
        $subscription = $record->user?->activeVipSubscription;

        return $subscription !== null
            && $subscription->isCurrentlyActive()
            && (bool) ($subscription->vipPlan?->priority_withdrawal ?? false);
    }

    /**
     * @return array{score: int, level: string, badges: array<int, string>}
     */
    private static function riskSummaryFor(Withdrawal $record, Table $table): array
    {
        $empty = ['score' => 0, 'level' => 'low', 'badges' => []];
        $user = $record->user;
        if (! $user instanceof User) {
            return $empty;
        }

        self::$pageRiskSummaryCache ??= new WeakMap;

        $records = null;
        try {
            $records = $table->getLivewire()->getTableRecords();
        } catch (Throwable) {
            $records = null;
        }

        if (is_object($records)) {
            if (! isset(self::$pageRiskSummaryCache[$records])) {
                $items = match (true) {
                    $records instanceof AbstractPaginator, $records instanceof CursorPaginator => $records->getCollection(),
                    $records instanceof SupportCollection => $records,
                    default => collect(),
                };

                $pageUsers = $items
                    ->map(static fn (mixed $item): ?User => $item instanceof Withdrawal && $item->user instanceof User ? $item->user : null)
                    ->filter()
                    ->unique('id')
                    ->values();

                self::$pageRiskSummaryCache[$records] = self::batchRiskSummaries(new EloquentCollection($pageUsers->all()));
            }

            return self::$pageRiskSummaryCache[$records][(int) $user->id] ?? $empty;
        }

        $single = self::batchRiskSummaries(new EloquentCollection([$user]));

        return $single[(int) $user->id] ?? $empty;
    }

    /**
     * @param  EloquentCollection<int, User>  $users
     * @return array<int, array{score: int, level: string, badges: array<int, string>}>
     */
    private static function batchRiskSummaries(EloquentCollection $users): array
    {
        if ($users->isEmpty()) {
            return [];
        }

        $service = app(ReferralFraudService::class);
        if (method_exists($service, 'withdrawalRiskSummariesForUsers')) {
            if (! AppSetting::current()->isReferralEnabled()) {
                $hasAnyFlagOrRef = $users->contains(
                    static fn (User $user): bool => $user->isReferralFrozen() || $user->referred_by_user_id !== null
                );

                if (! $hasAnyFlagOrRef) {
                    $userIds = $users->pluck('id')->all();
                    $hasHistoricalReferrals = Referral::query()
                        ->whereIn('referrer_id', $userIds)
                        ->exists();

                    if ($hasHistoricalReferrals) {
                        $users->load('referralsMade:id,referrer_id');
                    }
                }
            }

            /** @var array<int, array{score: int, level: string, badges: array<int, string>}> */
            return $service->withdrawalRiskSummariesForUsers($users);
        }

        if (! AppSetting::current()->isReferralEnabled()) {
            $hasAnyFlagOrRef = $users->contains(
                static fn (User $user): bool => $user->isReferralFrozen() || $user->referred_by_user_id !== null
            );

            if (! $hasAnyFlagOrRef) {
                $userIds = $users->pluck('id')->all();
                $hasAnyReferralRows = Referral::query()
                    ->whereIn('referrer_id', $userIds)
                    ->orWhereIn('referred_user_id', $userIds)
                    ->exists();

                if (! $hasAnyReferralRows) {
                    return [];
                }
            }
        }

        $summaries = [];
        foreach ($users as $user) {
            $summaries[(int) $user->id] = $service->withdrawalRiskSummary($user);
        }

        return $summaries;
    }

    /**
     * Searches bank code, bank label, and indexed hashed n-gram tokens for encrypted beneficiary details.
     */
    private static function applyBankSearch(Builder $query, string $search): Builder
    {
        $needle = trim($search);
        if ($needle === '') {
            return $query;
        }

        $normalizedNeedle = strtolower(VietnamBanks::stripVietnameseDiacritics($needle));
        $escaped = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $needle);

        $matchedBankCodes = [];
        foreach (VietnamBanks::all() as $code => $bank) {
            $haystack = strtolower(VietnamBanks::stripVietnameseDiacritics("{$code} {$bank['short_name']} {$bank['name']}"));
            if (str_contains($haystack, $normalizedNeedle)) {
                $matchedBankCodes[] = $code;
            }
        }

        /** @var list<array{scope: string, hashes: list<string>}> $tokenBranches */
        $tokenBranches = [];
        if (mb_strlen($needle) >= 2) {
            $accountNeedle = Withdrawal::normalizeSearchAccountNumber($needle);
            if ($accountNeedle !== '' && mb_strlen($accountNeedle) <= Withdrawal::SEARCH_MAX_ACCOUNT_LENGTH) {
                $hashes = Withdrawal::queryTokenHashes(Withdrawal::SEARCH_SCOPE_ACCOUNT, $accountNeedle);
                if ($hashes !== []) {
                    $tokenBranches[] = ['scope' => Withdrawal::SEARCH_SCOPE_ACCOUNT, 'hashes' => $hashes];
                }
            }

            $nameNeedle = Withdrawal::normalizeSearchAccountName($needle);
            if ($nameNeedle !== '' && mb_strlen($nameNeedle) <= Withdrawal::SEARCH_MAX_NAME_LENGTH) {
                $hashes = Withdrawal::queryTokenHashes(Withdrawal::SEARCH_SCOPE_NAME, $nameNeedle);
                if ($hashes !== []) {
                    $tokenBranches[] = ['scope' => Withdrawal::SEARCH_SCOPE_NAME, 'hashes' => $hashes];
                }
            }
        }

        return $query->where(function (Builder $subQuery) use ($escaped, $matchedBankCodes, $tokenBranches): void {
            $subQuery->whereRaw("bank_code LIKE ? ESCAPE '!'", ["%{$escaped}%"]);

            if ($matchedBankCodes !== []) {
                $subQuery->orWhereIn('bank_code', $matchedBankCodes);
            }

            foreach ($tokenBranches as $branch) {
                $subQuery->orWhere(function (Builder $tokenQuery) use ($branch): void {
                    foreach ($branch['hashes'] as $hash) {
                        $tokenQuery->whereExists(function (QueryBuilder $exists) use ($branch, $hash): void {
                            $exists->selectRaw('1')
                                ->from(Withdrawal::SEARCH_TOKEN_TABLE)
                                ->whereColumn(Withdrawal::SEARCH_TOKEN_TABLE.'.withdrawal_id', 'withdrawals.id')
                                ->where(Withdrawal::SEARCH_TOKEN_TABLE.'.scope', $branch['scope'])
                                ->where(Withdrawal::SEARCH_TOKEN_TABLE.'.token', $hash);
                        });
                    }
                });
            }
        });
    }
}
