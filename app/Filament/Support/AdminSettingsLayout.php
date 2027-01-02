<?php

namespace App\Filament\Support;

use Closure;
use Filament\Schemas\Components\Section;

/**
 * One set of layout declarations for ready Filament sections and the safe
 * structure sent to authorized loading links. Only ready rendering executes
 * the bound field factories.
 *
 * @phpstan-type Field array{
 *     kind: 'input'|'textarea'|'toggle'|'select'|'help'|'controls'|'repeater'|'fieldset', span?: int,
 *     label?: string, hiddenLabel?: bool, helperLines?: array{desktop: int, mobile: int}, rows?: int,
 *     fieldsetColumns?: int, fieldsetCount?: int, fieldsetDefaultColumns?: int,
 *     controlTitle?: string, controlLabels?: list<string>, controlWidths?: list<'short'|'medium'|'long'|'control'|'button'>,
 *     controlSize?: 'xs'|'sm'|'md', controlKeylines?: list<bool>, afterControl?: array{size: 'xs'|'sm'|'md', label: string, keyline: bool},
 *     build: Closure
 * }
 * @phpstan-type Group array{heading: string, description: string, columns: int, collapsed?: bool, fields: list<Field>}
 */
final class AdminSettingsLayout
{
    /**
     * @param  list<Group>  $definitions
     * @param  array<string, mixed>  $bindings
     * @return list<Section>
     */
    public static function sections(array $definitions, array $bindings = []): array
    {
        $sections = [];

        foreach ($definitions as $definition) {
            $fields = [];

            foreach ($definition['fields'] as $field) {
                $component = ($field['build'])($bindings, $field['label'] ?? null);

                if (is_array($component)) {
                    foreach ($component as $item) {
                        $fields[] = $item;
                    }

                    continue;
                }

                if (isset($field['label']) && ! ($field['hiddenLabel'] ?? false) && method_exists($component, 'label')) {
                    $component->label($field['label']);
                }

                if (isset($field['rows']) && method_exists($component, 'rows')) {
                    $component->rows($field['rows']);
                }

                if (isset($field['helperLines']) && method_exists($component, 'extraFieldWrapperAttributes')) {
                    $component->extraFieldWrapperAttributes([
                        'data-admin-loading-helper-desktop' => (string) $field['helperLines']['desktop'],
                        'data-admin-loading-helper-mobile' => (string) $field['helperLines']['mobile'],
                    ], merge: true);
                }

                if (isset($field['span'])) {
                    if ($field['span'] === $definition['columns']) {
                        $component->columnSpanFull();
                    } else {
                        $component->columnSpan($field['span']);
                    }
                }

                $fields[] = $component;
            }

            $section = Section::make($definition['heading'])
                ->description($definition['description'])
                ->columns($definition['columns'])
                ->schema($fields);

            if ($definition['collapsed'] ?? false) {
                $section->collapsible()->collapsed();
            }

            $sections[] = $section;
        }

        return $sections;
    }

    /**
     * @param  list<Group>  $definitions
     */
    public static function loadingRegion(array $definitions, bool $status = false, ?string $headerActionLabel = null): AdminLoadingRegion
    {
        $sections = [];

        foreach ($definitions as $definition) {
            $collapsed = (bool) ($definition['collapsed'] ?? false);
            $fields = [];

            if (! $collapsed) {
                foreach ($definition['fields'] as $field) {
                    $shape = ['kind' => $field['kind'], 'span' => $field['span'] ?? 1];
                    foreach (['label', 'helperLines', 'rows', 'fieldsetColumns', 'fieldsetCount', 'fieldsetDefaultColumns', 'controlTitle', 'controlLabels', 'controlWidths', 'controlSize', 'controlKeylines', 'afterControl'] as $key) {
                        if (isset($field[$key])) {
                            $shape[$key] = $field[$key];
                        }
                    }

                    $fields[] = $shape;
                }
            }

            $section = [
                'columns' => $definition['columns'],
                'heading' => $definition['heading'],
                'description' => $definition['description'],
                'fields' => $fields,
            ];

            if ($collapsed) {
                $section['collapsed'] = true;
            }

            $sections[] = $section;
        }

        return AdminLoadingRegion::settings($sections, status: $status, headerActionLabel: $headerActionLabel);
    }
}
