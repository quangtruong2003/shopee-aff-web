import { mkdtempSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join, resolve } from 'node:path';
import { randomBytes } from 'node:crypto';
import { spawn, spawnSync } from 'node:child_process';

const directory = mkdtempSync(join(tmpdir(), 'shopee-browser-'));
const database = join(directory, 'smoke.sqlite');
writeFileSync(database, '');
process.on('exit', () => {
    for (const extension of ['', '-journal', '-wal', '-shm']) rmSync(database + extension, { force: true });
});

const port = process.argv[2];
const env = {
    ...process.env,
    APP_ENV: 'testing',
    APP_DEBUG: 'false',
    APP_LOCALE: 'vi',
    APP_KEY: 'base64:' + randomBytes(32).toString('base64'),
    APP_URL: 'http://127.0.0.1:' + port,
    ADMIN_PASSKEY_ORIGIN: 'http://localhost:' + port,
    APP_CONFIG_CACHE: join(directory, 'config.php'),
    DB_CONNECTION: 'sqlite',
    DB_DATABASE: database,
    DB_URL: '',
    CACHE_STORE: 'database',
    QUEUE_CONNECTION: 'sync',
    MAIL_MAILER: 'array',
    GOOGLE_CLIENT_ID: 'browser-fixture-client',
    GOOGLE_CLIENT_SECRET: 'browser-fixture-secret',
    GOOGLE_REDIRECT_URI: 'http://127.0.0.1:' + port + '/auth/google/callback',
    TELEGRAM_BOT_USERNAME: 'BrowserFixtureBot',
    TELEGRAM_MINI_APP_ENABLED: 'true',
    TELEGRAM_SHOPPING_BULK_ENABLED: 'true',
    TELEGRAM_PRICE_ALERTS_ENABLED: 'false',
    TELEGRAM_FINANCIAL_WRITES_ENABLED: process.env.BROWSER_TEST_T04 === '1' ? 'true' : 'false',
    TELEGRAM_ACCOUNT_MERGE_ENABLED: process.env.BROWSER_TEST_T05 === '1' ? 'true' : 'false',
    TELEGRAM_WEBHOOK_SECRET: '',
    AUTH_REQUIRE_VERIFIED_ACCOUNT: 'false',
    GA4_ENABLED: 'false',
    INTERNAL_ANALYTICS_ENABLED: 'true',
    SEO_PRODUCT_SYNC_ENABLED: 'false',
    FILESYSTEM_DISK: 'local',
    SESSION_DRIVER: 'database',
    SESSION_DOMAIN: '',
    SESSION_SECURE_COOKIE: 'false',
    SESSION_COOKIE: 'shopee_browser_fixture',
    SHOPEE_OPEN_API_APP_ID: '',
    SHOPEE_OPEN_API_SECRET: '',
    SHOPEE_DATA_API_KEY: '',
    TELEGRAM_BOT_TOKEN: '123456:browser-fixture-token',
    ACCESSTRADE_API_TOKEN: 'browser-fixture-token',
    ACCESSTRADE_SHOPEE_MERCHANT: 'browser-fixture-merchant',
    ADDLIVETAG_VOUCHERS_ENABLED: 'false',
};

function artisan(args) {
    const result = spawnSync('php', ['artisan', ...args], { env, stdio: 'inherit' });
    if (result.status !== 0) throw new Error('Failed to prepare the disposable browser-test database.');
}

artisan(['migrate', '--force', '--no-interaction']);
artisan(['tinker', '--execute', [
    "$category = App\\Models\\ArticleCategory::create(['name' => 'Chủ đề thử nghiệm', 'slug' => 'browser-topic', 'description' => 'Hướng dẫn thử nghiệm']);",
    "App\\Models\\Article::factory()->published()->create(['title' => 'Bài viết thử nghiệm', 'slug' => 'browser-guide', 'summary' => 'Tóm tắt hướng dẫn', 'body' => 'Nội dung thử nghiệm', 'article_category_id' => $category->id]);",
    "App\\Models\\ProductSeoSnapshot::create(['name' => 'Sản phẩm thử nghiệm', 'slug' => 'browser-product', 'item_id' => '45364504028', 'shop_id' => '123456789', 'price_points' => [now()->subDay()->toDateString() => 120000, now()->toDateString() => 100000], 'observed_at' => now()]);",
    "App\\Models\\AffiliateAccount::create(['name' => 'Browser fixture', 'affiliate_id' => '17335480149', 'is_active' => true]);",
    "App\\Models\\AppSetting::current()->update(['google_step_up_enabled' => true, 'telegram_step_up_enabled' => true]);",
    "foreach (['desktop', 'tablet', 'mobile'] as $device) {",
    "$admin = App\\Models\\User::factory()->create(['email' => \"browser-admin-{$device}@example.test\", 'password' => 'browser-fixture-123', 'is_admin' => true]);",
    "if ($device === 'tablet') { $admin->forceFill(['admin_passkey_disabled_at' => now()])->save(); }",
    "$user = App\\Models\\User::factory()->acceptedTerms()->create(['email' => \"browser-{$device}@example.test\", 'password' => 'browser-fixture-123', 'available_balance' => 90000, 'bank_code' => 'VCB', 'bank_account_number' => '123400001234', 'bank_account_name' => 'NGUYEN VAN AN']);",
    "App\\Models\\User::factory()->acceptedTerms()->create(['google_id' => 'browser-google-member-'.$device, 'email' => \"browser-google-{$device}@example.test\", 'password' => 'browser-fixture-123', 'available_balance' => 90000, 'bank_code' => 'VCB', 'bank_account_number' => '123400001234', 'bank_account_name' => 'NGUYEN VAN AN']);",
    "App\\Models\\User::factory()->acceptedTerms()->create(['telegram_id' => 12345000 + array_search($device, ['desktop','tablet','mobile']), 'email' => \"browser-telegram-{$device}@example.test\", 'password' => 'browser-fixture-123', 'available_balance' => 90000, 'bank_code' => 'VCB', 'bank_account_number' => '123400001234', 'bank_account_name' => 'NGUYEN VAN AN']);",
    "App\\Models\\User::factory()->acceptedTerms()->create(['telegram_id' => 12350000 + array_search($device, ['desktop','tablet','mobile']), 'email' => \"browser-mini-session-{$device}@example.test\", 'password' => 'browser-fixture-123', 'available_balance' => 90000, 'bank_code' => 'VCB', 'bank_account_number' => '123400001234', 'bank_account_name' => 'NGUYEN VAN AN']);",
    "App\\Models\\User::factory()->acceptedTerms()->create(['telegram_id' => 12351000 + array_search($device, ['desktop','tablet','mobile']), 'email' => \"browser-shopping-{$device}@example.test\", 'password' => 'browser-fixture-123', 'available_balance' => 90000, 'bank_code' => 'VCB', 'bank_account_number' => '123400001234', 'bank_account_name' => 'NGUYEN VAN AN']);",
    "$opsUser = App\\Models\\User::factory()->acceptedTerms()->create(['telegram_id' => 12352000 + array_search($device, ['desktop','tablet','mobile']), 'email' => \"browser-ops-{$device}@example.test\", 'password' => 'browser-fixture-123', 'available_balance' => 90000, 'bank_code' => 'VCB', 'bank_account_number' => '123400001234', 'bank_account_name' => 'NGUYEN VAN AN']);",
    "(new App\\Models\\MemberSupportRequest)->forceFill(['reference' => (string) Illuminate\\Support\\Str::uuid(), 'user_id' => $opsUser->id, 'kind' => 'missing_order', 'status' => 'needs_info', 'details' => ['kind' => 'missing_order', 'order_code' => 'SHP-OPS-01', 'ordered_on' => now()->subDay()->toDateString(), 'product' => 'Tai nghe kiểm thử', 'message' => 'Đơn hàng thiếu hoàn tiền cần bổ sung thông tin'], 'reply' => 'Vui lòng cung cấp thêm chi tiết đơn hàng.'])->save();",
    "App\\Models\\User::factory()->acceptedTerms()->create(['telegram_id' => 12346000 + array_search($device, ['desktop','tablet','mobile']), 'email' => \"browser-recovery-{$device}@example.test\", 'password' => 'browser-fixture-123', 'available_balance' => 90000, 'bank_code' => 'VCB', 'bank_account_number' => '123400001234', 'bank_account_name' => 'NGUYEN VAN AN']);",
    "App\\Models\\CashbackOrder::create(['user_id' => $user->id, 'unique_item_key' => 'ORDER-'.$device, 'order_id' => 'ORD-001', 'item_id' => '45364504028', 'item_name' => 'Bình giữ nhiệt inox 600 ml', 'payout_status' => 'pending', 'shopee_status' => 'Pending', 'order_amount_vnd' => 129000, 'cashback_rate_percent' => 70, 'cashback_amount_vnd' => 14000, 'ordered_at' => now()->subDay()]);",
    "App\\Models\\CashbackOrder::create(['user_id' => $user->id, 'unique_item_key' => 'ORDER-SECOND-'.$device, 'order_id' => 'ORD-001', 'item_id' => '45364504029', 'item_name' => 'Cáp sạc thử nghiệm', 'payout_status' => 'ready', 'shopee_status' => 'Completed', 'order_amount_vnd' => 90000, 'cashback_amount_vnd' => 9000, 'ordered_at' => now()->subDay()]);",
    "App\\Models\\User::factory()->acceptedTerms()->create(['telegram_id' => 12348000 + array_search($device, ['desktop','tablet','mobile']), 'email' => null, 'email_verified_at' => null, 'password' => null, 'available_balance' => 100000]);",
    "$mergeSource = App\\Models\\User::factory()->acceptedTerms()->create(['telegram_id' => 12349000 + array_search($device, ['desktop','tablet','mobile']), 'email' => null, 'email_verified_at' => null, 'password' => null]);",
    "$mergeTarget = App\\Models\\User::factory()->acceptedTerms()->create(['email' => 'browser-merge-'.$device.'@example.test', 'password' => 'browser-fixture-123']);",
    "app(App\\Services\\WalletService::class)->recordLedgerEntry($mergeSource, 'admin_adjust', 'available', 12000); app(App\\Services\\WalletService::class)->recordLedgerEntry($mergeTarget, 'admin_adjust', 'available', 3000);",
    "$finance = App\\Models\\User::factory()->acceptedTerms()->create(['telegram_id' => 12347000 + array_search($device, ['desktop','tablet','mobile']), 'available_balance' => 130000, 'bank_code' => 'VCB', 'bank_account_number' => '987654321234', 'bank_account_name' => 'PRIVATE FIXTURE']);",
    "$pending = App\\Models\\CashbackOrder::create(['user_id' => $finance->id, 'unique_item_key' => 'FINANCE-PENDING-'.$device, 'order_id' => 'FIN-001', 'item_name' => 'Bình giữ nhiệt thử nghiệm', 'payout_status' => 'pending', 'shopee_status' => 'Pending', 'order_amount_vnd' => 129000, 'cashback_amount_vnd' => 14000, 'ordered_at' => now()->subDay()]);",
    "$ready = App\\Models\\CashbackOrder::create(['user_id' => $finance->id, 'unique_item_key' => 'FINANCE-READY-'.$device, 'order_id' => 'FIN-001', 'item_name' => 'Cáp sạc thử nghiệm', 'payout_status' => 'ready', 'shopee_status' => 'Completed', 'order_amount_vnd' => 90000, 'cashback_amount_vnd' => 9000, 'ordered_at' => now()->subDay()]);",
    "$wallet = app(App\\Services\\WalletService::class); $wallet->addPending($finance, 14000, $pending); $wallet->addPending($finance, 9000, $ready); $wallet->unlockOrder($ready, notifyTelegram: false);",
    "$held = App\\Models\\Withdrawal::create(['user_id' => $finance->id, 'amount_vnd' => 49000, 'fee_vnd' => 1000, 'net_amount_vnd' => 48000, 'bank_code' => 'VCB', 'bank_account_number' => '987654321234', 'bank_account_name' => 'PRIVATE FIXTURE', 'transfer_code' => 'RT'.str_pad((string) $finance->id, 10, '0', STR_PAD_LEFT), 'status' => 'pending']); $wallet->recordLedgerEntry($finance, 'withdrawal_hold', 'available', -49000, $held);",
    "}",
    "App\\Models\\VoucherFeed::create(['source' => 'accesstrade', 'synced_at' => now(), 'items' => array_map(fn ($i) => ['id' => 'browser-voucher-'.$i, 'code' => 'BROWSER'.str_pad((string)$i, 2, '0', STR_PAD_LEFT), 'title' => $i === 30 ? 'Freeship toàn sàn' : '[Shop thử nghiệm] Giảm 50.000đ cho đơn tối thiểu 200.000đ', 'description' => 'Điều kiện thử nghiệm', 'starts_at' => now()->subHour()->timestamp, 'ends_at' => now()->addHours(2)->timestamp + $i, 'discount_value' => 50000, 'percentage_used' => 20, 'image_url' => in_array($i, [1, 25], true) ? 'https://example.test/voucher-artwork-'.$i.'.png' : null, 'source' => 'accesstrade'], range(1, 30))]);",
].join(' ')]);

const server = spawn('php', ['-S', '127.0.0.1:' + port, '-t', 'public', resolve('tests/browser/router.php')], { env, stdio: 'inherit' });
server.on('exit', (code) => { process.exitCode = code || 0; });
for (const signal of ['SIGINT', 'SIGTERM']) process.on(signal, () => server.kill());
