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
const emptyAffiliateFixture = process.env.V2_FIXTURE === '1' && process.env.BROWSER_TEST_EMPTY_AFFILIATE === '1';
const env = {
    ...process.env,
    APP_ENV: 'testing',
    APP_DEBUG: 'false',
    APP_KEY: 'base64:' + randomBytes(32).toString('base64'),
    APP_URL: 'http://127.0.0.1:' + port,
    ADMIN_FIXTURE_NOW: process.env.V2_FIXTURE === '1' ? '2026-12-30 09:42:00' : '',
    ADMIN_FIXTURE_STARTED_AT: process.env.V2_FIXTURE === '1' ? String(Math.floor(Date.now() / 1000)) : '',
    ADMIN_PASSKEY_ORIGIN: 'http://localhost:' + port,
    APP_CONFIG_CACHE: join(directory, 'config.php'),
    DB_CONNECTION: 'sqlite',
    DB_DATABASE: database,
    DB_URL: '',
    CACHE_STORE: 'database',
    QUEUE_CONNECTION: 'sync',
    MAIL_MAILER: 'array',
    WITHDRAWAL_OTP_FIXED_CODE: '123456',
    GOOGLE_CLIENT_ID: 'browser-fixture-client',
    GOOGLE_CLIENT_SECRET: 'browser-fixture-secret',
    GOOGLE_REDIRECT_URI: 'http://127.0.0.1:' + port + '/auth/google/callback',
    TELEGRAM_BOT_USERNAME: 'BrowserFixtureBot',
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
    ...(emptyAffiliateFixture ? [] : [
        "App\\Models\\AffiliateAccount::create(['name' => 'Browser fixture', 'affiliate_id' => '17335480149', 'is_active' => true]);",
    ]),
    "App\\Models\\AppSetting::current()->update(['google_step_up_enabled' => true, 'telegram_step_up_enabled' => true]);",
    "foreach (['desktop', 'tablet', 'mobile'] as $device) {",
    "$admin = App\\Models\\User::factory()->create(['email' => \"browser-admin-{$device}@example.test\", 'password' => 'browser-fixture-123', 'is_admin' => true]);",
    "$passkeyAdmin = App\\Models\\User::factory()->create(['email' => \"browser-passkey-{$device}@example.test\", 'password' => 'browser-fixture-123', 'is_admin' => true]);",
    "if ($device === 'tablet') { $passkeyAdmin->forceFill(['admin_passkey_disabled_at' => now()])->save(); }",
    "if ($device === 'tablet') { $admin->forceFill(['admin_passkey_disabled_at' => now()])->save(); }",
    "$user = App\\Models\\User::factory()->acceptedTerms()->create(['email' => \"browser-{$device}@example.test\", 'password' => 'browser-fixture-123', 'available_balance' => 90000, 'bank_code' => 'VCB', 'bank_account_number' => '123400001234', 'bank_account_name' => 'NGUYEN VAN AN']);",
    "App\\Models\\User::factory()->acceptedTerms()->create(['google_id' => 'browser-google-member-'.$device, 'email' => \"browser-google-{$device}@example.test\", 'password' => 'browser-fixture-123', 'available_balance' => 90000, 'bank_code' => 'VCB', 'bank_account_number' => '123400001234', 'bank_account_name' => 'NGUYEN VAN AN']);",
    "App\\Models\\User::factory()->acceptedTerms()->create(['telegram_id' => 12345000 + array_search($device, ['desktop','tablet','mobile']), 'email' => \"browser-telegram-{$device}@example.test\", 'password' => 'browser-fixture-123', 'available_balance' => 90000, 'bank_code' => 'VCB', 'bank_account_number' => '123400001234', 'bank_account_name' => 'NGUYEN VAN AN']);",
    "App\\Models\\User::factory()->acceptedTerms()->create(['telegram_id' => 12346000 + array_search($device, ['desktop','tablet','mobile']), 'email' => \"browser-recovery-{$device}@example.test\", 'password' => 'browser-fixture-123', 'available_balance' => 90000, 'bank_code' => 'VCB', 'bank_account_number' => '123400001234', 'bank_account_name' => 'NGUYEN VAN AN']);",
    "App\\Models\\CashbackOrder::create(['user_id' => $user->id, 'unique_item_key' => 'ORDER-'.$device, 'order_id' => 'ORD-001', 'shop_id' => '123456789', 'item_id' => '45364504028', 'item_name' => 'Bình giữ nhiệt inox 600 ml', 'item_image_url' => 'https://cf.shopee.vn/file/browserimage123', 'payout_status' => 'pending', 'shopee_status' => 'Pending', 'order_amount_vnd' => 129000, 'cashback_rate_percent' => 70, 'cashback_amount_vnd' => 14000, 'ordered_at' => now()->subDay()]);",
    "App\\Models\\CashbackOrder::create(['user_id' => $user->id, 'unique_item_key' => 'ORDER-SECOND-'.$device, 'order_id' => 'ORD-001', 'item_id' => '45364504029', 'item_name' => 'Cáp sạc thử nghiệm', 'payout_status' => 'ready', 'shopee_status' => 'Completed', 'order_amount_vnd' => 90000, 'cashback_amount_vnd' => 9000, 'ordered_at' => now()->subDay()]);",
    "}",
    "foreach (range(1, 12) as $uxIndex) { App\\Models\\User::factory()->create(['name' => 'Quản trị UX '.$uxIndex, 'email' => 'browser-ux-'.$uxIndex.'@example.test', 'password' => 'browser-fixture-123', 'is_admin' => true]); }",
    "App\\Models\\VoucherFeed::create(['source' => 'accesstrade', 'synced_at' => now(), 'items' => array_map(fn ($i) => ['id' => 'browser-voucher-'.$i, 'code' => 'BROWSER'.str_pad((string)$i, 2, '0', STR_PAD_LEFT), 'title' => $i === 30 ? 'Freeship toàn sàn' : '[Shop thử nghiệm] Giảm 50.000đ cho đơn tối thiểu 200.000đ', 'description' => 'Điều kiện thử nghiệm', 'starts_at' => now()->subHour()->timestamp, 'ends_at' => now()->addHours(2)->timestamp + $i, 'discount_value' => 50000, 'percentage_used' => 20, 'image_url' => in_array($i, [1, 25], true) ? 'https://cf.shopee.vn/voucher-artwork-'.$i.'.png' : null, 'source' => 'accesstrade'], range(1, 30))]);",
].join(' ')]);

artisan(['tinker', '--execute', [
    "$admin = App\\Models\\User::where('email', 'browser-admin-desktop@example.test')->first();",
    "$member = App\\Models\\User::where('email', 'browser-desktop@example.test')->first();",
    "$account = App\\Models\\AffiliateAccount::query()->first();",
    "foreach ([['WD-FIX-001', 400000, 2000, now()->subHours(5)], ['WD-FIX-002', 350000, 2000, now()->subHours(3)], ['WD-FIX-003', 500000, 4000, now()->subHour()]] as [$code, $amount, $fee, $at]) {",
    "  $w = App\\Models\\Withdrawal::create(['user_id' => $member->id, 'idempotency_key' => 'fixture-'.$code, 'amount_vnd' => $amount, 'fee_vnd' => $fee, 'net_amount_vnd' => $amount - $fee, 'bank_code' => 'VCB', 'bank_account_number' => '123400001234', 'bank_account_name' => 'NGUYEN VAN AN', 'transfer_code' => $code, 'status' => 'pending']);",
    "  $w->forceFill(['created_at' => $at, 'updated_at' => $at])->saveQuietly();",
    "}",
    "$paid = App\\Models\\Withdrawal::create(['user_id' => $member->id, 'idempotency_key' => 'fixture-wd', 'amount_vnd' => 200000, 'fee_vnd' => 2000, 'net_amount_vnd' => 198000, 'bank_code' => 'VCB', 'bank_account_number' => '123400001234', 'bank_account_name' => 'NGUYEN VAN AN', 'transfer_code' => 'WD-PAID-001', 'status' => 'paid', 'processed_by' => $admin->id, 'processed_at' => now()->subDay()]);",
    "$paid->forceFill(['created_at' => now()->subDays(2), 'updated_at' => now()->subDay()])->saveQuietly();",
    "App\\Models\\PrivacyRequest::create(['reference' => '00000000-0000-4000-8000-000000000001', 'user_id' => $member->id, 'kind' => 'access', 'status' => 'received', 'message' => 'Yêu cầu dữ liệu quá hạn (fixture).', 'response_due_at' => now()->subDay(), 'completion_due_at' => now()->addDays(9)]);",
    "App\\Models\\PrivacyRequest::create(['reference' => '00000000-0000-4000-8000-000000000002', 'user_id' => $member->id, 'kind' => 'correct', 'status' => 'reviewing', 'message' => 'Yêu cầu đang xử lý trong hạn (fixture).', 'response_due_at' => now()->addDays(5), 'completion_due_at' => now()->addDays(10)]);",
    "App\\Models\\PrivacyRequest::create(['reference' => '00000000-0000-4000-8000-000000000003', 'user_id' => $member->id, 'kind' => 'erase', 'status' => 'closed', 'message' => 'Yêu cầu đã đóng (fixture).', 'response_due_at' => now()->subDays(5), 'completion_due_at' => now()->subDays(2), 'first_response_at' => now()->subDays(6), 'closed_at' => now()->subDays(2)]);",
    "for ($i = 1; $i <= 26; $i++) {",
    "  $link = App\\Models\\ConvertedLink::create(['user_id' => $member->id, 'affiliate_account_id' => $account?->id, 'affiliate_id' => '17335480149', 'country' => 'vn', 'shop_id' => '123456789', 'item_id' => '45364504028', 'product_name' => 'Sản phẩm mẫu '.$i, 'product_price_vnd' => 100000 + ($i * 1000), 'raw_input' => 'https://shopee.vn/product/123456789/45364504028', 'clean_landing_url' => 'https://shopee.vn/product/123456789/45364504028', 'affiliate_link' => 'https://s.shopee.vn/fixture'.$i, 'short_code' => sprintf('fxlink%06d', $i), 'shortlink_provider' => 'internal_go', 'source' => 'web', 'cashback_rate_snapshot' => 50]);",
    "  $link->forceFill(['created_at' => now()->subDays($i % 12)->subMinutes($i), 'updated_at' => now()->subDays($i % 12)->subMinutes($i)])->saveQuietly();",
    "}",
    "App\\Models\\AppSetting::current()->updateShopeePortalCookieMeta(['status' => 'cookie_expired', 'last_checked_at' => now()->subMinutes(12)->toIso8601String(), 'last_error_code' => 'SESSION_EXPIRED']);",
    "foreach ([[120000, now()->subHours(2)], [84000, now()->subDays(2)], [45000, now()->subDays(5)], [60000, now()->subDays(20)]] as [$amount, $at]) {",
    "  Illuminate\\Support\\Facades\\DB::table('wallet_transactions')->insert(['user_id' => $member->id, 'type' => 'unlock_to_available', 'balance_bucket' => 'available', 'amount_vnd' => $amount, 'balance_before' => 0, 'balance_after' => $amount, 'note' => 'Fixture unlock', 'created_at' => $at, 'updated_at' => $at]);",
    "}",
].join(' ')]);

if (process.env.V2_FIXTURE === '1') {
    artisan(['tinker', '--execute', "require base_path('tests/browser/seed-v2.php');"]);
    env.ADMIN_FIXTURE_STARTED_AT = String(Math.floor(Date.now() / 1000));
}

const server = spawn('php', ['-S', '127.0.0.1:' + port, '-t', 'public', resolve('tests/browser/router.php')], { env, stdio: 'inherit' });
server.on('exit', (code) => { process.exitCode = code || 0; });
for (const signal of ['SIGINT', 'SIGTERM']) process.on(signal, () => server.kill());
