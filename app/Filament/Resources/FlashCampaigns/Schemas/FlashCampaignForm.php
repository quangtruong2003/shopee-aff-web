<?php

namespace App\Filament\Resources\FlashCampaigns\Schemas;

use App\Filament\Auth\AdminStepUp;
use App\Filament\Support\AdminLoadingRegion;
use App\Filament\Support\AdminResourceLayout;
use App\Filament\Support\AdminResourceLayoutNode as Node;
use App\Filament\Support\AdminResourceTracks as Tracks;
use App\Filament\Support\MoneyInput;
use App\Models\AppSetting;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;

class FlashCampaignForm
{
    public static function configure(Schema $schema): Schema
    {
        return self::layout()->apply($schema);
    }

    public static function loadingRegion(string $purpose): AdminLoadingRegion
    {
        return self::layout()->loadingRegion($purpose);
    }

    private static function layout(): AdminResourceLayout
    {
        $full = Tracks::fixed('full');

        return new AdminResourceLayout(
            rootColumns: Tracks::fixed(2),
            children: [
                Node::section(
                    heading: 'Chiến dịch & phần thưởng',
                    description: null,
                    columns: Tracks::fixed(['md' => 2, 'xl' => 3]),
                    span: $full,
                    children: [
                        Node::field(
                            kind: 'input',
                            label: 'Tiêu đề chiến dịch',
                            make: static fn (string $label): TextInput => TextInput::make('title')
                                ->label($label)
                                ->placeholder('Giờ vàng 12.12')
                                ->required()
                                ->maxLength(140)
                                ->live(onBlur: true)
                                ->afterStateUpdated(function (string $operation, ?string $state, Set $set, Get $get): void {
                                    if ($operation === 'create' && blank($get('slug')) && filled($state)) {
                                        $set('slug', Str::limit(Str::slug($state), 64, ''));
                                    }
                                }),
                        ),
                        Node::field(
                            kind: 'input',
                            label: 'Mức cộng thêm yêu cầu',
                            helper: 'Nhập mức yêu cầu tối đa 30%. Trần hiện tại theo hoàn gốc và biên lợi nhuận tối thiểu.',
                            make: static fn (string $label): TextInput => TextInput::make('boost_percent')
                                ->label($label)
                                ->numeric()
                                ->integer()
                                ->minValue(1)
                                ->maxValue(30)
                                ->default(5)
                                ->live(onBlur: true)
                                ->suffix('%')
                                ->required()
                                ->helperText(function (Get $get): HtmlString|string {
                                    $settings = AppSetting::current();
                                    $maxBoost = $settings->effectiveMaxBuyerBoostPercent();
                                    $baseRate = (int) $settings->default_cashback_rate;
                                    $minMargin = $settings->effectiveMinPlatformMarginPercent();
                                    $effectiveLimit = $settings->flashBoostCeilingFromDefaultCashbackPercent();
                                    $value = is_numeric($get('boost_percent')) ? (int) $get('boost_percent') : 0;

                                    if ($value > $effectiveLimit) {
                                        return new HtmlString(
                                            '<span style="color: var(--shopee-warning-ink); font-weight: 600;">'
                                            ."Cảnh báo: Mức yêu cầu +{$value}% vượt trần hiện tại +{$effectiveLimit}%. Trần này tính theo mức hoàn gốc và biên lợi nhuận tối thiểu; tiền hoàn thực tế có thể thấp hơn."
                                            .'</span>'
                                        );
                                    }

                                    return "Nhập mức yêu cầu tối đa 30%. Trần hiện tại +{$effectiveLimit}% (trần hệ thống +{$maxBoost}%; hoàn gốc {$baseRate}%, biên tối thiểu {$minMargin}%). Mức áp dụng theo từng đơn có thể thấp hơn.";
                                }),
                        ),
                        Node::field(
                            kind: 'input',
                            label: 'Thưởng tối đa mỗi đơn',
                            make: static fn (string $label): TextInput => MoneyInput::make('max_bonus_per_order_vnd')
                                ->label($label)
                                ->numeric()
                                ->integer()
                                ->minValue(0)
                                ->maxValue(10_000_000)
                                ->default(50000)
                                ->suffix('đ')
                                ->required(),
                        ),
                        Node::field(
                            kind: 'input',
                            label: 'Giá trị đơn tối thiểu',
                            make: static fn (string $label): TextInput => MoneyInput::make('min_order_amount_vnd')
                                ->label($label)
                                ->numeric()
                                ->integer()
                                ->minValue(0)
                                ->maxValue(1_000_000_000)
                                ->default(0)
                                ->suffix('đ')
                                ->required(),
                        ),
                        Node::field(
                            kind: 'input',
                            label: 'Giới hạn số suất áp dụng',
                            helper: 'Để trống nếu không giới hạn số suất.',
                            make: static fn (string $label, ?string $helper): TextInput => TextInput::make('max_claims')
                                ->label($label)
                                ->numeric()
                                ->integer()
                                ->minValue(1)
                                ->maxValue(10_000_000)
                                ->helperText($helper),
                        ),
                        Node::field(
                            kind: 'input',
                            label: 'Ngân sách tối đa chiến dịch',
                            helper: 'Để trống để dùng ngân sách khuyến mãi chung.',
                            make: static fn (string $label, ?string $helper): TextInput => MoneyInput::make('budget_cap_vnd')
                                ->label($label)
                                ->numeric()
                                ->integer()
                                ->minValue(0)
                                ->maxValue(2_000_000_000)
                                ->suffix('đ')
                                ->helperText($helper),
                        ),
                    ],
                ),
                Node::section(
                    heading: 'Khung giờ áp dụng',
                    description: 'Chỉ cộng thưởng cho đơn đặt trong thời gian chiến dịch đang bật.',
                    columns: Tracks::fixed(2),
                    children: [
                        Node::field(
                            kind: 'datetime',
                            label: 'Bắt đầu',
                            make: static fn (string $label): DateTimePicker => DateTimePicker::make('starts_at')
                                ->label($label)
                                ->required(),
                        ),
                        Node::field(
                            kind: 'datetime',
                            label: 'Kết thúc',
                            make: static fn (string $label): DateTimePicker => DateTimePicker::make('ends_at')
                                ->label($label)
                                ->required()
                                ->after('starts_at'),
                        ),
                        Node::field(
                            kind: 'toggle',
                            label: 'Đang kích hoạt',
                            make: static fn (string $label): Toggle => Toggle::make('is_active')
                                ->label($label)
                                ->default(true)
                                ->inline(false),
                        ),
                    ],
                ),
                Node::section(
                    heading: 'Hiển thị trên trang săn deal',
                    description: 'Mã định danh và nội dung thành viên sẽ thấy.',
                    columns: Tracks::fixed(2),
                    children: [
                        Node::field(
                            kind: 'input',
                            label: 'Mã định danh (slug)',
                            helper: 'Tự tạo từ tiêu đề khi thêm mới.',
                            make: static fn (string $label, ?string $helper): TextInput => TextInput::make('slug')
                                ->label($label)
                                ->placeholder('flash-12-12-gio-vang')
                                ->required()
                                ->maxLength(64)
                                ->regex('/^[a-z0-9]+(?:-[a-z0-9]+)*$/D')
                                ->unique(ignoreRecord: true)
                                ->helperText($helper),
                        ),
                        Node::field(
                            kind: 'input',
                            label: 'Mô tả ngắn hiển thị dưới tiêu đề',
                            helper: 'Ví dụ: Đơn trong khung giờ vàng, tối đa 50.000đ/đơn.',
                            span: $full,
                            make: static fn (string $label, ?string $helper): TextInput => TextInput::make('subtitle')
                                ->label($label)
                                ->helperText($helper)
                                ->maxLength(255),
                        ),
                        Node::field(
                            kind: 'input',
                            label: 'Nhãn nổi bật',
                            make: static fn (string $label): TextInput => TextInput::make('badge_text')
                                ->label($label)
                                ->placeholder('GIỜ VÀNG')
                                ->maxLength(40),
                        ),
                        Node::field(
                            kind: 'input',
                            label: 'Ngành hàng mục tiêu (tùy chọn)',
                            helper: 'Để trống để áp dụng toàn sàn.',
                            make: static fn (string $label, ?string $helper): TextInput => TextInput::make('target_category')
                                ->label($label)
                                ->helperText($helper)
                                ->maxLength(80),
                        ),
                        Node::field(
                            kind: 'input',
                            label: 'Đường dẫn nút hành động (CTA URL)',
                            span: $full,
                            make: static fn (string $label): TextInput => TextInput::make('cta_url')
                                ->label($label)
                                ->placeholder('/san-deal')
                                ->maxLength(255),
                        ),
                    ],
                ),
                Node::readyOnly(
                    make: static fn () => AdminStepUp::operationalPasswordField(),
                    span: $full,
                ),
            ],
        );
    }
}
