<?php

namespace App\Filament\Pages\Settings\Schemas;

use App\Filament\Support\AdminLoadingRegion;
use App\Filament\Support\AdminSettingsLayout;
use App\Filament\Support\SettingsFieldFactory;
use App\Models\AppSetting;
use App\Services\OpenRouterSeo;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Throwable;

class GrowthSettingsSchema
{
    /**
     * @return list<Section>
     */
    public static function seo(): array
    {
        return AdminSettingsLayout::sections(self::seoLayout());
    }

    public static function seoLoadingRegion(): AdminLoadingRegion
    {
        return AdminSettingsLayout::loadingRegion(self::seoLayout());
    }

    /**
     * @return list<array{heading: string, description: string, columns: int, fields: list<array{kind: 'input'|'textarea'|'toggle', label: string, helperLines: array{desktop: int, mobile: int}, rows?: int, span?: int, build: Closure}>}>
     */
    private static function seoLayout(): array
    {
        return [
            [
                'heading' => 'Tên miền chuẩn & Xác minh công cụ tìm kiếm',
                'description' => 'Cấu hình tên miền gốc cho thẻ canonical/sitemap và mã xác minh chủ sở hữu với Google, Bing và IndexNow.',
                'columns' => 2,
                'fields' => [
                    [
                        'kind' => 'input',
                        'label' => 'Tên miền gốc công khai (Canonical Origin)',
                        'helperLines' => ['desktop' => 2, 'mobile' => 3],
                        'span' => 2,
                        'build' => static fn (): TextInput => TextInput::make('seo_origin')
                            ->label('Tên miền gốc công khai (Canonical Origin)')
                            ->placeholder('https://hoantienshopee.online')
                            ->url()
                            ->maxLength(255)
                            ->helperText('Dùng để tạo URL chuẩn trong sitemap.xml, canonical và thẻ chia sẻ. Không thêm dấu / ở cuối.'),
                    ],
                    [
                        'kind' => 'input',
                        'label' => 'Mã xác minh Google Search Console',
                        'helperLines' => ['desktop' => 1, 'mobile' => 2],
                        'build' => static fn (): TextInput => TextInput::make('seo_google_verification')
                            ->label('Mã xác minh Google Search Console')
                            ->placeholder('Dán giá trị content của thẻ meta google-site-verification')
                            ->maxLength(160)
                            ->helperText('Chỉ dán chuỗi mã (không dán cả thẻ HTML <meta>).'),
                    ],
                    [
                        'kind' => 'input',
                        'label' => 'Mã xác minh Bing Webmaster Tools',
                        'helperLines' => ['desktop' => 1, 'mobile' => 2],
                        'build' => static fn (): TextInput => TextInput::make('seo_bing_verification')
                            ->label('Mã xác minh Bing Webmaster Tools')
                            ->placeholder('Dán giá trị content của thẻ meta msvalidate.01')
                            ->maxLength(160)
                            ->helperText('Chỉ dán chuỗi mã xác minh từ Bing Webmaster.'),
                    ],
                    [
                        'kind' => 'input',
                        'label' => 'Khóa IndexNow (gửi URL mới tức thì)',
                        'helperLines' => ['desktop' => 1, 'mobile' => 2],
                        'span' => 2,
                        'build' => static fn (): TextInput => TextInput::make('seo_indexnow_key')
                            ->label('Khóa IndexNow (gửi URL mới tức thì)')
                            ->placeholder('8–128 ký tự gồm chữ, số hoặc dấu gạch ngang')
                            ->regex('/^[A-Za-z0-9-]*$/')
                            ->maxLength(128)
                            ->helperText('Hệ thống tự phục vụ tệp xác minh /{key}.txt khi đã cấu hình khóa hợp lệ.'),
                    ],
                ],
            ],
            [
                'heading' => 'Tự động hóa SEO & Đồng bộ trang lịch sử giá',
                'description' => 'Kiểm soát việc tự động thu thập sản phẩm ứng viên, đồng bộ lịch sử giá định kỳ và gửi báo cáo SEO hàng tuần.',
                'columns' => 2,
                'fields' => [
                    [
                        'kind' => 'toggle',
                        'label' => 'Bật tự động làm mới lịch sử giá sản phẩm SEO',
                        'helperLines' => ['desktop' => 2, 'mobile' => 2],
                        'build' => static fn (): Toggle => SettingsFieldFactory::featureToggle(
                            'seo_product_sync_enabled',
                            'Bật tự động làm mới lịch sử giá sản phẩm SEO',
                            'Khi bật, lịch nền sẽ định kỳ cập nhật dữ liệu giá cho các sản phẩm đủ tiêu chuẩn sitemap.',
                        ),
                    ],
                    [
                        'kind' => 'toggle',
                        'label' => 'Thu thập sản phẩm ứng viên từ lượt tra cứu',
                        'helperLines' => ['desktop' => 2, 'mobile' => 2],
                        'build' => static fn (): Toggle => SettingsFieldFactory::featureToggle(
                            'seo_candidate_collection_enabled',
                            'Thu thập sản phẩm ứng viên từ lượt tra cứu',
                            'Ghi nhận sản phẩm được người dùng tra cứu để xem xét đưa vào danh mục lịch sử giá.',
                        ),
                    ],
                    [
                        'kind' => 'toggle',
                        'label' => 'Bật báo cáo tổng kết SEO hàng tuần',
                        'helperLines' => ['desktop' => 1, 'mobile' => 2],
                        'build' => static fn (): Toggle => SettingsFieldFactory::featureToggle(
                            'seo_weekly_report_enabled',
                            'Bật báo cáo tổng kết SEO hàng tuần',
                            'Gửi bản tổng hợp chỉ số SEO và sức khỏe website định kỳ mỗi tuần.',
                        ),
                    ],
                    [
                        'kind' => 'input',
                        'label' => 'Ngưỡng tươi dữ liệu sản phẩm',
                        'helperLines' => ['desktop' => 1, 'mobile' => 2],
                        'build' => static fn (): TextInput => SettingsFieldFactory::duration('seo_product_freshness_days', 'Ngưỡng tươi dữ liệu sản phẩm', 'ngày', 1, 90)
                            ->helperText('Số ngày trước khi bản ghi lịch sử giá cần được làm mới lại. Mặc định: 7 ngày.'),
                    ],
                    [
                        'kind' => 'input',
                        'label' => 'Số sản phẩm đồng bộ mỗi lượt',
                        'helperLines' => ['desktop' => 1, 'mobile' => 2],
                        'build' => static fn (): TextInput => SettingsFieldFactory::count('seo_product_sync_limit', 'Số sản phẩm đồng bộ mỗi lượt', 'sản phẩm', 1, 100)
                            ->helperText('Giới hạn lượng sản phẩm cập nhật trong một lượt chạy để kiểm soát hạn mức API. Mặc định: 5.'),
                    ],
                    [
                        'kind' => 'input',
                        'label' => 'Chu kỳ chạy đồng bộ',
                        'helperLines' => ['desktop' => 1, 'mobile' => 2],
                        'build' => static fn (): TextInput => SettingsFieldFactory::duration('seo_product_sync_interval_hours', 'Chu kỳ chạy đồng bộ', 'giờ', 1, 48)
                            ->helperText('Khoảng cách giữa các lượt cập nhật lịch sử giá sản phẩm. Mặc định: 6 giờ.'),
                    ],
                ],
            ],
            [
                'heading' => 'Nguồn cấp RSS Bài viết',
                'description' => 'Tùy chỉnh tiêu đề, mô tả và số lượng bài viết hiển thị trong tệp /feed.xml.',
                'columns' => 2,
                'fields' => [
                    [
                        'kind' => 'input',
                        'label' => 'Tiêu đề nguồn cấp RSS',
                        'helperLines' => ['desktop' => 1, 'mobile' => 1],
                        'build' => static fn (): TextInput => TextInput::make('seo_rss_title')
                            ->label('Tiêu đề nguồn cấp RSS')
                            ->placeholder(AppSetting::DEFAULT_RSS_TITLE)
                            ->maxLength(180),
                    ],
                    [
                        'kind' => 'input',
                        'label' => 'Số bài viết trong RSS',
                        'helperLines' => ['desktop' => 1, 'mobile' => 1],
                        'build' => static fn (): TextInput => SettingsFieldFactory::count('seo_rss_limit', 'Số bài viết trong RSS', 'bài', 5, 100)
                            ->helperText('Mặc định: 30 bài mới nhất.'),
                    ],
                    [
                        'kind' => 'textarea',
                        'label' => 'Mô tả nguồn cấp RSS',
                        'helperLines' => ['desktop' => 1, 'mobile' => 1],
                        'rows' => 2,
                        'span' => 2,
                        'build' => static fn (): Textarea => Textarea::make('seo_rss_description')
                            ->label('Mô tả nguồn cấp RSS')
                            ->rows(2)
                            ->placeholder(AppSetting::DEFAULT_RSS_DESCRIPTION)
                            ->maxLength(400),
                    ],
                ],
            ],
        ];
    }

    /**
     * @return list<Section>
     */
    public static function analytics(): array
    {
        return AdminSettingsLayout::sections(self::analyticsLayout());
    }

    public static function analyticsLoadingRegion(): AdminLoadingRegion
    {
        return AdminSettingsLayout::loadingRegion(self::analyticsLayout());
    }

    /**
     * @return list<array{heading: string, description: string, columns: int, fields: list<array{kind: 'input'|'toggle', label: string, helperLines: array{desktop: int, mobile: int}, span?: int, build: Closure}>}>
     */
    private static function analyticsLayout(): array
    {
        return [
            [
                'heading' => 'Bộ đếm tăng trưởng nội bộ',
                'description' => 'Bộ đếm nhẹ lưu ngay trong cơ sở dữ liệu, không dùng cookie bên thứ ba, phục vụ trang Thống kê tăng trưởng.',
                'columns' => 1,
                'fields' => [
                    [
                        'kind' => 'toggle',
                        'label' => 'Bật bộ đếm lượt xem & lượt mở link nội bộ',
                        'helperLines' => ['desktop' => 2, 'mobile' => 2],
                        'build' => static fn (): Toggle => SettingsFieldFactory::featureToggle(
                            'internal_analytics_enabled',
                            'Bật bộ đếm lượt xem & lượt mở link nội bộ',
                            'Khi bật, hệ thống ghi nhận tổng lượt xem trang công khai và lượt bấm link affiliate theo từng ngày.',
                        ),
                    ],
                ],
            ],
            [
                'heading' => 'Google Analytics 4 (GA4)',
                'description' => 'Chỉ kích hoạt GA4 sau khi đã kiểm tra chính sách quyền riêng tư. Mã đo lường chỉ chạy khi khách hàng đồng ý trên thanh quyền riêng tư.',
                'columns' => 2,
                'fields' => [
                    [
                        'kind' => 'toggle',
                        'label' => 'Bật đo lường Google Analytics 4',
                        'helperLines' => ['desktop' => 1, 'mobile' => 2],
                        'build' => static fn (): Toggle => SettingsFieldFactory::featureToggle(
                            'ga4_enabled',
                            'Bật đo lường Google Analytics 4',
                            'Kích hoạt gắn thẻ GA4 trên các trang công khai khi người dùng cấp quyền.',
                        ),
                    ],
                    [
                        'kind' => 'toggle',
                        'label' => 'Dùng DNS-over-HTTPS khi gửi sự kiện GA4 phía server',
                        'helperLines' => ['desktop' => 2, 'mobile' => 2],
                        'build' => static fn (): Toggle => SettingsFieldFactory::featureToggle(
                            'ga4_dns_over_https',
                            'Dùng DNS-over-HTTPS khi gửi sự kiện GA4 phía server',
                            'Chỉ bật nếu môi trường máy chủ gặp lỗi phân giải DNS tới Google Analytics.',
                        ),
                    ],
                    [
                        'kind' => 'input',
                        'label' => 'GA4 Measurement ID',
                        'helperLines' => ['desktop' => 1, 'mobile' => 2],
                        'span' => 2,
                        'build' => static fn (): TextInput => TextInput::make('ga4_measurement_id')
                            ->label('GA4 Measurement ID')
                            ->placeholder('G-XXXXXXXXXX')
                            ->regex('/^(?:G-[A-Za-z0-9]+)?$/')
                            ->maxLength(32)
                            ->helperText('Định dạng G-XXXXXXXXXX lấy trong Google Analytics → Data Streams.'),
                    ],
                ],
            ],
            [
                'heading' => 'Đồng bộ báo cáo Google Search Console & GA4 về Admin',
                'description' => 'Kết nối đọc báo cáo thực tế về Trung tâm SEO (tệp JSON Service Account bảo mật nằm trên máy chủ, không lưu trong DB).',
                'columns' => 2,
                'fields' => [
                    [
                        'kind' => 'toggle',
                        'label' => 'Bật đồng bộ báo cáo Google API',
                        'helperLines' => ['desktop' => 2, 'mobile' => 2],
                        'span' => 2,
                        'build' => static fn (): Toggle => SettingsFieldFactory::featureToggle(
                            'seo_google_reporting_enabled',
                            'Bật đồng bộ báo cáo Google API',
                            'Cho phép lệnh nền kéo dữ liệu click, impression từ GSC và phiên organic từ GA4 về Trung tâm SEO.',
                        ),
                    ],
                    [
                        'kind' => 'input',
                        'label' => 'Google Search Console Property',
                        'helperLines' => ['desktop' => 2, 'mobile' => 3],
                        'build' => static fn (): TextInput => TextInput::make('seo_gsc_property')
                            ->label('Google Search Console Property')
                            ->placeholder('sc-domain:hoantienshopee.online')
                            ->maxLength(200)
                            ->helperText('Dùng dạng sc-domain:tenmien.com hoặc URL đầy đủ đã cấp quyền cho Service Account.'),
                    ],
                    [
                        'kind' => 'input',
                        'label' => 'GA4 Property ID (chỉ gồm chữ số)',
                        'helperLines' => ['desktop' => 3, 'mobile' => 3],
                        'build' => static fn (): TextInput => TextInput::make('seo_ga4_property_id')
                            ->label('GA4 Property ID (chỉ gồm chữ số)')
                            ->placeholder('123456789')
                            ->regex('/^\d*$/')
                            ->maxLength(32)
                            ->helperText('ID số của tài sản GA4 trong Admin → Property Settings (khác với Measurement ID G-...).'),
                    ],
                ],
            ],
        ];
    }

    /**
     * @param  Closure(string): string  $secretStatus
     * @param  Closure(string): list<Action>  $clearSecretActions
     * @param  Closure(): Action  $openRouterTestAction
     * @return list<Section>
     */
    public static function ai(
        Closure $secretStatus,
        Closure $clearSecretActions,
        Closure $openRouterTestAction,
    ): array {
        return AdminSettingsLayout::sections(
            self::aiLayout(),
            compact('secretStatus', 'clearSecretActions', 'openRouterTestAction'),
        );
    }

    public static function aiLoadingRegion(): AdminLoadingRegion
    {
        return AdminSettingsLayout::loadingRegion(self::aiLayout(), status: true);
    }

    /**
     * @return list<array{
     *     heading: string,
     *     description: string,
     *     columns: int,
     *     fields: list<array{
     *         kind: 'input'|'textarea'|'select',
     *         label: string,
     *         helperLines: array{desktop: int, mobile: int},
     *         rows?: int,
     *         span?: int,
     *         afterControl?: array{size: 'xs'|'sm'|'md', label: string, keyline: bool},
     *         build: Closure
     *     }>
     * }>
     */
    private static function aiLayout(): array
    {
        return [
            [
                'heading' => 'Kết nối AI viết bài nháp (OpenRouter)',
                'description' => 'Cấu hình tập trung khóa API OpenRouter, model văn bản, hạn mức sinh bài và câu lệnh hệ thống. Bài AI luôn ở trạng thái nháp và cần Admin duyệt trước khi xuất bản.',
                'columns' => 2,
                'fields' => [
                    [
                        'kind' => 'input',
                        'label' => 'OpenRouter API Key',
                        'helperLines' => ['desktop' => 2, 'mobile' => 3],
                        'afterControl' => ['size' => 'xs', 'label' => 'Kiểm tra key', 'keyline' => true],
                        'build' => static fn (array $bindings, string $label): TextInput => SettingsFieldFactory::secretKey('seo_openrouter_key', $label)
                            ->placeholder('sk-or-v1-…')
                            ->maxLength(512)
                            ->extraFieldWrapperAttributes(['class' => 'admin-credential-field'], merge: true)
                            ->afterContent([($bindings['openRouterTestAction'])(), ...($bindings['clearSecretActions'])('seo_openrouter_key')])
                            ->helperText(fn (): string => 'Mã hóa an toàn trong DB. Kiểm tra key vừa nhập, hoặc để trống để kiểm tra key đang dùng. Không lưu cấu hình hay tiêu token. '.($bindings['secretStatus'])('seo_openrouter_key')),
                    ],
                    [
                        'kind' => 'select',
                        'label' => 'Model văn bản sử dụng',
                        'helperLines' => ['desktop' => 1, 'mobile' => 1],
                        'build' => static fn (): Select => Select::make('seo_openrouter_model')
                            ->label('Model văn bản sử dụng')
                            ->searchable()
                            ->placeholder('Chọn model OpenRouter')
                            ->options(function (): array {
                                $options = [];
                                try {
                                    $options = app(OpenRouterSeo::class)->models();
                                } catch (Throwable) {
                                    $options = [];
                                }
                                $current = AppSetting::current()->effectiveOpenRouterModel();
                                if ($current !== '' && ! isset($options[$current])) {
                                    $options[$current] = $current.' · Đã lưu';
                                }

                                return $options;
                            })
                            ->helperText('Chỉ liệt kê các model sinh văn bản hợp lệ từ OpenRouter.'),
                    ],
                    [
                        'kind' => 'input',
                        'label' => 'Giới hạn tạo bài nháp mỗi 24 giờ',
                        'helperLines' => ['desktop' => 1, 'mobile' => 2],
                        'build' => static fn (): TextInput => SettingsFieldFactory::count('seo_openrouter_daily_limit', 'Giới hạn tạo bài nháp mỗi 24 giờ', 'bài / ngày', 1, 50)
                            ->helperText('Ngăn phát sinh chi phí AI ngoài kiểm soát. Mặc định: 5 bài / 24 giờ.'),
                    ],
                    [
                        'kind' => 'input',
                        'label' => 'Giới hạn độ dài đầu ra tối đa',
                        'helperLines' => ['desktop' => 1, 'mobile' => 2],
                        'build' => static fn (): TextInput => SettingsFieldFactory::count('seo_openrouter_max_tokens', 'Giới hạn độ dài đầu ra tối đa', 'tokens', 800, 8000)
                            ->helperText('Độ dài tối đa của mỗi bài nháp AI (mặc định: 3.000 tokens).'),
                    ],
                    [
                        'kind' => 'textarea',
                        'label' => 'Chỉ dẫn hệ thống cho AI (System Prompt — tùy chọn)',
                        'helperLines' => ['desktop' => 2, 'mobile' => 3],
                        'rows' => 6,
                        'span' => 2,
                        'build' => static fn (): Textarea => Textarea::make('seo_openrouter_system_prompt')
                            ->label('Chỉ dẫn hệ thống cho AI (System Prompt — tùy chọn)')
                            ->rows(6)
                            ->maxLength(4000)
                            ->helperText('Để trống để dùng chỉ dẫn chuẩn tiếng Việt của hệ thống. Hỗ trợ biến {brand}. Tùy chỉnh văn phong và quy tắc viết bài. Biến {brand} sẽ tự thay bằng tên website SEO hiện tại.'),
                    ],
                ],
            ],
        ];
    }
}
