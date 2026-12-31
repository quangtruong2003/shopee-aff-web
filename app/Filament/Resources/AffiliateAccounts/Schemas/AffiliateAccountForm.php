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
            ->components([
                Section::make('Thông tin tài khoản Shopee Affiliate')
                    ->description('Tài khoản đang kích hoạt sẽ được dùng mặc định để tạo link hoàn tiền cho người dùng trên website và Telegram.')
                    ->columns(2)
                    ->schema([
                        TextInput::make('name')
                            ->label('Tên gợi nhớ')
                            ->placeholder('Ví dụ: Tài khoản Shopee Affiliate chính')
                            ->helperText('Tên hiển thị nội bộ để phân biệt khi bạn quản lý nhiều tài khoản.')
                            ->required()
                            ->maxLength(255),

                        TextInput::make('affiliate_id')
                            ->label('Shopee Affiliate ID')
                            ->placeholder('17312345678')
                            ->helperText('Mã số tài khoản tiếp thị trên affiliate.shopee.vn (5–20 chữ số). Sai hoặc thiếu sẽ không ghi nhận hoa hồng.')
                            ->required()
                            ->unique(ignoreRecord: true)
                            ->regex('/^\d{5,20}$/'),

                        Toggle::make('is_active')
                            ->label('Kích hoạt làm tài khoản mặc định')
                            ->helperText('Khi bật tài khoản này, các tài khoản Affiliate khác sẽ tự động tắt.')
                            ->inline(false)
                            ->default(true)
                            ->columnSpanFull(),
                    ]),

                Section::make('Nhãn theo dõi mặc định (Sub ID)')
                    ->description('Các nhãn Sub ID đi kèm trong đường dẫn mua hàng để đối chiếu nguồn đơn trong báo cáo hoa hồng Shopee. Chỉ dùng chữ cái không dấu, chữ số hoặc dấu gạch dưới (_); không dùng dấu "-".')
                    ->collapsible($canCollapseSubIds)
                    ->collapsed(fn (Get $get, string $operation): bool => request()->isMethod('GET') && $canCollapseSubIds($get, $operation))
                    ->columns(3)
                    ->schema([
                        TextInput::make('default_sub1')
                            ->live(onBlur: true, condition: $canCollapseSubIds)
                            ->label('Sub1 mặc định (Người giới thiệu)')
                            ->placeholder('Để trống nếu gán theo thành viên')
                            ->helperText('Thường để trống vì hệ thống tự điền mã thành viên (u<id>) khi khách đăng nhập.')
                            ->regex('/^[a-zA-Z0-9_]*$/')
                            ->maxLength(AffiliateAccount::MAX_SUB_ID_LENGTH)
                            ->default(null),

                        TextInput::make('default_sub2')
                            ->live(onBlur: true, condition: $canCollapseSubIds)
                            ->label('Sub2 mặc định (Chiến dịch)')
                            ->placeholder('Ví dụ: cb')
                            ->helperText('Nhãn chiến dịch mặc định dùng cho liên kết không truyền chiến dịch riêng.')
                            ->regex('/^[a-zA-Z0-9_]*$/')
                            ->maxLength(AffiliateAccount::MAX_SUB_ID_LENGTH)
                            ->default(null),

                        TextInput::make('default_sub3')
                            ->live(onBlur: true, condition: $canCollapseSubIds)
                            ->label('Sub3 mặc định (Kênh tạo link)')
                            ->placeholder('messenger / threads / ...')
                            ->helperText('Để trống để hệ thống chọn ngẫu nhiên một kênh (messenger, threads, facebook, instagram, zalo, tiktok, youtube).')
                            ->regex('/^[a-zA-Z0-9_]*$/')
                            ->maxLength(AffiliateAccount::MAX_SUB_ID_LENGTH)
                            ->default(null),
                    ]),

                AdminStepUp::operationalPasswordField()->columnSpanFull(),
            ]);
    }
}
