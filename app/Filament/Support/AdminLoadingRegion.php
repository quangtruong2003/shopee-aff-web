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

    // Static optional columns published by their authorized index owners.
    // This allowlist is geometry metadata only; the native resource policy and
    // existing admin preferences runtime continue to own authorization/state.
    private const TABLE_PREFERENCE_COLUMNS = [
        'admin-audit-logs' => ['ip_address'],
        'affiliate-accounts' => ['default_sub1', 'default_sub2', 'default_sub3', 'created_at', 'updated_at'],
        'articles' => ['category.name', 'updated_at'],
        'cashback-orders' => [
            'shopee_item_status', 'commission_certainty', 'sync_source', 'attribution_review', 'has_clawback',
            'gross_commission_vnd', 'shopee_commission_vnd', 'xtra_commission_vnd', 'mcn_fee_vnd',
            'cashback_rate_percent', 'boost_amount_vnd', 'ordered_at', 'last_synced_at', 'last_reconciled_checked_at',
        ],
        'converted-links' => [
            'affiliate_link', 'shortlink_provider', 'product_name', 'item_id', 'source',
            'cashback_rate_snapshot', 'country', 'shop_id', 'category_name', 'is_xtra',
            'sub_id', 'affiliate_id', 'was_short_link', 'ip_address',
        ],
        'flash-campaigns' => ['slug'],
        'import-batches' => ['uploader.name', 'cancelled_rows', 'skipped_rows'],
        'missions' => ['reward_type', 'sort_order'],
        'privacy-requests' => ['completion_due_at', 'first_response_at'],
        'promo-codes' => ['name', 'reward_type', 'starts_at', 'ends_at'],
        'referral-commissions' => ['margin_guardrail_applied', 'reversal_reason', 'created_at'],
        'referrals' => ['qualified_at'],
        'seo-metadata' => ['description'],
        'users' => [
            'withdrawal_locked', 'email', 'referral_code', 'referral_tier', 'active_vip',
            'referral_frozen', 'telegram_username', 'custom_cashback_rate', 'is_admin',
        ],
        'vip-plans' => [
            'duration_days', 'subscriptions_count', 'zero_withdrawal_fee',
            'is_popular', 'badge_text', 'slug', 'sort_order',
        ],
        'vip-subscriptions' => ['cashback_boost_percent_snapshot', 'boost_used_this_month_vnd', 'starts_at', 'created_at'],
        'wallet-transactions' => ['balance_before', 'creator.name'],
        'withdrawals' => ['fee_vnd', 'processed_at'],
    ];

    /** @return array<string, list<string>> */
    public static function tablePreferenceColumns(): array
    {
        return self::TABLE_PREFERENCE_COLUMNS;
    }

    /**
     * Bounded structural layout of the read-only operations dashboard.
     * It carries only fixed landmark counts, never overview metrics or queues.
     */
    public static function overview(): self
    {
        return new self('overview', [
            'workRows' => 7,
            'plots' => 2,
            'serviceRows' => 6,
            'balanceRows' => 3,
            'quickLinks' => 5,
        ]);
    }

    /**
     * @param  array<string, mixed>  $layout
     */
    private function __construct(
        private string $kind,
        private array $layout,
    ) {}

    /**
     * @param  list<array{width: 'short'|'medium'|'long', align?: 'start'|'end', minRem?: 6.5|8.6|9|9.5|10.2|10.5, label?: string, sortable?: bool, variant?: 'text'|'badge'|'copy'|'lines'|'icon'|'image'|'toggle', preferenceKey?: string, hiddenByDefault?: bool}>  $columns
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
        ?string $densityFamily = null,
    ): self {
        if (! array_is_list($columns) || count($columns) < 1 || count($columns) > 32
            || ! in_array($densityFamily, [null, 'finance'], true)
            || ($preferencesKey !== null && ! array_key_exists($preferencesKey, self::TABLE_PREFERENCE_COLUMNS))) {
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
                    || ($minRem !== null && ! in_array($minRem, [6.5, 8.6, 9, 9.5, 10.2, 10.5], true))
                    || ($label !== null && ! is_string($label))
                    || ! is_bool($sortable)
                    || ! in_array($variant, ['text', 'badge', 'copy', 'lines', 'icon', 'image', 'toggle'], true)
                    || ($preferenceKey !== null && ! in_array($preferenceKey, self::TABLE_PREFERENCE_COLUMNS[$preferencesKey] ?? [], true))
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
            'densityFamily' => $densityFamily,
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
     *     columns: int, heading?: string, description?: string, collapsed?: bool,
     *     fields: list<array{
     *         kind: 'input'|'textarea'|'toggle'|'select'|'help'|'controls'|'repeater'|'fieldset', span?: int,
     *         label?: string, helperLines?: array{desktop: int, mobile: int}, rows?: int,
     *         fieldsetColumns?: int, fieldsetCount?: int, fieldsetDefaultColumns?: int,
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
                $collapsed = $section['collapsed'] ?? false;

                if (! is_int($columns) || $columns < 1 || $columns > 4 || ! is_array($fields)
                    || ! array_is_list($fields) || (! $collapsed && count($fields) < 1) || count($fields) > 32
                    || ! is_bool($collapsed)
                    || ($heading !== null && ! is_string($heading))
                    || ($description !== null && ! is_string($description))) {
                    throw new InvalidArgumentException('Invalid admin settings loading grid.');
                }

                $projectedSection = [
                    'columns' => $columns,
                    'heading' => $heading === null ? null : self::layoutLabel($heading, 96),
                    'description' => $description === null ? null : self::layoutLabel($description, 280),
                    'fields' => $collapsed ? [] : array_map(static function (array $field) use ($columns): array {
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
                        $fieldsetColumns = $field['fieldsetColumns'] ?? null;
                        $fieldsetCount = $field['fieldsetCount'] ?? null;
                        $fieldsetDefaultColumns = $field['fieldsetDefaultColumns'] ?? null;

                        if (! in_array($kind, ['input', 'textarea', 'toggle', 'select', 'help', 'controls', 'repeater', 'fieldset'], true)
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
                            || ($rows !== null && ($kind !== 'textarea' || ! is_int($rows) || $rows < 1 || $rows > 24))
                            || ($kind === 'fieldset' && (! is_int($fieldsetColumns) || $fieldsetColumns < 1 || $fieldsetColumns > 7
                                || ! is_int($fieldsetCount) || $fieldsetCount < 1 || $fieldsetCount > 12
                                || ($fieldsetDefaultColumns !== null && (! is_int($fieldsetDefaultColumns)
                                    || $fieldsetDefaultColumns < 1 || $fieldsetDefaultColumns > 7))))
                            || ($kind !== 'fieldset' && ($fieldsetColumns !== null || $fieldsetCount !== null || $fieldsetDefaultColumns !== null))) {
                            throw new InvalidArgumentException('Invalid admin settings loading field.');
                        }

                        $projectedField = [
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

                        if ($kind === 'fieldset') {
                            $projectedField['fieldsetColumns'] = $fieldsetColumns;
                            $projectedField['fieldsetCount'] = $fieldsetCount;
                            if ($fieldsetDefaultColumns !== null) {
                                $projectedField['fieldsetDefaultColumns'] = $fieldsetDefaultColumns;
                            }
                        }

                        return $projectedField;
                    }, $fields),
                ];

                if ($collapsed) {
                    $projectedSection['collapsed'] = true;
                }

                return $projectedSection;
            }, $sections),
        ]);
    }

    /** @param list<AdminRegionNode> $nodes */
    public static function schema(string $purpose, array $nodes): self
    {
        if (! in_array($purpose, ['create', 'edit', 'detail'], true)
            || ! array_is_list($nodes) || count($nodes) !== 1
            || ! $nodes[0] instanceof AdminRegionNode) {
            throw new InvalidArgumentException('Invalid admin schema loading root.');
        }

        $remaining = 96;
        $projected = [$nodes[0]->project($purpose, $remaining)];
        $region = new self('schema', ['purpose' => $purpose, 'nodes' => $projected]);
        if (strlen($region->encode()) > 32000) {
            throw new InvalidArgumentException('Admin schema loading projection exceeds bound.');
        }

        return $region;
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

    /**
     * Compact reference into the shared per-document region registry.
     *
     * @return array<string, string>
     */
    public static function referenceAttributes(string $key): array
    {
        if (preg_match('/\A\/admin(?:\/[a-z0-9-]+)*\z/', $key) !== 1) {
            throw new InvalidArgumentException('Invalid admin loading region reference.');
        }

        return ['data-admin-loading-region-ref' => $key];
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
