<?php

use App\Models\AdminAuditLog;
use App\Models\AffiliateAccount;
use App\Models\AppSetting;
use App\Models\CashbackOrder;
use App\Models\FlashCampaign;
use App\Models\ImportBatch;
use App\Models\Mission;
use App\Models\PromoCode;
use App\Models\Referral;
use App\Models\ReferralCommission;
use App\Models\SeoMetadata;
use App\Models\SeoRedirect;
use App\Models\User;
use App\Models\VipPlan;
use App\Models\VipSubscription;
use App\Models\Withdrawal;
use App\Services\AdminNavigationBadgeService;
use Illuminate\Support\Facades\DB;

$admin = User::where('email', 'browser-admin-desktop@example.test')->firstOrFail();
$member = User::where('email', 'browser-desktop@example.test')->firstOrFail();
$account = AffiliateAccount::query()->first();

// Keep only the admin accounts used by the V2 isolated browser fixture; the Members table has 26 rows total.
User::query()
    ->where('is_admin', true)
    ->whereNotIn('email', [
        'browser-admin-desktop@example.test',
        'browser-admin-tablet@example.test',
        'browser-admin-mobile@example.test',
        'browser-passkey-desktop@example.test',
        'browser-ux-1@example.test',
    ])
    ->delete();

// Pending withdrawal fee fixture: 350.000 -> fee 5.000, net 345.000.
DB::table('withdrawals')->where('transfer_code', 'WD-FIX-002')->update([
    'fee_vnd' => 5000,
    'net_amount_vnd' => 345000,
]);
DB::table('withdrawals')->where('transfer_code', 'WD-PAID-001')->update([
    'amount_vnd' => 270000,
    'fee_vnd' => 2000,
    'net_amount_vnd' => 268000,
]);

// Nine extra members => 21 members + 5 admins = 26 rows in the Members table.
$members = [$member];
for ($i = 1; $i <= 9; $i++) {
    $name = $i === 1
        ? 'Nguyễn Thị Phương Thảo Hoàng Long'
        : 'Thành viên V2 '.str_pad((string) $i, 2, '0', STR_PAD_LEFT);
    $members[] = User::factory()->acceptedTerms()->create([
        'name' => $name,
        'email' => "v2-member-{$i}@example.test",
        'password' => 'browser-fixture-123',
    ])->forceFill([
        'available_balance' => 500000,
        'bank_code' => 'VCB',
        'bank_account_number' => '123400001'.str_pad((string) $i, 3, '0', STR_PAD_LEFT),
        'bank_account_name' => 'NGUYEN VAN AN',
    ]);
    $members[$i]->save();
}

// Exact available wallet balance total for V1/V2 rail: 28.685.000 ₫.
$nonAdmins = User::query()->where('is_admin', false)->get();
$othersSum = (int) $nonAdmins->where('id', '!=', $member->id)->sum('available_balance');
$member->forceFill(['available_balance' => 28685000 - $othersSum])->save();

$extraUsers = array_slice($members, 1);

$order = function (array $attributes): CashbackOrder {
    $record = new CashbackOrder;
    $record->forceFill(array_merge([
        'shop_id' => '123456789',
        'item_id' => '45364504028',
        'shopee_status' => 'Completed',
        'payout_status' => CashbackOrder::PAYOUT_PENDING,
        'order_amount_vnd' => 200000,
        'net_commission_vnd' => 20000,
        'cashback_rate_percent' => 50,
        'unlocked_amount_vnd' => 0,
        'has_clawback' => false,
        'attribution_review' => false,
        'ordered_at' => now()->subDays(3),
    ], $attributes));
    $record->save();

    return $record;
};

// Baseline server created 3 groups (one per device) with pending 14k + ready 9k.
// Add 9 ready groups summing 296.400 in group totals => 12 groups / 365.400 ₫.
$order([
    'user_id' => $member->id,
    'unique_item_key' => 'V2-MULTI-1',
    'order_id' => 'V2-MULTI',
    'item_name' => 'Tai nghe không dây chống ồn',
    'payout_status' => CashbackOrder::PAYOUT_READY,
    'cashback_amount_vnd' => 110000,
    'ordered_at' => now()->subDays(1),
]);
$order([
    'user_id' => $member->id,
    'unique_item_key' => 'V2-MULTI-2',
    'order_id' => 'V2-MULTI',
    'item_id' => '45364504029',
    'item_name' => 'Ốp lưng silicon',
    'payout_status' => CashbackOrder::PAYOUT_READY,
    'cashback_amount_vnd' => 70000,
    'ordered_at' => now()->subDays(1),
]);
// Overlap group: one ready product + one pending clawback product.
$order([
    'user_id' => $member->id,
    'unique_item_key' => 'V2-OVERLAP-READY',
    'order_id' => 'V2-OVERLAP',
    'item_name' => 'Bàn phím cơ mini',
    'payout_status' => CashbackOrder::PAYOUT_READY,
    'cashback_amount_vnd' => 36000,
    'ordered_at' => now()->subDays(2),
]);
$order([
    'user_id' => $member->id,
    'unique_item_key' => 'V2-OVERLAP-CLAW',
    'order_id' => 'V2-OVERLAP',
    'item_id' => '45364504030',
    'item_name' => 'Chuột không dây',
    'payout_status' => CashbackOrder::PAYOUT_PENDING,
    'shopee_status' => 'Cancelled',
    'cashback_amount_vnd' => 20000,
    'has_clawback' => true,
    'ordered_at' => now()->subDays(2),
]);
// Duplicate order id across two owners => two separate groups.
$order([
    'user_id' => $extraUsers[0]->id,
    'unique_item_key' => 'V2-DUP-A',
    'order_id' => 'V2-DUP',
    'item_name' => 'Sạc dự phòng 20.000mAh',
    'payout_status' => CashbackOrder::PAYOUT_READY,
    'cashback_amount_vnd' => 20000,
    'ordered_at' => now()->subDays(2),
]);
$order([
    'user_id' => $extraUsers[1]->id,
    'unique_item_key' => 'V2-DUP-B',
    'order_id' => 'V2-DUP',
    'item_name' => 'Sạc dự phòng 20.000mAh',
    'payout_status' => CashbackOrder::PAYOUT_READY,
    'cashback_amount_vnd' => 15000,
    'ordered_at' => now()->subDays(2),
]);
$singleAmounts = [8000, 6400, 5000, 3000, 3000];
foreach ($singleAmounts as $index => $amount) {
    $order([
        'user_id' => $extraUsers[$index]->id,
        'unique_item_key' => 'V2-READY-'.$index,
        'order_id' => 'V2-READY-ORD-'.$index,
        'item_name' => 'Đơn chờ xác nhận hoa hồng '.($index + 1),
        'payout_status' => CashbackOrder::PAYOUT_READY,
        'cashback_amount_vnd' => $amount,
        'ordered_at' => now()->subDays(3 + $index),
    ]);
}
// Three unattributed review groups (pending so they contribute to reconciliation).
foreach ([50000, 66400, 40000] as $index => $amount) {
    $order([
        'user_id' => null,
        'unique_item_key' => 'V2-REVIEW-'.$index,
        'order_id' => 'V2-REVIEW-ORD-'.$index,
        'item_name' => 'Đơn chưa rõ chủ đơn '.($index + 1),
        'shopee_status' => 'Pending',
        'payout_status' => CashbackOrder::PAYOUT_PENDING,
        'cashback_amount_vnd' => $amount,
        'attribution_review' => true,
        'ordered_at' => now()->subDays(4 + $index),
    ]);
}
// Second clawback group (pure pending clawback, 122.000).
$order([
    'user_id' => $member->id,
    'unique_item_key' => 'V2-CLAWBACK-PURE',
    'order_id' => 'V2-CLAWBACK',
    'item_name' => 'Đơn bị truy thu toàn bộ',
    'shopee_status' => 'Cancelled',
    'payout_status' => CashbackOrder::PAYOUT_PENDING,
    'cashback_amount_vnd' => 122000,
    'has_clawback' => true,
    'ordered_at' => now()->subDays(5),
]);

// VIP plan + one pending VietQR subscription (99.000 ₫) and one wrong-method pending row.
$plan = VipPlan::firstOrCreate(
    ['slug' => 'v2-vip-30'],
    [
        'name' => 'VIP 30 ngày',
        'tagline' => 'Hoàn tiền cao hơn',
        'badge_text' => 'VIP',
        'duration_days' => 30,
        'price_vnd' => 99000,
        'cashback_boost_percent' => 10,
        'monthly_boost_cap_vnd' => 100000,
        'is_popular' => true,
        'is_active' => true,
        'sort_order' => 1,
    ],
);
$vip = new VipSubscription;
$vip->forceFill([
    'user_id' => $member->id,
    'vip_plan_id' => $plan->id,
    'idempotency_key' => 'v2-vip-sub-vietqr',
    'payment_method' => VipSubscription::METHOD_VIETQR,
    'status' => VipSubscription::STATUS_PENDING_PAYMENT,
    'price_vnd' => 99000,
    'discount_vnd' => 0,
    'paid_amount_vnd' => 99000,
    'transfer_code' => 'V2VIP001',
    'cashback_boost_percent_snapshot' => 10,
    'monthly_boost_cap_vnd_snapshot' => 100000,
    'duration_days_snapshot' => 30,
])->save();
$vipWrong = new VipSubscription;
$vipWrong->forceFill([
    'user_id' => $extraUsers[2]->id,
    'vip_plan_id' => $plan->id,
    'idempotency_key' => 'v2-vip-sub-wrong-method',
    'payment_method' => VipSubscription::METHOD_WALLET,
    'status' => VipSubscription::STATUS_PENDING_PAYMENT,
    'price_vnd' => 129000,
    'discount_vnd' => 0,
    'paid_amount_vnd' => 0,
    'transfer_code' => 'V2VIP002',
    'cashback_boost_percent_snapshot' => 10,
    'monthly_boost_cap_vnd_snapshot' => 100000,
    'duration_days_snapshot' => 30,
])->save();

// One referral flagged by both fraud_status and status (counts once).
$referral = new Referral;
$referral->forceFill([
    'referrer_id' => $member->id,
    'referred_user_id' => $extraUsers[3]->id,
    'referral_code_used' => 'SHOPEEV2',
    'source' => 'web',
    'status' => Referral::STATUS_FLAGGED,
    'fraud_status' => Referral::FRAUD_FLAGGED,
    'fraud_score' => 92,
    'risk_flags_json' => ['same_device', 'duplicate_ip'],
    'signup_ip_hash' => str_repeat('a', 64),
    'created_at' => now()->subDays(3),
    'updated_at' => now()->subDays(1),
])->save();
$extraUsers[3]->forceFill(['referred_by_user_id' => $member->id])->saveQuietly();

// Feature flags, Shopee API configured, last sync 09:30 today, session checked 09:40.
$setting = AppSetting::current();
$extra = $setting->extraSettings();
$extra = array_merge($extra, [
    'vip_enabled' => true,
    'referral_enabled' => true,
    '_order_sync_last_run_at' => now()->startOfDay()->setTime(9, 30)->toIso8601String(),
    '_order_sync_last_status' => 'manual',
]);
$setting->forceFill([
    'extra_settings' => $extra,
    'shopee_data_api_key' => 'fixture-shopee-data-api-key',
    // Default still exercises clearing a dummy persisted credential; the
    // isolated layout fixture can explicitly select the environment-only state.
    'google_client_secret' => getenv('BROWSER_TEST_V2_GOOGLE_SECRET_MISSING') === '1' ? null : 'fixture-persisted-google-client-secret',
])->save();
$setting->updateShopeePortalCookieMeta([
    'status' => 'cookie_expired',
    'last_checked_at' => now()->subMinutes(2)->toIso8601String(),
    'last_error_code' => 'SESSION_EXPIRED',
]);

// Thirty-day wallet unlock series matching the prototype metrics (5.847.000 ₫).
$wave = [192, 158, 181, 135, 125, 176, 215, 188, 199, 173, 136, 191, 180, 229, 256, 222, 167, 173, 203, 194, 219, 280, 267, 190, 205, 179, 166, 191, 202, 255];
DB::table('wallet_transactions')->where('type', 'unlock_to_available')->delete();
$today = now()->startOfDay();
$running = 0;
foreach ($wave as $index => $value) {
    $amount = $value * 1000;
    $at = $today->copy()->subDays(29 - $index)->setTime(9, 0);
    DB::table('wallet_transactions')->insert([
        'user_id' => $member->id,
        'type' => 'unlock_to_available',
        'balance_bucket' => 'available',
        'amount_vnd' => $amount,
        'balance_before' => $running,
        'balance_after' => $running + $amount,
        'note' => 'Fixture unlock',
        'created_at' => $at,
        'updated_at' => $at,
    ]);
    $running += $amount;
}

// Converted links daily series summing to 696 like the prototype chart.
$linkDaily = [18, 28, 20, 24, 24, 10, 17, 15, 13, 27, 23, 23, 28, 15, 19, 25, 20, 33, 34, 26, 32, 22, 19, 29, 23, 30, 34, 21, 25, 19];
DB::table('converted_links')->delete();
$number = 0;
foreach ($linkDaily as $index => $count) {
    $at = $today->copy()->subDays(29 - $index)->setTime(10, 0);
    $rows = [];
    for ($j = 0; $j < $count; $j++) {
        $number++;
        $rows[] = [
            'user_id' => $member->id,
            'affiliate_account_id' => $account?->id,
            'affiliate_id' => '17335480149',
            'country' => 'vn',
            'shop_id' => '123456789',
            'item_id' => '45364504028',
            'product_name' => 'Sản phẩm mẫu '.$number,
            'product_price_vnd' => 100000 + (($number % 20) * 1000),
            'raw_input' => 'https://shopee.vn/product/123456789/45364504028',
            'clean_landing_url' => 'https://shopee.vn/product/123456789/45364504028',
            'affiliate_link' => 'https://s.shopee.vn/v2'.$number,
            'short_code' => sprintf('v2link%06d', $number),
            'shortlink_provider' => 'internal_go',
            'source' => 'web',
            'cashback_rate_snapshot' => 50,
            'created_at' => $at->copy()->addMinutes($j),
            'updated_at' => $at->copy()->addMinutes($j),
        ];
    }
    foreach (array_chunk($rows, 50) as $chunk) {
        DB::table('converted_links')->insert($chunk);
    }
}

AdminNavigationBadgeService::flush();

// Additional representative rows for edit/view UI routes.
$importBatch = new ImportBatch;
$importBatch->forceFill([
    'filename' => 'bao-cao-shopee-30-12-2026.csv',
    'uploaded_by' => $admin->id,
    'total_rows' => 120,
    'inserted_rows' => 110,
    'updated_rows' => 8,
    'cancelled_rows' => 2,
    'clawback_rows' => 1,
    'skipped_rows' => 0,
    'total_delta_vnd' => 1250000,
    'summary_json' => ['source' => 'fixture', 'notes' => 'Dữ liệu đối soát mẫu'],
    'created_at' => now()->subHours(3),
    'updated_at' => now()->subHours(3),
])->save();

if (! PromoCode::query()->exists()) {
    $promo = new PromoCode;
    $promo->forceFill([
        'code' => 'V2PROMO10',
        'name' => 'Giảm 10% hoàn tiền',
        'description' => 'Ưu đãi thử nghiệm cho thành viên VIP',
        'reward_type' => PromoCode::REWARD_VIP_DISCOUNT_PERCENT,
        'reward_value' => 10,
        'max_discount_vnd' => 50000,
        'min_commission_vnd' => 10000,
        'ticket_ttl_hours' => 48,
        'max_total_uses' => 100,
        'max_uses_per_user' => 1,
        'used_count' => 2,
        'budget_cap_vnd' => 1000000,
        'budget_spent_vnd' => 50000,
        'first_order_only' => false,
        'vip_only' => false,
        'is_active' => true,
        'starts_at' => now()->subDays(5),
        'ends_at' => now()->addDays(25),
        'created_by' => $admin->id,
    ])->save();
}

if (! FlashCampaign::query()->exists()) {
    $flash = new FlashCampaign;
    $flash->forceFill([
        'slug' => 'v2-flash-tet',
        'title' => 'Flash hoàn tiền Tết',
        'subtitle' => 'Tăng hoàn tiền cho đơn hàng cuối năm',
        'badge_text' => 'HOT',
        'boost_percent' => 20,
        'max_bonus_per_order_vnd' => 50000,
        'min_order_amount_vnd' => 99000,
        'max_claims' => 500,
        'claimed_count' => 12,
        'budget_cap_vnd' => 2000000,
        'budget_spent_vnd' => 120000,
        'target_category' => 'Thời trang',
        'cta_url' => '/',
        'is_active' => true,
        'starts_at' => now()->subDay(),
        'ends_at' => now()->addDays(10),
        'created_by' => $admin->id,
    ])->save();
}

if (! Mission::query()->exists()) {
    $mission = new Mission;
    $mission->forceFill([
        'key' => 'v2-first-order',
        'title' => 'Đơn hoàn tiền đầu tiên',
        'description' => 'Hoàn thành đơn hoàn tiền đầu tiên để nhận thưởng ví.',
        'mission_type' => 'first_unlocked_order',
        'target_count' => 1,
        'min_net_commission_vnd' => 10000,
        'reward_type' => 'wallet_bonus',
        'reward_value' => 20000,
        'boost_ticket_ttl_hours' => 24,
        'period' => 'once',
        'is_active' => true,
        'sort_order' => 1,
    ])->save();
}

SeoMetadata::query()->firstOrCreate(
    ['route_name' => 'home'],
    ['title' => 'Mua sắm hoàn tiền Shopee', 'description' => 'Hoàn tiền khi mua sắm qua Shopee.', 'noindex' => false],
);

SeoRedirect::query()->firstOrCreate(
    ['source_path' => '/v2-old-shopee'],
    ['target_route' => 'home'],
);

$commission = new ReferralCommission;
$commission->forceFill([
    'idempotency_key' => 'v2-commission',
    'referral_id' => $referral->id,
    'referrer_id' => $member->id,
    'referred_user_id' => $extraUsers[3]->id,
    'source_type' => 'cashback_order',
    'source_id' => 1,
    'tier_key' => 'bronze',
    'rate_percent' => 5,
    'base_amount_vnd' => 500000,
    'raw_commission_vnd' => 25000,
    'commission_vnd' => 25000,
    'margin_guardrail_applied' => false,
    'status' => ReferralCommission::STATUS_HOLDING,
    'hold_until' => now()->addDays(7),
    'available_at' => null,
])->save();

$audit = new AdminAuditLog;
$audit->forceFill([
    'admin_id' => $admin->id,
    'action' => 'v2.fixture.seeded',
    'subject_type' => Withdrawal::class,
    'subject_id' => 1,
    'old_values_json' => ['status' => 'pending'],
    'new_values_json' => ['status' => 'pending_review'],
    'reason' => 'Bản ghi nhật ký mẫu cho kiểm thử giao diện.',
    'ip_address' => '127.0.0.1',
    'user_agent' => 'fixture-browser',
    'created_at' => now()->subHour(),
])->save();
