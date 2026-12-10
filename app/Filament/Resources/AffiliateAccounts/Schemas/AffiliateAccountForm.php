<?php

namespace App\Filament\Resources\AffiliateAccounts\Schemas;

use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Schema;

class AffiliateAccountForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('name')
                    ->label('Tên tài khoản')
                    ->placeholder('Ví dụ: Tài khoản Shopee Aff chính')
                    ->required()
                    ->maxLength(255),
                TextInput::make('affiliate_id')
                    ->label('Shopee Affiliate ID')
                    ->placeholder('17312345678')
                    ->helperText('Chỉ gồm chữ số (5–20 số). Sai/thiếu sẽ không ghi nhận hoa hồng.')
                    ->required()
                    ->unique(ignoreRecord: true)
                    ->regex('/^\d{5,20}$/'),
                TextInput::make('default_sub1')
                    ->label('Mặc định sub1 (Publisher/KOL)')
                    ->regex('/^[a-zA-Z0-9_]*$/')
                    ->maxLength(64)
                    ->default(null),
                TextInput::make('default_sub2')
                    ->label('Mặc định sub2 (Campaign)')
                    ->regex('/^[a-zA-Z0-9_]*$/')
                    ->maxLength(64)
                    ->default(null),
                TextInput::make('default_sub3')
                    ->label('Mặc định sub3 (Source)')
                    ->helperText('Không dùng dấu "-" bên trong từng sub.')
                    ->regex('/^[a-zA-Z0-9_]*$/')
                    ->maxLength(64)
                    ->default('web'),
                Toggle::make('is_active')
                    ->label('Đang kích hoạt (dùng cho trang đổi link)')
                    ->helperText('Khi bật tài khoản này, các tài khoản khác sẽ tự động tắt.')
                    ->default(true),
            ]);
    }
}
