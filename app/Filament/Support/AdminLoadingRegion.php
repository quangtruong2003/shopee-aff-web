<?php

namespace App\Filament\Support;

use InvalidArgumentException;

/**
 * Layout-only projection of a Filament region, never its records, form state,
 * labels, URLs, permissions, or action configuration.
 */
final readonly class AdminLoadingRegion
{
    private const VERSION = 2;

    private const CONTROL_SIZES = ['xs', 'sm', 'md'];

    /**
     * @param  array<string, mixed>  $layout
     */
    private function __construct(
        private string $kind,
        private array $layout,
    ) {}

    /**
     * @param  list<array{width: 'short'|'medium'|'long', align?: 'start'|'end', minRem?: 8.6|9|10.5, label?: string, sortable?: bool, variant?: 'text'|'badge'|'copy'|'lines', preferenceKey?: 'fee_vnd'|'processed_at', hiddenByDefault?: bool}>  $columns
     * @param  bool|list<string>  $tabs
     * @param  bool|list<string>  $toolbar
     * @param  list<string>  $tabLabels  Existing, unconditionally rendered labels for intrinsic layout only.
     * @param  list<bool>  $tabBadges  Declared capacity only. Never a count or actual badge state.
     */
    public static function table(
        array $columns,
        bool|array $tabs = true,
        bool|array $toolbar = true,
        ?string $preferencesKey = null,
        array $tabLabels = [],
        bool $afterActions = false,
        array $tabBadges = [],
    ): self
    {
        if (! array_is_list($columns) || count($columns) < 1 || count($columns) > 32
            || ! in_array($preferencesKey, [null, 'withdrawals'], true)) {
            throw new InvalidArgumentException('Invalid admin table loading columns.');
        }

        $tabs = self::slotWidths($tabs, ['medium', 'short', 'medium', 'short']);

        if (! array_is_list($tabLabels) || ($tabLabels !== [] && count($tabLabels) !== count($tabs))) {
            throw new InvalidArgumentException('Invalid admin table loading tab labels.');
        }

        if (! array_is_list($tabBadges) || ($tabBadges !== [] && count($tabBadges) !== count($tabs))
            || array_any($tabBadges, static fn (mixed $badge): bool => ! is_bool($badge))) {
            throw new InvalidArgumentException('Invalid admin table loading tab badge slots.');
        }

        return new self('table', [
            'columns' => array_map(static function (array $column) use ($preferencesKey): array {
                $width = $column['width'] ?? null;
                $align = $column['align'] ?? 'start';
                $minRem = $column['minRem'] ?? null;
                $label = $column['label'] ?? null;
                $sortable = $column['sortable'] ?? false;
                $variant = $column['variant'] ?? 'text';
                $preferenceKey = $column['preferenceKey'] ?? null;
                $hiddenByDefault = $column['hiddenByDefault'] ?? false;

                if (! in_array($width, ['short', 'medium', 'long'], true)
                    || ! in_array($align, ['start', 'end'], true)
                    || ($minRem !== null && ! in_array($minRem, [8.6, 9, 10.5], true))
                    || ($label !== null && ! is_string($label))
                    || ! is_bool($sortable)
                    || ! in_array($variant, ['text', 'badge', 'copy', 'lines'], true)
                    || ($preferenceKey !== null && ($preferencesKey !== 'withdrawals'
                        || ! in_array($preferenceKey, ['fee_vnd', 'processed_at'], true)))
                    || ! is_bool($hiddenByDefault)
                    || ($hiddenByDefault && $preferenceKey === null)) {
                    throw new InvalidArgumentException('Invalid admin table loading track.');
                }

                return [
                    'width' => $width,
                    'align' => $align,
                    'minRem' => $minRem,
                    'label' => $label === null ? null : self::layoutLabel($label, 96),
                    'sortable' => $sortable,
                    'variant' => $variant,
                    'preferenceKey' => $preferenceKey,
                    'hiddenByDefault' => $hiddenByDefault,
                ];
            }, $columns),
            'tabs' => $tabs,
            'tabLabels' => array_map(self::layoutLabel(...), $tabLabels),
            'tabBadges' => $tabBadges,
            'afterActions' => $afterActions,
            'toolbar' => self::slotWidths($toolbar, ['control', 'button']),
            'preferencesKey' => $preferencesKey,
        ]);
    }

    /**
     * @param  bool|list<string>  $widths
     * @param  list<string>  $default
     * @return list<string>
     */
    private static function slotWidths(bool|array $widths, array $default): array
    {
        if (is_bool($widths)) {
            return $widths ? $default : [];
        }

        if (! array_is_list($widths) || count($widths) > 16) {
            throw new InvalidArgumentException('Invalid admin table loading control slots.');
        }

        foreach ($widths as $width) {
            if (! in_array($width, ['short', 'medium', 'long', 'control', 'button'], true)) {
                throw new InvalidArgumentException('Invalid admin table loading control slot.');
            }
        }

        return $widths;
    }

    /**
     * @param  list<array{
     *     columns: int, heading?: string, description?: string,
     *     fields: list<array{
     *         kind: 'input'|'textarea'|'toggle'|'select'|'help'|'controls', span?: int,
     *         label?: string, helperLines?: array{desktop: int, mobile: int}, rows?: int,
     *         controlWidths?: list<string>, controlTitle?: string, controlLabels?: list<string>,
     *         controlSize?: 'xs'|'sm'|'md', controlKeylines?: list<bool>,
     *         afterControl?: array{size: 'xs'|'sm'|'md', label: string, keyline: bool}
     *     }>
     * }>  $sections
     */
    public static function settings(array $sections, bool $status = false, ?string $headerActionLabel = null): self
    {
        if (! array_is_list($sections) || count($sections) < 1 || count($sections) > 16) {
            throw new InvalidArgumentException('Invalid admin settings loading sections.');
        }

        return new self('settings', [
            'status' => $status,
            'headerActionLabel' => $headerActionLabel === null ? null : self::layoutLabel($headerActionLabel),
            'sections' => array_map(static function (array $section): array {
                $columns = $section['columns'] ?? null;
                $fields = $section['fields'] ?? null;
                $heading = $section['heading'] ?? null;
                $description = $section['description'] ?? null;

                if (! is_int($columns) || $columns < 1 || $columns > 4 || ! is_array($fields)
                    || ! array_is_list($fields) || count($fields) < 1 || count($fields) > 32
                    || ($heading !== null && ! is_string($heading))
                    || ($description !== null && ! is_string($description))) {
                    throw new InvalidArgumentException('Invalid admin settings loading grid.');
                }

                return [
                    'columns' => $columns,
                    'heading' => $heading === null ? null : self::layoutLabel($heading, 96),
                    'description' => $description === null ? null : self::layoutLabel($description, 280),
                    'fields' => array_map(static function (array $field) use ($columns): array {
                        $kind = $field['kind'] ?? null;
                        $span = $field['span'] ?? 1;
                        $controls = $field['controlWidths'] ?? null;
                        $controlTitle = $field['controlTitle'] ?? null;
                        $controlLabels = $field['controlLabels'] ?? null;
                        $controlSize = $field['controlSize'] ?? null;
                        $controlKeylines = $field['controlKeylines'] ?? null;
                        $afterControl = $field['afterControl'] ?? null;
                        $label = $field['label'] ?? null;
                        $helperLines = $field['helperLines'] ?? null;
                        $rows = $field['rows'] ?? null;

                        if (! in_array($kind, ['input', 'textarea', 'toggle', 'select', 'help', 'controls'], true)
                            || ! is_int($span) || $span < 1 || $span > $columns
                            || ($controls !== null && ($kind !== 'controls' || ! is_array($controls)
                                || count($controls) < 1 || count($controls) > 6))
                            || ($controlTitle !== null && ($kind !== 'controls' || ! is_string($controlTitle)))
                            || ($controlLabels !== null && ($kind !== 'controls' || ! is_array($controlLabels)
                                || ! array_is_list($controlLabels) || count($controlLabels) !== count($controls ?? ['medium', 'medium'])))
                            || ($controlSize !== null && ($kind !== 'controls' || ! in_array($controlSize, self::CONTROL_SIZES, true)))
                            || ($controlKeylines !== null && ($kind !== 'controls' || ! is_array($controlKeylines)
                                || ! array_is_list($controlKeylines) || count($controlKeylines) !== count($controls ?? ['medium', 'medium'])
                                || array_filter($controlKeylines, static fn ($keyline): bool => ! is_bool($keyline)) !== []))
                            || ($afterControl !== null && ($kind !== 'input' || ! is_array($afterControl)
                                || count($afterControl) !== 3 || ! in_array($afterControl['size'] ?? null, self::CONTROL_SIZES, true)
                                || ! is_string($afterControl['label'] ?? null) || ! is_bool($afterControl['keyline'] ?? null)))
                            || ($label !== null && ($kind === 'controls' || ! is_string($label)))
                            || ($helperLines !== null && ($kind === 'controls' || ! is_array($helperLines)
                                || count($helperLines) !== 2 || ! self::validLineCount($helperLines['desktop'] ?? null)
                                || ! self::validLineCount($helperLines['mobile'] ?? null)))
                            || ($rows !== null && ($kind !== 'textarea' || ! is_int($rows) || $rows < 1 || $rows > 24))) {
                            throw new InvalidArgumentException('Invalid admin settings loading field.');
                        }

                        return [
                            'kind' => $kind,
                            'span' => $span,
                            'label' => $label === null ? null : self::layoutLabel($label, 96),
                            'helperLines' => $helperLines,
                            'rows' => $rows,
                            'controlTitle' => $controlTitle === null ? null : self::layoutLabel($controlTitle, 96),
                            'controlLabels' => $controlLabels === null ? null : array_map(self::layoutLabel(...), $controlLabels),
                            'controlWidths' => $kind === 'controls'
                                ? self::slotWidths($controls ?? ['medium', 'medium'], [])
                                : null,
                            'controlSize' => $controlSize,
                            'controlKeylines' => $controlKeylines,
                            'afterControl' => $afterControl === null ? null : [
                                'size' => $afterControl['size'],
                                'label' => self::layoutLabel($afterControl['label'], 96),
                                'keyline' => $afterControl['keyline'],
                            ],
                        ];
                    }, $fields),
                ];
            }, $sections),
        ]);
    }

    private static function validLineCount(mixed $count): bool
    {
        return is_int($count) && $count >= 1 && $count <= 4;
    }

    private static function layoutLabel(string $label, int $max = 70): string
    {
        if (mb_strlen($label) < 1 || mb_strlen($label) > $max
            || preg_match('/[\\x00-\\x1f\\x7f<>]/u', $label) !== 0) {
            throw new InvalidArgumentException('Invalid admin loading layout label.');
        }

        return $label;
    }

    /** @return array<string, string> */
    public function navigationAttributes(): array
    {
        return ['data-admin-loading-region' => $this->encode()];
    }

    /** @return array<string, string> */
    public function slotAttributes(): array
    {
        return ['data-admin-loading-slot' => $this->encode()];
    }

    private function encode(): string
    {
        // Attribute bags may backslash-escape raw quotes. The transport is
        // an HTML-attribute-safe encoding, not an authorization token.
        return base64_encode(json_encode([
            'v' => self::VERSION,
            'kind' => $this->kind,
            ...$this->layout,
        ], JSON_THROW_ON_ERROR));
    }
}
