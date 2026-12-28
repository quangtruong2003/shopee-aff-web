<?php

namespace App\Filament\Support;

use Filament\Forms\Components\TextInput;

class MoneyInput extends TextInput
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->type('text')
            ->stripCharacters(['.', ','])
            ->afterStateHydrated(static function (self $component): void {
                $state = $component->getRawState();

                if (is_int($state) || (is_string($state) && preg_match('/^-?\d+$/', $state) === 1)) {
                    $component->rawState(number_format((int) $state, 0, ',', '.'));
                }
            })
            ->extraInputAttributes(['data-vn-money' => 'true']);
    }
}
