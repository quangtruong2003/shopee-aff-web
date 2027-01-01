<?php

namespace Tests\Unit;

use App\Filament\Resources\AdminAuditLogs\Tables\AdminAuditLogsTable;
use PHPUnit\Framework\TestCase;

class AdminAuditEventPresentationTest extends TestCase
{
    public function test_recorded_actions_have_specific_descriptions_without_inventing_an_outcome(): void
    {
        $this->assertSame('Duyệt lệnh rút', AdminAuditLogsTable::actionLabel('withdrawal.approved'));
        $this->assertSame('Từ chối lệnh rút', AdminAuditLogsTable::actionLabel('withdrawal.rejected'));
        $this->assertSame('Điều chỉnh ví', AdminAuditLogsTable::actionLabel('wallet.adjusted'));
        $this->assertSame('Cập nhật cài đặt', AdminAuditLogsTable::actionLabel('settings.updated'));
        $this->assertSame('Gỡ đóng băng người giới thiệu', AdminAuditLogsTable::actionLabel('referral.referrer_unfrozen'));
        $this->assertSame('warning', AdminAuditLogsTable::actionColor('referral.referrer_frozen'));
        $this->assertSame('info', AdminAuditLogsTable::actionColor('referral.referrer_unfrozen'));
    }

    public function test_unknown_codes_are_not_interpreted_by_substring_or_prefix(): void
    {
        foreach (['v2.fixture.seeded', 'vendor.approved_unverified', 'withdrawal.approved.unknown', 'vendor.fraud_delete'] as $action) {
            $this->assertSame('Sự kiện chưa phân loại', AdminAuditLogsTable::actionLabel($action));
            $this->assertSame('gray', AdminAuditLogsTable::actionColor($action));
        }
    }
}
