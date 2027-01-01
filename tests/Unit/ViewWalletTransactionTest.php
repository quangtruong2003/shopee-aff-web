<?php

namespace Tests\Unit;

use App\Filament\Resources\WalletTransactions\Pages\ViewWalletTransaction;
use App\Models\WalletTransaction;
use PHPUnit\Framework\TestCase;

class ViewWalletTransactionTest extends TestCase
{
    public function test_subheading_keeps_signed_and_zero_amounts_with_their_currency_unit(): void
    {
        foreach ([
            [WalletTransaction::TYPE_UNLOCK_TO_AVAILABLE, 255_000, "Cộng tiền hoàn khả dụng · 255.000\u{00A0}₫"],
            [WalletTransaction::TYPE_CLAWBACK_DEDUCT, -122_000, "Thu hồi tiền hoàn · -122.000\u{00A0}₫"],
            [WalletTransaction::TYPE_ADMIN_ADJUST, 0, "Điều chỉnh số dư · 0\u{00A0}₫"],
        ] as [$type, $amount, $expected]) {
            $record = new WalletTransaction(['type' => $type, 'amount_vnd' => $amount]);
            $page = new ViewWalletTransaction;
            $page->record = $record;

            $this->assertSame($expected, $page->getSubheading());
            $this->assertSame($amount, $record->amount_vnd);
            $this->assertFalse($record->exists);
        }
    }
}
