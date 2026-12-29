<?php

namespace Tests\Feature;

use App\Jobs\SendTelegramMessageJob;
use App\Models\AffiliateAccount;
use App\Models\AppSetting;
use App\Models\CashbackOrder;
use App\Models\ConvertedLink;
use App\Models\ImportBatch;
use App\Models\TelegramLinkToken;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Models\Withdrawal;
use App\Services\ShopeeAffiliateService;
use App\Services\ShopeeReportImportService;
use App\Services\WalletService;
use App\Support\VietnamBanks;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use LogicException;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer as XlsxWriter;
use Tests\TestCase;

class CashbackCoreTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<int, string> */
    private array $tempFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $path) {
            if (is_file($path)) {
                @unlink($path);
            }
        }

        parent::tearDown();
    }

    public function test_app_setting_singleton_and_telegram_first_users_and_link_tokens(): void
    {
        $settings = AppSetting::current();
        $this->assertSame(70, $settings->default_cashback_rate);
        $this->assertTrue($settings->auto_unlock_completed);
        $this->assertSame(50000, $settings->first_withdrawal_min_vnd);
        $this->assertSame(10000, $settings->subsequent_withdrawal_min_vnd);

        $settings->update(['default_cashback_rate' => 75]);
        $this->assertSame(75, AppSetting::current()->default_cashback_rate);

        // Multiple Telegram-first users with nullable email and password must be allowed.
        $tg1 = User::create([
            'name' => 'Telegram User 1',
            'email' => null,
            'password' => null,
            'telegram_id' => 5123456789,
            'telegram_username' => 'tguser1',
        ]);
        $tg2 = User::create([
            'name' => 'Telegram User 2',
            'email' => null,
            'password' => null,
            'telegram_id' => 5987654321,
            'telegram_username' => 'tguser2',
        ]);

        $this->assertNull($tg1->email);
        $this->assertNull($tg2->password);
        $this->assertSame('u'.$tg1->id, $tg1->trackingCode());

        // Single-use expiring TelegramLinkToken
        $token = TelegramLinkToken::issue($tg1, TelegramLinkToken::PURPOSE_MAGIC_LOGIN, 10);
        $this->assertSame(hash('sha256', $token->plainToken), $token->fresh()->token);
        $this->assertNull(TelegramLinkToken::findValid($token->fresh()->token, TelegramLinkToken::PURPOSE_MAGIC_LOGIN));
        $this->assertNotNull(TelegramLinkToken::findValid($token->plainToken, TelegramLinkToken::PURPOSE_MAGIC_LOGIN));
        $this->assertNull(TelegramLinkToken::findValid($token->plainToken, TelegramLinkToken::PURPOSE_LINK_TELEGRAM));
        $this->assertTrue($token->consume());
        $this->assertFalse($token->consume()); // Second consume must fail
        $this->assertNull(TelegramLinkToken::findValid($token->plainToken, TelegramLinkToken::PURPOSE_MAGIC_LOGIN));
    }

    public function test_vietnam_banks_catalog_normalization_and_vietqr_url(): void
    {
        $this->assertGreaterThanOrEqual(40, count(VietnamBanks::all()));
        $this->assertSame('970436', VietnamBanks::binFor('VCB'));
        $this->assertSame('970436', VietnamBanks::binFor('vcb'));
        $this->assertSame('970436', VietnamBanks::binFor('970436'));
        $this->assertSame('970422', VietnamBanks::binFor('MB'));
        $this->assertTrue(VietnamBanks::isValid('TCB'));
        $this->assertFalse(VietnamBanks::isValid('NOTABANK'));

        $this->assertSame('NGUYEN VAN DAT', VietnamBanks::normalizeAccountName('  Nguyễn Văn Đạt  '));
        $this->assertSame('TRAN THI MY PHUONG', VietnamBanks::normalizeAccountName('Trần Thị Mỹ Phượng 123'));

        $qrUrl = VietnamBanks::buildVietQrUrl('VCB', '0123 456 789', 50000, 'HOANTIEN12', 'Nguyễn Văn Đạt');
        $this->assertStringStartsWith('data:image/svg+xml;base64,', $qrUrl);
        $this->assertStringContainsString('540550000', VietnamBanks::buildVietQrPayload('VCB', '0123456789', 50000, 'HOANTIEN12'));
    }

    public function test_shopee_affiliate_service_convert_for_user_locks_snapshot_and_sub4(): void
    {
        AffiliateAccount::create([
            'name' => 'Main',
            'affiliate_id' => '17300001111',
            'default_sub2' => 'cb',
            'default_sub3' => 'messenger',
            'is_active' => true,
        ]);

        AppSetting::current()->update(['default_cashback_rate' => 70]);
        $vipUser = User::factory()->acceptedTerms()->create(['custom_cashback_rate' => 85]);
        $normalUser = User::factory()->create(['legal_registration_pending' => true]);

        $service = app(ShopeeAffiliateService::class);

        $vipRes = $service->convertForUser(
            input: 'https://shopee.vn/Ao-Thun-i.1608621545.43363310862?utm_source=fb&sp_atk=abc',
            user: $vipUser,
            source: ConvertedLink::SOURCE_WEB,
        );

        $this->assertSame(85, $vipRes['cashback_rate_snapshot']);
        $this->assertSame("{$vipUser->attribution_code}-cb-messenger-{$vipRes['converted_link']->attribution_code}", $vipRes['sub_id']);
        $this->assertSame(
            "https://s.shopee.vn/an_redir?origin_link=https%3A%2F%2Fshopee.vn%2Fproduct%2F1608621545%2F43363310862&affiliate_id=17300001111&sub_id={$vipUser->attribution_code}-cb-messenger-{$vipRes['converted_link']->attribution_code}",
            $vipRes['affiliate_link']
        );

        $this->assertDatabaseHas('converted_links', [
            'id' => $vipRes['converted_link_id'],
            'user_id' => $vipUser->id,
            'source' => 'web',
            'cashback_rate_snapshot' => 85,
            'sub_id' => "{$vipUser->attribution_code}-cb-messenger-{$vipRes['converted_link']->attribution_code}",
            'raw_input' => 'https://shopee.vn/product/1608621545/43363310862',
            'ip_address' => null,
        ]);

        // Normal user gets default rate, guest gets sub1=guest
        $normalRes = $service->convertForUser(
            input: 'https://shopee.vn/product/111/222',
            user: $normalUser,
            source: ConvertedLink::SOURCE_TELEGRAM,
            campaign: 'sale1212',
        );
        $this->assertSame(70, $normalRes['cashback_rate_snapshot']);
        $this->assertSame("{$normalUser->attribution_code}-sale1212-tg-{$normalRes['converted_link']->attribution_code}", $normalRes['sub_id']);

        $guestRes = $service->convertForUser('https://shopee.vn/product/333/444');
        $this->assertSame("guest-cb-messenger-c{$guestRes['converted_link_id']}", $guestRes['sub_id']);
    }

    public function test_shopee_affiliate_service_bulk_text_replaces_only_shopee_links_and_preserves_captions(): void
    {
        AffiliateAccount::create([
            'name' => 'Main',
            'affiliate_id' => '17300002222',
            'is_active' => true,
        ]);

        Http::fake([
            'https://vn.shp.ee/deal2' => Http::response('', 302, [
                'Location' => 'https://shopee.vn/San-Pham-2-i.555.666?smtt=0.1',
            ]),
        ]);

        $admin = User::factory()->create(['is_admin' => true]);
        $service = app(ShopeeAffiliateService::class);

        $post = "🔥 DEAL SỐC HÔM NAY 🔥\n"
            ."1. Áo khoác giảm 50%: https://shopee.vn/Ao-Khoac-i.111.222?utm_source=other\n"
            ."2. Tai nghe Bluetooth: https://vn.shp.ee/deal2!\n"
            ."3. Link trang chủ không phải SP: https://shopee.vn/flash_sale\n"
            .'👉 Tham gia kênh Telegram: https://t.me/sandeal_demo';

        $res = $service->convertBulkText($post, $admin, ConvertedLink::SOURCE_TELEGRAM, 'flash12');

        $this->assertSame(2, $res['converted_count']);
        $this->assertSame(1, $res['failed_count']);
        $this->assertSame('NOT_PRODUCT_URL', $res['failed'][0]['code']);

        $link1 = $res['converted'][0]['affiliate_link'];
        $link2 = $res['converted'][1]['affiliate_link'];

        $this->assertStringContainsString('🔥 DEAL SỐC HÔM NAY 🔥', $res['text']);
        $this->assertStringContainsString("1. Áo khoác giảm 50%: {$link1}\n", $res['text']);
        $this->assertStringContainsString("2. Tai nghe Bluetooth: {$link2}!\n", $res['text']);
        $this->assertStringContainsString('3. Link trang chủ không phải SP: https://shopee.vn/flash_sale', $res['text']);
        $this->assertStringContainsString('👉 Tham gia kênh Telegram: https://t.me/sandeal_demo', $res['text']);
        $this->assertStringContainsString('sub_id='.$res['converted'][0]['sub_id'], $link1);
        $this->assertStringContainsString('sub_id='.$res['converted'][1]['sub_id'], $link2);
    }

    public function test_wallet_service_two_tier_limits_anti_abuse_immutable_ledger_and_vietqr(): void
    {
        Queue::fake();

        $admin = User::factory()->create([
            'is_admin' => true,
            'telegram_id' => 999000111,
        ]);

        $adminWithoutTelegram = User::factory()->create(['is_admin' => true, 'telegram_id' => null]);

        $user = User::factory()->create([
            'telegram_id' => 111222333,
            'bank_code' => 'VCB',
            'bank_account_number' => '0123456789',
            'bank_account_name' => 'Nguyễn Văn A',
        ]);

        $wallet = app(WalletService::class);

        // Admin credits 120,000 VND to available_balance
        $tx = $wallet->adjustBalance($user, WalletTransaction::BUCKET_AVAILABLE, 120000, 'Cộng thưởng test', $admin);
        $this->assertSame(0, $tx->balance_before);
        $this->assertSame(120000, $tx->balance_after);
        $this->assertSame(120000, $user->fresh()->available_balance);

        // Ledger immutability check: update and delete must throw LogicException
        try {
            $tx->update(['note' => 'tampered']);
            $this->fail('Expected LogicException when updating WalletTransaction');
        } catch (LogicException) {
            $this->assertTrue(true);
        }
        try {
            $tx->delete();
            $this->fail('Expected LogicException when deleting WalletTransaction');
        } catch (LogicException) {
            $this->assertTrue(true);
        }

        // First withdrawal tier: < 50,000 must fail
        $elig = $wallet->getWithdrawalEligibility($user->fresh());
        $this->assertTrue($elig['is_first_withdrawal']);
        $this->assertSame(50000, $elig['min_amount_vnd']);

        try {
            $wallet->createWithdrawal($user, 40000);
            $this->fail('Expected first withdrawal below 50,000 to be rejected');
        } catch (DomainException $e) {
            $this->assertStringContainsString('50.000', $e->getMessage());
        }

        // Create first withdrawal = 50,000 -> immediately deducts available_balance & notifies admin
        $wd1 = $wallet->createWithdrawal($user, 50000);
        $this->assertSame(70000, $user->fresh()->available_balance);
        $this->assertSame('NGUYEN VAN A', $wd1->bank_account_name);
        $this->assertMatchesRegularExpression('/^RT[0-9]{10}$/', $wd1->transfer_code);
        $this->assertStringStartsWith('data:image/svg+xml;base64,', (string) $wd1->vietQrUrl());
        Queue::assertPushed(SendTelegramMessageJob::class, fn (SendTelegramMessageJob $job) => $job->chatId === 999000111);
        Queue::assertPushed(SendTelegramMessageJob::class, fn (SendTelegramMessageJob $job) => $job->chatId === 111222333 && str_contains($job->htmlMessage, $wd1->transfer_code) && str_contains($job->htmlMessage, 'Chờ xử lý'));
        $this->assertTrue($adminWithoutTelegram->notifications()->get()->contains(fn ($notification) => ($notification->data['title'] ?? '') === 'Có yêu cầu rút tiền mới'));
        $this->assertSame(0, $user->notifications()->count());

        // Concurrent second pending withdrawal must be blocked
        try {
            $wallet->createWithdrawal($user, 50000);
            $this->fail('Expected second concurrent pending withdrawal to be blocked');
        } catch (DomainException $e) {
            $this->assertStringContainsString('chờ duyệt', $e->getMessage());
        }

        // Reject first withdrawal -> refunds full 50,000 AND does NOT unlock 10k tier!
        $wallet->rejectWithdrawal($wd1, $admin, 'Sai thông tin STK');
        $this->assertSame(120000, $user->fresh()->available_balance);
        $this->assertSame(Withdrawal::STATUS_REJECTED, $wd1->fresh()->status);

        try {
            $wallet->createWithdrawal($user, 10000);
            $this->fail('Rejected withdrawal must NOT unlock subsequent 10,000 tier');
        } catch (DomainException $e) {
            $this->assertStringContainsString('50.000', $e->getMessage());
        }

        // Create & approve withdrawal with 2,000 VND fee
        AppSetting::current()->update(['withdrawal_fee_vnd' => 2000]);
        $wd2 = $wallet->createWithdrawal($user, 60000);
        $this->assertMatchesRegularExpression('/^RT[0-9]{10}$/', $wd2->transfer_code);
        $this->assertNotSame($wd1->transfer_code, $wd2->transfer_code);
        $this->assertSame(2000, $wd2->fee_vnd);
        $this->assertSame(58000, $wd2->net_amount_vnd);
        $this->assertStringContainsString('540558000', VietnamBanks::buildVietQrPayload($wd2->bank_code, $wd2->bank_account_number, $wd2->net_amount_vnd, $wd2->transfer_code));

        $wallet->approveWithdrawal($wd2, $admin, 'Đã CK VCB');
        $this->assertSame(Withdrawal::STATUS_PAID, $wd2->fresh()->status);
        $this->assertSame(60000, $user->fresh()->available_balance);

        // Now user has 1 PAID withdrawal -> subsequent tier (10,000 VND) is unlocked!
        $eligAfter = $wallet->getWithdrawalEligibility($user->fresh());
        $this->assertFalse($eligAfter['is_first_withdrawal']);
        $this->assertSame(10000, $eligAfter['min_amount_vnd']);

        $wd3 = $wallet->createWithdrawal($user, 10000);
        $this->assertSame(10000, $wd3->amount_vnd);
        $this->assertSame(50000, $user->fresh()->available_balance);
        $wallet->approveWithdrawal($wd3, $admin);

        // Locked user cannot withdraw
        $user->forceFill(['withdrawal_locked' => true])->save();
        try {
            $wallet->createWithdrawal($user, 10000);
            $this->fail('Locked user must be blocked from withdrawing');
        } catch (DomainException $e) {
            $this->assertStringContainsString('tạm khóa', $e->getMessage());
        }
    }

    public function test_import_service_dry_run_vn_csv_and_xlsx_multi_item_and_snapshot_invariance(): void
    {
        Queue::fake();

        AffiliateAccount::create([
            'name' => 'Main',
            'affiliate_id' => '17300003333',
            'is_active' => true,
        ]);

        AppSetting::current()->update([
            'default_cashback_rate' => 70,
            'auto_unlock_completed' => false,
        ]);

        $admin = User::factory()->create(['is_admin' => true]);
        $user = User::factory()->acceptedTerms()->create([
            'telegram_id' => 555666777,
            'custom_cashback_rate' => 80,
        ]);

        // Convert link while user has 80% rate -> locks cashback_rate_snapshot = 80
        $affService = app(ShopeeAffiliateService::class);
        $converted = $affService->convertForUser('https://shopee.vn/product/100/200', $user, ConvertedLink::SOURCE_WEB);
        $sub4 = $converted['converted_link']->attribution_code;

        // Now change BOTH global rate to 50% and user custom rate to 40% BEFORE importing!
        AppSetting::current()->update(['default_cashback_rate' => 50]);
        $user->forceFill(['custom_cashback_rate' => 40])->save();

        // Vietnamese header CSV with BOTH "Hoa hồng ước tính" and "Hoa hồng ròng" (must pick Hoa hồng ròng!)
        // Net commission 10.001 VND * 80% = 8000.8 -> floor = 8000 VND!
        $csvPath = $this->makeTempCsv([
            ['Mã đơn hàng', 'Mã sản phẩm', 'Tên sản phẩm', 'Trạng thái đơn hàng', 'Giá trị đơn hàng', 'Hoa hồng ước tính', 'Hoa hồng ròng', 'Sub_id1', 'Sub_id4', 'Thời gian đặt hàng'],
            ['ORD_VN_01', '200', 'Áo thun Cotton', 'Đang chờ', '250.000 ₫', '15.000', '10.001', $user->attribution_code, $sub4, '2026-12-10 10:00:00'],
            ['', '', 'Dòng tổng cộng không hợp lệ', '', '', '', '', '', '', ''],
        ]);

        $importService = app(ShopeeReportImportService::class);

        // 1) Dry-run MUST NOT write anything to database
        $preview = $importService->dryRun($csvPath, 'shopee_vn_report.csv');
        $this->assertSame(2, $preview['total_rows']);
        $this->assertSame(1, $preview['inserted_rows']);
        $this->assertSame(1, $preview['skipped_rows']);
        $this->assertSame(8000, $preview['total_delta_vnd']);
        $this->assertSame(0, CashbackOrder::count());
        $this->assertSame(0, ImportBatch::count());
        $this->assertSame(0, WalletTransaction::count());
        $this->assertSame(0, $user->fresh()->pending_balance);

        // 2) Commit CSV -> locks 80% from converted_link snapshot, floors to 8,000 VND, notifies Telegram
        $batch1 = $importService->commit($csvPath, $admin, 'shopee_vn_report.csv');
        $this->assertSame(1, $batch1->inserted_rows);
        $this->assertSame(1, $batch1->skipped_rows);
        $this->assertSame(8000, $batch1->total_delta_vnd);
        $this->assertNotNull(AppSetting::current(fresh: true)->last_reconciled_at);

        $order = CashbackOrder::where('order_id', 'ORD_VN_01')->firstOrFail();
        $this->assertSame(80, $order->cashback_rate_percent);
        $this->assertSame(8000, $order->cashback_amount_vnd);
        $this->assertSame(CashbackOrder::PAYOUT_PENDING, $order->payout_status);
        $this->assertSame(8000, $user->fresh()->pending_balance);
        Queue::assertPushed(SendTelegramMessageJob::class, fn (SendTelegramMessageJob $job) => $job->chatId === 555666777);

        // 3) Re-import identical CSV -> 100% idempotent
        $batchRepeat = $importService->commit($csvPath, $admin, 'shopee_vn_report.csv');
        $this->assertSame(0, $batchRepeat->inserted_rows);
        $this->assertSame(0, $batchRepeat->updated_rows);
        $this->assertSame(2, $batchRepeat->skipped_rows);
        $this->assertSame(0, $batchRepeat->total_delta_vnd);
        $this->assertSame(8000, $user->fresh()->pending_balance);

        // 4) XLSX with English headers + multi-item order (same Order ID, 2 items + 2 variants)
        // Also tests re-import delta on ORD_VN_01: Net commission changes 10,001 -> 20,000 (still locked 80% => 16,000, delta +8,000!)
        $xlsxPath = $this->makeTempXlsx([
            ['Order ID', 'Item ID', 'Model ID', 'Item Name', 'Order Status', 'Purchase Value', 'Net Affiliate Commission', 'Sub_id1', 'Sub_id4', 'Purchase Time'],
            ['ORD_VN_01', '200', '', 'Áo thun Cotton', 'Pending', 250000, 20000, $user->attribution_code, $sub4, '2026-12-10 10:00:00'],
            ['ORD_MULTI_99', 'ITEM_A', 'MOD_1', 'Sản phẩm A - Đỏ', 'Pending', 100000, 10000, $user->attribution_code, '', '2026-12-10 11:00:00'],
            ['ORD_MULTI_99', 'ITEM_A', 'MOD_2', 'Sản phẩm A - Xanh', 'Pending', 100000, 10000, $user->attribution_code, '', '2026-12-10 11:00:00'],
            ['ORD_MULTI_99', 'ITEM_B', '', 'Sản phẩm B', 'Completed', 200000, 25000, $user->attribution_code, '', '2026-12-10 11:00:00'],
        ]);

        $batchXlsx = $importService->commit($xlsxPath, $admin, 'shopee_en_report.xlsx');
        $this->assertSame(3, $batchXlsx->inserted_rows);
        $this->assertSame(1, $batchXlsx->updated_rows);

        // ORD_VN_01 still locked at 80% => 16,000 (delta +8,000)
        $this->assertSame(16000, $order->fresh()->cashback_amount_vnd);
        $this->assertSame(80, $order->fresh()->cashback_rate_percent);

        // ORD_MULTI_99 has 3 separate items (no overwrite!), using user's current custom rate 40%:
        // ITEM_A MOD_1 = 4,000; ITEM_A MOD_2 = 4,000; ITEM_B = 10,000 (confirmed, auto-unlocked)
        $this->assertSame(3, CashbackOrder::where('order_id', 'ORD_MULTI_99')->count());
        $itemB = CashbackOrder::where('order_id', 'ORD_MULTI_99')->where('item_id', 'ITEM_B')->firstOrFail();
        $this->assertSame(CashbackOrder::PAYOUT_UNLOCKED, $itemB->payout_status);
        $this->assertSame(10000, $itemB->cashback_amount_vnd);

        // Total pending = 16,000 + 4,000 + 4,000 = 24,000; completed confirmed order auto-unlocked 10,000
        $this->assertSame(24000, $user->fresh()->pending_balance);
        $this->assertSame(10000, $user->fresh()->available_balance);
    }

    public function test_import_cancel_auto_unlock_and_post_unlock_clawback(): void
    {
        Queue::fake();

        AppSetting::current()->update([
            'default_cashback_rate' => 70,
            'auto_unlock_completed' => false,
        ]);

        $admin = User::factory()->create(['is_admin' => true]);
        $user = User::factory()->create([
            'telegram_id' => 777888999,
            'bank_code' => 'MB',
            'bank_account_number' => '9988776655',
            'bank_account_name' => 'LE VAN B',
        ]);

        $importService = app(ShopeeReportImportService::class);
        $walletService = app(WalletService::class);

        // Import 2 pending orders: ORD_CANCEL (100,000 net -> 70,000 cb) and ORD_CLAWBACK (100,000 net -> 70,000 cb)
        $csv1 = $this->makeTempCsv([
            ['Order ID', 'Item ID', 'Item Name', 'Order Status', 'Purchase Value', 'Net Commission', 'Sub_id1'],
            ['ORD_CANCEL', '1', 'SP Hủy', 'Pending', '1000000', '100000', $user->attribution_code],
            ['ORD_CLAWBACK', '2', 'SP Truy Thu', 'Pending', '1000000', '100000', $user->attribution_code],
        ]);
        $importService->commit($csv1, $admin);
        $this->assertSame(140000, $user->fresh()->pending_balance);

        // Step 2: ORD_CANCEL becomes Cancelled (pulls pending down by 70k); ORD_CLAWBACK becomes Completed and auto-unlocks
        $csv2 = $this->makeTempCsv([
            ['Order ID', 'Item ID', 'Item Name', 'Order Status', 'Purchase Value', 'Net Commission', 'Sub_id1'],
            ['ORD_CANCEL', '1', 'SP Hủy', 'Cancelled', '1000000', '0', $user->attribution_code],
            ['ORD_CLAWBACK', '2', 'SP Truy Thu', 'Completed', '1000000', '100000', $user->attribution_code],
        ]);
        $batch2 = $importService->commit($csv2, $admin);
        $this->assertSame(1, $batch2->cancelled_rows);
        $this->assertSame(0, $user->fresh()->pending_balance);
        $this->assertSame(70000, $user->fresh()->available_balance);
        $this->assertSame(CashbackOrder::PAYOUT_CANCELLED, CashbackOrder::where('order_id', 'ORD_CANCEL')->value('payout_status'));

        // Step 3: Completed confirmed order is already unlocked; a repeat unlock stays idempotent.
        $clawOrder = CashbackOrder::where('order_id', 'ORD_CLAWBACK')->firstOrFail();
        $this->assertSame(CashbackOrder::PAYOUT_UNLOCKED, $clawOrder->payout_status);
        $this->assertFalse($walletService->unlockOrder($clawOrder->fresh(), $admin));
        $this->assertSame(0, $user->fresh()->pending_balance);
        $this->assertSame(70000, $user->fresh()->available_balance);

        // Step 4: User withdraws entire 70,000 VND (available -> 0)
        $wd = $walletService->createWithdrawal($user, 70000);
        $walletService->approveWithdrawal($wd, $admin);
        $this->assertSame(0, $user->fresh()->available_balance);

        // Step 5: Shopee later cancels/returns ORD_CLAWBACK -> Post-unlock Clawback deducts available_balance to -70,000!
        $csv3 = $this->makeTempCsv([
            ['Order ID', 'Item ID', 'Item Name', 'Order Status', 'Purchase Value', 'Net Commission', 'Sub_id1'],
            ['ORD_CLAWBACK', '2', 'SP Truy Thu', 'Invalid', '1000000', '0', $user->attribution_code],
        ]);
        $batch3 = $importService->commit($csv3, $admin);
        $this->assertSame(1, $batch3->clawback_rows);
        $this->assertSame(-70000, $user->fresh()->available_balance);
        $this->assertTrue($clawOrder->fresh()->has_clawback);
        $this->assertSame(CashbackOrder::PAYOUT_CLAWBACK, $clawOrder->fresh()->payout_status);
        $this->assertDatabaseHas('wallet_transactions', [
            'user_id' => $user->id,
            'type' => WalletTransaction::TYPE_CLAWBACK_DEDUCT,
            'balance_bucket' => WalletTransaction::BUCKET_AVAILABLE,
            'amount_vnd' => -70000,
            'balance_before' => 0,
            'balance_after' => -70000,
        ]);

        // Re-importing same clawback CSV MUST NOT double-deduct!
        $batch3Repeat = $importService->commit($csv3, $admin);
        $this->assertSame(0, $batch3Repeat->clawback_rows);
        $this->assertSame(1, $batch3Repeat->skipped_rows);
        $this->assertSame(-70000, $user->fresh()->available_balance);

        // Withdrawal must be blocked when available_balance <= 0
        try {
            $walletService->createWithdrawal($user, 10000);
            $this->fail('Negative available balance must block withdrawal');
        } catch (DomainException $e) {
            $this->assertStringContainsString('không đủ', $e->getMessage());
        }

        // Step 6: Auto-unlock toggle test on a fresh user
        AppSetting::current()->update(['auto_unlock_completed' => true]);
        $autoUser = User::factory()->create(['telegram_id' => 888999000]);
        $csvAuto = $this->makeTempCsv([
            ['Order ID', 'Item ID', 'Order Status', 'Net Commission', 'Sub_id1'],
            ['ORD_AUTO_1', '99', 'Hoàn thành', '50000', $autoUser->attribution_code],
        ]);
        $importService->commit($csvAuto, $admin);
        $this->assertSame(0, $autoUser->fresh()->pending_balance);
        $this->assertSame(35000, $autoUser->fresh()->available_balance);
        $this->assertSame(CashbackOrder::PAYOUT_UNLOCKED, CashbackOrder::where('order_id', 'ORD_AUTO_1')->value('payout_status'));
    }

    public function test_parse_numeric_amount_handles_vn_en_currency_and_three_decimal_floats_without_inflation(): void
    {
        $service = app(ShopeeReportImportService::class);

        $this->assertSame(15000.0, $service->parseNumericAmount('15.000'));
        $this->assertSame(1250000.0, $service->parseNumericAmount('1.250.000'));
        $this->assertSame(15000.0, $service->parseNumericAmount('₫15.000'));
        $this->assertSame(15000.5, $service->parseNumericAmount('15,000.50'));
        $this->assertSame(150000.5, $service->parseNumericAmount('150.000,50 ₫'));
        $this->assertSame(15000.0, $service->parseNumericAmount('15000'));
        $this->assertSame(15000.125, $service->parseNumericAmount('15000.125'));
        $this->assertSame(15000.125, $service->parseNumericAmount('15000,125'));
        $this->assertSame(-15000.0, $service->parseNumericAmount('-15.000'));
        $this->assertSame(-15000.0, $service->parseNumericAmount('(15,000)'));
        $this->assertSame(0.5, $service->parseNumericAmount('0.500'));
        $this->assertSame(10500, $service->calculateCashbackVnd($service->parseNumericAmount('15000.125'), 70));
    }

    public function test_send_telegram_message_job_skips_when_token_empty_and_sends_when_configured(): void
    {
        Http::fake([
            'https://api.telegram.org/*' => Http::response(['ok' => true], 200),
        ]);

        config()->set('services.telegram.bot_token', '');
        (new SendTelegramMessageJob(123456, '<b>Hello</b>'))->handle();
        Http::assertNothingSent();

        config()->set('services.telegram.bot_token', 'test-bot-token');
        (new SendTelegramMessageJob(
            123456,
            '<b>Link sẵn sàng</b>',
            [[['text' => 'Mở Shopee', 'url' => 'https://s.shopee.vn/an_redir?origin_link=x']]]
        ))->handle();

        Http::assertSent(function ($request): bool {
            return $request->url() === 'https://api.telegram.org/bottest-bot-token/sendMessage'
                && $request['chat_id'] === 123456
                && $request['parse_mode'] === 'HTML'
                && $request['text'] === '<b>Link sẵn sàng</b>'
                && isset($request['reply_markup']['inline_keyboard'][0][0]['text']);
        });
    }

    /**
     * @param  array<int, array<int, string|int|float>>  $rows
     */
    private function makeTempCsv(array $rows): string
    {
        $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.'shopee_test_'.uniqid('', true).'.csv';
        $handle = fopen($path, 'wb');
        fwrite($handle, "\xEF\xBB\xBF"); // UTF-8 BOM like real Shopee exports
        foreach ($rows as $row) {
            fputcsv($handle, $row);
        }
        fclose($handle);
        $this->tempFiles[] = $path;

        return $path;
    }

    /**
     * @param  array<int, array<int, string|int|float>>  $rows
     */
    private function makeTempXlsx(array $rows): string
    {
        $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.'shopee_test_'.uniqid('', true).'.xlsx';
        $writer = new XlsxWriter;
        $writer->openToFile($path);
        foreach ($rows as $row) {
            $writer->addRow(Row::fromValues($row));
        }
        $writer->close();
        $this->tempFiles[] = $path;

        return $path;
    }
}
