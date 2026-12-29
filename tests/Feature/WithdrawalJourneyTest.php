<?php

namespace Tests\Feature;

use App\Jobs\SendTelegramMessageJob;
use App\Models\AffiliateAccount;
use App\Models\AppSetting;
use App\Models\CashbackOrder;
use App\Models\ConvertedLink;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Models\Withdrawal;
use App\Services\ShopeeReportImportService;
use App\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class WithdrawalJourneyTest extends TestCase
{
    use RefreshDatabase;

    public function test_converted_purchase_report_becomes_withdrawable_and_rejected_hold_is_returned(): void
    {
        Http::fake(['https://api.telegram.org/botfixture-token/sendMessage' => Http::response(['ok' => true])]);
        AppSetting::current()->update(['auto_unlock_completed' => false, 'withdrawal_fee_vnd' => 2000, 'telegram_bot_token' => 'fixture-token', 'telegram_bot_username' => 'FixtureBot']);
        AffiliateAccount::create(['name' => 'Shopee journey', 'affiliate_id' => '17335480149', 'is_active' => true]);
        $admin = User::factory()->create(['is_admin' => true]);
        $user = User::factory()->acceptedTerms()->create([
            'bank_code' => 'VCB',
            'bank_account_number' => '0123456789',
            'bank_account_name' => 'NGUYEN VAN AN',
            'custom_cashback_rate' => 70,
            'telegram_id' => 123456789,
        ]);

        $result = $this->actingAs($user)->postJson(route('converter.convert'), ['input' => 'https://shopee.vn/product/123456789/45364504028'])
            ->assertOk()->assertJsonPath('ok', true);
        $link = ConvertedLink::findOrFail($result->json('converted_link_id'));
        $this->assertSame($user->id, $link->user_id);
        $this->assertStringContainsString($link->attribution_code, $result->json('affiliate_link'));

        $this->importPurchase($admin, $user, $link, 'Pending');
        $order = CashbackOrder::where('order_id', 'ORDER-JOURNEY')->sole();
        $this->assertSame($user->id, $order->user_id);
        $this->assertSame($link->id, $order->converted_link_id);
        $this->assertSame(70000, $user->fresh()->pending_balance);
        $this->assertSame(0, $user->fresh()->available_balance);
        $this->get(route('wallet.index'))->assertOk()->assertSee('70.000đ');
        $this->postJson(route('wallet.preview'), ['amount_vnd' => 50000])->assertUnprocessable();

        Queue::fake([SendTelegramMessageJob::class]);
        $this->importPurchase($admin, $user, $link, 'Completed');
        $wallet = app(WalletService::class);
        $this->assertSame(CashbackOrder::PAYOUT_UNLOCKED, $order->fresh()->payout_status);
        $this->assertSame(0, $user->fresh()->pending_balance);
        $this->assertSame(70000, $user->fresh()->available_balance);

        Queue::assertPushed(SendTelegramMessageJob::class, fn (SendTelegramMessageJob $job): bool => (int) $job->chatId === 123456789);
        Queue::fake([SendTelegramMessageJob::class]);
        $this->withCredentials()->withCookie(config('session.cookie'), session()->getId());
        $review = $this->postJson(route('wallet.preview'), ['amount_vnd' => 50000])
            ->assertOk()->assertJsonPath('fee', 2000)->assertJsonPath('net', 48000)->assertJsonPath('balance_after', 20000)->json();
        $token = $review['token'];
        $this->postJson(route('wallet.withdraw.otp'), ['method' => 'telegram', 'confirmation' => $token])->assertOk();
        $job = Queue::pushed(SendTelegramMessageJob::class)->sole();
        $this->assertSame(1, preg_match('/<b>(\d{6})<\/b>/', $job->htmlMessage, $matches));
        $otp = $matches[1];
        $payload = ['method' => 'telegram', 'confirmation' => $token, 'otp' => $otp];
        $result = $this->postJson(route('wallet.withdraw'), $payload)->assertOk()->assertJsonPath('status', 'pending');
        $this->postJson(route('wallet.withdraw'), $payload)->assertOk()->assertJsonPath('id', $result->json('id'));
        $this->get($result->json('url'))->assertOk()->assertSee('Đã gửi yêu cầu rút tiền');
        $this->assertSame(20000, $user->fresh()->available_balance);

        $withdrawal = Withdrawal::findOrFail($result->json('id'));
        $wallet->rejectWithdrawal($withdrawal, $admin, 'Từ chối trong môi trường kiểm thử');
        $this->assertSame(70000, $user->fresh()->available_balance);
        $this->assertSame(0, $user->fresh()->pending_balance);
        $this->assertSame([
            ['pending', 70000, 70000],
            ['pending', -70000, 0],
            ['available', 70000, 70000],
            ['available', -50000, 20000],
            ['available', 50000, 70000],
        ], WalletTransaction::where('user_id', $user->id)->orderBy('id')->get()->map(
            fn (WalletTransaction $row): array => [$row->balance_bucket, $row->amount_vnd, $row->balance_after],
        )->all());
    }

    private function importPurchase(User $admin, User $user, ConvertedLink $link, string $status): void
    {
        $path = tempnam(sys_get_temp_dir(), 'shopee-journey-');
        try {
            $csv = fopen($path, 'wb');
            fputcsv($csv, ['Order ID', 'Item ID', 'Order Status', 'Purchase Value', 'Net Commission', 'Sub_id1', 'Sub_id4'], escape: '');
            fputcsv($csv, ['ORDER-JOURNEY', '45364504028', $status, 500000, 100000, $user->attribution_code, $link->attribution_code], escape: '');
            fclose($csv);
            app(ShopeeReportImportService::class)->commit($path, $admin, 'purchase-journey.csv');
        } finally {
            unlink($path);
        }
    }
}
