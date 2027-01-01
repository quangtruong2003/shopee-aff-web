<?php

namespace Tests\Feature;

use Tests\TestCase;

class AdminAccessibilityTranslationsTest extends TestCase
{
    public function test_vietnamese_section_toggle_names_are_localized_in_both_states(): void
    {
        app()->setLocale('vi');
        app('translator')->setFallback('vi');

        $this->assertSame('Mở rộng mục', __('filament-schemas::components.section.actions.expand.label'));
        $this->assertSame('Thu gọn mục', __('filament-schemas::components.section.actions.collapse.label'));

        $this->assertSame('Quay lại', __('filament-schemas::components.wizard.actions.previous_step.label'));
    }

    public function test_vietnamese_boolean_icons_expose_meaningful_true_and_false_screen_reader_text(): void
    {
        app()->setLocale('vi');
        app('translator')->setFallback('vi');

        $this->assertSame('Có', __('filament-infolists::components.entries.icon.true'));
        $this->assertSame('Không', __('filament-infolists::components.entries.icon.false'));

        $this->assertSame('Khóa', __('filament-infolists::components.entries.key_value.columns.key.label'));
    }

    public function test_vietnamese_table_boolean_icons_expose_meaningful_true_and_false_screen_reader_text(): void
    {
        app()->setLocale('vi');
        app('translator')->setFallback('vi');

        $this->assertSame('Có', __('filament-tables::table.columns.icon.boolean.true'));
        $this->assertSame('Không', __('filament-tables::table.columns.icon.boolean.false'));

        $this->assertSame('Tìm kiếm', __('filament-tables::table.fields.search.label'));
    }

    public function test_vietnamese_table_result_count_preserves_zero_and_plural_counts(): void
    {
        app()->setLocale('vi');
        app('translator')->setFallback('vi');

        $this->assertSame('Không có kết quả', trans_choice('filament-tables::table.result_count', 0));
        $this->assertSame('1 kết quả', trans_choice('filament-tables::table.result_count', 1));
        $this->assertSame('2 kết quả', trans_choice('filament-tables::table.result_count', 2));
        $this->assertSame('128 kết quả', trans_choice('filament-tables::table.result_count', 128));
    }

    public function test_vietnamese_table_loading_announces_a_localized_status(): void
    {
        app()->setLocale('vi');
        app('translator')->setFallback('vi');

        $this->assertSame('Đang tải…', __('filament-tables::table.loading'));
    }

    public function test_vietnamese_record_filter_tabs_have_a_localized_accessible_name(): void
    {
        app()->setLocale('vi');
        app('translator')->setFallback('vi');

        $this->assertSame('Lọc bản ghi', __('filament-panels::resources/pages/list-records.tabs.label'));
        $this->assertSame('Danh sách', __('filament-panels::resources/pages/list-records.breadcrumb'));
    }

    public function test_vietnamese_required_select_description_preserves_existing_select_copy(): void
    {
        app()->setLocale('vi');
        app('translator')->setFallback('vi');

        $this->assertSame('Chọn một tùy chọn.', __('filament-forms::components.select.required_description'));
        $this->assertSame('Xóa lựa chọn', __('filament-forms::components.select.actions.clear.label'));
        $this->assertSame('Chọn một tùy chọn', __('filament-forms::components.select.placeholder'));
    }

    public function test_vietnamese_required_fieldsets_announce_the_required_marker(): void
    {
        app()->setLocale('vi');
        app('translator')->setFallback('vi');

        $this->assertSame('(bắt buộc)', __('filament::components/required-mark.label'));
        $this->assertSame('Sao chép mã', __('filament::components/copyable.label', ['label' => 'mã']));
    }
}
