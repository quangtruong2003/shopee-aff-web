<?php

namespace App\Filament\Support;

use Closure;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Textarea;
use Filament\Infolists\Components\Entry;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use InvalidArgumentException;

/**
 * Co-locate native component construction and its pure geometry declaration.
 * The projection path must never invoke the ready factory, even indirectly.
 *
 * This is not a separate view or mockup. Filament's actual Section, Grid and
 * Field/Entry builders consume the exact same literal labels, responsive
 * tracks and spans that the core AdminRegionNode's codec validates.
 */
final readonly class AdminResourceLayoutNode
{
    /**
     * @param  Closure(): Component  $ready
     * @param  (Closure(string): AdminRegionNode)|null  $project
     */
    private function __construct(
        private Closure $ready,
        private ?Closure $project,
    ) {}

    /**
     * @param  list<self>  $children
     * @param  (Closure(Section): Section)|null  $configureReady
     */
    public static function section(
        string $heading,
        ?string $description,
        AdminResourceTracks $columns,
        array $children,
        ?AdminResourceTracks $span = null,
        ?Closure $configureReady = null,
        ?string $editVariant = null,
        bool $defaultCollapsedCreate = false,
        bool $defaultCollapsed = false,
        ?string $readyVariant = null,
    ): self {
        return new self(
            ready: static function () use ($heading, $description, $columns, $children, $span, $configureReady, $editVariant, $readyVariant): Section {
                $section = Section::make($heading);

                if ($description !== null) {
                    $section->description($description);
                }

                if ($readyVariant !== null) {
                    $attrs = self::readyVariantAttributes($readyVariant);
                    if ($attrs !== []) {
                        $section->extraAttributes($attrs, merge: true);
                    }
                    if (in_array($readyVariant, ['compact-section', 'member-wallet-section', 'member-bank-section', 'member-identity-section'], true)) {
                        $section->compact();
                    }
                }

                if ($editVariant !== null) {
                    $section->extraAttributes(
                        static fn (string $operation): array => $operation === 'edit' ? self::readyVariantAttributes($editVariant) : [],
                        merge: true,
                    );
                    if (in_array($editVariant, ['compact-section', 'member-wallet-section', 'member-bank-section', 'member-identity-section'], true)) {
                        $section->compact();
                    }
                }

                self::applySpan($section, $span);

                if ($configureReady !== null) {
                    // Real native configuration only, including genuine
                    // state-dependent collapsed/visible callbacks.
                    $section = $configureReady($section);
                }

                return $section->columns($columns->nativeColumnsValue())->schema(self::materialize($children));
            },
            project: static function (string $purpose) use ($heading, $description, $columns, $children, $span, $editVariant, $readyVariant, $defaultCollapsedCreate, $defaultCollapsed): AdminRegionNode {
                $headerOnly = $defaultCollapsed || ($purpose === 'create' && $defaultCollapsedCreate);
                $variant = $headerOnly ? 'collapsed-section' : ($purpose === 'edit' && $editVariant !== null ? $editVariant : $readyVariant);

                return AdminRegionNode::section(
                    heading: $heading,
                    description: $description,
                    columns: $columns->projectedColumns($purpose),
                    children: $headerOnly ? [] : self::projectChildren($children, $purpose),
                    span: $span?->projectedSpan($purpose) ?? [],
                    variant: $variant,
                );
            },
        );
    }

    /** @param list<self> $children */
    public static function grid(
        AdminResourceTracks $columns,
        array $children,
        ?AdminResourceTracks $span = null,
    ): self {
        return new self(
            ready: static function () use ($columns, $children, $span): Grid {
                $grid = Grid::make($columns->nativeColumnsValue());
                self::applySpan($grid, $span);

                return $grid->schema(self::materialize($children));
            },
            project: static fn (string $purpose): AdminRegionNode => AdminRegionNode::grid(
                columns: $columns->projectedColumns($purpose),
                children: self::projectChildren($children, $purpose),
                span: $span?->projectedSpan($purpose) ?? [],
            ),
        );
    }

    /**
     * The native factory retains field name, state, validators, defaults,
     * events and business rules. Geometry literals are assigned here once.
     *
     * The ready factory receives those literals at the original native setter
     * positions so the ready builder chain does not change order.
     *
     * @param  Closure(string, ?string, ?int): Component  $make
     */
    public static function field(
        string $kind,
        string $label,
        Closure $make,
        ?AdminResourceTracks $span = null,
        ?string $helper = null,
        ?int $rows = null,
        ?string $variant = null,
    ): self {
        return new self(
            ready: static function () use ($make, $label, $span, $helper, $rows): Component {
                $field = $make($label, $helper, $rows);

                if ($rows !== null && ! $field instanceof Textarea) {
                    throw new InvalidArgumentException('Only a real Textarea may declare rows.');
                }

                self::applySpan($field, $span);

                return $field;
            },
            project: static fn (string $purpose): AdminRegionNode => AdminRegionNode::field(
                kind: $kind,
                label: $label,
                span: $span?->projectedSpan($purpose) ?? [],
                helper: $helper,
                rows: $rows,
                variant: $variant,
            ),
        );
    }

    /** @param Closure(?string): Component $make */
    public static function entry(
        string $kind,
        ?string $label,
        Closure $make,
        ?AdminResourceTracks $span = null,
        ?string $variant = null,
    ): self {
        return new self(
            ready: static function () use ($make, $label, $span): Component {
                $entry = $make($label);
                self::applySpan($entry, $span);

                return $entry;
            },
            project: static fn (string $purpose): AdminRegionNode => AdminRegionNode::entry(
                kind: $kind,
                label: $label,
                span: $span?->projectedSpan($purpose) ?? [],
                variant: $variant,
            ),
        );
    }

    /**
     * Fields, actions, panels or groups with record/permission/setting-
     * dependent exposure remain purely native. No placeholder or label for
     * them can leak into the destination before it resolves authorization.
     *
     * @param  Closure(): Component  $make
     */
    public static function readyOnly(Closure $make, ?AdminResourceTracks $span = null): self
    {
        return new self(
            ready: static function () use ($make, $span): Component {
                $component = $make();
                self::applySpan($component, $span);

                return $component;
            },
            project: null,
        );
    }

    /** @param list<self> $children @return list<Component> */
    public static function materialize(array $children): array
    {
        return array_map(static fn (self $child): Component => ($child->ready)(), $children);
    }

    /** @param list<self> $children @return list<AdminRegionNode> */
    public static function projectChildren(array $children, string $purpose): array
    {
        $nodes = [];

        foreach ($children as $child) {
            if ($child->project !== null) {
                // Only pure literal layout factories exist on this path.
                $nodes[] = ($child->project)($purpose);
            }
        }

        return $nodes;
    }

    /** @return array<string, string> */
    public static function readyVariantAttributes(string $variant): array
    {
        // Keep the actual existing application CSS; no caller-supplied
        // selector/classes can be serialized or installed.
        return match ($variant) {
            'affiliate-edit-root' => ['class' => 'admin-affiliate-edit-grid'],
            'affiliate-edit-section' => ['class' => 'admin-affiliate-edit-section'],
            'member-edit-root' => ['class' => 'admin-member-context-grid'],
            'member-wallet-section' => ['class' => 'admin-member-wallet-summary'],
            'member-bank-section' => ['class' => 'admin-member-bank-summary'],
            'member-identity-section' => ['class' => 'admin-member-identity'],
            'compact-section', 'schema-root' => [],
            default => throw new InvalidArgumentException('Unknown native layout variant.'),
        };
    }

    private static function applySpan(Component $component, ?AdminResourceTracks $span): void
    {
        if ($span === null) {
            return;
        }

        $native = $span->nativeValue();

        if ($native === 'full') {
            $component->columnSpanFull();
        } else {
            $component->columnSpan($native);
        }
    }
}
