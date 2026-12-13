<?php

namespace Tests\Feature;

use App\Models\AppSetting;
use App\Models\User;
use App\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class AdminPaletteSearchTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $member;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();

        AppSetting::current(fresh: true);

        $this->admin = User::factory()->create([
            'name' => 'Admin Boss',
            'email' => 'admin@example.test',
            'is_admin' => true,
        ]);

        $this->member = User::factory()->create([
            'name' => 'Nguyen Van A',
            'email' => 'member@example.test',
            'is_admin' => false,
            'available_balance' => 120000,
            'bank_code' => 'VCB',
            'bank_account_number' => '0123456789',
            'bank_account_name' => 'NGUYEN VAN A',
        ]);
    }

    public function test_admin_pages_do_not_render_filament_global_search(): void
    {
        $this->actingAsVerifiedAdmin($this->admin)->get('/admin')
            ->assertOk()
            ->assertDontSee('fi-global-search', false)
            ->assertDontSee('global-search-', false);
    }

    public function test_palette_trigger_present_and_payload_includes_badge_and_keywords(): void
    {
        app(WalletService::class)->createWithdrawal($this->member, 50000);

        $html = $this->actingAsVerifiedAdmin($this->admin)->get('/admin')
            ->assertOk()
            ->assertSee('admin-command-trigger', false)
            ->getContent();

        // Authored keywords for the withdrawals entry ride in the @js payload.
        $this->assertStringContainsString('withdraw tien', $html);

        // Pending withdrawal count surfaces as the withdrawals badge.
        $decoded = str_replace('\\u0022', '"', html_entity_decode($html, ENT_QUOTES, 'UTF-8'));
        $this->assertMatchesRegularExpression('/"badge"\s*:\s*"1"/', $decoded);

        // Enum icons (Heroicon::OutlinedBanknotes) normalize to a string icon name.
        $this->assertMatchesRegularExpression('/"label"\s*:\s*"[^"]*rút[^"]*","group"\s*:\s*"[^"]*","url"\s*:\s*"[^"]*withdrawals[^"]*","icon"\s*:\s*"heroicon-o-banknotes"/i', $decoded);

        // String icons (SeoCenter page) survive normalization too.
        $this->assertStringContainsString('"icon":"heroicon-o-magnifying-glass"', $decoded);
    }
}
