<?php

namespace App\Filament\Pages\Settings\Schemas;

use App\Filament\Support\SettingsFieldFactory;
use Filament\Schemas\Components\Section;

class SecuritySettingsSchema
{
    /**
     * @return list<Section>
     */
    public static function security(): array
    {
        return [
            Section::make('Phương thức xác minh tài chính của thành viên')
                ->description('Áp dụng khi thành viên rút tiền và xác minh lại tài khoản ngân hàng. Bắt buộc bật ít nhất một trong hai kênh Google hoặc Telegram OTP.')
                ->columns(2)
                ->schema([
                    SettingsFieldFactory::featureToggle(
                        'google_step_up_enabled',
                        'Xác minh qua Google',
                        'Thành viên xác minh lại bằng tài khoản Google đã liên kết.',
                    ),

                    SettingsFieldFactory::featureToggle(
                        'telegram_step_up_enabled',
                        'Xác minh qua Telegram OTP',
                        'Gửi mã OTP một lần qua Bot Telegram tới tài khoản đã liên kết.',
                    ),
                ]),

            Section::make('Tài khoản người dùng & Phiên đăng nhập')
                ->description('Kiểm soát yêu cầu xác minh hồ sơ ngân hàng, điều kiện đăng ký tài khoản và thời lượng giữ đăng nhập.')
                ->columns(2)
                ->schema([
                    SettingsFieldFactory::featureToggle(
                        'profile_reauth_required',
                        'Yêu cầu xác minh lại khi sửa ngân hàng',
                        'Khi bật, thành viên phải xác minh danh tính trước khi thay đổi tài khoản nhận tiền (hiệu lực 5 phút).',
                    ),

                    SettingsFieldFactory::featureToggle(
                        'auth_require_verified_account',
                        'Yêu cầu xác minh tài khoản khi sử dụng',
                        'Chỉ cho phép các tài khoản đã liên kết/xác minh thực hiện thao tác tài chính.',
                    ),

                    SettingsFieldFactory::duration('session_lifetime_minutes', 'Thời gian duy trì đăng nhập', 'phút', 1, 525600)
                        ->required()
                        ->default(43200)
                        ->helperText('43.200 phút = 30 ngày. Áp dụng từ lần tải trang kế tiếp (ưu tiên hơn .env).'),

                    SettingsFieldFactory::duration('privacy_response_due_days', 'Mốc phản hồi yêu cầu quyền riêng tư', 'ngày', 1, 30)
                        ->helperText('Số ngày mục tiêu nội bộ để phản hồi yêu cầu dữ liệu/khiếu nại trước khi cảnh báo quá hạn. Mặc định: 2 ngày.'),
                ]),

            Section::make('Xác thực thao tác & Thông báo trong Admin')
                ->description('Tùy chỉnh cơ chế xác thực bước hai cho các thao tác nhạy cảm của quản trị viên và tần suất cập nhật chuông thông báo.')
                ->columns(2)
                ->schema([
                    SettingsFieldFactory::featureToggle(
                        'admin_operational_reauth_required',
                        'Bắt buộc nhập lại mật khẩu khi thao tác nhạy cảm',
                        'Mặc định bật: yêu cầu nhập mật khẩu Admin khi lưu cấu hình, duyệt rút tiền, chốt kỳ hoặc điều chỉnh ví. Tắt chỉ nên dùng tạm thời khi vận hành khẩn cấp.',
                    )->columnSpanFull(),

                    SettingsFieldFactory::duration('admin_step_up_proof_minutes', 'Thời gian ghi nhớ xác thực (Grace window)', 'phút', 1, 60)
                        ->helperText('Khoảng thời gian không cần nhập lại mật khẩu cho các thao tác tiền tệ liên tiếp. Mặc định: 10 phút.'),

                    SettingsFieldFactory::count('admin_step_up_max_failures', 'Số lần nhập sai mật khẩu trước khi khóa', 'lần', 3, 20)
                        ->helperText('Vượt ngưỡng này tài khoản quản trị sẽ tạm bị giới hạn thử lại. Mặc định: 5 lần.'),

                    SettingsFieldFactory::duration('admin_step_up_throttle_minutes', 'Thời gian tạm khóa khi nhập sai nhiều lần', 'phút', 1, 120)
                        ->helperText('Thời gian chờ trước khi được xác thực mật khẩu lại. Mặc định: 15 phút.'),

                    SettingsFieldFactory::duration('admin_notifications_polling_seconds', 'Tần suất kiểm tra thông báo Admin', 'giây', 10, 600)
                        ->helperText('Khoảng thời gian tự động làm mới hộp thông báo ở góc trên phải. Mặc định: 60 giây.'),

                    SettingsFieldFactory::featureToggle(
                        'admin_notify_new_member',
                        'Thông báo Admin khi có thành viên mới đăng ký',
                        'Tạo thông báo trên chuông Admin mỗi khi có tài khoản mới.',
                    ),

                    SettingsFieldFactory::featureToggle(
                        'admin_notify_failed_job',
                        'Thông báo Admin khi tiến trình nền gặp lỗi',
                        'Cảnh báo ngay trên chuông Admin nếu tác vụ hàng đợi (queue job) thất bại.',
                    ),
                ]),
        ];
    }
}
