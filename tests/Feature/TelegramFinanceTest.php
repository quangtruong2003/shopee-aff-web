<?php

namespace Tests\Feature;

use App\Models\AppSetting;
use App\Models\CashbackOrder;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Models\Withdrawal;
use App\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class TelegramFinanceTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = '123456:finance-fixture';

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.telegram.bot_token' => self::TOKEN, 'services.telegram.webhook_secret' => 'finance-secret', 'services.telegram.mini_app_enabled' => true, 'app.url' => 'https://cashback.example.test']);
        AppSetting::clearCache();
        Http::preventStrayRequests();
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 42]])]);
    }

    public function test_balances_and_withdrawal_history_are_current_masked_and_read_only(): void
    {
        $user = User::factory()->acceptedTerms()->create(['telegram_id' => 710001, 'available_balance' => 125001, 'pending_balance' => 23456, 'bank_code' => 'VCB', 'bank_account_number' => '0123456789', 'bank_account_name' => 'PRIVATE NAME']);
        $withdrawal = $this->withdrawal($user);
        $token = $this->launch($user);
        $this->withToken($token)->getJson('/api/telegram/mini-app/finance/wallet')->assertOk()
            ->assertJsonPath('balances.available', 125001)->assertJsonPath('balances.pending', 23456)->assertJsonPath('balances.held', 50001)
            ->assertJsonPath('bank.number', '•••• 6789')->assertDontSee('0123456789')->assertDontSee('PRIVATE NAME');
        $user->forceFill(['available_balance' => 135001])->save();
        $this->getJson('/api/telegram/mini-app/finance/wallet')->assertOk()->assertJsonPath('balances.available', 135001);
        $this->getJson('/api/telegram/mini-app/finance/ledger?tab=withdrawals&status=pending')->assertOk()
            ->assertJsonCount(1, 'items')->assertJsonPath('items.0.code', $withdrawal->transfer_code)->assertJsonPath('items.0.net', 49001)
            ->assertDontSee('0123456789')->assertDontSee('PRIVATE NAME')->assertJsonMissingPath('items.0.admin_note');
        $this->getJson('/api/telegram/mini-app/finance/withdrawals/'.$withdrawal->id)->assertOk()->assertJsonPath('item.status', 'pending');
        $this->postJson('/api/telegram/mini-app/finance/wallet', ['amount' => 100])->assertMethodNotAllowed();
        $this->assertDatabaseCount('wallet_transactions', 0);
        $this->assertDatabaseCount('withdrawals', 1);
        $this->assertSame(135001, $user->fresh()->available_balance);
    }

    public function test_order_groups_filters_and_ledger_pair_match_web_without_rate_leakage(): void
    {
        $user = User::factory()->acceptedTerms()->create(['telegram_id' => 710002, 'is_admin' => true]);
        $other = User::factory()->acceptedTerms()->create(['telegram_id' => 710003]);
        $order = $this->order($user, 'MIX', 'pending', 12000);
        $second = $this->order($user, 'MIX', 'unlocked', 8000);
        $this->order($other, 'MIX', 'pending', 99999);
        $this->ledger($user, $second, 'pending', -8000);
        $credit = $this->ledger($user, $second, 'available', 8000);
        $token = $this->launch($user);
        $this->withToken($token)->getJson('/api/telegram/mini-app/finance/orders?status=pending&q=MIX')->assertOk()
            ->assertJsonCount(1, 'items')->assertJsonPath('items.0.item_count', 2)->assertJsonPath('items.0.cashback', 20000)
            ->assertJsonPath('summary.pending', 12000)->assertJsonPath('summary.net', 8000)
            ->assertJsonMissingPath('items.0.cashback_rate_percent')->assertJsonMissingPath('items.0.net_commission_vnd');
        $this->getJson('/api/telegram/mini-app/finance/orders/detail?order_id=MIX')->assertOk()
            ->assertJsonCount(2, 'items')->assertJsonPath('items.1.credited_total', 8000)
            ->assertJsonMissingPath('items.0.raw_row_json')->assertJsonMissingPath('items.0.cashback_rate_percent');
        $this->getJson('/api/telegram/mini-app/finance/ledger')->assertOk()->assertJsonCount(1, 'items')
            ->assertJsonPath('items.0.id', $credit->id)->assertJsonPath('items.0.is_transfer', true);
        $this->getJson('/api/telegram/mini-app/finance/ledger/'.$credit->id)->assertOk()->assertJsonCount(2, 'entries')
            ->assertJsonPath('entries.0.amount', -8000)->assertJsonPath('entries.1.amount', 8000)->assertDontSee('INTERNAL RATE');
        $this->getJson('/api/telegram/mini-app/finance/ledger?bucket=pending')->assertOk()->assertJsonCount(1, 'items')->assertJsonPath('items.0.is_transfer', false);
        $this->actingAs($user)->get(route('orders.index', ['status' => 'pending', 'q' => 'MIX']))->assertOk()->assertSee('MIX')->assertSee('20.000');
        $this->assertDatabaseCount('wallet_transactions', 2);
        $this->assertDatabaseCount('cashback_orders', 3);
    }

    public function test_reads_are_owner_scoped_and_require_live_mini_app_session(): void
    {
        $a = User::factory()->acceptedTerms()->create(['telegram_id' => 710004]);
        $b = User::factory()->acceptedTerms()->create(['telegram_id' => 710005]);
        $order = $this->order($a, 'SECRET', 'unlocked', 20000);
        $tx = $this->ledger($a, $order, 'available', 20000);
        $withdrawal = $this->withdrawal($a);
        $this->getJson('/api/telegram/mini-app/finance/wallet')->assertUnauthorized();
        $token = $this->launch($b);
        $this->withToken($token)->getJson('/api/telegram/mini-app/finance/orders?user_id='.$a->id)->assertOk()->assertJsonCount(0, 'items');
        $this->getJson('/api/telegram/mini-app/finance/orders/detail?order_id=SECRET')->assertNotFound();
        $this->getJson('/api/telegram/mini-app/finance/ledger/'.$tx->id)->assertNotFound();
        $this->getJson('/api/telegram/mini-app/finance/withdrawals/'.$withdrawal->id)->assertNotFound();
        $this->getJson('/api/telegram/mini-app/finance/orders?page=10001')->assertUnprocessable();
        $this->deleteJson('/api/telegram/mini-app/session')->assertNoContent();
        $this->getJson('/api/telegram/mini-app/finance/wallet')->assertUnauthorized();
    }

    public function test_existing_wallet_service_updates_bot_mini_app_and_web_without_double_credit(): void
    {
        $user = User::factory()->acceptedTerms()->create(['telegram_id' => 710006, 'available_balance' => 10000, 'pending_balance' => 0]);
        $order = $this->order($user, 'SYNC', 'ready', 15001);
        $wallet = app(WalletService::class);
        $wallet->addPending($user, 15001, $order);
        $token = $this->launch($user);
        $this->withToken($token)->getJson('/api/telegram/mini-app/finance/wallet')->assertOk()->assertJsonPath('balances.pending', 15001);
        $this->assertTrue($wallet->unlockOrder($order, notifyTelegram: false));
        $this->assertFalse($wallet->unlockOrder($order, notifyTelegram: false));
        $this->getJson('/api/telegram/mini-app/account')->assertOk()->assertJsonPath('account.available_balance', 25001)->assertJsonPath('account.pending_balance', 0);
        $this->getJson('/api/telegram/mini-app/finance/orders?status=unlocked')->assertOk()->assertJsonPath('items.0.order_id', 'SYNC')->assertJsonPath('summary.net', 15001)->assertJsonPath('summary.ledger_mismatch', false);
        $this->getJson('/api/telegram/mini-app/finance/ledger')->assertOk()->assertJsonCount(2, 'items')->assertJsonPath('items.0.is_transfer', true);
        $web = $this->actingAs($user)->get(route('wallet.index'))->assertOk();
        $this->assertSame(25001, $web->viewData('user')->available_balance);
        $this->assertSame(0, $web->viewData('user')->pending_balance);

        foreach (['/vi', '/don SYNC', '/giaodich SYNC', '/lenhrut'] as $i => $command) {
            $this->postJson('/api/telegram/webhook', ['update_id' => 8000 + $i, 'message' => ['message_id' => $i + 1, 'from' => ['id' => 710006, 'first_name' => 'Minh'], 'chat' => ['id' => 710006, 'type' => 'private'], 'text' => $command]], ['X-Telegram-Bot-Api-Secret-Token' => 'finance-secret'])->assertOk();
        }
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/sendMessage') && str_contains($request['text'], '25.001 đ'));
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/sendMessage') && str_contains($request['text'], 'Mã đơn: <code>SYNC</code>'));
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/sendMessage') && str_contains($request['text'], 'Chờ duyệt → Khả dụng'));
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/sendMessage') && str_contains($request['text'], 'Chưa có giao dịch phù hợp'));
        $this->assertSame(25001, $user->fresh()->available_balance);
        $this->assertDatabaseCount('wallet_transactions', 3);
    }

    public function test_history_pagination_date_range_and_withdrawal_refund_details(): void
    {
        $user = User::factory()->acceptedTerms()->create(['telegram_id' => 710007]);
        $this->freezeTime();
        foreach (range(1, 12) as $i) {
            $order = $this->order($user, 'PAGE-'.$i, 'pending', 1000);
            $order->forceFill(['ordered_at' => now()->subDays($i)])->save();
        }
        $withdrawal = $this->withdrawal($user);
        $withdrawal->forceFill(['status' => 'rejected', 'processed_at' => now()])->save();
        WalletTransaction::create(['user_id' => $user->id, 'type' => 'withdrawal_refund', 'balance_bucket' => 'available', 'amount_vnd' => 50001, 'balance_before' => 0, 'balance_after' => 50001, 'reference_type' => $withdrawal->getMorphClass(), 'reference_id' => $withdrawal->id]);
        $token = $this->launch($user);
        $this->withToken($token)->getJson('/api/telegram/mini-app/finance/orders')->assertOk()->assertJsonCount(10, 'items')->assertJsonPath('has_more', true)->assertJsonPath('items.0.order_id', 'PAGE-1');
        $this->getJson('/api/telegram/mini-app/finance/orders?page=2')->assertOk()->assertJsonCount(2, 'items')->assertJsonPath('has_more', false);
        $this->getJson('/api/telegram/mini-app/finance/orders?range=7')->assertOk()->assertJsonPath('total', 6);
        $this->getJson('/api/telegram/mini-app/finance/withdrawals/'.$withdrawal->id)->assertOk()->assertJsonPath('refund', 50001)->assertJsonPath('item.status', 'rejected');
        $this->getJson('/api/telegram/mini-app/finance/wallet')->assertOk()->assertJsonPath('balances.held', 0);
        $this->getJson('/api/telegram/mini-app/finance/ledger?tab=withdrawals&status=pending')->assertOk()->assertJsonCount(0, 'items');
        $this->getJson('/api/telegram/mini-app/finance/ledger/999999999999999999999999999')->assertNotFound();
    }

    private function launch(User $user): string
    {
        $fields = ['auth_date' => (string) now()->timestamp, 'user' => json_encode(['id' => (int) $user->telegram_id, 'first_name' => 'Minh'], JSON_THROW_ON_ERROR)];
        ksort($fields);
        $pairs = [];
        foreach ($fields as $key => $value) {
            $pairs[] = $key.'='.$value;
        }
        $fields['hash'] = hash_hmac('sha256', implode("\n", $pairs), hash_hmac('sha256', self::TOKEN, 'WebAppData', true));

        return $this->postJson('/api/telegram/mini-app/session', ['init_data' => http_build_query($fields, '', '&', PHP_QUERY_RFC3986)])->assertCreated()->json('token');
    }

    private function order(User $user, string $code, string $status, int $amount): CashbackOrder
    {
        return CashbackOrder::create(['unique_item_key' => $user->id.':'.$code.':'.$status, 'user_id' => $user->id, 'order_id' => $code, 'item_name' => 'Fixture '.$status, 'shopee_status' => 'Pending', 'payout_status' => $status, 'order_amount_vnd' => 100000, 'net_commission_vnd' => 30000, 'cashback_rate_percent' => 87, 'cashback_amount_vnd' => $amount, 'unlocked_amount_vnd' => $status === 'unlocked' ? $amount : 0, 'ordered_at' => now()->subDay(), 'raw_row_json' => ['secret' => 'INTERNAL RATE']]);
    }

    private function ledger(User $user, CashbackOrder $order, string $bucket, int $amount): WalletTransaction
    {
        return WalletTransaction::create(['user_id' => $user->id, 'operation_id' => sprintf('00000000-0000-4000-8000-%012d', $order->id), 'reference_type' => $order->getMorphClass(), 'reference_id' => $order->id, 'type' => 'unlock_to_available', 'balance_bucket' => $bucket, 'amount_vnd' => $amount, 'balance_before' => $bucket === 'pending' ? -$amount : 0, 'balance_after' => $bucket === 'pending' ? 0 : $amount, 'note' => 'INTERNAL RATE 87%']);
    }

    private function withdrawal(User $user): Withdrawal
    {
        return Withdrawal::create(['user_id' => $user->id, 'amount_vnd' => 50001, 'fee_vnd' => 1000, 'net_amount_vnd' => 49001, 'bank_code' => 'VCB', 'bank_account_number' => '0123456789', 'bank_account_name' => 'PRIVATE NAME', 'transfer_code' => 'RT'.str_pad((string) $user->id, 10, '0', STR_PAD_LEFT), 'status' => 'pending', 'admin_note' => 'INTERNAL RATE']);
    }
}
