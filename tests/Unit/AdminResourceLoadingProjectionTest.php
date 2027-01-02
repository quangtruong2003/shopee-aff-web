<?php

namespace Tests\Unit;

use App\Filament\Resources\AffiliateAccounts\Schemas\AffiliateAccountForm;
use App\Filament\Resources\ConvertedLinks\Schemas\ConvertedLinkInfolist;
use App\Filament\Support\AdminLoadingRegion;
use App\Filament\Support\AdminResourceLayout;
use App\Filament\Support\AdminResourceLayoutNode as Node;
use App\Filament\Support\AdminResourceTracks as Tracks;
use LogicException;
use PHPUnit\Framework\TestCase;

final class AdminResourceLoadingProjectionTest extends TestCase
{
    public function test_tracks_preserve_native_lazy_operation_and_scalar_span_semantics(): void
    {
        $columns = Tracks::forEdit(['lg' => 2], ['lg' => 3]);
        self::assertSame(['default' => 1, 'lg' => 2], $columns->projectedColumns('create'));
        self::assertSame(['default' => 1, 'lg' => 3], $columns->projectedColumns('edit'));
        $operationColumn = $columns->nativeColumnsValue()['lg'];
        self::assertSame(2, $operationColumn('create'));
        self::assertSame(3, $operationColumn('edit'));

        $span = Tracks::forEdit(['default' => 'full', 'lg' => 'full'], ['default' => 'full', 'lg' => 1]);
        self::assertSame(['default' => 'full', 'lg' => 'full'], $span->projectedSpan('create'));
        self::assertSame(['default' => 'full', 'lg' => 1], $span->projectedSpan('edit'));
        self::assertSame('full', $span->nativeValue()['default']);
        self::assertSame(1, ($span->nativeValue()['lg'])('edit'));

        self::assertSame(['default' => 1, 'lg' => 3], Tracks::fixed(3)->projectedColumns('create'));
        self::assertSame(['default' => 1, 'lg' => 3], Tracks::fixed(3)->projectedSpan('create'));
        self::assertSame(['default' => 'full'], Tracks::fixed('full')->projectedSpan('create'));
        self::assertSame(['default' => 1, 'sm' => 2, 'lg' => 3], Tracks::fixed(['sm' => 2, 'lg' => 3])->projectedColumns('detail'));
    }

    public function test_projection_never_executes_ready_factories_or_conditional_components(): void
    {
        // No Laravel TestCase, app, session, or DB. A single accidental native
        // build (including section configuration) must throw.
        $poison = static fn (): never => throw new LogicException('Ready factory was called when projecting geometry.');

        $layout = new AdminResourceLayout(
            rootColumns: Tracks::fixed(2),
            children: [
                Node::section(
                    heading: 'Source-owned heading',
                    description: 'Source-owned description',
                    columns: Tracks::fixed(2),
                    span: Tracks::fixed('full'),
                    configureReady: $poison,
                    children: [
                        Node::field(kind: 'input', label: 'Static field', make: $poison, helper: 'Literal u<id>.'),
                        Node::readyOnly(make: $poison),
                        Node::grid(
                            columns: Tracks::fixed(['default' => 1, 'lg' => 2]),
                            span: Tracks::fixed('full'),
                            children: [Node::field(kind: 'toggle', label: 'Static nested field', make: $poison)],
                        ),
                    ],
                ),
            ],
        );

        $payload = self::decode($layout->loadingRegion('edit'));
        self::assertSame('schema', $payload['kind']);
        self::assertSame('edit', $payload['purpose']);
        self::assertCount(1, $payload['nodes']);
        $root = $payload['nodes'][0];
        self::assertSame('schema-root', $root['variant']);
        self::assertSame(['default' => 1, 'lg' => 2], $root['columns']);
        $section = $root['children'][0];
        self::assertSame('section', $section['kind']);
        self::assertSame('Source-owned heading', $section['heading']);
        self::assertSame(['default' => 'full'], $section['span']);
        self::assertCount(2, $section['children']);
        self::assertSame('Static field', $section['children'][0]['label']);
        self::assertSame('Literal u<id>.', $section['children'][0]['helper']);
        self::assertSame('Static nested field', $section['children'][1]['children'][0]['label']);
    }

    public function test_affiliate_create_edit_structure_is_source_owned_without_sensitive_native_state(): void
    {
        $create = self::decode(AffiliateAccountForm::loadingRegion('create'));
        $edit = self::decode(AffiliateAccountForm::loadingRegion('edit'));
        self::assertSame('create', $create['purpose']);
        self::assertSame('edit', $edit['purpose']);
        [$createRoot] = $create['nodes'];
        [$editRoot] = $edit['nodes'];
        self::assertSame('schema-root', $createRoot['variant']);
        self::assertSame('affiliate-edit-root', $editRoot['variant']);
        self::assertSame(['default' => 1, 'lg' => 2], $createRoot['columns']);
        self::assertSame($createRoot['columns'], $editRoot['columns']);
        [$createAccount, $createSubId] = $createRoot['children'];
        [$editAccount, $editSubId] = $editRoot['children'];
        self::assertSame(['default' => 1, 'lg' => 2], $createAccount['columns']);
        self::assertSame(['default' => 1, 'lg' => 3], $editAccount['columns']);
        self::assertSame(['default' => 1, 'lg' => 1], $createAccount['span']);
        self::assertSame(['default' => 1, 'lg' => 'full'], $editAccount['span']);
        self::assertSame(['Tên gợi nhớ', 'Shopee Affiliate ID', 'Kích hoạt làm tài khoản mặc định'], array_column($createAccount['children'], 'label'));
        self::assertSame(array_column($createAccount['children'], 'label'), array_column($editAccount['children'], 'label'));
        self::assertSame('collapsed-section', $createSubId['variant']);
        self::assertSame([], $createSubId['children']);
        self::assertSame('affiliate-edit-section', $editSubId['variant']);
        self::assertCount(3, $editSubId['children']);
        self::assertStringContainsString('u<id>', $editSubId['children'][0]['helper']);
        $json = json_encode([$create, $edit], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        foreach (['17312345678', 'default_sub1', 'default_sub2', 'default_sub3', 'affiliate_id', 'is_active', 'password', 'Mật khẩu', 'Affiliate chính', 'VD: messenger'] as $disallowed) {
            self::assertStringNotContainsString($disallowed, $json);
        }
    }

    public function test_converted_link_structure_has_no_link_record_values_or_contextual_urls(): void
    {
        $region = ConvertedLinkInfolist::loadingRegion();
        $payload = self::decode($region);
        self::assertSame('detail', $payload['purpose']);
        self::assertSame('schema-root', $payload['nodes'][0]['variant']);
        $sections = $payload['nodes'][0]['children'];
        self::assertSame(['Tổng quan', 'Thông số Shopee', 'Đường dẫn'], array_column($sections, 'heading'));
        self::assertSame(['default' => 1, 'sm' => 2, 'lg' => 3], $sections[0]['columns']);
        self::assertSame(['default' => 'full'], $sections[0]['span']);
        self::assertSame(['default' => 1, 'lg' => 2], $sections[0]['children'][0]['columns']);
        self::assertSame(['Link rút gọn nội bộ (/go)', 'Link Affiliate hoàn tiền'], array_column($sections[0]['children'][0]['children'], 'label'));
        $json = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        foreach (['https://', 'short_code', 'affiliate_link', 'user.name', 'user_id', 'raw_input', 'ip_address', 'shortlink_provider', 'created_at', 'cashback_rate_snapshot'] as $disallowed) {
            self::assertStringNotContainsString($disallowed, $json);
        }
        self::assertSame($region->navigationAttributes()['data-admin-loading-region'], $region->slotAttributes()['data-admin-loading-slot']);
    }

    /** @return array<string,mixed> */
    private static function decode(AdminLoadingRegion $region): array
    {
        return json_decode(base64_decode($region->navigationAttributes()['data-admin-loading-region'], strict: true), true, flags: JSON_THROW_ON_ERROR);
    }
}
