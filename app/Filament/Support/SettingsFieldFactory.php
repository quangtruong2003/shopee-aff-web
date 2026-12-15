<?php

namespace App\Filament\Support;

use App\Models\AppSetting;
use Closure;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;

class SettingsFieldFactory
{
    public static function secretKey(string $name, ?string $label = null): TextInput
    {
        return TextInput::make($name)
            ->label($label)
            ->password()
            ->trim()
            ->autocomplete('off')
            ->extraInputAttributes(['spellcheck' => 'false', 'autocapitalize' => 'off']);
    }

    public static function writeOnlySecretPlaceholder(string $field, string $emptyPlaceholder): Closure
    {
        return static function () use ($field, $emptyPlaceholder): string {
            $source = AppSetting::current()->secretSource($field);
            if ($source !== null && $source['db'] !== '') {
                return 'Đã cấu hình — để trống để giữ nguyên';
            }

            return $emptyPlaceholder;
        };
    }

    public static function moneyVnd(string $name, string $label, int $min = 0, ?int $max = null): TextInput
    {
        $field = TextInput::make($name)
            ->label($label)
            ->numeric()
            ->integer()
            ->minValue($min)
            ->suffix('VNĐ');

        if ($max !== null) {
            $field->maxValue($max);
        }

        return $field;
    }

    public static function percentage(string $name, string $label, int|float $min = 0, int|float $max = 100, bool $integer = true): TextInput
    {
        $field = TextInput::make($name)
            ->label($label)
            ->numeric()
            ->minValue($min)
            ->maxValue($max)
            ->suffix('%');

        if ($integer) {
            $field->integer();
        } else {
            $field->step('0.01');
        }

        return $field;
    }

    public static function duration(string $name, string $label, string $unit, int $min = 0, ?int $max = null): TextInput
    {
        $field = TextInput::make($name)
            ->label($label)
            ->numeric()
            ->integer()
            ->minValue($min)
            ->suffix($unit);

        if ($max !== null) {
            $field->maxValue($max);
        }

        return $field;
    }

    public static function count(string $name, string $label, string $unit, int $min = 1, ?int $max = null): TextInput
    {
        $field = TextInput::make($name)
            ->label($label)
            ->numeric()
            ->integer()
            ->minValue($min)
            ->suffix($unit);

        if ($max !== null) {
            $field->maxValue($max);
        }

        return $field;
    }

    public static function featureToggle(string $name, string $label, string|Closure|null $helperText = null): Toggle
    {
        $toggle = Toggle::make($name)
            ->label($label)
            ->inline(false);

        if ($helperText !== null) {
            $toggle->helperText($helperText);
        }

        return $toggle;
    }
}
