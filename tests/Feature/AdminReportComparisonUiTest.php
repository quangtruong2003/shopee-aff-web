<?php

namespace Tests\Feature;

use App\Filament\Pages\Analytics;
use App\Filament\Pages\ExecutiveProfit;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AdminReportComparisonUiTest extends TestCase
{
    public function test_compact_axis_labels_preserve_sign_magnitude_and_integer_trailing_zeros(): void
    {
        foreach ([0 => '0', 999 => '999', 1000 => '1k', 1250 => '1,3k', 10000 => '10k', 100000 => '100k', 100000000 => '100M'] as $value => $label) {
            $this->assertSame($label, Analytics::formatCompactTick($value));
            $this->assertSame($label, ExecutiveProfit::formatCompactVnd($value));
        }
        $this->assertSame('-10B', ExecutiveProfit::formatCompactVnd(-10000000000));
        $this->assertSame('-10k', ExecutiveProfit::formatCompactVnd(-10000));
    }

    /** @return array<string, array{int, int, string}> */
    public static function comparisons(): array
    {
        return [
            'no activity in either period' => [0, 0, 'Không phát sinh'],
            'no percentage without a baseline' => [4, 0, 'Mới phát sinh'],
            'complete decline' => [0, 4, '-100,0%'],
            'ordinary increase' => [6, 4, '+50,0%'],
            'no change above zero' => [4, 4, '0,0%'],
        ];
    }

    #[DataProvider('comparisons')]
    public function test_growth_uses_the_real_baseline(int $current, int $prior, string $comparison): void
    {
        $view = $this->view('filament.pages.partials.analytics-comparison-metric', [
            'label' => 'Lượt xem công khai',
            'current' => $current,
            'prior' => $prior,
        ]);

        $view->assertSeeText($comparison)->assertSeeText('Kỳ trước: '.$prior);
        if ($prior === 0) {
            $view->assertDontSeeText('%');
        }
    }

    public function test_changed_audit_fields_keep_missing_null_and_masked_values_distinct(): void
    {
        $view = $this->view('filament.partials.admin-audit-comparison', [
            'before' => ['status' => 'pending', 'reason' => null, 'amount_vnd' => 0, 'token' => '[REDACTED]'],
            'after' => ['status' => 'done', 'new_field' => null, 'amount_vnd' => 0, 'token' => '[REDACTED]'],
        ]);

        $view->assertSeeText('3 trường khác nhau')->assertSeeText('Không có trường này')
            ->assertSeeText('Thêm')->assertSeeText('Bỏ')->assertSeeText('null')
            ->assertSeeText('[REDACTED]')->assertSeeText('Xem dữ liệu đã lưu (JSON)');
    }

    public function test_audit_comparison_escapes_nested_strings_and_labels(): void
    {
        $view = $this->view('filament.partials.admin-audit-comparison', [
            'before' => [],
            'after' => ['<b>label</b>' => ['note' => '<i>value</i>']],
        ]);

        $view->assertSee('<b>label</b>')->assertSee('<i>value</i>')
            ->assertDontSee('<b>label</b>', false)->assertDontSee('<i>value</i>', false);
    }

    public function test_equal_size_nested_payloads_show_the_actual_difference_not_just_counts(): void
    {
        $before = ['settings' => ['active' => false, 'quota' => 10, 'nested' => ['token' => '[REDACTED]']]];
        $after = ['settings' => ['active' => true, 'quota' => 12, 'nested' => ['token' => '[REDACTED]']]];

        $view = $this->view('filament.partials.admin-audit-comparison', compact('before', 'after'));

        $view->assertSeeText('2 trường khác nhau')
            ->assertSeeText('settings["active"]')
            ->assertSeeText('settings["quota"]')
            ->assertSeeText('false')
            ->assertSeeText('true')
            ->assertSeeText('10')
            ->assertSeeText('12')
            ->assertDontSeeText('settings["nested"]["token"]');
    }

    public function test_nested_preview_can_distinguish_absence_null_and_array_depth(): void
    {
        $before = ['config' => ['removed' => null, 'deep' => ['child' => ['grandchild' => ['field' => 'old']]]]];
        $after = ['config' => ['added' => null, 'deep' => ['child' => ['grandchild' => ['field' => 'new']]]]];

        $this->view('filament.partials.admin-audit-comparison', compact('before', 'after'))
            ->assertSeeText('3 trường khác nhau')
            ->assertSeeText('config["removed"]')
            ->assertSeeText('config["added"]')
            ->assertSeeText('Không có trường này')
            ->assertSeeText('null')
            ->assertSeeText('Có khác biệt bên trong · xem JSON')
            ->assertSeeText('Xem dữ liệu đã lưu (JSON)');
    }

    public function test_preview_caps_large_diffs_and_keeps_complete_stored_json(): void
    {
        $before = ['list' => array_fill(0, 60, 'old')];
        $after = ['list' => array_fill(0, 59, 'new') + [59 => 'tail-value']];

        $this->view('filament.partials.admin-audit-comparison', compact('before', 'after'))
            ->assertSeeText('Hiển thị 50 trường khác nhau')
            ->assertSeeText('Xem JSON để đọc đủ')
            ->assertSeeText('list[49]')
            ->assertDontSeeText('list[50]')
            ->assertSeeText('tail-value');
    }

    public function test_an_unchanged_redacted_audit_does_not_claim_a_secret_was_changed(): void
    {
        $recorded = ['token' => '[REDACTED]'];
        $this->view('filament.partials.admin-audit-comparison', ['before' => $recorded, 'after' => $recorded])
            ->assertSeeText('Không có khác biệt hiển thị')->assertDontSeeText('trường khác nhau');

        $this->view('filament.partials.admin-audit-comparison', ['before' => [], 'after' => []])
            ->assertSeeText('Bản ghi không lưu giá trị trước hoặc sau.')->assertDontSeeText('Xem dữ liệu đã lưu');
    }
}
