<?php

namespace App\Filament\Auth;

use Filament\Forms\Components\TextInput;

class AdminStepUp
{
    public static function passwordField(): TextInput
    {
        return TextInput::make('confirmation_password')
            ->label('Mật khẩu quản trị hiện tại')
            ->password()
            ->autocomplete('current-password')
            ->maxLength(4096)
            ->required()
            ->rule('current_password:admin')
            ->dehydrated(false);
    }
}
