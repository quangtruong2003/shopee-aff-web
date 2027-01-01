<?php

namespace App\Filament\Pages\Settings\Schemas;

use App\Filament\Support\SettingsFieldFactory;
use App\Models\AppSetting;
use Filament\Forms\Components\ColorPicker;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;

class WebsiteSettingsSchema
{
    /**
     * @return list<Section>
     */
    public static function general(): array
    {
        return [
            Section::make('Thương hiệu & Nhận diện')
                ->description('Tên, khẩu hiệu, màu chủ đạo và logo hiển thị trên website công khai và khu vực quản trị.')
                ->columns(2)
                ->schema([
                    TextInput::make('brand_name')
                        ->label('Tên thương hiệu')
                        ->placeholder('Mua Sắm Hoàn Tiền')
                        ->helperText('Hiển thị trên thanh tiêu đề, trang đăng nhập và thông báo gửi tới thành viên.')
                        ->required()
                        ->maxLength(120),

                    TextInput::make('admin_brand_label')
                        ->label('Nhãn khu vực quản trị')
                        ->placeholder(AppSetting::DEFAULT_ADMIN_BRAND_LABEL)
                        ->helperText('Dòng chữ nhỏ hiển thị ngay dưới tên thương hiệu ở góc trên bên trái Admin.')
                        ->maxLength(40),

                    TextInput::make('brand_slogan')
                        ->label('Khẩu hiệu (Slogan)')
                        ->placeholder('Hoàn tiền minh bạch khi mua sắm online — rút tiền nhanh về ngân hàng')
                        ->helperText('Mô tả ngắn đi kèm tên thương hiệu trên trang công khai.')
                        ->maxLength(255)
                        ->columnSpanFull(),

                    TextInput::make('seo_site_name')
                        ->label('Tên website cho SEO & Chia sẻ mạng xã hội')
                        ->placeholder('Mua Sắm Hoàn Tiền')
                        ->helperText('Dùng cho thẻ og:site_name, dữ liệu có cấu trúc Schema.org và tiêu đề RSS.')
                        ->maxLength(160),

                    ColorPicker::make('brand_primary_color')
                        ->label('Màu nhấn chủ đạo (Trang công khai)')
                        ->regex('/^#[0-9a-fA-F]{6}$/')
                        ->helperText('Mã màu HEX dùng cho nút chính và màu nhấn thương hiệu trên website công khai (mặc định '.AppSetting::DEFAULT_BRAND_PRIMARY_COLOR.'). Khu vực quản trị dùng bảng màu Stone Commerce cố định để đảm bảo tương phản vận hành.'),

                    TextInput::make('brand_logo_url')
                        ->label('URL ảnh Logo tùy chỉnh (tùy chọn)')
                        ->placeholder('/brand/logo-mark.svg hoặc https://...')
                        ->helperText('Chấp nhận đường dẫn tương đối bắt đầu bằng / hoặc URL https://. Để trống để dùng logo mặc định.')
                        ->maxLength(500),

                    TextInput::make('brand_favicon_url')
                        ->label('URL biểu tượng Favicon (tùy chọn)')
                        ->placeholder(AppSetting::DEFAULT_FAVICON_URL)
                        ->helperText('Biểu tượng hiển thị trên tab trình duyệt. Để trống để dùng /favicon.svg.')
                        ->maxLength(500),
                ]),

            Section::make('Liên hệ & Đơn vị vận hành')
                ->description('Thông tin hiển thị công khai trên trang Liên hệ, Giới thiệu, Chính sách và chân trang.')
                ->columns(2)
                ->schema([
                    TextInput::make('support_url')
                        ->label('Link CSKH / Báo thiếu đơn')
                        ->placeholder('https://t.me/your_support_handle')
                        ->helperText('Đường dẫn hỗ trợ nhanh khi người dùng cần kiểm tra đơn hàng hoặc ví tiền.')
                        ->url()
                        ->maxLength(500)
                        ->columnSpanFull(),

                    TextInput::make('contact_operator_name')
                        ->label('Tên đơn vị / Người vận hành')
                        ->placeholder('Nguyễn Quang Trường')
                        ->helperText('Hiển thị tại mục thông tin chịu trách nhiệm nội dung và trung tâm pháp lý.')
                        ->maxLength(120),

                    TextInput::make('contact_author_name')
                        ->label('Tên tác giả mặc định')
                        ->placeholder('Nguyễn Quang Trường')
                        ->helperText('Hiển thị cho các bài viết hướng dẫn không chỉ định tác giả riêng.')
                        ->maxLength(120),

                    TextInput::make('contact_email')
                        ->label('Email liên hệ công khai')
                        ->email()
                        ->placeholder('support@example.com')
                        ->helperText('Địa chỉ email hiển thị trên trang Liên hệ và tiếp nhận yêu cầu quyền riêng tư.')
                        ->maxLength(160),

                    TextInput::make('contact_zalo_number')
                        ->label('Số Zalo hỗ trợ')
                        ->placeholder('0947890450')
                        ->helperText('Số điện thoại Zalo hỗ trợ khách hàng (chỉ gồm chữ số).')
                        ->maxLength(30),
                ]),
        ];
    }

    /**
     * @return list<Section>
     */
    public static function storefront(): array
    {
        return [
            Section::make('Thông báo đầu trang (Announcement Banner)')
                ->description('Hiển thị thanh thông báo nổi bật trên cùng website công khai khi có khuyến mãi, bảo trì hoặc lưu ý quan trọng.')
                ->columns(2)
                ->schema([
                    SettingsFieldFactory::featureToggle(
                        'announcement_enabled',
                        'Bật thanh thông báo đầu trang',
                        'Khi bật và có nội dung bên dưới, thanh thông báo sẽ xuất hiện ở đầu các trang công khai.',
                    )->columnSpanFull(),

                    TextInput::make('announcement_text')
                        ->label('Nội dung thông báo')
                        ->placeholder('Nội dung thông báo')
                        ->helperText('Nên viết ngắn gọn 1–2 câu để hiển thị đẹp trên cả điện thoại. Ví dụ: Hệ thống đang đồng bộ đơn hàng ngày sale 12.12 — vui lòng chờ 15 phút.')
                        ->maxLength(280)
                        ->columnSpanFull(),

                    TextInput::make('announcement_url')
                        ->label('Đường dẫn khi bấm vào thông báo (tùy chọn)')
                        ->placeholder('/huong-dan hoặc https://...')
                        ->helperText('Để trống nếu chỉ hiển thị thông báo dạng văn bản thuần.')
                        ->maxLength(500)
                        ->columnSpanFull(),
                ]),

            Section::make('Nội dung Trang chủ & Chân trang')
                ->description('Tùy chỉnh câu tiêu đề chính của công cụ đổi link và phần giới thiệu / miễn trừ trách nhiệm ở chân trang.')
                ->columns(1)
                ->schema([
                    TextInput::make('home_hero_title')
                        ->label('Tiêu đề chính trang chủ')
                        ->placeholder(AppSetting::DEFAULT_HOME_HERO_TITLE)
                        ->helperText('Dòng tiêu đề lớn hiển thị ngay trên ô dán link sản phẩm ở trang chủ.')
                        ->maxLength(180),

                    Textarea::make('home_hero_subtitle')
                        ->label('Mô tả ngắn dưới tiêu đề trang chủ')
                        ->rows(2)
                        ->placeholder(AppSetting::DEFAULT_HOME_HERO_SUBTITLE)
                        ->helperText('Giải thích ngắn gọn giá trị công cụ cho khách mới ghé thăm.')
                        ->maxLength(400),

                    Textarea::make('footer_description')
                        ->label('Mô tả thương hiệu ở chân trang')
                        ->rows(2)
                        ->placeholder(AppSetting::DEFAULT_FOOTER_DESCRIPTION)
                        ->maxLength(400),

                    Textarea::make('footer_disclosure')
                        ->label('Tuyên bố tiếp thị liên kết ở chân trang')
                        ->rows(2)
                        ->placeholder(AppSetting::DEFAULT_FOOTER_DISCLOSURE)
                        ->helperText('Nội dung minh bạch khẳng định nền tảng độc lập với sàn thương mại điện tử đối tác.')
                        ->maxLength(500),
                ]),

            Section::make('Phân trang & Giới hạn hiển thị')
                ->description('Điều chỉnh số lượng mục hiển thị trên mỗi trang ở website người dùng để cân bằng tốc độ tải và trải nghiệm duyệt.')
                ->columns(3)
                ->schema([
                    SettingsFieldFactory::count('deals_per_page', 'Deal mỗi trang', 'sản phẩm', 4, 60)
                        ->helperText('Mặc định: 25 sản phẩm.'),
                    SettingsFieldFactory::count('deals_filtered_limit', 'Giới hạn deal khi lọc', 'sản phẩm', 12, 120)
                        ->helperText('Mặc định: 50 sản phẩm.'),
                    SettingsFieldFactory::count('deals_campaigns_per_page', 'Chiến dịch deal / trang', 'chiến dịch', 4, 48)
                        ->helperText('Mặc định: 18 chiến dịch.'),
                    SettingsFieldFactory::count('vouchers_per_page', 'Voucher mỗi trang', 'mã', 6, 60)
                        ->helperText('Mặc định: 24 mã.'),
                    SettingsFieldFactory::count('articles_per_page', 'Bài viết mỗi trang', 'bài', 6, 48)
                        ->helperText('Mặc định: 20 bài.'),
                    SettingsFieldFactory::count('price_history_per_page', 'Lịch sử giá / trang', 'sản phẩm', 6, 100)
                        ->helperText('Mặc định: 50 sản phẩm.'),
                    SettingsFieldFactory::count('recent_links_limit', 'Link gần đây ở trang chủ', 'link', 3, 50)
                        ->helperText('Mặc định: 5 link gần nhất.'),
                    SettingsFieldFactory::count('orders_per_page', 'Đơn hàng mỗi trang', 'đơn', 5, 100)
                        ->helperText('Mặc định: 10 đơn.'),
                    SettingsFieldFactory::count('wallet_per_page', 'Giao dịch ví / trang', 'dòng', 5, 100)
                        ->helperText('Mặc định: 10 giao dịch.'),
                ]),
        ];
    }
}
