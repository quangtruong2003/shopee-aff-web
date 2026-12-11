<?php

namespace App\Filament\Resources\Articles\Schemas;

use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;

class ArticleForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('title')->label('Tiêu đề')->required()->maxLength(180),
            TextInput::make('slug')->label('Đường dẫn')->required()->maxLength(180)
                ->regex('/^[a-z0-9]+(?:-[a-z0-9]+)*$/D')->unique(ignoreRecord: true)
                ->disabledOn('edit')->helperText('Slug cố định sau khi tạo để tránh liên kết hỏng.'),
            Select::make('article_category_id')->label('Danh mục')->relationship('category', 'name')->searchable()->preload(),
            TextInput::make('author_name')->label('Tên tác giả công khai')->maxLength(120),
            Textarea::make('summary')->label('Tóm tắt')->required()->maxLength(1000)->columnSpanFull(),
            Textarea::make('body')->label('Nội dung Markdown')->required()->rows(20)->maxLength(100000)->columnSpanFull()
                ->helperText('HTML thô bị loại bỏ. Chỉ xuất bản nội dung đã được xác minh.'),
            Select::make('status')->label('Trạng thái')->required()->default('draft')->live()->options([
                'draft' => 'Bản nháp', 'in_review' => 'Chờ duyệt', 'scheduled' => 'Lên lịch', 'published' => 'Xuất bản', 'archived' => 'Lưu trữ',
            ]),
            Toggle::make('reviewed')->label('Đã xác minh và duyệt nội dung')->default(false)->helperText('Nếu sửa nội dung đã duyệt, hệ thống thu hồi duyệt. Lưu nội dung trước, sau đó kiểm tra và duyệt lại.'),
            DateTimePicker::make('published_at')->label('Thời gian xuất bản')
                ->required(fn (Get $get): bool => in_array($get('status'), ['published', 'scheduled'], true)),
            TextInput::make('seo_title')->label('SEO title (tùy chọn)')->maxLength(120),
            Textarea::make('seo_description')->label('SEO description (tùy chọn)')->maxLength(300)->columnSpanFull(),
        ]);
    }
}
