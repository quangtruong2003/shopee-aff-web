<?php

namespace App\Filament\Resources\Articles\Schemas;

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

    private static function editorContextData(?Article $record, bool $returnOnly = false): array
    {
        return [
            'statusLabels' => self::STATUS_OPTIONS,
            'savedStatus' => $record?->status,
            'savedReviewed' => $record?->reviewed,
            'returnOnly' => $returnOnly,
        ];
    }

    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            View::make('filament.partials.article-editor-context')
                ->viewData(fn (?Article $record): array => self::editorContextData($record))
                ->columnSpanFull(),

            Section::make('Nội dung bài viết')
                ->id('article-content')
                ->extraAttributes(['tabindex' => '-1', 'class' => 'admin-article-anchor'])
                ->description('Soạn thảo nội dung hướng dẫn, chia sẻ kinh nghiệm săn deal và hoàn tiền bằng định dạng Markdown.')
                ->columns(2)
                ->schema([
                    TextInput::make('title')
                        ->label('Tiêu đề bài viết')
                        ->required()
                        ->maxLength(180)
                        ->live(onBlur: true)
                        ->afterStateUpdated(function (string $operation, ?string $state, Set $set, Get $get): void {
                            if ($operation === 'create' && blank($get('slug')) && filled($state)) {
                                $set('slug', Str::slug($state));
                            }
                        }),

                    TextInput::make('slug')
                        ->label('Đường dẫn (slug)')
                        ->required()
                        ->maxLength(180)
                        ->regex('/^[a-z0-9]+(?:-[a-z0-9]+)*$/D')
                        ->unique(ignoreRecord: true)
                        ->disabledOn('edit')
                        ->helperText('Tự tạo từ tiêu đề khi thêm mới. Cố định sau khi tạo để không làm hỏng liên kết SEO.'),

                    Select::make('article_category_id')
                        ->label('Danh mục')
                        ->relationship('category', 'name')
                        ->searchable()
                        ->preload()
                        ->placeholder('Chọn danh mục'),

                    TextInput::make('author_name')
                        ->label('Tên tác giả công khai')
                        ->helperText('Để trống để dùng tên tác giả mặc định trong Cài đặt.')
                        ->maxLength(120),

                    Textarea::make('summary')
                        ->label('Tóm tắt ngắn')
                        ->helperText('Hiển thị ở danh sách bài viết và phần mở đầu.')
                        ->rows(3)
                        ->required()
                        ->maxLength(1000)
                        ->columnSpanFull(),

                    Textarea::make('body')
                        ->label('Nội dung Markdown')
                        ->required()
                        ->rows(18)
                        ->maxLength(100000)
                        ->columnSpanFull()
                        ->helperText('Hỗ trợ cú pháp Markdown (tiêu đề ##, danh sách, bảng). HTML thô sẽ tự động bị loại bỏ khi hiển thị.'),
                ]),

            Section::make('Xuất bản & Kiểm duyệt')
                ->id('article-publication')
                ->extraAttributes(['tabindex' => '-1', 'class' => 'admin-article-anchor'])
                ->description('Bài viết chỉ hiển thị công khai khi đã chọn trạng thái Xuất bản/Lên lịch, có thời gian xuất bản và được đánh dấu đã kiểm duyệt.')
                ->columns(2)
                ->schema([
                    Select::make('status')
                        ->label('Trạng thái')
                        ->required()
                        ->default('draft')
                        ->live()
                        ->options(self::STATUS_OPTIONS),

                    DateTimePicker::make('published_at')
                        ->label('Thời gian xuất bản')
                        ->required(fn (Get $get): bool => in_array($get('status'), ['published', 'scheduled'], true)),

                    Toggle::make('reviewed')
                        ->label('Đã xác minh và duyệt nội dung')
                        ->default(false)
                        ->inline(false)
                        ->helperText('Khi chỉnh sửa nội dung bài đã duyệt, hệ thống tự thu hồi trạng thái duyệt để đảm bảo kiểm tra lại trước khi công khai.')
                        ->columnSpanFull(),

                    View::make('filament.partials.article-editor-context')
                        ->viewData(fn (?Article $record): array => self::editorContextData($record, true))
                        ->columnSpanFull(),
                ]),

            Section::make('Tối ưu SEO')
                ->description('Tùy chọn ghi đè tiêu đề và mô tả hiển thị trên Google Search. Để trống sẽ tự lấy theo tiêu đề và tóm tắt bài viết.')
                ->columns(1)
                ->schema([
                    TextInput::make('seo_title')
                        ->label('Tiêu đề SEO (tùy chọn)')
                        ->maxLength(120)
                        ->live(debounce: 400)
                        ->helperText(fn (?string $state): string => 'Khuyến nghị 50–60 ký tự (hiện tại: '.mb_strlen((string) $state).'/120 ký tự).'),

                    Textarea::make('seo_description')
                        ->label('Mô tả SEO (tùy chọn)')
                        ->rows(3)
                        ->maxLength(300)
                        ->live(debounce: 400)
                        ->helperText(fn (?string $state): string => 'Khuyến nghị 120–160 ký tự để hiển thị đầy đủ trên Google (hiện tại: '.mb_strlen((string) $state).'/300 ký tự).'),
                ]),
        ]);
    }
}
