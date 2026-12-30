<?php

namespace Tests\Support;

use App\Models\AdminAuditLog;
use App\Models\AppSetting;
use App\Models\CashbackOrder;
use App\Models\ImportBatch;
use App\Models\PrivacyRequest;
use App\Models\Referral;
use App\Models\ReferralCommission;
use App\Models\User;
use App\Models\VipPlan;
use App\Models\VipSubscription;
use App\Models\WalletTransaction;
use App\Models\Withdrawal;
use Illuminate\Support\Str;

/**
 * Deterministic, realistic fixture for the admin redesign browser checks (issue #122).
 * Run only in the disposable browser-test database (tests/browser/server.mjs).
 */
final class AdminRedesignFixture
{
    public static function seed(): void
    {
        $owners = [];

        foreach ([
            ['Nguyễn Thị Phương Anh', 'phuonganh.redesign@example.test', 'VCB', '123400001234', 'NGUYEN THI PHUONG ANH'],
            ['Trần Minh Quân', 'minhquan.redesign@example.test', 'ACB', '9988776655', 'TRAN MINH QUAN'],
            ['Lê Hoàng Long Tên Rất Dài Để Kiểm Tra Xuống Dòng', 'hoanglong.redesign@example.test', 'TPB', '5566778899', 'LE HOANG LONG TEN RAT DAI'],
        ] as $index => [$name, $email, $bankCode, $account, $holder]) {
            $owner = User::factory()->create([
                'name' => $name,
                'email' => $email,
                'password' => 'browser-fixture-123',
                'bank_code' => $bankCode,
                'bank_account_number' => $account,
                'bank_account_name' => $holder,
            ]);
            $owner->forceFill([
                'available_balance' => 850000 + $index * 125000,
                'pending_balance' => 65000 + $index * 5000,
                'referral_code' => 'RED'.str_pad((string) ($index + 1), 5, '0', STR_PAD_LEFT),
                'referral_tier' => ['bronze', 'silver', 'gold'][$index],
            ])->save();
            $owners[] = $owner;
        }

        // 3 owners · same order code · 2 product rows each = 3 groups / 6 products.
        $matrix = [
            [CashbackOrder::PAYOUT_READY, CashbackOrder::CERTAINTY_CONFIRMED, 'Completed', 30000, 0, false],
            [CashbackOrder::PAYOUT_PENDING, CashbackOrder::CERTAINTY_ESTIMATED, 'Pending', 14000, 0, false],
            [CashbackOrder::PAYOUT_UNLOCKED, CashbackOrder::CERTAINTY_CONFIRMED, 'Completed', 22000, 22000, false],
            [CashbackOrder::PAYOUT_CLAWBACK, CashbackOrder::CERTAINTY_CONFLICTING, 'Invalid', 9000, 0, true],
            [CashbackOrder::PAYOUT_READY, CashbackOrder::CERTAINTY_CONFIRMED, 'Completed', 35000, 0, false],
            [CashbackOrder::PAYOUT_CANCELLED, CashbackOrder::CERTAINTY_UNCONFIRMED, 'Cancelled', 11000, 0, false],
        ];
        $products = [
            ['45364504028', 'Bình giữ nhiệt inox 600ml giữ nhiệt 12 giờ'],
            ['45364504029', 'Cáp sạc nhanh USB-C 100W bọc dù'],
            ['45364504030', 'Nồi chiên không dầu 5 lít có bảng điều khiển số'],
            ['45364504031', 'Áo thun cotton form rộng unisex'],
            ['45364504032', 'Máy hút bụi cầm tay không dây'],
            ['45364504033', 'Bộ chăn ga gối lụa cao cấp 4 món'],
        ];
        $rowIndex = 0;
        foreach ($owners as $ownerIndex => $owner) {
            foreach ([0, 1] as $slot) {
                [$payout, $certainty, $shopeeStatus, $cashback, $unlocked, $clawback] = $matrix[$rowIndex];
                [$itemId, $itemName] = $products[$rowIndex];
                CashbackOrder::query()->create([
                    'unique_item_key' => 'REDESIGN-'.$rowIndex.'-'.Str::random(6),
                    'user_id' => $owner->id,
                    'order_id' => 'ORD-MIX-123',
                    'shop_id' => '123456789',
                    'item_id' => $itemId,
                    'model_id' => 'MOD-'.$rowIndex,
                    'item_name' => $itemName,
                    'item_image_url' => $rowIndex === 2 ? 'https://cf.shopee.vn/file/missing-redesign.jpg' : 'https://cf.shopee.vn/file/redesign'.$rowIndex.'.jpg',
                    'quantity' => 1,
                    'buyer_type' => 'NEW',
                    'shopee_status' => $shopeeStatus,
                    'shopee_item_status' => $rowIndex === 5 ? 'Returned' : $shopeeStatus,
                    'payout_status' => $payout,
                    'commission_certainty' => $certainty,
                    'gross_commission_vnd' => $cashback + 4000,
                    'shopee_commission_vnd' => $cashback + 2000,
                    'xtra_commission_vnd' => $cashback + 2000,
                    'mcn_fee_vnd' => 4000,
                    'net_commission_vnd' => $cashback,
                    'cashback_rate_percent' => 70,
                    'cashback_amount_vnd' => $cashback,
                    'unlocked_amount_vnd' => $unlocked,
                    'has_clawback' => $clawback,
                    'invalid_reason' => $clawback ? 'Người mua hoàn trả một phần sản phẩm' : null,
                    'ordered_at' => now()->subDays(5 - $ownerIndex),
                    'completed_at' => $shopeeStatus === 'Completed' ? now()->subDays(2) : null,
                    'last_synced_at' => now()->subHours(3),
                ]);
                $rowIndex++;
            }
        }

        $unattributed = CashbackOrder::query()->create([
            'unique_item_key' => 'REDESIGN-UNATTRIBUTED-1',
            'user_id' => null,
            'order_id' => 'ORD-REVIEW-9',
            'item_id' => '990011',
            'item_name' => 'Tai nghe chống ồn cần xác minh người nhận',
            'shopee_status' => 'Completed',
            'payout_status' => CashbackOrder::PAYOUT_PENDING,
            'cashback_amount_vnd' => 48000,
            'net_commission_vnd' => 48000,
            'attribution_review' => true,
            'ordered_at' => now()->subDay(),
        ]);

        // Withdrawals: mixed fee, status and long beneficiary.
        foreach ([
            [0, Withdrawal::STATUS_PENDING, 120000, 5000],
            [1, Withdrawal::STATUS_PENDING, 80000, 0],
            [2, Withdrawal::STATUS_PENDING, 250000, 5000],
            [0, Withdrawal::STATUS_PAID, 60000, 0],
            [1, Withdrawal::STATUS_REJECTED, 70000, 0],
        ] as $i => [$ownerIndex, $status, $amount, $fee]) {
            $owner = $owners[$ownerIndex];
            $net = $amount - $fee;
            Withdrawal::query()->create([
                'user_id' => $owner->id,
                'idempotency_key' => 'redesign-withdrawal-'.$i,
                'amount_vnd' => $amount,
                'fee_vnd' => $fee,
                'net_amount_vnd' => $net,
                'bank_code' => $owner->bank_code,
                'bank_account_number' => $owner->bank_account_number,
                'bank_account_name' => $owner->bank_account_name,
                'transfer_code' => 'SBW-RED'.str_pad((string) ($i + 1), 4, '0', STR_PAD_LEFT),
                'status' => $status,
                'admin_note' => $status === Withdrawal::STATUS_REJECTED ? 'Sai tên chủ tài khoản, vui lòng cập nhật lại.' : null,
                'processed_at' => $status === Withdrawal::STATUS_PENDING ? null : now()->subHour(),
            ]);
        }

        $owner = $owners[0];
        PrivacyRequest::query()->create([
            'reference' => 'PRV-RED-0001',
            'user_id' => $owner->id,
            'kind' => 'access',
            'status' => 'reviewing',
            'message' => 'Tôi muốn xem bản sao dữ liệu cá nhân đang lưu.',
            'response_due_at' => now()->subDay(),
            'completion_due_at' => now()->addDays(5),
        ]);
        PrivacyRequest::query()->create([
            'reference' => 'PRV-RED-0002',
            'user_id' => $owners[1]->id,
            'kind' => 'erase',
            'status' => 'received',
            'message' => 'Yêu cầu xóa dữ liệu và đóng tài khoản.',
            'response_due_at' => now()->addDays(2),
            'completion_due_at' => now()->subDays(2),
        ]);
        PrivacyRequest::query()->create([
            'reference' => 'PRV-RED-0003',
            'user_id' => $owners[2]->id,
            'kind' => 'complaint',
            'status' => 'responded',
            'message' => 'Khiếu nại về tiền hoàn chưa cộng.',
            'response_due_at' => now()->subDays(6),
            'first_response_at' => now()->subDays(5),
        ]);

        $referral = Referral::query()->create([
            'referrer_id' => $owners[0]->id,
            'referred_user_id' => $owners[1]->id,
            'referral_code_used' => $owners[0]->referral_code,
            'source' => 'web',
            'status' => Referral::STATUS_FLAGGED,
            'fraud_status' => Referral::FRAUD_FLAGGED,
            'fraud_score' => 78,
            'risk_flags_json' => ['same_bank_account' => true],
        ]);
        ReferralCommission::query()->create([
            'idempotency_key' => 'redesign-commission-1',
            'referral_id' => $referral->id,
            'referrer_id' => $owners[0]->id,
            'referred_user_id' => $owners[1]->id,
            'source_type' => ReferralCommission::SOURCE_ORDER,
            'source_id' => 1,
            'tier_key' => ReferralCommission::TIER_BRONZE,
            'rate_percent' => 10,
            'base_amount_vnd' => 50000,
            'raw_commission_vnd' => 5000,
            'commission_vnd' => 5000,
            'status' => ReferralCommission::STATUS_HOLDING,
            'hold_until' => now()->addDays(7),
        ]);

        $plan = VipPlan::query()->create([
            'slug' => 'vip-redesign',
            'name' => 'VIP Redesign 30 ngày',
            'tagline' => 'Tăng hoàn và rút ưu tiên',
            'duration_days' => 30,
            'price_vnd' => 99000,
            'cashback_boost_percent' => 5,
            'monthly_boost_cap_vnd' => 100000,
            'is_active' => true,
            'sort_order' => 1,
        ]);
        VipSubscription::query()->create([
            'user_id' => $owners[2]->id,
            'vip_plan_id' => $plan->id,
            'idempotency_key' => 'redesign-vip-1',
            'payment_method' => VipSubscription::METHOD_VIETQR,
            'status' => VipSubscription::STATUS_PENDING_PAYMENT,
            'price_vnd' => 99000,
            'discount_vnd' => 0,
            'paid_amount_vnd' => 99000,
            'transfer_code' => 'VIPRED001',
            'cashback_boost_percent_snapshot' => 5,
            'monthly_boost_cap_vnd_snapshot' => 100000,
            'duration_days_snapshot' => 30,
        ]);

        WalletTransaction::query()->create([
            'user_id' => $owners[0]->id,
            'type' => WalletTransaction::TYPE_UNLOCK_TO_AVAILABLE,
            'balance_bucket' => WalletTransaction::BUCKET_AVAILABLE,
            'amount_vnd' => 22000,
            'balance_before' => 828000,
            'balance_after' => 850000,
            'reference_type' => CashbackOrder::class,
            'reference_id' => $unattributed->id,
            'note' => 'Mở khóa tiền hoàn đơn ORD-MIX-123',
        ]);
        WalletTransaction::query()->create([
            'user_id' => $owners[1]->id,
            'type' => WalletTransaction::TYPE_WITHDRAWAL_HOLD,
            'balance_bucket' => WalletTransaction::BUCKET_AVAILABLE,
            'amount_vnd' => -80000,
            'balance_before' => 1055000,
            'balance_after' => 975000,
            'reference_type' => Withdrawal::class,
            'reference_id' => 2,
            'note' => 'Tạm giữ lệnh rút SBW-RED0002',
        ]);

        ImportBatch::query()->create([
            'filename' => 'bao-cao-hoa-hong-shopee-thang-12.csv',
            'uploaded_by' => User::query()->where('is_admin', true)->value('id'),
            'total_rows' => 120,
            'inserted_rows' => 80,
            'updated_rows' => 30,
            'cancelled_rows' => 6,
            'clawback_rows' => 2,
            'skipped_rows' => 4,
            'total_delta_vnd' => -245000,
            'summary_json' => ['error_rows' => 3, 'errors' => [['row' => 12, 'reason' => 'Thiếu mã đơn'], ['row' => 44, 'reason' => 'Sai định dạng tiền']]],
        ]);

        AdminAuditLog::query()->create([
            'admin_id' => User::query()->where('is_admin', true)->value('id'),
            'action' => 'withdrawal.approved',
            'subject_type' => Withdrawal::class,
            'subject_id' => 4,
            'old_values_json' => ['status' => 'pending'],
            'new_values_json' => ['status' => 'paid', 'net_amount_vnd' => 60000],
            'reason' => 'Đã chuyển khoản qua ngân hàng',
            'ip_address' => '127.0.0.1',
        ]);

        AppSetting::current(fresh: true)->applySectionPayload('referral', ['referral_enabled' => true]);
        AppSetting::current(fresh: true)->applySectionPayload('vip_membership', ['vip_enabled' => true]);
        AppSetting::current(fresh: true)->applySectionPayload('promotions_missions', [
            'promo_codes_enabled' => true,
            'flash_deals_enabled' => true,
            'missions_enabled' => true,
        ]);
    }
}
