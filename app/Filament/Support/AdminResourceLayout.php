<?php

namespace App\Filament\Support;

use Filament\Schemas\Schema;

/**
 * Root shared configuration for the existing native Filament form/infolist.
 * Do not render a second page tree: the sole projected grid root denotes
 * this real Schema, not an extra Section or .fi-sc-component wrapper.
 */
final readonly class AdminResourceLayout
{
    /**
     * @param  list<AdminResourceLayoutNode>  $children
     */
    public function __construct(
        private AdminResourceTracks $rootColumns,
        private array $children,
        private ?string $editRootVariant = null,
    ) {}

    public function apply(Schema $schema): Schema
    {
        if ($this->editRootVariant !== null) {
            $variant = $this->editRootVariant;
            // Preserve Affiliate's original runtime operation-mode lookup.
            $schema->extraAttributes(static fn (Schema $container): array => $container->getOperation() === 'edit'
                ? AdminResourceLayoutNode::readyVariantAttributes($variant)
                : [], merge: true);
        }

        // Native resource pages already configure their default two-column
        // root. Preserve any alternate schema that a native caller has
        // explicitly configured instead of replacing its breakpoints.
        if (! $schema->hasCustomColumns()) {
            $schema->columns($this->rootColumns->nativeColumnsValue());
        }

        return $schema
            ->extraAttributes(['data-admin-loading-ready' => 'schema'], merge: true)
            ->components(AdminResourceLayoutNode::materialize($this->children));
    }

    public function loadingRegion(string $purpose): AdminLoadingRegion
    {
        $rootVariant = $purpose === 'edit' && $this->editRootVariant !== null
            ? $this->editRootVariant
            : 'schema-root';

        // No real Filament component, relationship, model or request is
        // instantiated here. The core transport owns validation and encoding.
        return AdminLoadingRegion::schema($purpose, [
            AdminRegionNode::grid(
                columns: $this->rootColumns->projectedColumns($purpose),
                children: AdminResourceLayoutNode::projectChildren($this->children, $purpose),
                variant: $rootVariant,
            ),
        ]);
    }
}
