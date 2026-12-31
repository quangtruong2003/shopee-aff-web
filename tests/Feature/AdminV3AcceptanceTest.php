<?php

namespace Tests\Feature;

use App\Filament\Pages\Analytics;
use App\Filament\Resources\Withdrawals\Pages\ViewWithdrawal;
use App\Models\AppSetting;
use App\Models\User;
use App\Models\Withdrawal;
use App\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class AdminV3AcceptanceTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $member;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();

        AppSetting::current(fresh: true)->update(['admin_operational_reauth_required' => true]);

        $this->admin = User::factory()->create([
            'name' => 'Admin V3 Acceptance',
            'email' => 'admin-v3@example.test',
            'is_admin' => true,
        ]);

        $this->member = User::factory()->create([
            'name' => 'Nguyen Van An',
            'email' => 'member-v3@example.test',
            'is_admin' => false,
            'available_balance' => 600000,
            'bank_code' => 'VCB',
            'bank_account_number' => '123400001234',
            'bank_account_name' => 'NGUYEN VAN AN',
        ]);
    }

    public function test_withdrawal_detail_renders_verification_facts_strictly_before_decision_buttons(): void
    {
        $withdrawal = Withdrawal::create([
            'user_id' => $this->member->id,
            'idempotency_key' => (string) Str::uuid(),
            'amount_vnd' => 500000,
            'fee_vnd' => 4000,
            'net_amount_vnd' => 496000,
            'bank_code' => 'VCB',
            'bank_account_number' => '123400001234',
            'bank_account_name' => 'NGUYEN VAN AN',
            'transfer_code' => 'WD-V3-SAFE',
            'status' => Withdrawal::STATUS_PENDING,
        ]);

        $response = $this->actingAsVerifiedAdmin($this->admin)
            ->get(route('filament.admin.resources.withdrawals.view', ['record' => $withdrawal]));

        $response->assertOk();
        $html = (string) $response->getContent();

        $mainStart = strpos($html, '<main');
        $this->assertNotFalse($mainStart);
        $mainHtml = substr($html, $mainStart);

        $approvePos = strpos($mainHtml, 'Đã chuyển khoản');
        $rejectPos = strpos($mainHtml, 'Từ chối &amp; Hoàn tiền');
        if ($rejectPos === false) {
            $rejectPos = strpos($mainHtml, 'Từ chối & Hoàn tiền');
        }

        $this->assertNotFalse($approvePos, 'Expected approve decision button inside <main>.');
        $this->assertNotFalse($rejectPos, 'Expected reject decision button inside <main>.');

        foreach ([
            'WD-V3-SAFE' => 'transfer code',
            'NGUYEN VAN AN' => 'recipient name',
            'Vietcombank' => 'bank name',
            '123400001234' => 'bank account number',
            '500.000' => 'gross amount',
            '4.000' => 'fee amount',
            '496.000' => 'net transfer amount',
        ] as $needle => $label) {
            $pos = strpos($mainHtml, $needle);
            $this->assertNotFalse($pos, "Missing {$label} ({$needle}) on withdrawal detail.");
            $this->assertLessThan(
                $approvePos,
                $pos,
                "Expected {$label} ({$needle}) to appear strictly before 'Đã chuyển khoản' in DOM order.",
            );
            $this->assertLessThan(
                $rejectPos,
                $pos,
                "Expected {$label} ({$needle}) to appear strictly before 'Từ chối & Hoàn tiền' in DOM order.",
            );
        }
    }

    public function test_withdrawal_detail_preserves_password_verified_approve_and_reject_livewire_actions(): void
    {
        $walletService = app(WalletService::class);
        $w1 = $walletService->createWithdrawal($this->member, 50000);

        $balanceBefore = $this->member->fresh()->available_balance;
        $ledgerBefore = $this->member->walletTransactions()->count();
        Livewire::actingAs($this->admin, 'admin')
            ->test(ViewWithdrawal::class, ['record' => $w1->getKey()])
            ->mountAction('approve')
            ->call('unmountAction')
            ->assertOk();
        $this->assertSame(Withdrawal::STATUS_PENDING, $w1->fresh()->status);
        $this->assertSame($balanceBefore, $this->member->fresh()->available_balance);
        $this->assertSame($ledgerBefore, $this->member->walletTransactions()->count());

        Livewire::actingAs($this->admin, 'admin')
            ->test(ViewWithdrawal::class, ['record' => $w1->getKey()])
            ->callAction('approve', data: ['confirmation_password' => 'wrong-password'])
            ->assertHasActionErrors(['confirmation_password' => 'current_password']);
        $this->assertSame(Withdrawal::STATUS_PENDING, $w1->fresh()->status);

        Livewire::actingAs($this->admin, 'admin')
            ->test(ViewWithdrawal::class, ['record' => $w1->getKey()])
            ->callAction('approve', data: [
                'confirmation_password' => 'password',
                'admin_note' => 'V3 verified approve',
            ])
            ->assertHasNoActionErrors();
        $this->assertSame(Withdrawal::STATUS_PAID, $w1->fresh()->status);

        $w2 = $walletService->createWithdrawal($this->member->fresh(), 20000);

        Livewire::actingAs($this->admin, 'admin')
            ->test(ViewWithdrawal::class, ['record' => $w2->getKey()])
            ->callAction('reject', data: [
                'confirmation_password' => 'password',
                'reason' => 'V3 verified reject',
            ])
            ->assertHasNoActionErrors();
        $this->assertSame(Withdrawal::STATUS_REJECTED, $w2->fresh()->status);
    }

    public function test_admin_skeleton_contract_enforces_v3_archetypes_timing_abort_and_inert_locking(): void
    {
        $response = $this->actingAsVerifiedAdmin($this->admin)->get('/admin');

        $response->assertOk();
        $html = (string) $response->getContent();

        $this->assertStringNotContainsString('const DELAY_MS = 0;', $html);
        $this->assertStringNotContainsString('const MIN_SHOW_MS = 180;', $html);
        $this->assertStringNotContainsString("'admin-settings': 'settings'", $html);
        $this->assertStringNotContainsString("'shopee-api-data': 'analytics'", $html);
        $this->assertStringContainsString('data-archetype="admin-settings"', $html);
        $this->assertStringContainsString('AbortController', $html);
        $this->assertStringContainsString('.inert', $html);

        $dashboardStart = strpos($html, 'data-archetype="dashboard"');
        $tableStart = strpos($html, 'data-archetype="table"');
        $this->assertNotFalse($dashboardStart);
        $this->assertNotFalse($tableStart);
        $dashboardTemplate = substr($html, $dashboardStart, $tableStart - $dashboardStart);
        $this->assertStringNotContainsString('admin-skel-kpi-grid', $dashboardTemplate);
        $this->assertStringNotContainsString('admin-skel-chart-bars', $dashboardTemplate);
    }

    public function test_financial_report_tables_expose_keyboard_focusable_scroll_regions(): void
    {
        $this->actingAsVerifiedAdmin($this->admin);

        $profitHtml = (string) $this->get('/admin/executive-profit')->assertOk()->getContent();
        $this->assertMatchesRegularExpression(
            '/class="[^"]*shopee-admin-analytics__table-wrap[^"]*"[^>]*tabindex="0"|tabindex="0"[^>]*class="[^"]*shopee-admin-analytics__table-wrap[^"]*"/',
            $profitHtml,
            'Expected keyboard-focusable scroll container on /admin/executive-profit.',
        );

        $analyticsHtml = Livewire::actingAs($this->admin, 'admin')
            ->test(Analytics::class)
            ->call('loadAnalytics')
            ->assertOk()
            ->html();
        $this->assertMatchesRegularExpression(
            '/class="[^"]*shopee-admin-analytics__table-wrap[^"]*"[^>]*tabindex="0"|tabindex="0"[^>]*class="[^"]*shopee-admin-analytics__table-wrap[^"]*"/',
            $analyticsHtml,
            'Expected keyboard-focusable scroll container on hydrated /admin/analytics.',
        );
    }

    public function test_admin_shell_localizes_skip_link_and_blocks_non_admin_access(): void
    {
        $html = (string) $this->actingAsVerifiedAdmin($this->admin)->get('/admin')->assertOk()->getContent();

        $this->assertDoesNotMatchRegularExpression('/>\s*Skip to content\s*</i', $html);
        $this->assertMatchesRegularExpression('/Chuyển tới nội dung|Bỏ qua điều hướng|Đi tới nội dung/u', $html);

        $this->actingAs($this->member, 'admin')
            ->get('/admin/shopee-browser-worker')
            ->assertForbidden();
        $this->actingAs($this->member, 'admin')
            ->get('/admin/admin-settings')
            ->assertForbidden();
    }
}
