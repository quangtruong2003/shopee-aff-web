<?php

namespace App\Filament\Pages\Settings\Schemas;

use App\Filament\Support\SettingsFieldFactory;
use App\Models\AppSetting;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;

class CommerceSettingsSchema
{
    /**
     * @return list<Section>
     */
    public static function cashback(): array
    {
        return [
            Section::make('Chính sách hoàn tiền mặc định')
                ->description('Tỷ lệ hoàn tiền áp dụng khi tạo link mua sắm mới. Các đơn hàng đã ghi nhận và khóa tỷ lệ trước đó sẽ không bị thay đổi.')
                ->columns(2)
                ->schema([
                    SettingsFieldFactory::percentage('default_cashback_rate', 'Tỷ lệ hoàn tiền mặc định', 0, 100)
                        ->required()
                        ->helperText('Ví dụ: 70 nghĩa là hoàn 70% hoa hồng ròng Shopee cho thành viên (trừ tài khoản có tỷ lệ VIP riêng).'),

                    SettingsFieldFactory::featureToggle(
                        'auto_unlock_completed',
                        'Tự động mở khóa tiền khi đơn Hoàn thành (luôn áp dụng)',
                        'Hệ thống luôn tự chuyển phần hoàn tiền còn thiếu sang ví Khả dụng khi đơn hoàn thành và hoa hồng ròng đã được xác nhận. Công tắc cũ chỉ giữ để tương thích, không chặn quy trình tự động.',
                    ),
                ]),

            Section::make('Nhãn theo dõi mặc định (Sub ID)')
                ->description('Giá trị sub2 và sub3 gắn tự động vào link affiliate tạo từ công cụ đổi link khi tài khoản Affiliate không ghi đè riêng.')
                ->columns(2)
                ->schema([
                    TextInput::make('default_sub2_campaign')
                        ->label('Nhãn chiến dịch mặc định (sub2)')
                        ->placeholder('cb')
                        ->regex('/^[A-Za-z0-9_]*$/')
                        ->maxLength(32)
                        ->helperText('Chỉ gồm chữ cái, chữ số hoặc dấu gạch dưới (_). Mặc định: cb.'),

                    TextInput::make('default_sub3_source')
                        ->label('Nhãn nguồn mặc định (sub3)')
                        ->placeholder('messenger / threads / ...')
                        ->regex('/^[A-Za-z0-9_]*$/')
                        ->maxLength(32)
                        ->helperText('Phân biệt kênh chuyển đổi trong báo cáo Shopee Affiliate. Để trống: hệ thống chọn ngẫu nhiên messenger, threads, facebook, instagram, zalo, tiktok, youtube.'),
                ]),
        ];
    }

    /**
     * @return list<Section>
     */
    public static function withdrawals(): array
    {
        return [
            Section::make('Hạn mức rút tiền & Chuyển khoản VietQR')
                ->description('Cấu hình hạn mức rút 2 tầng (lần đầu và các lần sau), phí rút, thời gian chờ đổi ngân hàng và tiền tố mã nội dung chuyển khoản.')
                ->columns(2)
                ->schema([
                    SettingsFieldFactory::moneyVnd('first_withdrawal_min_vnd', 'Hạn mức rút lần đầu', 1000, 100_000_000)
                        ->required()
                        ->default(50000)
                        ->helperText('Số tiền tối thiểu cho thành viên chưa từng có lệnh rút được thanh toán.'),

                    SettingsFieldFactory::moneyVnd('subsequent_withdrawal_min_vnd', 'Hạn mức rút các lần sau', 1000, 100_000_000)
                        ->required()
                        ->default(10000)
                        ->helperText('Số tiền tối thiểu sau khi thành viên đã có ít nhất 1 lệnh rút thành công.'),

                    SettingsFieldFactory::moneyVnd('withdrawal_fee_vnd', 'Phí rút tiền', 0, 10_000_000)
                        ->required()
                        ->default(0)
                        ->helperText('Nhập 0 để miễn phí hoàn toàn cho thành viên.'),

                    SettingsFieldFactory::duration('bank_cooldown_hours', 'Giờ chờ sau khi đổi ngân hàng', 'giờ', 0, 168)
                        ->required()
                        ->default(24)
                        ->helperText('Mặc định 24 giờ để khóa tạm chống chiếm đoạt sau khi đổi STK. Đặt 0 để thành viên rút ngay sau khi đổi STK.'),

                    TextInput::make('bank_transfer_prefix')
                        ->label('Tiền tố mã nội dung chuyển khoản')
                        ->placeholder(AppSetting::DEFAULT_TRANSFER_PREFIX)
                        ->regex('/^[A-Za-z0-9]*$/')
                        ->maxLength(10)
                        ->helperText('Chỉ gồm chữ cái không dấu và số (tối đa 10 ký tự, mặc định RT). Ví dụ: RT → nội dung CK dạng RT123456.')
                        ->columnSpanFull(),
                ]),

            Section::make('Xác minh rút tiền & Giới hạn OTP')
                ->description('Tinh chỉnh thời hạn mã OTP, số lần thử sai và giới hạn gửi lại để bảo vệ ví thành viên khỏi spam và đánh cắp.')
                ->columns(2)
                ->schema([
                    Placeholder::make('withdrawal_verification_policy_notice')
                        ->label('Chính sách bảo mật bắt buộc')
                        ->content('Xác minh rút tiền (qua Google hoặc Telegram OTP) luôn được hệ thống bắt buộc ở tầng bảo mật và không thể tắt để tránh rút tiền trái phép.')
                        ->columnSpanFull(),

                    SettingsFieldFactory::duration('withdrawal_otp_ttl_minutes', 'Thời hạn hiệu lực mã OTP', 'phút', 1, 30)
                        ->helperText('Mã OTP hết hạn sau số phút này. Mặc định: 5 phút.'),

                    SettingsFieldFactory::count('withdrawal_otp_max_attempts', 'Số lần nhập sai OTP tối đa', 'lần', 1, 10)
                        ->helperText('Vượt quá số lần này mã OTP sẽ bị hủy. Mặc định: 5 lần.'),

                    SettingsFieldFactory::duration('withdrawal_otp_resend_cooldown_seconds', 'Thời gian chờ gửi lại OTP', 'giây', 15, 300)
                        ->helperText('Khoảng chờ tối thiểu giữa hai lần yêu cầu gửi mã. Mặc định: 60 giây.'),

                    SettingsFieldFactory::count('withdrawal_otp_hourly_limit', 'Giới hạn yêu cầu OTP mỗi giờ', 'lần / giờ', 1, 20)
                        ->helperText('Chặn spam gửi mã OTP Telegram theo từng tài khoản. Mặc định: 3 lần/giờ.'),

                    SettingsFieldFactory::duration('withdrawal_confirmation_ttl_minutes', 'Hiệu lực phiên xác nhận rút tiền', 'phút', 2, 60)
                        ->helperText('Thời gian tối đa để hoàn tất bước xác nhận lệnh rút sau khi xác minh. Mặc định: 5 phút.'),
                ]),
        ];
    }
}
