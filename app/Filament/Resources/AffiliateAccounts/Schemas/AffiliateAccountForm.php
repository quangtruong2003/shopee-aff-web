<?php

namespace App\Filament\Resources\AffiliateAccounts\Schemas;

use App\Filament\Auth\AdminStepUp;
use App\Filament\Support\AdminLoadingRegion;
use App\Filament\Support\AdminResourceLayout;
use App\Filament\Support\AdminResourceLayoutNode as Node;
use App\Filament\Support\AdminResourceTracks as Tracks;
use App\Models\AffiliateAccount;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use InvalidArgumentException;

class AffiliateAccountForm
{
    public static function configure(Schema $schema): Schema
    {
        return self::layout()->apply($schema);
    }

    /**
     * Only attach this to the existing, actually authorized native URL
     * CreateAction or EditAction. The descriptor is not authorization.
     */
    public static function loadingRegion(string $purpose): AdminLoadingRegion
    {
        if (! in_array($purpose, ['create', 'edit'], true)) {
            throw new InvalidArgumentException('Affiliate account form requires create or edit mode.');
        }

        return self::layout()->loadingRegion($purpose);
    }

    private static function layout(): AdminResourceLayout
    {
        // Preserve these native callbacks exactly. The separate pure
        // projection cannot execute Get/blank/request at all.
        $canCollapseSubIds = static fn (Get $get, string $operation): bool => $operation === 'create'
            && blank($get('default_sub1'))
            && blank($get('default_sub2'))
            && blank($get('default_sub3'));

        $sectionSpan = Tracks::forEdit(
            ['default' => 1, 'lg' => 1],
            ['default' => 1, 'lg' => 'full'],
        );

        $accountColumns = Tracks::forEdit(
            ['lg' => 2],
            ['lg' => 3],
        );

        $operationControlSpan = Tracks::forEdit(
            ['default' => 'full', 'lg' => 'full'],
            ['default' => 'full', 'lg' => 1],
        );

        // The native resource form convention remains one track, then two at lg.
        return new AdminResourceLayout(
            rootColumns: Tracks::fixed(2),
            editRootVariant: 'affiliate-edit-root',
            children: [
                Node::section(
                    heading: 'Thông tin tài khoản Shopee Affiliate',
                    description: 'Tài khoản mặc định tạo link hoàn tiền trên website và Telegram.',
                    columns: $accountColumns,
                    span: $sectionSpan,
                    editVariant: 'affiliate-edit-section',
                    children: [
                        Node::field(
                            kind: 'input',
                            label: 'Tên gợi nhớ',
                            helper: 'Tên nội bộ để phân biệt tài khoản.',
                            make: static fn (string $label, ?string $helper, ?int $rows): TextInput => TextInput::make('name')
                                ->label($label)
                                ->placeholder('Affiliate chính')
                                ->helperText($helper)
                                ->required()
                                ->maxLength(255),
                        ),
                        Node::field(
                            kind: 'input',
                            label: 'Shopee Affiliate ID',
                            helper: 'ID tại affiliate.shopee.vn (5–20 chữ số). Sai hoặc thiếu ID sẽ không ghi nhận hoa hồng.',
                            make: static fn (string $label, ?string $helper, ?int $rows): TextInput => TextInput::make('affiliate_id')
                                ->label($label)
                                ->placeholder('17312345678')
                                ->helperText($helper)
                                ->required()
                                ->unique(ignoreRecord: true)
                                ->regex('/^\d{5,20}$/'),
                        ),
                        Node::field(
                            kind: 'toggle',
                            label: 'Kích hoạt làm tài khoản mặc định',
                            helper: 'Bật tài khoản này sẽ tự tắt các tài khoản Affiliate khác.',
                            span: $operationControlSpan,
                            make: static fn (string $label, ?string $helper, ?int $rows): Toggle => Toggle::make('is_active')
                                ->label($label)
                                ->helperText($helper)
                                ->inline(false)
                                ->default(true),
                        ),
                        // This native field may be withheld according to
                        // the real operational step-up setting/session.
                        Node::readyOnly(
                            make: static fn () => AdminStepUp::operationalPasswordField(),
                            span: $operationControlSpan,
                        ),
                    ],
                ),
                Node::section(
                    heading: 'Nhãn theo dõi mặc định (Sub ID)',
                    description: 'Nhãn đối soát nguồn đơn Shopee. Dùng chữ không dấu, số hoặc dấu _; không dùng dấu -.',
                    columns: Tracks::fixed(3),
                    span: $sectionSpan,
                    editVariant: 'affiliate-edit-section',
                    // Only the authorized, unfilled native create route
                    // has this known default collapsed header. Ready GET
                    // conditions continue to decide its actual state.
                    defaultCollapsedCreate: true,
                    configureReady: static fn (Section $section): Section => $section
                        ->collapsible($canCollapseSubIds)
                        ->collapsed(fn (Get $get, string $operation): bool => request()->isMethod('GET') && $canCollapseSubIds($get, $operation)),
                    children: [
                        Node::field(
                            kind: 'input',
                            label: 'Sub1 mặc định (Người giới thiệu)',
                            helper: 'Khi khách đăng nhập, để trống để hệ thống tự điền mã u<id>.',
                            make: static fn (string $label, ?string $helper, ?int $rows): TextInput => TextInput::make('default_sub1')
                                ->live(onBlur: true, condition: $canCollapseSubIds)
                                ->label($label)
                                ->placeholder(static fn (string $operation): string => $operation === 'edit' ? 'Tự động' : 'Để trống: mã thành viên')
                                ->helperText($helper)
                                ->regex('/^[a-zA-Z0-9_]*$/')
                                ->maxLength(AffiliateAccount::MAX_SUB_ID_LENGTH)
                                ->default(null),
                        ),
                        Node::field(
                            kind: 'input',
                            label: 'Sub2 mặc định (Chiến dịch)',
                            helper: 'Dùng khi link không có nhãn chiến dịch riêng.',
                            make: static fn (string $label, ?string $helper, ?int $rows): TextInput => TextInput::make('default_sub2')
                                ->live(onBlur: true, condition: $canCollapseSubIds)
                                ->label($label)
                                ->placeholder('VD: cb')
                                ->helperText($helper)
                                ->regex('/^[a-zA-Z0-9_]*$/')
                                ->maxLength(AffiliateAccount::MAX_SUB_ID_LENGTH)
                                ->default(null),
                        ),
                        Node::field(
                            kind: 'input',
                            label: 'Sub3 mặc định (Kênh tạo link)',
                            helper: 'Để trống: hệ thống chọn ngẫu nhiên messenger, threads, facebook, instagram, zalo, tiktok hoặc youtube.',
                            make: static fn (string $label, ?string $helper, ?int $rows): TextInput => TextInput::make('default_sub3')
                                ->live(onBlur: true, condition: $canCollapseSubIds)
                                ->label($label)
                                ->placeholder('VD: messenger')
                                ->helperText($helper)
                                ->regex('/^[a-zA-Z0-9_]*$/')
                                ->maxLength(AffiliateAccount::MAX_SUB_ID_LENGTH)
                                ->default(null),
                        ),
                    ],
                ),
            ],
        );
    }
}
