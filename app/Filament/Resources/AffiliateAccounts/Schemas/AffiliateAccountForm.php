<?php

namespace App\Filament\Resources\AffiliateAccounts\Schemas;

use App\Filament\Auth\AdminStepUp;
use App\Models\AffiliateAccount;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;

class AffiliateAccountForm
{
    public static function configure(Schema $schema): Schema
    {
        $canCollapseSubIds = static fn (Get $get, string $operation): bool => $operation === 'create'
            && blank($get('default_sub1'))
            && blank($get('default_sub2'))
            && blank($get('default_sub3'));

        return $schema
            ->extraAttributes(static fn (Schema $container): array => $container->getOperation() === 'edit' ? ['class' => 'admin-affiliate-edit-grid'] : [], merge: true)
            ->components([
                Section::make('Thông tin tài khoản Shopee Affiliate')
                    ->description('Tài khoản mặc định tạo link hoàn tiền trên website và Telegram.')
                    ->extraAttributes(static fn (string $operation): array => $operation === 'edit' ? ['class' => 'admin-affiliate-edit-section'] : [], merge: true)
                    ->columnSpan(['default' => 1, 'lg' => static fn (string $operation): int|string => $operation === 'edit' ? 'full' : 1])
                    ->columns(['lg' => static fn (string $operation): int => $operation === 'edit' ? 3 : 2])
                    ->schema([
                        TextInput::make('name')
                            ->label('Tên gợi nhớ')
                            ->placeholder('Affiliate chính')
                            ->helperText('Tên nội bộ để phân biệt tài khoản.')
                            ->required()
                            ->maxLength(255),

                        TextInput::make('affiliate_id')
                            ->label('Shopee Affiliate ID')
                            ->placeholder('17312345678')
                            ->helperText('ID tại affiliate.shopee.vn (5–20 chữ số). Sai hoặc thiếu ID sẽ không ghi nhận hoa hồng.')
                            ->required()
                            ->unique(ignoreRecord: true)
                            ->regex('/^\d{5,20}$/'),

                        Toggle::make('is_active')
                            ->label('Kích hoạt làm tài khoản mặc định')
                            ->helperText('Bật tài khoản này sẽ tự tắt các tài khoản Affiliate khác.')
                            ->inline(false)
                            ->default(true)
                            ->columnSpan(['default' => 'full', 'lg' => static fn (string $operation): int|string => $operation === 'edit' ? 1 : 'full']),

                        AdminStepUp::operationalPasswordField()
                            ->columnSpan(['default' => 'full', 'lg' => static fn (string $operation): int|string => $operation === 'edit' ? 1 : 'full']),
                    ]),

                Section::make('Nhãn theo dõi mặc định (Sub ID)')
                    ->description('Nhãn đối soát nguồn đơn Shopee. Dùng chữ không dấu, số hoặc dấu _; không dùng dấu -.')
                    ->extraAttributes(static fn (string $operation): array => $operation === 'edit' ? ['class' => 'admin-affiliate-edit-section'] : [], merge: true)
                    ->columnSpan(['default' => 1, 'lg' => static fn (string $operation): int|string => $operation === 'edit' ? 'full' : 1])
                    ->collapsible($canCollapseSubIds)
                    ->collapsed(fn (Get $get, string $operation): bool => request()->isMethod('GET') && $canCollapseSubIds($get, $operation))
                    ->columns(3)
                    ->schema([
                        TextInput::make('default_sub1')
                            ->live(onBlur: true, condition: $canCollapseSubIds)
                            ->label('Sub1 mặc định (Người giới thiệu)')
                            ->placeholder(static fn (string $operation): string => $operation === 'edit' ? 'Tự động' : 'Để trống: mã thành viên')
                            ->helperText('Khi khách đăng nhập, để trống để hệ thống tự điền mã u<id>.')
                            ->regex('/^[a-zA-Z0-9_]*$/')
                            ->maxLength(AffiliateAccount::MAX_SUB_ID_LENGTH)
                            ->default(null),

                        TextInput::make('default_sub2')
                            ->live(onBlur: true, condition: $canCollapseSubIds)
                            ->label('Sub2 mặc định (Chiến dịch)')
                            ->placeholder('VD: cb')
                            ->helperText('Dùng khi link không có nhãn chiến dịch riêng.')
                            ->regex('/^[a-zA-Z0-9_]*$/')
                            ->maxLength(AffiliateAccount::MAX_SUB_ID_LENGTH)
                            ->default(null),

                        TextInput::make('default_sub3')
                            ->live(onBlur: true, condition: $canCollapseSubIds)
                            ->label('Sub3 mặc định (Kênh tạo link)')
                            ->placeholder('VD: messenger')
                            ->helperText('Để trống: hệ thống chọn ngẫu nhiên messenger, threads, facebook, instagram, zalo, tiktok hoặc youtube.')
                            ->regex('/^[a-zA-Z0-9_]*$/')
                            ->maxLength(AffiliateAccount::MAX_SUB_ID_LENGTH)
                            ->default(null),
                    ]),
            ]);
    }
}
