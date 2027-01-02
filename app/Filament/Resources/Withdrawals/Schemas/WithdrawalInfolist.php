<?php

namespace App\Filament\Resources\Withdrawals\Schemas;

use App\Filament\Resources\Users\UserResource;
use App\Filament\Resources\Withdrawals\WithdrawalResource;
use App\Filament\Support\AdminLoadingRegion;
use App\Filament\Support\AdminResourceLayout;
use App\Filament\Support\AdminResourceLayoutNode as Node;
use App\Filament\Support\AdminResourceTracks as Tracks;
use App\Models\User;
use App\Models\Withdrawal;
use App\Services\ReferralFraudService;
use Filament\Infolists\Components\TextEntry;
use Filament\Infolists\Components\ViewEntry;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Enums\IconPosition;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\HtmlString;
use WeakMap;

class WithdrawalInfolist
{
    /**
     * @var WeakMap<Withdrawal, array{score: int, level: string, badges: array<int, string>}>|null
     */
    private static ?WeakMap $riskSummaryCache = null;

    public static function configure(Schema $schema): Schema
    {
        return self::layout()->apply($schema);
    }

    public static function loadingRegion(): AdminLoadingRegion
    {
        return self::layout()->loadingRegion('detail');
    }

    private static function layout(): AdminResourceLayout
    {
        $full = Tracks::fixed('full');

        return new AdminResourceLayout(
            rootColumns: Tracks::fixed(2),
            children: [
                Node::section(
                    heading: 'Số tiền rút, phí & Thực chuyển',
                    description: null,
                    columns: Tracks::fixed(['default' => 1, 'sm' => 3]),
                    configureReady: static fn (Section $section): Section => $section->extraAttributes([
                        'class' => 'admin-withdrawal-section admin-withdrawal-section--amounts',
                        'data-withdrawal-step' => 'amounts',
                    ]),
                    children: [
                        Node::entry(
                            kind: 'text',
                            label: 'Yêu cầu rút',
                            make: static fn (string $label): TextEntry => TextEntry::make('amount_vnd')
                                ->label($label)
                                ->formatStateUsing(fn (int $state): string => number_format($state, 0, ',', '.').'đ'),
                        ),
                        Node::entry(
                            kind: 'text',
                            label: 'Phí rút',
                            make: static fn (string $label): TextEntry => TextEntry::make('fee_vnd')
                                ->label($label)
                                ->formatStateUsing(fn (int $state): string => number_format($state, 0, ',', '.').'đ'),
                        ),
                        Node::entry(
                            kind: 'text',
                            label: 'Thực chuyển',
                            make: static fn (string $label): TextEntry => TextEntry::make('net_amount_vnd')
                                ->label($label)
                                ->formatStateUsing(fn (int $state): string => number_format($state, 0, ',', '.').'đ')
                                ->color('success')
                                ->weight('bold')
                                ->extraAttributes(['class' => 'admin-withdrawal-net']),
                        ),
                    ],
                ),
                Node::section(
                    heading: 'Rủi ro & Trạng thái xử lý',
                    description: null,
                    columns: Tracks::fixed(['default' => 1, 'sm' => 2, 'lg' => 4]),
                    configureReady: static fn (Section $section): Section => $section->extraAttributes([
                        'class' => 'admin-withdrawal-section admin-withdrawal-section--risk-status',
                        'data-withdrawal-step' => 'risk-status',
                    ]),
                    children: [
                        Node::entry(
                            kind: 'badge',
                            label: 'Mức rủi ro',
                            make: static fn (string $label): TextEntry => TextEntry::make('risk_level')
                                ->label($label)
                                ->badge()
                                ->state(function (Withdrawal $record): string {
                                    $summary = self::riskSummaryFor($record);

                                    return match ($summary['level']) {
                                        'high' => "Rủi ro cao ({$summary['score']})",
                                        'medium' => "Rủi ro TB ({$summary['score']})",
                                        default => 'Chưa ghi nhận rủi ro',
                                    };
                                })
                                ->color(fn (Withdrawal $record): string => match (self::riskSummaryFor($record)['level']) {
                                    'high' => 'danger',
                                    'medium' => 'warning',
                                    default => 'success',
                                }),
                        ),
                        Node::entry(
                            kind: 'badge',
                            label: 'Trạng thái',
                            make: static fn (string $label): TextEntry => TextEntry::make('status')
                                ->label($label)
                                ->badge()
                                ->formatStateUsing(fn (string $state, Withdrawal $record): string => $record->statusLabel())
                                ->color(fn (string $state): string => match ($state) {
                                    Withdrawal::STATUS_PENDING => 'warning',
                                    Withdrawal::STATUS_PAID => 'success',
                                    Withdrawal::STATUS_REJECTED => 'danger',
                                    default => 'gray',
                                }),
                        ),
                        Node::entry(
                            kind: 'text',
                            label: 'Người xử lý',
                            make: static fn (string $label): TextEntry => TextEntry::make('processor.name')
                                ->label($label)
                                ->placeholder('Chưa xử lý'),
                        ),
                        Node::entry(
                            kind: 'text',
                            label: 'Xử lý lúc',
                            make: static fn (string $label): TextEntry => TextEntry::make('processed_at')
                                ->label($label)
                                ->dateTime('d/m/Y H:i:s')
                                ->placeholder('Chưa xử lý'),
                        ),
                        Node::readyOnly(
                            make: static fn (): TextEntry => TextEntry::make('risk_reasons')
                                ->label('Chi tiết dấu hiệu rủi ro')
                                ->visible(fn (Withdrawal $record): bool => self::riskSummaryFor($record)['badges'] !== [])
                                ->state(fn (Withdrawal $record): HtmlString => self::renderRiskReasons(self::riskSummaryFor($record)['badges']))
                                ->columnSpanFull(),
                            span: $full,
                        ),
                        Node::entry(
                            kind: 'text',
                            label: 'Ghi chú Admin / Lý do từ chối',
                            span: $full,
                            make: static fn (string $label): TextEntry => TextEntry::make('admin_note')
                                ->label($label)
                                ->placeholder('—')
                                ->columnSpanFull(),
                        ),
                    ],
                ),
                Node::section(
                    heading: 'Mã lệnh & Thành viên',
                    description: null,
                    columns: Tracks::fixed(['default' => 1, 'sm' => 2, 'lg' => 3]),
                    configureReady: static fn (Section $section): Section => $section->extraAttributes([
                        'class' => 'admin-withdrawal-section admin-withdrawal-section--identity',
                        'data-withdrawal-step' => 'identity',
                    ]),
                    children: [
                        Node::entry(
                            kind: 'copy',
                            label: 'Mã chuyển khoản',
                            make: static fn (string $label): TextEntry => TextEntry::make('transfer_code')
                                ->label($label)
                                ->icon(Heroicon::OutlinedDocumentDuplicate)
                                ->iconPosition(IconPosition::After)
                                ->copyable()
                                ->weight('bold')
                                ->extraAttributes(['class' => 'admin-withdrawal-code']),
                        ),
                        Node::entry(
                            kind: 'text',
                            label: 'Thành viên',
                            make: static fn (string $label): TextEntry => TextEntry::make('user.name')
                                ->label($label)
                                ->formatStateUsing(fn (?string $state, Withdrawal $record): string => $record->user ? "{$record->user->name} (u{$record->user_id})" : "#{$record->user_id}")
                                ->url(fn (Withdrawal $record): ?string => self::resolveUserUrl($record))
                                ->color(fn (Withdrawal $record): ?string => self::resolveUserUrl($record) !== null ? 'primary' : null)
                                ->icon(fn (Withdrawal $record): ?Heroicon => self::resolveUserUrl($record) !== null ? Heroicon::OutlinedArrowTopRightOnSquare : null),
                        ),
                        Node::entry(
                            kind: 'text',
                            label: 'Tạo lúc',
                            make: static fn (string $label): TextEntry => TextEntry::make('created_at')
                                ->label($label)
                                ->dateTime('d/m/Y H:i:s'),
                        ),
                    ],
                ),
                Node::section(
                    heading: 'Người nhận & Tài khoản ngân hàng',
                    description: null,
                    columns: Tracks::fixed(['default' => 1, 'sm' => 3]),
                    configureReady: static fn (Section $section): Section => $section->extraAttributes([
                        'class' => 'admin-withdrawal-section admin-withdrawal-section--beneficiary',
                        'data-withdrawal-step' => 'beneficiary',
                    ]),
                    children: [
                        Node::entry(
                            kind: 'copy',
                            label: 'Chủ tài khoản',
                            make: static fn (string $label): TextEntry => TextEntry::make('bank_account_name')
                                ->label($label)
                                ->icon(Heroicon::OutlinedDocumentDuplicate)
                                ->iconPosition(IconPosition::After)
                                ->copyable()
                                ->weight('bold'),
                        ),
                        Node::entry(
                            kind: 'text',
                            label: 'Ngân hàng',
                            make: static fn (string $label): TextEntry => TextEntry::make('bank_code')
                                ->label($label)
                                ->formatStateUsing(fn (string $state, Withdrawal $record): string => $record->bankName())
                                ->weight('bold'),
                        ),
                        Node::entry(
                            kind: 'copy',
                            label: 'Số tài khoản',
                            make: static fn (string $label): TextEntry => TextEntry::make('bank_account_number')
                                ->label($label)
                                ->icon(Heroicon::OutlinedDocumentDuplicate)
                                ->iconPosition(IconPosition::After)
                                ->copyable()
                                ->weight('bold')
                                ->extraAttributes(['class' => 'admin-withdrawal-mono']),
                        ),
                    ],
                ),
                Node::section(
                    heading: 'Mã VietQR & Thông tin chuyển khoản',
                    description: 'Quét mã VietQR bằng ứng dụng ngân hàng hoặc đối chiếu và sao chép trực tiếp số tài khoản, tên chủ tài khoản, số tiền thực chuyển và nội dung CK.',
                    columns: Tracks::fixed(1),
                    span: $full,
                    configureReady: static fn (Section $section): Section => $section->extraAttributes([
                        'class' => 'admin-withdrawal-section admin-withdrawal-section--vietqr',
                        'data-withdrawal-step' => 'vietqr',
                    ]),
                    children: [
                        Node::entry(
                            kind: 'panel',
                            label: null,
                            span: $full,
                            make: static fn (?string $label): ViewEntry => ViewEntry::make('vietqr_preview')
                                ->hiddenLabel()
                                ->view('filament.partials.vietqr-preview')
                                ->columnSpanFull(),
                        ),
                    ],
                ),
                Node::readyOnly(
                    make: static fn (): Section => Section::make('Quyết định duyệt lệnh')
                        ->columnSpanFull()
                        ->description('Đối chiếu đủ thông tin người nhận, ngân hàng, số tài khoản, số tiền thực chuyển và cảnh báo rủi ro trước khi xác nhận thao tác.')
                        ->extraAttributes([
                            'class' => 'admin-withdrawal-section admin-withdrawal-decision',
                            'data-withdrawal-step' => 'decision',
                            'data-withdrawal-decision' => 'true',
                        ])
                        ->visible(fn (Withdrawal $record): bool => $record->status === Withdrawal::STATUS_PENDING)
                        ->schema([
                            Actions::make([
                                WithdrawalResource::makeApproveAction()
                                    ->extraAttributes(['x-on:click.capture' => '$el.focus({ preventScroll: true })'], merge: true),
                                WithdrawalResource::makeRejectAction(),
                            ])
                                ->extraAttributes(['class' => 'admin-withdrawal-decision__actions'])
                                ->alignStart(),
                        ]),
                    span: $full,
                ),
            ],
        );
    }

    /**
     * @return array{score: int, level: string, badges: array<int, string>}
     */
    private static function riskSummaryFor(Withdrawal $record): array
    {
        self::$riskSummaryCache ??= new WeakMap;

        if (isset(self::$riskSummaryCache[$record])) {
            return self::$riskSummaryCache[$record];
        }

        $empty = ['score' => 0, 'level' => 'low', 'badges' => []];
        if ($record->user_id === null) {
            return self::$riskSummaryCache[$record] = $empty;
        }

        $user = $record->relationLoaded('user') ? $record->getRelation('user') : null;
        if (! $user instanceof User || ! array_key_exists('created_at', $user->getAttributes())) {
            $user = User::query()
                ->select([
                    'id',
                    'name',
                    'created_at',
                    'available_balance',
                    'bank_account_hash',
                    'referral_frozen',
                    'referral_frozen_reason',
                    'referral_tier',
                    'withdrawal_locked',
                    'referred_by_user_id',
                ])
                ->find($record->user_id);

            if ($user instanceof User) {
                $record->setRelation('user', $user);
            }
        }

        if (! $user instanceof User) {
            return self::$riskSummaryCache[$record] = $empty;
        }

        return self::$riskSummaryCache[$record] = app(ReferralFraudService::class)->withdrawalRiskSummary($user);
    }

    /**
     * @param  array<int, string>  $badges
     */
    private static function renderRiskReasons(array $badges): HtmlString
    {
        $items = implode('', array_map(
            static fn (string $badge): string => '<li>'.e($badge).'</li>',
            $badges,
        ));

        return new HtmlString('<ul class="admin-withdrawal-risk-reasons">'.$items.'</ul>');
    }

    private static function resolveUserUrl(Withdrawal $record): ?string
    {
        if ($record->user_id === null || $record->user === null || ! UserResource::canEdit($record->user)) {
            return null;
        }

        return UserResource::getUrl('edit', ['record' => $record->user_id]);
    }
}
