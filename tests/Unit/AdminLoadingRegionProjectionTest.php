<?php

namespace Tests\Unit;

use App\Filament\Pages\Settings\Schemas\IntegrationsSettingsSchema;
use App\Filament\Pages\Settings\Schemas\WebsiteSettingsSchema;
use App\Filament\Resources\WalletTransactions\Tables\WalletTransactionsTable;
use App\Filament\Resources\Withdrawals\Tables\WithdrawalsTable;
use PHPUnit\Framework\TestCase;

final class AdminLoadingRegionProjectionTest extends TestCase
{
    public function test_withdrawal_geometry_can_be_built_without_mounting_a_destination_or_its_badge_queries(): void
    {
        // Deliberately no Laravel application or DB. Factories, risk callbacks,
        // Search and counts belong only to the real authorized route.
        $region = WithdrawalsTable::loadingRegion();
        $encoded = $region->navigationAttributes()['data-admin-loading-region'];
        $payload = json_decode(base64_decode($encoded, strict: true), true, flags: JSON_THROW_ON_ERROR);

        self::assertSame(['v', 'kind', 'columns', 'tabs', 'tabLabels', 'tabBadges', 'afterActions', 'toolbar', 'preferencesKey', 'densityFamily'], array_keys($payload));
        self::assertSame(2, $payload['v']);
        self::assertSame('table', $payload['kind']);
        self::assertCount(10, $payload['columns']);
        self::assertSame('withdrawals', $payload['preferencesKey']);
        self::assertSame('finance', $payload['densityFamily']);
        self::assertSame([null, null, null, null, null, null, null, 'fee_vnd', null, 'processed_at'], array_column($payload['columns'], 'preferenceKey'));
        self::assertSame([false, false, false, false, false, false, false, true, false, true], array_column($payload['columns'], 'hiddenByDefault'));
        self::assertSame(['start', 'end', 'end', 'start', 'start', 'start', 'start', 'end', 'start', 'start'], array_column($payload['columns'], 'align'));
        self::assertSame([null, null, null, null, 9, 8.6, 10.5, null, null, null], array_column($payload['columns'], 'minRem'));
        self::assertSame(['medium', 'long', 'long', 'short'], $payload['tabs']);
        self::assertSame(['Chờ duyệt', 'Đã chuyển khoản', 'Đã từ chối', 'Tất cả'], $payload['tabLabels']);
        self::assertSame([], $payload['tabBadges']);
        self::assertTrue($payload['afterActions']);
        self::assertSame(['long', 'control', 'control'], $payload['toolbar']);
        self::assertSame(['Mã CK', 'Số tiền rút', 'Thực chuyển', 'Trạng thái', 'Cảnh báo rủi ro', 'Thành viên', 'Ngân hàng thụ hưởng', 'Phí', 'Ngày tạo', 'Ngày xử lý'], array_column($payload['columns'], 'label'));
        self::assertSame([false, true, true, false, false, false, false, false, true, false], array_column($payload['columns'], 'sortable'));
        // Only the bank has an unconditional secondary native description.
        // Risk disclosures and priority-member badges require record data.
        self::assertSame(['copy', 'text', 'text', 'badge', 'badge', 'text', 'lines', 'text', 'text', 'text'], array_column($payload['columns'], 'variant'));

        foreach ($payload['columns'] as $column) {
            self::assertSame(['width', 'align', 'minRem', 'label', 'sortable', 'variant', 'preferenceKey', 'hiddenByDefault'], array_keys($column));
        }
    }

    public function test_wallet_ledger_projects_only_static_tracks_from_actual_shared_definitions(): void
    {
        $region = WalletTransactionsTable::loadingRegion();
        $encoded = $region->navigationAttributes()['data-admin-loading-region'];
        $payload = json_decode(base64_decode($encoded, strict: true), true, flags: JSON_THROW_ON_ERROR);

        self::assertSame(['v', 'kind', 'columns', 'tabs', 'tabLabels', 'tabBadges', 'afterActions', 'toolbar', 'preferencesKey', 'densityFamily'], array_keys($payload));
        self::assertSame('table', $payload['kind']);
        self::assertSame('wallet-transactions', $payload['preferencesKey']);
        self::assertSame('finance', $payload['densityFamily']);
        self::assertCount(10, $payload['columns']);
        self::assertSame(['#', 'Thời gian', 'Thành viên', 'Nghiệp vụ', 'Loại ví', 'Biến động', 'Trước GD', 'Sau GD', 'Ghi chú', 'Thực hiện bởi'], array_column($payload['columns'], 'label'));
        self::assertSame([null, null, null, null, null, null, 'balance_before', null, null, 'creator.name'], array_column($payload['columns'], 'preferenceKey'));
        self::assertSame([false, false, false, false, false, false, true, false, false, true], array_column($payload['columns'], 'hiddenByDefault'));
        self::assertSame(['text', 'text', 'text', 'badge', 'badge', 'text', 'text', 'text', 'text', 'text'], array_column($payload['columns'], 'variant'));
        self::assertSame([true, true, false, false, false, true, false, true, false, false], array_column($payload['columns'], 'sortable'));
        self::assertSame(['start', 'start', 'start', 'start', 'start', 'end', 'end', 'end', 'start', 'start'], array_column($payload['columns'], 'align'));
        self::assertSame([], $payload['tabs']);
        self::assertSame([], $payload['tabLabels']);
        self::assertSame([], $payload['tabBadges']);
        self::assertSame(['long', 'control', 'control'], $payload['toolbar']);
        self::assertTrue($payload['afterActions']);
        self::assertSame($region->navigationAttributes()['data-admin-loading-region'], $region->slotAttributes()['data-admin-loading-slot']);
    }

    public function test_google_projects_neutral_layout_without_secret_state_or_conditional_clear_action(): void
    {
        $region = IntegrationsSettingsSchema::googleLoadingRegion();
        $encoded = $region->navigationAttributes()['data-admin-loading-region'];
        $payload = json_decode(base64_decode($encoded, strict: true), true, flags: JSON_THROW_ON_ERROR);

        self::assertSame('settings', $payload['kind']);
        self::assertTrue($payload['status']);
        self::assertNull($payload['headerActionLabel']);
        self::assertCount(1, $payload['sections']);
        $section = $payload['sections'][0];
        self::assertSame('Đăng nhập Google OAuth (tùy chọn)', $section['heading']);
        self::assertSame(2, $section['columns']);
        self::assertSame(['Google Client ID', 'Google Client Secret', 'Authorized Redirect URI (tùy chọn)'], array_column($section['fields'], 'label'));
        self::assertSame(['input', 'input', 'input'], array_column($section['fields'], 'kind'));
        self::assertSame([1, 1, 2], array_column($section['fields'], 'span'));
        self::assertSame([['desktop' => 2, 'mobile' => 3], ['desktop' => 1, 'mobile' => 2], ['desktop' => 1, 'mobile' => 3]], array_column($section['fields'], 'helperLines'));
        self::assertSame([null, null, null], array_column($section['fields'], 'afterControl'));
        self::assertSame([null, null, null], array_column($section['fields'], 'controlLabels'));
        self::assertSame($region->navigationAttributes()['data-admin-loading-region'], $region->slotAttributes()['data-admin-loading-slot']);
    }

    public function test_telegram_geometry_does_not_boot_settings_or_create_live_fields_and_actions(): void
    {
        // The ready bindings have no defaults; the skeleton must still be
        // constructible in a process with no app, session or authentication.
        $region = IntegrationsSettingsSchema::telegramLoadingRegion();
        $encoded = $region->navigationAttributes()['data-admin-loading-region'];
        $payload = json_decode(base64_decode($encoded, strict: true), true, flags: JSON_THROW_ON_ERROR);

        self::assertSame(['v', 'kind', 'status', 'headerActionLabel', 'sections'], array_keys($payload));
        self::assertSame('settings', $payload['kind']);
        self::assertTrue($payload['status']);
        self::assertSame(IntegrationsSettingsSchema::TELEGRAM_HEADER_ACTION_LABEL, $payload['headerActionLabel']);
        self::assertSame([2, 2, 2], array_column($payload['sections'], 'columns'));
        self::assertSame(['Kết nối Bot Telegram', 'Webhook Telegram', 'Thông báo tự động & Liên kết tài khoản Telegram'], array_column($payload['sections'], 'heading'));
        self::assertSame(['Telegram Bot Token', 'Username Bot Telegram', null], array_column($payload['sections'][0]['fields'], 'label'));
        self::assertSame(['desktop' => 2, 'mobile' => 2], $payload['sections'][0]['fields'][0]['helperLines']);
        self::assertSame(['desktop' => 2, 'mobile' => 2], $payload['sections'][0]['fields'][1]['helperLines']);
        self::assertSame(['desktop' => 2, 'mobile' => 3], $payload['sections'][1]['fields'][1]['helperLines']);
        self::assertSame('Kiểm tra & Menu lệnh', $payload['sections'][0]['fields'][2]['controlTitle']);
        self::assertSame(['Kiểm tra Bot & Lấy Username', 'Đồng bộ Menu lệnh'], $payload['sections'][0]['fields'][2]['controlLabels']);
        self::assertSame('Quản lý Webhook', $payload['sections'][1]['fields'][2]['controlTitle']);
        self::assertSame(['Đăng ký Webhook (đã lưu)', 'Trạng thái Webhook', 'Xóa Webhook (Polling)'], $payload['sections'][1]['fields'][2]['controlLabels']);
        self::assertSame(4, $payload['sections'][2]['fields'][4]['rows']);
        self::assertSame(['long', 'medium'], $payload['sections'][0]['fields'][2]['controlWidths']);
        self::assertSame(['long', 'medium', 'long'], $payload['sections'][1]['fields'][2]['controlWidths']);
        self::assertSame('sm', $payload['sections'][0]['fields'][2]['controlSize']);
        self::assertSame('sm', $payload['sections'][1]['fields'][2]['controlSize']);
        self::assertSame([false, false], $payload['sections'][0]['fields'][2]['controlKeylines']);
        self::assertSame([true, false, true], $payload['sections'][1]['fields'][2]['controlKeylines']);
        $afterControls = array_map(static fn (array $section): array => array_column($section['fields'], 'afterControl'), $payload['sections']);
        // Only Generate has a stable native after-content slot. API and
        // secret-state-dependent actions never appear in navigation metadata.
        self::assertSame([
            [null, null, null],
            [IntegrationsSettingsSchema::TELEGRAM_WEBHOOK_GENERATE_CONTROL, null, null],
            [null, null, null, null, null],
        ], $afterControls);
        self::assertSame(['size' => 'xs', 'label' => 'Tạo mã', 'keyline' => true], $afterControls[1][0]);
        $shapes = array_map(
            static fn (array $section): array => array_map(
                static fn (array $field): array => ['kind' => $field['kind'], 'span' => $field['span']],
                $section['fields'],
            ),
            $payload['sections'],
        );
        self::assertSame([
            [['kind' => 'input', 'span' => 1], ['kind' => 'input', 'span' => 1], ['kind' => 'controls', 'span' => 2]],
            [['kind' => 'input', 'span' => 1], ['kind' => 'input', 'span' => 1], ['kind' => 'controls', 'span' => 2]],
            [
                ['kind' => 'input', 'span' => 1],
                ['kind' => 'toggle', 'span' => 1],
                ['kind' => 'toggle', 'span' => 1],
                ['kind' => 'toggle', 'span' => 1],
                ['kind' => 'textarea', 'span' => 2],
            ],
        ], $shapes);
        self::assertSame($region->navigationAttributes()['data-admin-loading-region'], $region->slotAttributes()['data-admin-loading-slot']);
    }

    public function test_general_settings_geometry_comes_from_the_live_form_declarations_without_an_app(): void
    {
        $encoded = WebsiteSettingsSchema::generalLoadingRegion()->navigationAttributes()['data-admin-loading-region'];
        $payload = json_decode(base64_decode($encoded, strict: true), true, flags: JSON_THROW_ON_ERROR);

        self::assertSame(['v', 'kind', 'status', 'headerActionLabel', 'sections'], array_keys($payload));
        self::assertSame('settings', $payload['kind']);
        self::assertFalse($payload['status']);
        self::assertNull($payload['headerActionLabel']);
        self::assertSame([2, 2], array_column($payload['sections'], 'columns'));
        self::assertSame(['Thương hiệu & Nhận diện', 'Liên hệ & Đơn vị vận hành'], array_column($payload['sections'], 'heading'));
        self::assertSame(['Tên thương hiệu', 'Nhãn khu vực quản trị', 'Khẩu hiệu (Slogan)', 'Tên website cho SEO & Chia sẻ mạng xã hội', 'Màu nhấn chủ đạo (Trang công khai)', 'URL ảnh Logo tùy chỉnh (tùy chọn)', 'URL biểu tượng Favicon (tùy chọn)'], array_column($payload['sections'][0]['fields'], 'label'));
        self::assertSame([2, 2, 2, 2, 4, 2, 2], array_map(static fn (array $field): int => $field['helperLines']['mobile'], $payload['sections'][0]['fields']));
        self::assertSame([2, 2, 2, 2, 1], array_map(static fn (array $field): int => $field['helperLines']['mobile'], $payload['sections'][1]['fields']));
        self::assertSame([1, 1, 2, 1, 1, 1, 1], array_column($payload['sections'][0]['fields'], 'span'));
        self::assertSame([2, 1, 1, 1, 1], array_column($payload['sections'][1]['fields'], 'span'));
    }
}
