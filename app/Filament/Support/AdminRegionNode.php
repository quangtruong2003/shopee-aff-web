<?php

namespace App\Filament\Support;

use InvalidArgumentException;

/**
 * Pure, source-owned, bounded native Schema geometry. It cannot contain a
 * component closure, state path, record, action, permission or contextual URL.
 * Actual fields/infolists keep their own factories in AdminResourceLayoutNode.
 */
final readonly class AdminRegionNode
{
    private const BREAKPOINTS = ['default', 'sm', 'md', 'lg', 'xl', '2xl'];

    /** @param array<string,mixed> $geometry @param list<self> $children */
    private function __construct(
        private string $kind,
        private array $geometry,
        private array $children = [],
    ) {}

    /**
     * @param  array<string,int>  $columns
     * @param  list<self>  $children
     * @param  array<string,int|string>  $span
     */
    public static function grid(array $columns, array $children, array $span = [], ?string $variant = null): self
    {
        self::validVariant($variant, [null, 'schema-root', 'affiliate-edit-root', 'member-edit-root']);

        return new self('grid', [
            'columns' => self::tracks($columns, false),
            'span' => self::tracks($span, true),
            'variant' => $variant,
        ], self::children($children, false));
    }

    /**
     * @param  array<string,int>  $columns
     * @param  list<self>  $children
     * @param  array<string,int|string>  $span
     */
    public static function section(
        string $heading,
        ?string $description,
        array $columns,
        array $children,
        array $span = [],
        ?string $variant = null,
    ): self {
        self::validVariant($variant, [
            null,
            'affiliate-edit-section',
            'collapsed-section',
            'compact-section',
            'member-wallet-section',
            'member-bank-section',
            'member-identity-section',
        ]);
        if (($variant === 'collapsed-section') !== ($children === [])) {
            throw new InvalidArgumentException('Invalid admin loading section collapsed body.');
        }

        return new self('section', [
            'heading' => self::text($heading, 96),
            'description' => $description === null ? null : self::text($description, 280),
            'columns' => self::tracks($columns, false),
            'span' => self::tracks($span, true),
            'variant' => $variant,
        ], self::children($children, $variant === 'collapsed-section'));
    }

    /** @param array<string,int|string> $span */
    public static function field(
        string $kind,
        string $label,
        array $span = [],
        ?string $helper = null,
        ?int $rows = null,
        ?string $variant = null,
    ): self {
        self::validVariant($variant, [null]);
        if (! in_array($kind, ['input', 'toggle', 'select', 'textarea', 'datetime', 'repeater'], true)
            || ($rows !== null && ($kind !== 'textarea' || $rows < 1 || $rows > 24))) {
            throw new InvalidArgumentException('Invalid admin loading field kind.');
        }

        return new self('field', [
            'type' => $kind,
            'label' => self::text($label, 96),
            'helper' => $helper === null ? null : self::text($helper, 280, true),
            'rows' => $rows,
            'span' => self::tracks($span, true),
            'variant' => $variant,
        ]);
    }

    /** @param array<string,int|string> $span */
    public static function entry(string $kind, ?string $label, array $span = [], ?string $variant = null): self
    {
        self::validVariant($variant, [null]);
        if (! in_array($kind, ['text', 'copy', 'badge', 'icon', 'panel'], true)
            || ($label === null && $kind !== 'panel')) {
            throw new InvalidArgumentException('Invalid admin loading entry kind.');
        }

        return new self('entry', [
            'type' => $kind,
            'label' => $label === null ? null : self::text($label, 96),
            'span' => self::tracks($span, true),
            'variant' => $variant,
        ]);
    }

    /** @return array<string,mixed> */
    public function project(string $purpose, int &$remaining, int $depth = 0): array
    {
        if (! in_array($purpose, ['create', 'edit', 'detail'], true) || --$remaining < 0 || $depth > 6) {
            throw new InvalidArgumentException('Invalid admin loading schema depth or budget.');
        }
        $variant = $this->geometry['variant'];
        $rootVariants = ['schema-root', 'affiliate-edit-root', 'member-edit-root'];
        $editOnlyVariants = [
            'affiliate-edit-root',
            'affiliate-edit-section',
            'member-edit-root',
            'member-wallet-section',
            'member-bank-section',
            'member-identity-section',
        ];
        if (($depth === 0 && ($this->kind !== 'grid' || ! in_array($variant, $rootVariants, true)
                || $this->geometry['span'] !== []))
            || ($depth > 0 && in_array($variant, $rootVariants, true))
            || (in_array($variant, $editOnlyVariants, true) && $purpose !== 'edit')
            || ($variant === 'collapsed-section' && ! in_array($purpose, ['create', 'detail'], true))
            || ($this->kind === 'field' && $purpose === 'detail')
            || ($this->kind === 'entry' && ! in_array($purpose, ['detail', 'edit'], true))) {
            throw new InvalidArgumentException('Invalid admin loading schema node placement.');
        }
        $result = ['kind' => $this->kind, ...$this->geometry];

        if (in_array($this->kind, ['grid', 'section'], true)) {
            $children = [];
            foreach ($this->children as $child) {
                $children[] = $child->project($purpose, $remaining, $depth + 1);
            }
            $result['children'] = $children;
        }

        return $result;
    }

    /**
     * Only explicit native breakpoints and bounded integer tracks. A span may
     * be omitted, leaving the real framework's default one track in effect.
     *
     * @return array<string,int|string>
     */
    private static function tracks(array $tracks, bool $span): array
    {
        if ((! $span && ! isset($tracks['default'])) || count($tracks) > count(self::BREAKPOINTS)) {
            throw new InvalidArgumentException('Invalid admin loading tracks.');
        }
        foreach ($tracks as $key => $value) {
            if (! in_array($key, self::BREAKPOINTS, true)
                || (! ($span && $value === 'full') && (! is_int($value) || $value < 1 || $value > 12))) {
                throw new InvalidArgumentException('Invalid admin loading track value.');
            }
        }

        return $tracks;
    }

    /** @param list<self> $children @return list<self> */
    private static function children(array $children, bool $allowEmpty): array
    {
        if (! array_is_list($children) || count($children) > 32 || (! $allowEmpty && $children === [])) {
            throw new InvalidArgumentException('Invalid admin loading schema children.');
        }
        foreach ($children as $child) {
            if (! $child instanceof self) {
                throw new InvalidArgumentException('Invalid admin loading schema child.');
            }
        }

        return $children;
    }

    /** @param list<string|null> $allowed */
    private static function validVariant(?string $variant, array $allowed): void
    {
        if (! in_array($variant, $allowed, true)) {
            throw new InvalidArgumentException('Invalid admin loading schema visual variant.');
        }
    }

    private static function text(string $text, int $limit, bool $helper = false): string
    {
        // Reserved literal documented by the actual Affiliate SubID field.
        // The JS projection always uses textContent; no extra markup admitted.
        $checked = $helper ? str_replace('u<id>', 'uid', $text) : $text;
        if (mb_strlen($text) < 1 || mb_strlen($text) > $limit
            || preg_match('/[\x00-\x1f\x7f<>]/u', $checked) !== 0) {
            throw new InvalidArgumentException('Invalid admin loading schema text.');
        }

        return $text;
    }
}
