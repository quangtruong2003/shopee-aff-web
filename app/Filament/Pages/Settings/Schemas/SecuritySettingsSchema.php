<?php

namespace App\Filament\Pages\Settings\Schemas;

use App\Filament\Support\AdminLoadingRegion;
use App\Filament\Support\AdminSettingsLayout;
use App\Filament\Support\SettingsFieldFactory;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;

class SecuritySettingsSchema
{
    /**
     * @return list<Section>
     */
    public static function security(): array
    {
        return AdminSettingsLayout::sections(self::securityLayout());
    }

    public static function securityLoadingRegion(): AdminLoadingRegion
    {
        return AdminSettingsLayout::loadingRegion(self::securityLayout());
    }

    /**
     * @return list<array{heading: string, description: string, columns: int, fields: list<array{kind: 'input'|'toggle', label: string, helperLines: array{desktop: int, mobile: int}, span?: int, build: \Closure}>}>
     */
    private static function securityLayout(): array
    {
        return [
            [
                'heading' => 'Xác minh giao dịch thành viên',
                'description' => 'Giữ ít nhất một kênh để thành viên xác minh khi rút tiền hoặc đổi tài khoản nhận.',
                'columns' => 2,
                'fields' => [
                    [
                        'kind' => 'toggle',
                        'label' => 'Xác minh qua Google',
                        'helperLines' => ['desktop' => 1, 'mobile' => 1],
                        'build' => static fn (): Toggle => SettingsFieldFactory::featureToggle(
                            'google_step_up_enabled',
                            'Xác minh qua Google',
                            'Thành viên xác minh lại bằng tài khoản Google đã liên kết.',
                        ),
                    ],
                    [
                        'kind' => 'toggle',
                        'label' => 'Xác minh qua Telegram OTP',
                        'helperLines' => ['desktop' => 1, 'mobile' => 1],
                        'build' => static fn (): Toggle => SettingsFieldFactory::featureToggle(
                            'telegram_step_up_enabled',
                            'Xác minh qua Telegram OTP',
                            'Gửi mã OTP một lần qua Bot Telegram tới tài khoản đã liên kết.',
                        ),
                    ],
                ],
            ],
            [
                'heading' => 'Quyền truy cập của thành viên',
                'description' => 'Chọn thao tác cần xác minh và thời hạn duy trì phiên.',
                'columns' => 2,
                'fields' => [
                    [
                        'kind' => 'toggle',
                        'label' => 'Yêu cầu xác minh lại khi sửa ngân hàng',
                        'helperLines' => ['desktop' => 2, 'mobile' => 3],
                        'build' => static fn (): Toggle => SettingsFieldFactory::featureToggle(
                            'profile_reauth_required',
                            'Yêu cầu xác minh lại khi sửa ngân hàng',
                            'Khi bật, thành viên phải xác minh danh tính trước khi thay đổi tài khoản nhận tiền (hiệu lực 5 phút).',
                        ),
                    ],
                    [
                        'kind' => 'toggle',
                        'label' => 'Chỉ cho tài khoản đã xác minh giao dịch',
                        'helperLines' => ['desktop' => 2, 'mobile' => 2],
                        'build' => static fn (): Toggle => SettingsFieldFactory::featureToggle(
                            'auth_require_verified_account',
                            'Chỉ cho tài khoản đã xác minh giao dịch',
                            'Chỉ cho phép các tài khoản đã liên kết/xác minh thực hiện thao tác tài chính.',
                        ),
                    ],
                    [
                        'kind' => 'input',
                        'label' => 'Thời gian duy trì đăng nhập',
                        'helperLines' => ['desktop' => 2, 'mobile' => 2],
                        'build' => static fn (): TextInput => SettingsFieldFactory::duration('session_lifetime_minutes', 'Thời gian duy trì đăng nhập', 'phút', 1, 525600)
                            ->required()
                            ->default(43200)
                            ->helperText('43.200 phút = 30 ngày. Áp dụng từ lần tải trang kế tiếp (ưu tiên hơn .env).'),
                    ],
                    [
                        'kind' => 'input',
                        'label' => 'Mốc phản hồi yêu cầu quyền riêng tư',
                        'helperLines' => ['desktop' => 3, 'mobile' => 3],
                        'build' => static fn (): TextInput => SettingsFieldFactory::duration('privacy_response_due_days', 'Mốc phản hồi yêu cầu quyền riêng tư', 'ngày', 1, 30)
                            ->helperText('Số ngày mục tiêu nội bộ để phản hồi yêu cầu dữ liệu/khiếu nại trước khi cảnh báo quá hạn. Mặc định: 2 ngày.'),
                    ],
                ],
            ],
            [
                'heading' => 'Bảo vệ thao tác quản trị',
                'description' => 'Áp dụng khi lưu cấu hình, duyệt rút tiền, chốt kỳ hoặc điều chỉnh ví.',
                'columns' => 2,
                'fields' => [
                    [
                        'kind' => 'toggle',
                        'label' => 'Bắt buộc nhập lại mật khẩu khi thao tác nhạy cảm',
                        'helperLines' => ['desktop' => 2, 'mobile' => 3],
                        'span' => 2,
                        'build' => static fn (): Toggle => SettingsFieldFactory::featureToggle(
                            'admin_operational_reauth_required',
                            'Bắt buộc nhập lại mật khẩu khi thao tác nhạy cảm',
                            'Mặc định bật. Tắt sẽ bỏ lớp xác nhận mật khẩu cho các thao tác trên; chỉ dùng tạm thời khi khẩn cấp.',
                        ),
                    ],
                    [
                        'kind' => 'input',
                        'label' => 'Ghi nhớ lần xác thực gần nhất',
                        'helperLines' => ['desktop' => 1, 'mobile' => 2],
                        'build' => static fn (): TextInput => SettingsFieldFactory::duration('admin_step_up_proof_minutes', 'Ghi nhớ lần xác thực gần nhất', 'phút', 1, 60)
                            ->helperText('Khoảng thời gian không cần nhập lại mật khẩu cho các thao tác tiền tệ liên tiếp. Mặc định: 10 phút.'),
                    ],
                    [
                        'kind' => 'input',
                        'label' => 'Số lần nhập sai mật khẩu trước khi khóa',
                        'helperLines' => ['desktop' => 1, 'mobile' => 2],
                        'build' => static fn (): TextInput => SettingsFieldFactory::count('admin_step_up_max_failures', 'Số lần nhập sai mật khẩu trước khi khóa', 'lần', 3, 20)
                            ->helperText('Vượt ngưỡng này tài khoản quản trị sẽ tạm bị giới hạn thử lại. Mặc định: 5 lần.'),
                    ],
                    [
                        'kind' => 'input',
                        'label' => 'Thời gian tạm khóa khi nhập sai nhiều lần',
                        'helperLines' => ['desktop' => 1, 'mobile' => 2],
                        'build' => static fn (): TextInput => SettingsFieldFactory::duration('admin_step_up_throttle_minutes', 'Thời gian tạm khóa khi nhập sai nhiều lần', 'phút', 1, 120)
                            ->helperText('Thời gian chờ trước khi được xác thực mật khẩu lại. Mặc định: 15 phút.'),
                    ],
                ],
            ],
            [
                'heading' => 'Thông báo quản trị',
                'description' => 'Chọn sự kiện xuất hiện ở chuông thông báo và chu kỳ làm mới.',
                'columns' => 2,
                'fields' => [
                    [
                        'kind' => 'input',
                        'label' => 'Làm mới chuông thông báo',
                        'helperLines' => ['desktop' => 1, 'mobile' => 2],
                        'build' => static fn (): TextInput => SettingsFieldFactory::duration('admin_notifications_polling_seconds', 'Làm mới chuông thông báo', 'giây', 10, 600)
                            ->helperText('Khoảng thời gian tự động làm mới hộp thông báo ở góc trên phải. Mặc định: 60 giây.'),
                    ],
                    [
                        'kind' => 'toggle',
                        'label' => 'Thành viên mới đăng ký',
                        'helperLines' => ['desktop' => 1, 'mobile' => 1],
                        'build' => static fn (): Toggle => SettingsFieldFactory::featureToggle(
                            'admin_notify_new_member',
                            'Thành viên mới đăng ký',
                            'Tạo thông báo trên chuông Admin mỗi khi có tài khoản mới.',
                        ),
                    ],
                    [
                        'kind' => 'toggle',
                        'label' => 'Tiến trình nền thất bại',
                        'helperLines' => ['desktop' => 1, 'mobile' => 1],
                        'build' => static fn (): Toggle => SettingsFieldFactory::featureToggle(
                            'admin_notify_failed_job',
                            'Tiến trình nền thất bại',
                            'Cảnh báo ngay trên chuông Admin nếu tác vụ hàng đợi (queue job) thất bại.',
                        ),
                    ],
                ],
            ],
        ];
    }
}
