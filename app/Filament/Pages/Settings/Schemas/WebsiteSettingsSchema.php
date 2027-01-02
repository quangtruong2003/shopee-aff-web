<?php

namespace App\Filament\Pages\Settings\Schemas;

use App\Filament\Support\AdminLoadingRegion;
use App\Filament\Support\AdminSettingsLayout;
use App\Filament\Support\SettingsFieldFactory;
use App\Models\AppSetting;
use Filament\Forms\Components\ColorPicker;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;

class WebsiteSettingsSchema
{
    /**
     * @return list<Section>
     */
    public static function general(): array
    {
        return AdminSettingsLayout::sections(self::generalLayout());
    }

    public static function generalLoadingRegion(): AdminLoadingRegion
    {
        return AdminSettingsLayout::loadingRegion(self::generalLayout());
    }

    /**
     * @return list<array{heading: string, description: string, columns: int, fields: list<array{kind: 'input', label: string, helperLines: array{desktop: int, mobile: int}, span?: int, build: \Closure}>}>
     */
    private static function generalLayout(): array
    {
        return [
            [
                'heading' => 'Thương hiệu & Nhận diện',
                'description' => 'Tên, khẩu hiệu, màu chủ đạo và logo hiển thị trên website công khai và khu vực quản trị.',
                'columns' => 2,
                'fields' => [
                    [
                        'kind' => 'input',
                        'label' => 'Tên thương hiệu',
                        'helperLines' => ['desktop' => 2, 'mobile' => 2],
                        'build' => static fn (): TextInput => TextInput::make('brand_name')
                            ->placeholder('Mua Sắm Hoàn Tiền')
                            ->helperText('Hiển thị trên thanh tiêu đề, trang đăng nhập và thông báo gửi tới thành viên.')
                            ->required()
                            ->maxLength(120),
                    ],
                    [
                        'kind' => 'input',
                        'label' => 'Nhãn khu vực quản trị',
                        'helperLines' => ['desktop' => 2, 'mobile' => 2],
                        'build' => static fn (): TextInput => TextInput::make('admin_brand_label')
                            ->placeholder(AppSetting::DEFAULT_ADMIN_BRAND_LABEL)
                            ->helperText('Dòng chữ nhỏ hiển thị ngay dưới tên thương hiệu ở góc trên bên trái Admin.')
                            ->maxLength(40),
                    ],
                    [
                        'kind' => 'input',
                        'label' => 'Khẩu hiệu (Slogan)',
                        'helperLines' => ['desktop' => 1, 'mobile' => 2],
                        'span' => 2,
                        'build' => static fn (): TextInput => TextInput::make('brand_slogan')
                            ->placeholder('Hoàn tiền minh bạch khi mua sắm online — rút tiền nhanh về ngân hàng')
                            ->helperText('Mô tả ngắn đi kèm tên thương hiệu trên trang công khai.')
                            ->maxLength(255),
                    ],
                    [
                        'kind' => 'input',
                        'label' => 'Tên website cho SEO & Chia sẻ mạng xã hội',
                        'helperLines' => ['desktop' => 2, 'mobile' => 2],
                        'build' => static fn (): TextInput => TextInput::make('seo_site_name')
                            ->placeholder('Mua Sắm Hoàn Tiền')
                            ->helperText('Dùng cho thẻ og:site_name, dữ liệu có cấu trúc Schema.org và tiêu đề RSS.')
                            ->maxLength(160),
                    ],
                    [
                        'kind' => 'input',
                        'label' => 'Màu nhấn chủ đạo (Trang công khai)',
                        'helperLines' => ['desktop' => 3, 'mobile' => 4],
                        'build' => static fn (): ColorPicker => ColorPicker::make('brand_primary_color')
                            ->regex('/^#[0-9a-fA-F]{6}$/')
                            ->helperText('Mã màu HEX dùng cho nút chính và màu nhấn thương hiệu trên website công khai (mặc định '.AppSetting::DEFAULT_BRAND_PRIMARY_COLOR.'). Khu vực quản trị dùng bảng màu Stone Commerce cố định để đảm bảo tương phản vận hành.'),
                    ],
                    [
                        'kind' => 'input',
                        'label' => 'URL ảnh Logo tùy chỉnh (tùy chọn)',
                        'helperLines' => ['desktop' => 2, 'mobile' => 2],
                        'build' => static fn (): TextInput => TextInput::make('brand_logo_url')
                            ->placeholder('/brand/logo-mark.svg hoặc https://...')
                            ->helperText('Chấp nhận đường dẫn tương đối bắt đầu bằng / hoặc URL https://. Để trống để dùng logo mặc định.')
                            ->maxLength(500),
                    ],
                    [
                        'kind' => 'input',
                        'label' => 'URL biểu tượng Favicon (tùy chọn)',
                        'helperLines' => ['desktop' => 2, 'mobile' => 2],
                        'build' => static fn (): TextInput => TextInput::make('brand_favicon_url')
                            ->placeholder(AppSetting::DEFAULT_FAVICON_URL)
                            ->helperText('Biểu tượng hiển thị trên tab trình duyệt. Để trống để dùng /favicon.svg.')
                            ->maxLength(500),
                    ],
                ],
            ],
            [
                'heading' => 'Liên hệ & Đơn vị vận hành',
                'description' => 'Thông tin hiển thị công khai trên trang Liên hệ, Giới thiệu, Chính sách và chân trang.',
                'columns' => 2,
                'fields' => [
                    [
                        'kind' => 'input',
                        'label' => 'Link CSKH / Báo thiếu đơn',
                        'helperLines' => ['desktop' => 1, 'mobile' => 2],
                        'span' => 2,
                        'build' => static fn (): TextInput => TextInput::make('support_url')
                            ->placeholder('https://t.me/your_support_handle')
                            ->helperText('Đường dẫn hỗ trợ nhanh khi người dùng cần kiểm tra đơn hàng hoặc ví tiền.')
                            ->url()
                            ->maxLength(500),
                    ],
                    [
                        'kind' => 'input',
                        'label' => 'Tên đơn vị / Người vận hành',
                        'helperLines' => ['desktop' => 2, 'mobile' => 2],
                        'build' => static fn (): TextInput => TextInput::make('contact_operator_name')
                            ->placeholder('Nguyễn Quang Trường')
                            ->helperText('Hiển thị tại mục thông tin chịu trách nhiệm nội dung và trung tâm pháp lý.')
                            ->maxLength(120),
                    ],
                    [
                        'kind' => 'input',
                        'label' => 'Tên tác giả mặc định',
                        'helperLines' => ['desktop' => 2, 'mobile' => 2],
                        'build' => static fn (): TextInput => TextInput::make('contact_author_name')
                            ->placeholder('Nguyễn Quang Trường')
                            ->helperText('Hiển thị cho các bài viết hướng dẫn không chỉ định tác giả riêng.')
                            ->maxLength(120),
                    ],
                    [
                        'kind' => 'input',
                        'label' => 'Email liên hệ công khai',
                        'helperLines' => ['desktop' => 2, 'mobile' => 2],
                        'build' => static fn (): TextInput => TextInput::make('contact_email')
                            ->email()
                            ->placeholder('support@example.com')
                            ->helperText('Địa chỉ email hiển thị trên trang Liên hệ và tiếp nhận yêu cầu quyền riêng tư.')
                            ->maxLength(160),
                    ],
                    [
                        'kind' => 'input',
                        'label' => 'Số Zalo hỗ trợ',
                        'helperLines' => ['desktop' => 1, 'mobile' => 1],
                        'build' => static fn (): TextInput => TextInput::make('contact_zalo_number')
                            ->placeholder('0947890450')
                            ->helperText('Số điện thoại Zalo hỗ trợ khách hàng (chỉ gồm chữ số).')
                            ->maxLength(30),
                    ],
                ],
            ],
        ];
    }

    /**
     * @return list<Section>
     */
    public static function storefront(): array
    {
        return AdminSettingsLayout::sections(self::storefrontLayout());
    }

    public static function storefrontLoadingRegion(): AdminLoadingRegion
    {
        return AdminSettingsLayout::loadingRegion(self::storefrontLayout());
    }

    /**
     * @return list<array{heading: string, description: string, columns: int, fields: list<array{kind: 'input'|'textarea'|'toggle', label: string, helperLines: array{desktop: int, mobile: int}, rows?: int, span?: int, build: \Closure}>}>
     */
    private static function storefrontLayout(): array
    {
        return [
            [
                'heading' => 'Thông báo đầu trang (Announcement Banner)',
                'description' => 'Hiển thị thanh thông báo nổi bật trên cùng website công khai khi có khuyến mãi, bảo trì hoặc lưu ý quan trọng.',
                'columns' => 2,
                'fields' => [
                    [
                        'kind' => 'toggle',
                        'label' => 'Bật thanh thông báo đầu trang',
                        'helperLines' => ['desktop' => 2, 'mobile' => 3],
                        'span' => 2,
                        'build' => static fn (): Toggle => SettingsFieldFactory::featureToggle(
                            'announcement_enabled',
                            'Bật thanh thông báo đầu trang',
                            'Khi bật và có nội dung bên dưới, thanh thông báo sẽ xuất hiện ở đầu các trang công khai.',
                        ),
                    ],
                    [
                        'kind' => 'input',
                        'label' => 'Nội dung thông báo',
                        'helperLines' => ['desktop' => 2, 'mobile' => 4],
                        'span' => 2,
                        'build' => static fn (): TextInput => TextInput::make('announcement_text')
                            ->label('Nội dung thông báo')
                            ->placeholder('Nội dung thông báo')
                            ->helperText('Nên viết ngắn gọn 1–2 câu để hiển thị đẹp trên cả điện thoại. Ví dụ: Hệ thống đang đồng bộ đơn hàng ngày sale 12.12 — vui lòng chờ 15 phút.')
                            ->maxLength(280),
                    ],
                    [
                        'kind' => 'input',
                        'label' => 'Đường dẫn khi bấm vào thông báo (tùy chọn)',
                        'helperLines' => ['desktop' => 1, 'mobile' => 2],
                        'span' => 2,
                        'build' => static fn (): TextInput => TextInput::make('announcement_url')
                            ->label('Đường dẫn khi bấm vào thông báo (tùy chọn)')
                            ->placeholder('/huong-dan hoặc https://...')
                            ->helperText('Để trống nếu chỉ hiển thị thông báo dạng văn bản thuần.')
                            ->maxLength(500),
                    ],
                ],
            ],
            [
                'heading' => 'Nội dung Trang chủ & Chân trang',
                'description' => 'Tùy chỉnh câu tiêu đề chính của công cụ đổi link và phần giới thiệu / miễn trừ trách nhiệm ở chân trang.',
                'columns' => 1,
                'fields' => [
                    [
                        'kind' => 'input',
                        'label' => 'Tiêu đề chính trang chủ',
                        'helperLines' => ['desktop' => 2, 'mobile' => 3],
                        'build' => static fn (): TextInput => TextInput::make('home_hero_title')
                            ->label('Tiêu đề chính trang chủ')
                            ->placeholder(AppSetting::DEFAULT_HOME_HERO_TITLE)
                            ->helperText('Dòng tiêu đề lớn hiển thị ngay trên ô dán link sản phẩm ở trang chủ.')
                            ->maxLength(180),
                    ],
                    [
                        'kind' => 'textarea',
                        'label' => 'Mô tả ngắn dưới tiêu đề trang chủ',
                        'helperLines' => ['desktop' => 2, 'mobile' => 2],
                        'rows' => 2,
                        'build' => static fn (): Textarea => Textarea::make('home_hero_subtitle')
                            ->label('Mô tả ngắn dưới tiêu đề trang chủ')
                            ->rows(2)
                            ->placeholder(AppSetting::DEFAULT_HOME_HERO_SUBTITLE)
                            ->helperText('Giải thích ngắn gọn giá trị công cụ cho khách mới ghé thăm.')
                            ->maxLength(400),
                    ],
                    [
                        'kind' => 'textarea',
                        'label' => 'Mô tả thương hiệu ở chân trang',
                        'helperLines' => ['desktop' => 1, 'mobile' => 2],
                        'rows' => 2,
                        'build' => static fn (): Textarea => Textarea::make('footer_description')
                            ->label('Mô tả thương hiệu ở chân trang')
                            ->rows(2)
                            ->placeholder(AppSetting::DEFAULT_FOOTER_DESCRIPTION)
                            ->maxLength(400),
                    ],
                    [
                        'kind' => 'textarea',
                        'label' => 'Tuyên bố tiếp thị liên kết ở chân trang',
                        'helperLines' => ['desktop' => 2, 'mobile' => 2],
                        'rows' => 2,
                        'build' => static fn (): Textarea => Textarea::make('footer_disclosure')
                            ->label('Tuyên bố tiếp thị liên kết ở chân trang')
                            ->rows(2)
                            ->placeholder(AppSetting::DEFAULT_FOOTER_DISCLOSURE)
                            ->helperText('Nội dung minh bạch khẳng định nền tảng độc lập với sàn thương mại điện tử đối tác.')
                            ->maxLength(500),
                    ],
                ],
            ],
            [
                'heading' => 'Phân trang & Giới hạn hiển thị',
                'description' => 'Điều chỉnh số lượng mục hiển thị trên mỗi trang ở website người dùng để cân bằng tốc độ tải và trải nghiệm duyệt.',
                'columns' => 3,
                'fields' => [
                    [
                        'kind' => 'input',
                        'label' => 'Deal mỗi trang',
                        'helperLines' => ['desktop' => 1, 'mobile' => 2],
                        'build' => static fn (): TextInput => SettingsFieldFactory::count('deals_per_page', 'Deal mỗi trang', 'sản phẩm', 4, 60)
                            ->helperText('Mặc định: 25 sản phẩm.'),
                    ],
                    [
                        'kind' => 'input',
                        'label' => 'Giới hạn deal khi lọc',
                        'helperLines' => ['desktop' => 1, 'mobile' => 2],
                        'build' => static fn (): TextInput => SettingsFieldFactory::count('deals_filtered_limit', 'Giới hạn deal khi lọc', 'sản phẩm', 12, 120)
                            ->helperText('Mặc định: 50 sản phẩm.'),
                    ],
                    [
                        'kind' => 'input',
                        'label' => 'Chiến dịch deal / trang',
                        'helperLines' => ['desktop' => 1, 'mobile' => 2],
                        'build' => static fn (): TextInput => SettingsFieldFactory::count('deals_campaigns_per_page', 'Chiến dịch deal / trang', 'chiến dịch', 4, 48)
                            ->helperText('Mặc định: 18 chiến dịch.'),
                    ],
                    [
                        'kind' => 'input',
                        'label' => 'Voucher mỗi trang',
                        'helperLines' => ['desktop' => 1, 'mobile' => 2],
                        'build' => static fn (): TextInput => SettingsFieldFactory::count('vouchers_per_page', 'Voucher mỗi trang', 'mã', 6, 60)
                            ->helperText('Mặc định: 24 mã.'),
                    ],
                    [
                        'kind' => 'input',
                        'label' => 'Bài viết mỗi trang',
                        'helperLines' => ['desktop' => 1, 'mobile' => 2],
                        'build' => static fn (): TextInput => SettingsFieldFactory::count('articles_per_page', 'Bài viết mỗi trang', 'bài', 6, 48)
                            ->helperText('Mặc định: 20 bài.'),
                    ],
                    [
                        'kind' => 'input',
                        'label' => 'Lịch sử giá / trang',
                        'helperLines' => ['desktop' => 1, 'mobile' => 2],
                        'build' => static fn (): TextInput => SettingsFieldFactory::count('price_history_per_page', 'Lịch sử giá / trang', 'sản phẩm', 6, 100)
                            ->helperText('Mặc định: 50 sản phẩm.'),
                    ],
                    [
                        'kind' => 'input',
                        'label' => 'Link gần đây ở trang chủ',
                        'helperLines' => ['desktop' => 1, 'mobile' => 2],
                        'build' => static fn (): TextInput => SettingsFieldFactory::count('recent_links_limit', 'Link gần đây ở trang chủ', 'link', 3, 50)
                            ->helperText('Mặc định: 5 link gần nhất.'),
                    ],
                    [
                        'kind' => 'input',
                        'label' => 'Đơn hàng mỗi trang',
                        'helperLines' => ['desktop' => 1, 'mobile' => 2],
                        'build' => static fn (): TextInput => SettingsFieldFactory::count('orders_per_page', 'Đơn hàng mỗi trang', 'đơn', 5, 100)
                            ->helperText('Mặc định: 10 đơn.'),
                    ],
                    [
                        'kind' => 'input',
                        'label' => 'Giao dịch ví / trang',
                        'helperLines' => ['desktop' => 1, 'mobile' => 2],
                        'build' => static fn (): TextInput => SettingsFieldFactory::count('wallet_per_page', 'Giao dịch ví / trang', 'dòng', 5, 100)
                            ->helperText('Mặc định: 10 giao dịch.'),
                    ],
                ],
            ],
        ];
    }
}
