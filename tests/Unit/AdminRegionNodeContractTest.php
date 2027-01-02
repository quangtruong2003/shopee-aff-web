<?php

namespace Tests\Unit;

use App\Filament\Support\AdminLoadingRegion;
use App\Filament\Support\AdminRegionNode;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AdminRegionNodeContractTest extends TestCase
{
    public function test_static_root_tracks_and_helper_literal_use_bounded_layout_only_transport(): void
    {
        $node = AdminRegionNode::grid(
            columns: ['default' => 1, 'sm' => 2, 'lg' => 3],
            children: [AdminRegionNode::section(
                heading: 'Static section',
                description: 'Static explanation',
                columns: ['default' => 1, 'lg' => 2],
                children: [AdminRegionNode::field('input', 'Static label', ['default' => 'full'], 'Literal u<id>.')],
            )],
            variant: 'schema-root',
        );
        $region = AdminLoadingRegion::schema('create', [$node]);
        $payload = json_decode(base64_decode($region->navigationAttributes()['data-admin-loading-region'], strict: true), true, flags: JSON_THROW_ON_ERROR);

        self::assertSame(['v', 'kind', 'purpose', 'nodes'], array_keys($payload));
        self::assertSame('create', $payload['purpose']);
        self::assertSame(['default' => 1, 'sm' => 2, 'lg' => 3], $payload['nodes'][0]['columns']);
        $field = $payload['nodes'][0]['children'][0]['children'][0];
        self::assertSame('field', $field['kind']);
        self::assertSame('input', $field['type']);
        self::assertSame(['default' => 'full'], $field['span']);
        self::assertSame('Literal u<id>.', $field['helper']);
        self::assertSame($region->navigationAttributes()['data-admin-loading-region'], $region->slotAttributes()['data-admin-loading-slot']);
    }

    /** @return array<string, array{string}> */
    public static function invalidSchemas(): array
    {
        return array_combine(
            ['variant', 'breakpoint', 'columns', 'span', 'field-kind', 'markup', 'conditional', 'purpose', 'root', 'depth', 'budget', 'table-owner', 'density'],
            array_map(static fn (string $value): array => [$value], ['variant', 'breakpoint', 'columns', 'span', 'field-kind', 'markup', 'conditional', 'purpose', 'root', 'depth', 'budget', 'table-owner', 'density']),
        );
    }

    #[DataProvider('invalidSchemas')]
    public function test_unknown_layout_values_or_excess_geometry_fail_closed(string $case): void
    {
        $leaf = static fn (): AdminRegionNode => AdminRegionNode::field('input', 'Safe static field');
        $root = static fn (array $children): AdminRegionNode => AdminRegionNode::grid(['default' => 1], $children, variant: 'schema-root');

        $this->expectException(InvalidArgumentException::class);
        switch ($case) {
            case 'variant':
                AdminRegionNode::grid(['default' => 1], [$leaf()], variant: 'arbitrary-css-class');
                break;
            case 'breakpoint':
                AdminRegionNode::grid(['default' => 1, 'sm onclick' => 2], [$leaf()]);
                break;
            case 'columns':
                AdminRegionNode::grid(['default' => 13], [$leaf()]);
                break;
            case 'span':
                AdminRegionNode::field('input', 'Safe', ['lg' => 'hidden']);
                break;
            case 'field-kind':
                AdminRegionNode::field('password', 'Hidden credential');
                break;
            case 'markup':
                AdminRegionNode::field('input', 'Safe', helper: 'Literal u<id><img src=x>.');
                break;
            case 'conditional':
                AdminRegionNode::section('Collapsed', null, ['default' => 1], [$leaf()], variant: 'collapsed-section');
                break;
            case 'purpose':
                AdminLoadingRegion::schema('detail', [$root([$leaf()])]);
                break;
            case 'root':
                AdminLoadingRegion::schema('edit', [$leaf()]);
                break;
            case 'depth':
                $nested = $leaf();
                for ($i = 0; $i < 7; $i++) {
                    $nested = AdminRegionNode::grid(['default' => 1], [$nested]);
                }
                AdminLoadingRegion::schema('edit', [$root([$nested])]);
                break;
            case 'budget':
                $groups = [];
                for ($i = 0; $i < 4; $i++) {
                    $groups[] = AdminRegionNode::grid(['default' => 1], array_fill(0, 24, $leaf()));
                }
                AdminLoadingRegion::schema('edit', [$root($groups)]);
                break;
            case 'table-owner':
                AdminLoadingRegion::table([['width' => 'short', 'preferenceKey' => 'secret']], preferencesKey: 'wallet-transactions');
                break;
            case 'density':
                AdminLoadingRegion::table([['width' => 'short']], densityFamily: 'arbitrary-css-class');
                break;
        }
    }
}
