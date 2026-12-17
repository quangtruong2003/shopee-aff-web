<?php

namespace Database\Seeders;

use App\Models\Mission;
use App\Models\VipPlan;
use Illuminate\Database\Seeder;

class MonetizationDefaultsSeeder extends Seeder
{
    public function run(): void
    {
        $plans = [
            [
                'slug' => 'vip-thang',
                'name' => 'VIP Tháng',
                'tagline' => 'Khởi đầu linh hoạt cho người mua sắm Shopee thường xuyên',
                'badge_text' => 'Trải nghiệm',
                'duration_days' => 30,
                'price_vnd' => 49_000,
                'original_price_vnd' => 69_000,
                'cashback_boost_percent' => 5,
                'monthly_boost_cap_vnd' => 100_000,
                'first_withdrawal_min_vnd' => null,
                'zero_withdrawal_fee' => true,
                'priority_withdrawal' => false,
                'is_popular' => false,
                'is_active' => true,
                'sort_order' => 1,
                'perks_json' => [
                    'Cộng thêm +5% tỷ lệ hoàn tiền trên mọi đơn hàng hợp lệ',
                    'Hạn mức thưởng cộng thêm lên đến 100.000đ mỗi tháng',
                    'Miễn 100% phí rút tiền về tài khoản ngân hàng',
                ],
            ],
            [
                'slug' => 'vip-quy',
                'name' => 'VIP Quý',
                'tagline' => 'Tối ưu chi phí & ưu tiên duyệt rút cho khách săn sale đều đặn',
                'badge_text' => 'Phổ biến nhất',
                'duration_days' => 90,
                'price_vnd' => 99_000,
                'original_price_vnd' => 147_000,
                'cashback_boost_percent' => 8,
                'monthly_boost_cap_vnd' => 250_000,
                'first_withdrawal_min_vnd' => 10_000,
                'zero_withdrawal_fee' => true,
                'priority_withdrawal' => true,
                'is_popular' => true,
                'is_active' => true,
                'sort_order' => 2,
                'perks_json' => [
                    'Cộng thêm +8% tỷ lệ hoàn tiền trên mọi đơn hàng hợp lệ',
                    'Hạn mức thưởng cộng thêm lên đến 250.000đ mỗi tháng',
                    'Giảm hạn mức rút tiền lần đầu chỉ còn 10.000đ',
                    'Miễn 100% phí rút tiền & ưu tiên xử lý lệnh rút nhanh',
                ],
            ],
            [
                'slug' => 'vip-nam',
                'name' => 'VIP Năm',
                'tagline' => 'Mức thưởng cao nhất cả năm — dành cho tín đồ săn deal & KOC',
                'badge_text' => 'Tiết kiệm nhất',
                'duration_days' => 365,
                'price_vnd' => 299_000,
                'original_price_vnd' => 588_000,
                'cashback_boost_percent' => 10,
                'monthly_boost_cap_vnd' => 500_000,
                'first_withdrawal_min_vnd' => 10_000,
                'zero_withdrawal_fee' => true,
                'priority_withdrawal' => true,
                'is_popular' => false,
                'is_active' => true,
                'sort_order' => 3,
                'perks_json' => [
                    'Cộng thêm +10% tỷ lệ hoàn tiền trên mọi đơn hàng hợp lệ',
                    'Hạn mức thưởng cộng thêm lên đến 500.000đ mỗi tháng',
                    'Giảm hạn mức rút tiền lần đầu chỉ còn 10.000đ',
                    'Miễn 100% phí rút tiền & ưu tiên duyệt lệnh rút cao nhất',
                ],
            ],
        ];

        foreach ($plans as $plan) {
            VipPlan::query()->firstOrCreate(
                ['slug' => $plan['slug']],
                $plan,
            );
        }

        $missions = [
            [
                'key' => 'link-telegram',
                'title' => 'Liên kết Bot Telegram',
                'description' => 'Kết nối tài khoản Telegram để nhận thông báo đơn hàng và nhận ngay vé tăng +5% hoàn tiền trong 24 giờ.',
                'mission_type' => Mission::TYPE_LINK_TELEGRAM,
                'target_count' => 1,
                'min_net_commission_vnd' => 0,
                'reward_type' => Mission::REWARD_BOOST_TICKET,
                'reward_value' => 5,
                'boost_ticket_ttl_hours' => 24,
                'period' => Mission::PERIOD_ONCE,
                'is_active' => true,
                'sort_order' => 1,
            ],
            [
                'key' => 'first-unlocked-order',
                'title' => 'Đơn hàng hoàn tiền đầu tiên',
                'description' => 'Hoàn thành đơn hàng Shopee đầu tiên được cộng ví (hoa hồng ròng từ 15.000đ) để nhận thưởng 3.000đ.',
                'mission_type' => Mission::TYPE_FIRST_UNLOCKED_ORDER,
                'target_count' => 1,
                'min_net_commission_vnd' => 15_000,
                'reward_type' => Mission::REWARD_WALLET_BONUS,
                'reward_value' => 3_000,
                'boost_ticket_ttl_hours' => 24,
                'period' => Mission::PERIOD_ONCE,
                'is_active' => true,
                'sort_order' => 2,
            ],
            [
                'key' => 'first-qualified-referral',
                'title' => 'Giới thiệu người bạn đầu tiên',
                'description' => 'Mời 1 người bạn đăng ký qua link giới thiệu và phát sinh đơn hoàn tiền hợp lệ để nhận 7 ngày dùng thử VIP miễn phí.',
                'mission_type' => Mission::TYPE_FIRST_QUALIFIED_REFERRAL,
                'target_count' => 1,
                'min_net_commission_vnd' => 0,
                'reward_type' => Mission::REWARD_VIP_TRIAL_DAYS,
                'reward_value' => 7,
                'boost_ticket_ttl_hours' => 24,
                'period' => Mission::PERIOD_ONCE,
                'is_active' => true,
                'sort_order' => 3,
            ],
            [
                'key' => 'monthly-power-shopper',
                'title' => 'Thành viên mua sắm tích cực hàng tháng',
                'description' => 'Đạt tối thiểu 3 đơn hàng được cộng ví trong tháng với tổng hoa hồng ròng từ 150.000đ để nhận thưởng 10.000đ.',
                'mission_type' => Mission::TYPE_MONTHLY_ORDERS,
                'target_count' => 3,
                'min_net_commission_vnd' => 150_000,
                'reward_type' => Mission::REWARD_WALLET_BONUS,
                'reward_value' => 10_000,
                'boost_ticket_ttl_hours' => 24,
                'period' => Mission::PERIOD_MONTHLY,
                'is_active' => true,
                'sort_order' => 4,
            ],
        ];

        foreach ($missions as $mission) {
            Mission::query()->firstOrCreate(
                ['key' => $mission['key']],
                $mission,
            );
        }
    }
}
