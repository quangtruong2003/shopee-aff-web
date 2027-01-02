<?php

namespace App\Filament\Resources\Articles\Schemas;

use App\Filament\Support\AdminLoadingRegion;
use App\Filament\Support\AdminResourceLayout;
use App\Filament\Support\AdminResourceLayoutNode as Node;
use App\Filament\Support\AdminResourceTracks as Tracks;
use App\Models\Article;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Illuminate\Support\Str;

class ArticleForm
{
    private const STATUS_OPTIONS = [
        'draft' => 'Bản nháp',
        'in_review' => 'Chờ duyệt',
        'scheduled' => 'Lên lịch',
        'published' => 'Xuất bản',
        'archived' => 'Lưu trữ',
    ];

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
                Node::readyOnly(
                    make: static fn (): View => View::make('filament.partials.article-editor-context')
                        ->viewData(fn (?Article $record): array => self::editorContextData($record)),
                    span: $full,
                ),
                Node::section(
                    heading: 'Nội dung bài viết',
                    description: 'Soạn thảo nội dung hướng dẫn, chia sẻ kinh nghiệm săn deal và hoàn tiền bằng định dạng Markdown.',
                    columns: Tracks::fixed(2),
                    configureReady: static fn (Section $section): Section => $section
                        ->id('article-content')
                        ->extraAttributes(['tabindex' => '-1', 'class' => 'admin-article-anchor']),
                    children: [
                        Node::field(
                            kind: 'input',
                            label: 'Tiêu đề bài viết',
                            make: static fn (string $label): TextInput => TextInput::make('title')
                                ->label($label)
                                ->required()
                                ->maxLength(180)
                                ->live(onBlur: true)
                                ->afterStateUpdated(function (string $operation, ?string $state, Set $set, Get $get): void {
                                    if ($operation === 'create' && blank($get('slug')) && filled($state)) {
                                        $set('slug', Str::slug($state));
                                    }
                                }),
                        ),
                        Node::field(
                            kind: 'input',
                            label: 'Đường dẫn (slug)',
                            helper: 'Tự tạo từ tiêu đề khi thêm mới. Cố định sau khi tạo để không làm hỏng liên kết SEO.',
                            make: static fn (string $label, ?string $helper): TextInput => TextInput::make('slug')
                                ->label($label)
                                ->required()
                                ->maxLength(180)
                                ->regex('/^[a-z0-9]+(?:-[a-z0-9]+)*$/D')
                                ->unique(ignoreRecord: true)
                                ->disabledOn('edit')
                                ->helperText($helper),
                        ),
                        Node::field(
                            kind: 'select',
                            label: 'Danh mục',
                            make: static fn (string $label): Select => Select::make('article_category_id')
                                ->label($label)
                                ->relationship('category', 'name')
                                ->searchable()
                                ->preload()
                                ->placeholder('Chọn danh mục'),
                        ),
                        Node::field(
                            kind: 'input',
                            label: 'Tên tác giả công khai',
                            helper: 'Để trống để dùng tên tác giả mặc định trong Cài đặt.',
                            make: static fn (string $label, ?string $helper): TextInput => TextInput::make('author_name')
                                ->label($label)
                                ->helperText($helper)
                                ->maxLength(120),
                        ),
                        Node::field(
                            kind: 'textarea',
                            label: 'Tóm tắt ngắn',
                            helper: 'Hiển thị ở danh sách bài viết và phần mở đầu.',
                            rows: 3,
                            span: $full,
                            make: static fn (string $label, ?string $helper, ?int $rows): Textarea => Textarea::make('summary')
                                ->label($label)
                                ->helperText($helper)
                                ->rows($rows)
                                ->required()
                                ->maxLength(1000),
                        ),
                        Node::field(
                            kind: 'textarea',
                            label: 'Nội dung Markdown',
                            helper: 'Hỗ trợ cú pháp Markdown (tiêu đề ##, danh sách, bảng). HTML thô sẽ tự động bị loại bỏ khi hiển thị.',
                            rows: 18,
                            span: $full,
                            make: static fn (string $label, ?string $helper, ?int $rows): Textarea => Textarea::make('body')
                                ->label($label)
                                ->required()
                                ->rows($rows)
                                ->maxLength(100000)
                                ->helperText($helper),
                        ),
                    ],
                ),
                Node::section(
                    heading: 'Xuất bản & Kiểm duyệt',
                    description: 'Bài viết chỉ hiển thị công khai khi đã chọn trạng thái Xuất bản/Lên lịch, có thời gian xuất bản và được đánh dấu đã kiểm duyệt.',
                    columns: Tracks::fixed(2),
                    configureReady: static fn (Section $section): Section => $section
                        ->id('article-publication')
                        ->extraAttributes(['tabindex' => '-1', 'class' => 'admin-article-anchor']),
                    children: [
                        Node::field(
                            kind: 'select',
                            label: 'Trạng thái',
                            make: static fn (string $label): Select => Select::make('status')
                                ->label($label)
                                ->required()
                                ->default('draft')
                                ->live()
                                ->options(self::STATUS_OPTIONS),
                        ),
                        Node::field(
                            kind: 'datetime',
                            label: 'Thời gian xuất bản',
                            make: static fn (string $label): DateTimePicker => DateTimePicker::make('published_at')
                                ->label($label)
                                ->required(fn (Get $get): bool => in_array($get('status'), ['published', 'scheduled'], true)),
                        ),
                        Node::field(
                            kind: 'toggle',
                            label: 'Đã xác minh và duyệt nội dung',
                            helper: 'Khi chỉnh sửa nội dung bài đã duyệt, hệ thống tự thu hồi trạng thái duyệt để đảm bảo kiểm tra lại trước khi công khai.',
                            span: $full,
                            make: static fn (string $label, ?string $helper): Toggle => Toggle::make('reviewed')
                                ->label($label)
                                ->default(false)
                                ->inline(false)
                                ->helperText($helper),
                        ),
                        Node::readyOnly(
                            make: static fn (): View => View::make('filament.partials.article-editor-context')
                                ->viewData(fn (?Article $record): array => self::editorContextData($record, true)),
                            span: $full,
                        ),
                    ],
                ),
                Node::section(
                    heading: 'Tối ưu SEO',
                    description: 'Tùy chọn ghi đè tiêu đề và mô tả hiển thị trên Google Search. Để trống sẽ tự lấy theo tiêu đề và tóm tắt bài viết.',
                    columns: Tracks::fixed(1),
                    children: [
                        Node::field(
                            kind: 'input',
                            label: 'Tiêu đề SEO (tùy chọn)',
                            helper: 'Khuyến nghị 50–60 ký tự (hiện tại: 0/120 ký tự).',
                            make: static fn (string $label): TextInput => TextInput::make('seo_title')
                                ->label($label)
                                ->maxLength(120)
                                ->live(debounce: 400)
                                ->helperText(fn (?string $state): string => 'Khuyến nghị 50–60 ký tự (hiện tại: '.mb_strlen((string) $state).'/120 ký tự).'),
                        ),
                        Node::field(
                            kind: 'textarea',
                            label: 'Mô tả SEO (tùy chọn)',
                            helper: 'Khuyến nghị 120–160 ký tự để hiển thị đầy đủ trên Google (hiện tại: 0/300 ký tự).',
                            rows: 3,
                            make: static fn (string $label, ?string $helper, ?int $rows): Textarea => Textarea::make('seo_description')
                                ->label($label)
                                ->rows($rows)
                                ->maxLength(300)
                                ->live(debounce: 400)
                                ->helperText(fn (?string $state): string => 'Khuyến nghị 120–160 ký tự để hiển thị đầy đủ trên Google (hiện tại: '.mb_strlen((string) $state).'/300 ký tự).'),
                        ),
                    ],
                ),
            ],
        );
    }

    /**
     * @return array<string, mixed>
     */
    private static function editorContextData(?Article $record, bool $returnOnly = false): array
    {
        return [
            'statusLabels' => self::STATUS_OPTIONS,
            'savedStatus' => $record?->status,
            'savedReviewed' => $record?->reviewed,
            'returnOnly' => $returnOnly,
        ];
    }
}
