<?php

namespace Tests\Feature;

use App\Filament\Resources\CashbackOrders\CashbackOrderResource;
use App\Filament\Resources\Users\UserResource;
use App\Filament\Resources\WalletTransactions\WalletTransactionResource;
use App\Filament\Resources\Withdrawals\WithdrawalResource;
use App\Models\AppSetting;
use App\Models\CashbackOrder;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Models\Withdrawal;
use App\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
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
        $decoded = str_replace(['\\u0022', '\\\\/', '\\/'], ['"', '/', '/'], html_entity_decode($html, ENT_QUOTES, 'UTF-8'));
        $this->assertMatchesRegularExpression('/"badge"\s*:\s*"1 lệnh"/u', $decoded);

        // Enum icons (Heroicon::OutlinedBanknotes) normalize to a string icon name.
        $this->assertMatchesRegularExpression('/"label"\s*:\s*"[^"]*rút[^"]*","group"\s*:\s*"[^"]*","url"\s*:\s*"[^"]*withdrawals[^"]*","icon"\s*:\s*"heroicon-o-banknotes"/i', $decoded);

        // String icons (SeoCenter page) survive normalization too.
        $this->assertStringContainsString('"icon":"heroicon-o-magnifying-glass"', $decoded);

        // All 12 Settings Center sections are indexed as direct deep links in the palette.
        $this->assertStringContainsString('/admin/manage-settings/google', $decoded);
        $this->assertStringContainsString('/admin/manage-settings/storefront', $decoded);
        $this->assertStringContainsString('/admin/manage-settings/ai', $decoded);
    }

    public function test_record_search_requires_admin_auth_and_session_proof(): void
    {
        CashbackOrder::create([
            'unique_item_key' => 'palette-auth-1',
            'user_id' => $this->member->id,
            'order_id' => 'AUTHPROOF9',
            'item_id' => '1',
            'shopee_status' => 'Completed',
            'payout_status' => CashbackOrder::PAYOUT_PENDING,
        ]);

        // Guest: no admin session at all → Filament's Authenticate answers
        // JSON requests with 401 instead of a redirect.
        $this->postJson(route('filament.admin.palette.search'), ['query' => 'AUTHPROOF9'])
            ->assertUnauthorized();

        // Logged in on the admin guard but without the session proof
        // AdminSessionSecurity requires (same setup as the expired-session
        // case in FilamentAdminTest) → must bounce to login, not serve data.
        // This proves the route sits behind the persistent auth middleware.
        $this->actingAs($this->admin, 'admin')
            ->postJson(route('filament.admin.palette.search'), ['query' => 'AUTHPROOF9'])
            ->assertRedirect('/admin/login');

        // With proof: request reaches the controller.
        $this->actingAsVerifiedAdmin($this->admin)
            ->postJson(route('filament.admin.palette.search'), ['query' => 'AUTHPROOF9'])
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('results.0.type', 'cashback_order');
    }

    public function test_record_search_non_admin_forbidden(): void
    {
        // Web-guard customer session: Filament's Authenticate sees the user
        // is not authenticated on the admin guard (401 for JSON requests).
        $this->actingAs($this->member, 'web')
            ->postJson(route('filament.admin.palette.search'), ['query' => 'member@example.test'])
            ->assertUnauthorized();

        // Admin guard but is_admin=false: canAccessPanel fails before the
        // session-proof middleware runs → 403 for JSON requests.
        $this->actingAs($this->member, 'admin')
            ->postJson(route('filament.admin.palette.search'), ['query' => 'member@example.test'])
            ->assertForbidden();
    }

    public function test_record_search_cashback_by_id_and_order_id_prefix(): void
    {
        $order = CashbackOrder::create([
            'unique_item_key' => 'palette-cashback-1',
            'user_id' => $this->member->id,
            'order_id' => 'SHOPEE-8842',
            'item_id' => '1',
            'shopee_status' => 'Completed',
            'payout_status' => CashbackOrder::PAYOUT_READY,
        ]);

        // order_id prefix hit
        $this->actingAsVerifiedAdmin($this->admin)
            ->postJson(route('filament.admin.palette.search'), ['query' => 'SHOPEE-88'])
            ->assertOk()
            ->assertJsonPath('results.0.type', 'cashback_order')
            ->assertJsonPath('results.0.id', $order->id)
            ->assertJsonPath('results.0.title', 'SHOPEE-8842')
            ->assertJsonPath('results.0.subtitle', 'Nguyen Van A (u'.$this->member->id.') · SP #1 · dòng #'.$order->id)
            ->assertJsonPath('results.0.status', 'Chờ xác nhận hoa hồng');

        // numeric query → exact internal ID
        $this->actingAsVerifiedAdmin($this->admin)
            ->postJson(route('filament.admin.palette.search'), ['query' => (string) $order->id])
            ->assertOk()
            ->assertJsonPath('results.0.type', 'cashback_order')
            ->assertJsonPath('results.0.id', $order->id);

        // substring (not prefix) must not match
        $this->actingAsVerifiedAdmin($this->admin)
            ->postJson(route('filament.admin.palette.search'), ['query' => '8842'])
            ->assertOk()
            ->assertJsonPath('results', []);
    }

    public function test_record_search_user_by_email_prefix_not_substring(): void
    {
        $other = User::factory()->create([
            'name' => 'Le Van C',
            'email' => 'duc.le@other.test',
            'is_admin' => false,
        ]);

        // email prefix hits the right user only
        $this->actingAsVerifiedAdmin($this->admin)
            ->postJson(route('filament.admin.palette.search'), ['query' => 'member@'])
            ->assertOk()
            ->assertJsonPath('results.0.type', 'user')
            ->assertJsonPath('results.0.id', $this->member->id)
            ->assertJsonPath('results.0.title', 'Nguyen Van A')
            ->assertJsonPath('results.0.subtitle', 'member@example.test');

        // domain substring must NOT match everyone on that domain
        $response = $this->actingAsVerifiedAdmin($this->admin)
            ->postJson(route('filament.admin.palette.search'), ['query' => 'example.test'])
            ->assertOk();

        $userResults = array_values(array_filter(
            $response->json('results'),
            fn (array $result): bool => ($result['type'] ?? null) === 'user',
        ));
        $this->assertSame([], $userResults);

        // name prefix also searchable
        $this->actingAsVerifiedAdmin($this->admin)
            ->postJson(route('filament.admin.palette.search'), ['query' => 'Le Van'])
            ->assertOk()
            ->assertJsonPath('results.0.type', 'user')
            ->assertJsonPath('results.0.id', $other->id);
    }

    public function test_record_search_escapes_like_wildcards(): void
    {
        CashbackOrder::create([
            'unique_item_key' => 'palette-wildcard-1',
            'user_id' => $this->member->id,
            'order_id' => '100%SALE',
            'item_id' => '1',
            'shopee_status' => 'Completed',
            'payout_status' => CashbackOrder::PAYOUT_PENDING,
        ]);
        User::factory()->create(['name' => 'Unders_core', 'email' => 'under_score@example.test', 'is_admin' => false]);
        // Decoys: unescaped '%' would match '1000SALE' for query '100%';
        // unescaped '_' would match 'underXcore' for query 'under_';
        // '!' must be escaped, or 'wow!' would match 'wowx' style rows.
        CashbackOrder::create([
            'unique_item_key' => 'palette-wildcard-decoy-1',
            'user_id' => $this->member->id,
            'order_id' => '1000SALE',
            'item_id' => '2',
            'shopee_status' => 'Completed',
            'payout_status' => CashbackOrder::PAYOUT_PENDING,
        ]);
        User::factory()->create(['name' => 'underXcore', 'email' => 'underxcore@example.test', 'is_admin' => false]);

        // Bare '%' and '_' are wildcards: must return zero results, no error.
        $this->actingAsVerifiedAdmin($this->admin)
            ->postJson(route('filament.admin.palette.search'), ['query' => '%'])
            ->assertOk()
            ->assertJsonPath('results', []);

        $this->actingAsVerifiedAdmin($this->admin)
            ->postJson(route('filament.admin.palette.search'), ['query' => '_'])
            ->assertOk()
            ->assertJsonPath('results', []);

        // Literal '%' inside a real prefix still matches literally, and the
        // '1000SALE' decoy (which an unescaped '%' would match) stays out.
        $response = $this->actingAsVerifiedAdmin($this->admin)
            ->postJson(route('filament.admin.palette.search'), ['query' => '100%'])
            ->assertOk();

        $titles = array_column($response->json('results'), 'title');
        $this->assertContains('100%SALE', $titles);
        $this->assertNotContains('1000SALE', $titles);

        // Literal '_' inside a real prefix matches literally too.
        $response = $this->actingAsVerifiedAdmin($this->admin)
            ->postJson(route('filament.admin.palette.search'), ['query' => 'under_'])
            ->assertOk();

        $userTitles = array_values(array_filter(
            $response->json('results'),
            fn (array $result): bool => ($result['type'] ?? null) === 'user',
        ));
        $this->assertCount(1, $userTitles);
        $this->assertSame('Unders_core', $userTitles[0]['title']);

        // Literal '!' is the escape character itself: a row whose value
        // contains '!' matches only literally, never via '!x' escape tricks.
        CashbackOrder::create([
            'unique_item_key' => 'palette-wildcard-bang-1',
            'user_id' => $this->member->id,
            'order_id' => 'wow!deals',
            'item_id' => '3',
            'shopee_status' => 'Completed',
            'payout_status' => CashbackOrder::PAYOUT_PENDING,
        ]);
        CashbackOrder::create([
            'unique_item_key' => 'palette-wildcard-bang-decoy',
            'user_id' => $this->member->id,
            'order_id' => 'wowxdeals',
            'item_id' => '4',
            'shopee_status' => 'Completed',
            'payout_status' => CashbackOrder::PAYOUT_PENDING,
        ]);

        $response = $this->actingAsVerifiedAdmin($this->admin)
            ->postJson(route('filament.admin.palette.search'), ['query' => 'wow!'])
            ->assertOk();

        $titles = array_column($response->json('results'), 'title');
        $this->assertContains('wow!deals', $titles);
        $this->assertNotContains('wowxdeals', $titles);
    }

    public function test_record_search_withdrawal_by_transfer_code_prefix(): void
    {
        $withdrawal = Withdrawal::create([
            'user_id' => $this->member->id,
            'idempotency_key' => 'a1b2c3d4-0001-4000-8000-000000000001',
            'amount_vnd' => 50000,
            'fee_vnd' => 0,
            'net_amount_vnd' => 50000,
            'bank_code' => 'VCB',
            'bank_account_number' => '0123456789',
            'bank_account_name' => 'NGUYEN VAN A',
            'transfer_code' => 'SBW-TEST123',
            'status' => Withdrawal::STATUS_PENDING,
        ]);

        $response = $this->actingAsVerifiedAdmin($this->admin)
            ->postJson(route('filament.admin.palette.search'), ['query' => 'SBW-TEST'])
            ->assertOk();
        $withdrawalResults = array_values(array_filter(
            $response->json('results'),
            fn (array $result): bool => ($result['type'] ?? null) === 'withdrawal',
        ));
        $this->assertCount(1, $withdrawalResults);
        $this->assertSame($withdrawal->id, $withdrawalResults[0]['id']);
        $this->assertSame('SBW-TEST123', $withdrawalResults[0]['title']);
        $this->assertSame('Chờ duyệt', $withdrawalResults[0]['status']);

        // numeric → exact internal ID (a user with the same ID may also hit;
        // filter by type before asserting)
        $response = $this->actingAsVerifiedAdmin($this->admin)
            ->postJson(route('filament.admin.palette.search'), ['query' => (string) $withdrawal->id])
            ->assertOk();
        $withdrawalResults = array_values(array_filter(
            $response->json('results'),
            fn (array $result): bool => ($result['type'] ?? null) === 'withdrawal',
        ));
        $this->assertCount(1, $withdrawalResults);
        $this->assertSame($withdrawal->id, $withdrawalResults[0]['id']);
    }

    public function test_record_search_wallet_transaction_by_id_exact(): void
    {
        $transaction = WalletTransaction::create([
            'user_id' => $this->member->id,
            'type' => WalletTransaction::TYPE_UNLOCK_TO_AVAILABLE,
            'balance_bucket' => WalletTransaction::BUCKET_AVAILABLE,
            'amount_vnd' => 7000,
            'balance_before' => 0,
            'balance_after' => 7000,
        ]);
        $other = WalletTransaction::create([
            'user_id' => $this->member->id,
            'type' => WalletTransaction::TYPE_ADMIN_ADJUST,
            'balance_bucket' => WalletTransaction::BUCKET_AVAILABLE,
            'amount_vnd' => 1000,
            'balance_before' => 7000,
            'balance_after' => 8000,
        ]);

        $response = $this->actingAsVerifiedAdmin($this->admin)
            ->postJson(route('filament.admin.palette.search'), ['query' => (string) $transaction->id])
            ->assertOk();

        $walletResults = array_values(array_filter(
            $response->json('results'),
            fn (array $result): bool => ($result['type'] ?? null) === 'wallet_transaction',
        ));
        $this->assertCount(1, $walletResults);
        $this->assertSame($transaction->id, $walletResults[0]['id']);
        $this->assertSame('Cộng tiền hoàn khả dụng', $walletResults[0]['status']);

        // Non-numeric query never matches wallet transactions (exact-ID type only).
        $response = $this->actingAsVerifiedAdmin($this->admin)
            ->postJson(route('filament.admin.palette.search'), ['query' => 'Cộng'])
            ->assertOk();

        $walletResults = array_values(array_filter(
            $response->json('results'),
            fn (array $result): bool => ($result['type'] ?? null) === 'wallet_transaction',
        ));
        $this->assertSame([], $walletResults);
        $this->assertNotSame($other->id, $walletResults[0]['id'] ?? null);
    }

    public function test_record_search_short_and_long_queries(): void
    {
        // 1 char → empty results, still 200 with no-store header.
        $this->actingAsVerifiedAdmin($this->admin)
            ->postJson(route('filament.admin.palette.search'), ['query' => 'a'])
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('results', []);

        // 65-char query → trimmed to 64, no 500.
        $this->actingAsVerifiedAdmin($this->admin)
            ->postJson(route('filament.admin.palette.search'), ['query' => str_repeat('x', 65)])
            ->assertOk()
            ->assertJsonPath('results', []);

        // Missing query entirely → empty results, no 500.
        $this->actingAsVerifiedAdmin($this->admin)
            ->postJson(route('filament.admin.palette.search'), [])
            ->assertOk()
            ->assertJsonPath('results', []);

        // Array-valued query (query[]=x) → treated as empty, no warning/500.
        $this->actingAsVerifiedAdmin($this->admin)
            ->postJson(route('filament.admin.palette.search'), ['query' => ['x']])
            ->assertOk()
            ->assertJsonPath('results', []);
    }

    public function test_record_search_skips_type_without_view_permission(): void
    {
        CashbackOrder::create([
            'unique_item_key' => 'palette-perm-1',
            'user_id' => $this->member->id,
            'order_id' => 'PERMSKIP1',
            'item_id' => '1',
            'shopee_status' => 'Completed',
            'payout_status' => CashbackOrder::PAYOUT_PENDING,
        ]);
        Withdrawal::create([
            'user_id' => $this->member->id,
            'idempotency_key' => 'a1b2c3d4-0002-4000-8000-000000000002',
            'amount_vnd' => 50000,
            'fee_vnd' => 0,
            'net_amount_vnd' => 50000,
            'bank_code' => 'VCB',
            'bank_account_number' => '0123456789',
            'bank_account_name' => 'NGUYEN VAN A',
            'transfer_code' => 'PERMSKIP-W1',
            'status' => Withdrawal::STATUS_PENDING,
        ]);

        // Gate::before runs ahead of policies, so it can deny one type here.
        Gate::before(fn (?User $user, string $ability, array $arguments): ?bool => $ability === 'viewAny'
            && ($arguments[0] ?? null) === CashbackOrder::class ? false : null);

        $response = $this->actingAsVerifiedAdmin($this->admin)
            ->postJson(route('filament.admin.palette.search'), ['query' => 'PERMSKIP'])
            ->assertOk();

        $types = array_column($response->json('results'), 'type');
        $this->assertNotContains('cashback_order', $types);
        $this->assertContains('withdrawal', $types);
    }

    public function test_record_search_urls_point_to_view_or_user_edit_pages(): void
    {
        $order = CashbackOrder::create([
            'unique_item_key' => 'palette-url-1',
            'user_id' => $this->member->id,
            'order_id' => 'URLCHECK1',
            'item_id' => '1',
            'shopee_status' => 'Completed',
            'payout_status' => CashbackOrder::PAYOUT_PENDING,
        ]);
        $withdrawal = Withdrawal::create([
            'user_id' => $this->member->id,
            'idempotency_key' => 'a1b2c3d4-0003-4000-8000-000000000003',
            'amount_vnd' => 50000,
            'fee_vnd' => 0,
            'net_amount_vnd' => 50000,
            'bank_code' => 'VCB',
            'bank_account_number' => '0123456789',
            'bank_account_name' => 'NGUYEN VAN A',
            'transfer_code' => 'URLCHECK-W1',
            'status' => Withdrawal::STATUS_PENDING,
        ]);
        $transaction = WalletTransaction::create([
            'user_id' => $this->member->id,
            'type' => WalletTransaction::TYPE_WITHDRAWAL_HOLD,
            'balance_bucket' => WalletTransaction::BUCKET_AVAILABLE,
            'amount_vnd' => -50000,
            'balance_before' => 120000,
            'balance_after' => 70000,
        ]);

        $byType = fn (array $results, string $type): array => array_values(array_filter(
            $results,
            fn (array $result): bool => ($result['type'] ?? null) === $type,
        ));

        $response = $this->actingAsVerifiedAdmin($this->admin)
            ->postJson(route('filament.admin.palette.search'), ['query' => 'URLCHECK'])
            ->assertOk();
        $results = $response->json('results');

        $this->assertSame(
            CashbackOrderResource::getUrl('view', ['record' => $order->id]),
            $byType($results, 'cashback_order')[0]['url'] ?? null,
        );
        $this->assertSame(
            WithdrawalResource::getUrl('view', ['record' => $withdrawal->id]),
            $byType($results, 'withdrawal')[0]['url'] ?? null,
        );

        $response = $this->actingAsVerifiedAdmin($this->admin)
            ->postJson(route('filament.admin.palette.search'), ['query' => 'member@'])
            ->assertOk();

        $this->assertSame(
            UserResource::getUrl('edit', ['record' => $this->member->id]),
            $byType($response->json('results'), 'user')[0]['url'] ?? null,
        );

        $response = $this->actingAsVerifiedAdmin($this->admin)
            ->postJson(route('filament.admin.palette.search'), ['query' => (string) $transaction->id])
            ->assertOk();

        $this->assertSame(
            WalletTransactionResource::getUrl('view', ['record' => $transaction->id]),
            $byType($response->json('results'), 'wallet_transaction')[0]['url'] ?? null,
        );
    }

    public function test_record_search_is_throttled_after_sixty_requests(): void
    {
        // Short query short-circuits before any DB work, but the throttle
        // middleware still counts every request (throttle:60,1).
        for ($i = 0; $i < 60; $i++) {
            $this->actingAsVerifiedAdmin($this->admin)
                ->postJson(route('filament.admin.palette.search'), ['query' => 'a'])
                ->assertOk();
        }

        $this->actingAsVerifiedAdmin($this->admin)
            ->postJson(route('filament.admin.palette.search'), ['query' => 'a'])
            ->assertStatus(429);
    }
}
