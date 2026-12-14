<?php

namespace Tests\Feature;

use App\Models\AffiliateAccount;
use App\Models\AppSetting;
use App\Models\CashbackOrder;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Models\Withdrawal;
use App\Services\ShopeeAffiliateService;
use App\Services\ShopeeReportImportService;
use App\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class AccountMergeTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/telegram/mini-app';

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.telegram.bot_token' => '123456:merge-fixture', 'services.telegram.mini_app_enabled' => true, 'services.telegram.account_merge_enabled' => true, 'app.url' => 'https://fixture.example.test']);
        AppSetting::clearCache();
        AppSetting::current()->update(['default_cashback_rate' => 70, 'auto_unlock_completed' => false]);
        AffiliateAccount::create(['name' => 'Merge fixture', 'affiliate_id' => '17300001111', 'is_active' => true]);
        Http::preventStrayRequests();
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 42]])]);
    }

    public function test_dual_confirmation_conserves_ledger_and_routes_late_attribution(): void
    {
        [$source, $target] = $this->members();
        $wallet = app(WalletService::class);
        $wallet->recordLedgerEntry($source, 'admin_adjust', 'available', 12000);
        $wallet->recordLedgerEntry($target, 'admin_adjust', 'available', 3000);
        $link = app(ShopeeAffiliateService::class)->convertForUser('https://shopee.vn/product/100/200', $source)['converted_link'];
        $oldLink = $link->affiliate_link;
        $oldSub = $link->sub_id;
        $oldCode = $source->attribution_code;
        $this->import($oldCode, $link->attribution_code, 'BEFORE', 10000);
        $sourceLedger = $source->walletTransactions()->orderBy('id')->get()->map->getAttributes()->all();
        $token = $this->launch($source);
        $start = $this->start($target);
        $id = $start['id'];
        $this->withToken($token)->postJson(self::API.'/merge/claim', ['merge_code' => $start['code']])->assertOk()
            ->assertJsonPath('preview.total.available', 15000)->assertJsonPath('preview.total.pending', 7000)->assertJsonPath('preview.reasons', []);
        $this->postJson(route('profile.merge.confirm', $id), ['confirmed' => true])->assertConflict();
        $this->postJson(self::API.'/merge/'.$id.'/confirm', ['confirmed' => true])->assertOk()->assertJsonPath('status', 'confirmed');
        $this->getJson(route('profile.merge.status', $id))->assertOk()->assertJsonPath('status', 'confirmed');
        $this->postJson(route('profile.merge.confirm', $id), ['confirmed' => true])->assertOk()->assertJsonPath('status', 'completed');
        $this->assertSame(0, $source->fresh()->available_balance);
        $this->assertSame(0, $source->fresh()->pending_balance);
        $this->assertSame($target->id, (int) $source->fresh()->merged_into_user_id);
        $this->assertSame(15000, $target->fresh()->available_balance);
        $this->assertSame(7000, $target->fresh()->pending_balance);
        $this->assertSame($oldCode, $source->fresh()->attribution_code);
        $this->assertSame($oldLink, $link->fresh()->affiliate_link);
        $this->assertSame($oldSub, $link->fresh()->sub_id);
        $this->assertSame($target->id, $link->fresh()->user_id);
        $this->assertSame($sourceLedger, WalletTransaction::query()->whereIn('id', array_column($sourceLedger, 'id'))->orderBy('id')->get()->map->getAttributes()->all());
        $this->assertDatabaseHas('attribution_aliases', ['source_user_id' => $source->id, 'canonical_user_id' => $target->id, 'attribution_code' => $oldCode]);
        $this->assertSame(0, (int) WalletTransaction::query()->where('type', 'account_merge')->sum('amount_vnd'));
        $this->getJson(self::API.'/account')->assertUnauthorized();

        $newToken = $this->launch($source, 981001);
        $this->withToken($newToken)->getJson(self::API.'/account')->assertOk()->assertJsonPath('account.member_code', $target->trackingCode());
        $this->import($oldCode, $link->attribution_code, 'LATE', 20000);
        $this->import($oldCode, $link->attribution_code, 'LATE', 20000);
        $this->import($oldCode, '', 'CAMPAIGN', 10000);
        $this->assertSame(28000, $target->fresh()->pending_balance);
        $this->assertSame(0, $source->fresh()->pending_balance);
        $this->assertSame(3, CashbackOrder::query()->where('user_id', $target->id)->count());
        $this->getJson(self::API.'/finance/ledger')->assertOk();
        $this->getJson(self::API.'/finance/orders')->assertOk()->assertJsonPath('summary.pending', 28000);
        $this->assertDatabaseCount('attribution_aliases', 1);
    }

    public function test_conflict_requires_review_without_moving_money_and_no_admin_merge(): void
    {
        [$source, $target] = $this->members();
        $source->forceFill(['available_balance' => 5000, 'withdrawal_locked' => true])->save();
        $token = $this->launch($source);
        $start = $this->start($target);
        $this->withToken($token)->postJson(self::API.'/merge/claim', ['merge_code' => $start['code']])->assertOk()
            ->assertJsonPath('preview.reasons', ['restriction_or_policy', 'ledger_mismatch']);
        $this->postJson(self::API.'/merge/'.$start['id'].'/confirm', ['confirmed' => true])->assertOk();
        $this->postJson(route('profile.merge.confirm', $start['id']), ['confirmed' => true])->assertOk()->assertJsonPath('status', 'review');
        $this->assertSame(5000, $source->fresh()->available_balance);
        $this->assertNull($target->fresh()->telegram_id);
        $this->assertDatabaseCount('attribution_aliases', 0);
        $this->assertDatabaseCount('wallet_transactions', 0);
    }

    public function test_replay_foreign_session_and_stale_preview_are_rejected(): void
    {
        [$source, $target] = $this->members();
        $token = $this->launch($source);
        $second = $this->launch($source);
        $start = $this->start($target);
        $this->withToken($token)->postJson(self::API.'/merge/claim', ['merge_code' => $start['code']])->assertOk();
        $this->postJson(self::API.'/merge/claim', ['merge_code' => $start['code']])->assertNotFound();
        $this->withToken($second)->postJson(self::API.'/merge/'.$start['id'].'/confirm', ['confirmed' => true])->assertConflict();
        app(WalletService::class)->recordLedgerEntry($source, 'admin_adjust', 'available', 5000);
        $this->withToken($token)->postJson(self::API.'/merge/'.$start['id'].'/confirm', ['confirmed' => true])->assertConflict();
        $this->assertDatabaseCount('attribution_aliases', 0);
    }

    public function test_revoking_confirmed_source_session_blocks_final_merge(): void
    {
        [$source, $target] = $this->members();
        $token = $this->launch($source);
        $start = $this->start($target);
        $this->withToken($token)->postJson(self::API.'/merge/claim', ['merge_code' => $start['code']])->assertOk();
        $this->postJson(self::API.'/merge/'.$start['id'].'/confirm', ['confirmed' => true])->assertOk();
        $this->deleteJson(self::API.'/sessions')->assertOk();
        $this->postJson(route('profile.merge.confirm', $start['id']), ['confirmed' => true])->assertUnauthorized();
        $this->assertDatabaseCount('attribution_aliases', 0);
    }

    public function test_session_listing_and_revocation_are_owner_scoped(): void
    {
        [$source, $target] = $this->members();
        $token = $this->launch($source);
        $second = $this->launch($source);
        $other = User::factory()->acceptedTerms()->create(['telegram_id' => 981002]);
        $otherToken = $this->launch($other);
        $otherId = DB::table('telegram_mini_app_sessions')->where('user_id', $other->id)->value('id');
        $this->withToken($token)->getJson(self::API.'/sessions')->assertOk()->assertJsonCount(2, 'sessions')->assertJsonMissingPath('sessions.0.token_hash');
        $this->deleteJson(self::API.'/sessions/'.$otherId)->assertNotFound();
        $secondId = DB::table('telegram_mini_app_sessions')->where('token_hash', hash('sha256', $second))->value('id');
        $this->deleteJson(self::API.'/sessions/'.$secondId)->assertOk();
        $this->withToken($second)->getJson(self::API.'/account')->assertUnauthorized();
        $this->withToken($otherToken)->getJson(self::API.'/account')->assertOk();
    }

    public function test_empty_merge_and_stale_source_ledger_writes_fail_closed(): void
    {
        [$source, $target] = $this->members();
        $token = $this->launch($source);
        $start = $this->start($target);
        $this->withToken($token)->postJson(self::API.'/merge/claim', ['merge_code' => $start['code']])->assertOk()->assertJsonPath('preview.reasons', []);
        $this->postJson(self::API.'/merge/'.$start['id'].'/confirm', ['confirmed' => true])->assertOk();
        $this->postJson(route('profile.merge.confirm', $start['id']), ['confirmed' => true])->assertOk()->assertJsonPath('status', 'completed');
        $this->assertDatabaseCount('wallet_transactions', 0);
        $this->assertDatabaseCount('attribution_aliases', 1);
        try {
            app(WalletService::class)->recordLedgerEntry($source, 'admin_adjust', 'available', 10);
            $this->fail('Archived source accepted a financial write.');
        } catch (\DomainException) {
            $this->assertSame(0, $source->fresh()->available_balance);
        }
    }

    public function test_merge_rolls_back_when_a_ledger_write_fails(): void
    {
        [$source, $target] = $this->members();
        app(WalletService::class)->recordLedgerEntry($source, 'admin_adjust', 'available', 12000);
        $token = $this->launch($source);
        $start = $this->start($target);
        $this->withToken($token)->postJson(self::API.'/merge/claim', ['merge_code' => $start['code']])->assertOk();
        $this->postJson(self::API.'/merge/'.$start['id'].'/confirm', ['confirmed' => true])->assertOk();
        WalletTransaction::creating(function (WalletTransaction $row) use ($target): void {
            if ($row->type === 'account_merge' && (int) $row->user_id === $target->id) {
                throw new \RuntimeException('Fixture rollback');
            }
        });
        $this->postJson(route('profile.merge.confirm', $start['id']), ['confirmed' => true])->assertServerError();
        $this->assertSame(12000, $source->fresh()->available_balance);
        $this->assertSame(0, $target->fresh()->available_balance);
        $this->assertNull($source->fresh()->merged_into_user_id);
        $this->assertSame(981001, $source->fresh()->telegram_id);
        $this->assertDatabaseCount('wallet_transactions', 1);
        $this->assertDatabaseCount('attribution_aliases', 0);
        $this->getJson(self::API.'/account')->assertOk();
    }

    public function test_pending_withdrawal_or_existing_email_requires_review_and_admin_cannot_start(): void
    {
        [$source, $target] = $this->members();
        $source->forceFill(['email' => 'existing-source@example.test', 'email_verified_at' => now()])->save();
        Withdrawal::create(['user_id' => $source->id, 'amount_vnd' => 50000, 'fee_vnd' => 1000, 'net_amount_vnd' => 49000, 'bank_code' => 'VCB', 'bank_account_number' => '1234567890', 'bank_account_name' => 'FIXTURE', 'transfer_code' => 'RT9000000001', 'status' => 'pending']);
        $token = $this->launch($source);
        $start = $this->start($target);
        $this->withToken($token)->postJson(self::API.'/merge/claim', ['merge_code' => $start['code']])->assertOk()
            ->assertJsonPath('preview.reasons', ['credential_conflict', 'pending_withdrawal']);
        $this->postJson(self::API.'/merge/'.$start['id'].'/confirm', ['confirmed' => true])->assertOk();
        $this->postJson(route('profile.merge.confirm', $start['id']), ['confirmed' => true])->assertOk()->assertJsonPath('status', 'review');
        $this->assertDatabaseHas('withdrawals', ['user_id' => $source->id, 'status' => 'pending']);
        $admin = User::factory()->acceptedTerms()->create(['is_admin' => true]);
        $this->actingAs($admin)->postJson(route('profile.merge.start'), ['current_password' => 'password'])->assertForbidden();
    }

    private function members(): array
    {
        return [
            User::factory()->acceptedTerms()->create(['telegram_id' => 981001, 'email' => null, 'email_verified_at' => null, 'password' => null]),
            User::factory()->acceptedTerms()->create(['telegram_id' => null, 'password' => 'fixture-password-123']),
        ];
    }

    private function start(User $target): array
    {
        $this->actingAs($target)->get(route('profile.merge.show'))->assertOk();
        $this->withCredentials()->withCookie(config('session.cookie'), session()->getId());
        $result = $this->postJson(route('profile.merge.start'), ['current_password' => 'fixture-password-123'])->assertOk()->json();
        $this->withCookie(config('session.cookie'), session()->getId());

        return $result;
    }

    private function launch(User $user, ?int $telegramId = null): string
    {
        $fields = ['auth_date' => (string) now()->timestamp, 'query_id' => (string) Str::uuid(), 'user' => json_encode(['id' => $telegramId ?? $user->telegram_id, 'first_name' => 'Fixture'], JSON_THROW_ON_ERROR)];
        ksort($fields);
        $pairs = [];
        foreach ($fields as $key => $value) {
            $pairs[] = $key.'='.$value;
        }
        $fields['hash'] = hash_hmac('sha256', implode("\n", $pairs), hash_hmac('sha256', '123456:merge-fixture', 'WebAppData', true));

        return $this->postJson(self::API.'/session', ['init_data' => http_build_query($fields, '', '&', PHP_QUERY_RFC3986)])->assertCreated()->json('token');
    }

    private function import(string $member, string $link, string $order, int $commission): void
    {
        $path = tempnam(sys_get_temp_dir(), 'merge-report-');
        try {
            $file = fopen($path, 'wb');
            fputcsv($file, ['Order ID', 'Item ID', 'Item Name', 'Order Status', 'Purchase Value', 'Net Affiliate Commission', 'Sub_id1', 'Sub_id4', 'Purchase Time'], ',', '"', '');
            fputcsv($file, [$order, '200', 'Fixture', 'Pending', 100000, $commission, $member, $link, '2026-12-14 10:00:00'], ',', '"', '');
            fclose($file);
            app(ShopeeReportImportService::class)->commit($path, null, 'fixture.csv');
        } finally {
            unlink($path);
        }
    }
}
