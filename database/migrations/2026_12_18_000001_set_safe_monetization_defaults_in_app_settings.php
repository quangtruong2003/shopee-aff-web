<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * @var list<string>
     */
    private const MONETIZATION_TOGGLE_KEYS = [
        'referral_enabled',
        'referral_activation_bonus_enabled',
        'vip_enabled',
        'vip_wallet_conversion_enabled',
        'vip_vietqr_enabled',
        'promo_codes_enabled',
        'flash_deals_enabled',
        'missions_enabled',
        'share_cards_enabled',
    ];

    public function up(): void
    {
        $now = now();

        if (Schema::hasTable('app_settings') && Schema::hasColumn('app_settings', 'extra_settings')) {
            $row = DB::table('app_settings')->where('id', 1)->first(['id', 'extra_settings']);

            if ($row !== null) {
                $decoded = is_string($row->extra_settings) && trim($row->extra_settings) !== ''
                    ? json_decode($row->extra_settings, true)
                    : [];
                $extra = is_array($decoded) ? $decoded : [];

                foreach (self::MONETIZATION_TOGGLE_KEYS as $key) {
                    $extra[$key] = false;
                }

                DB::table('app_settings')
                    ->where('id', 1)
                    ->update([
                        'extra_settings' => json_encode($extra, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                        'updated_at' => $now,
                    ]);
            }
        }

        if (Schema::hasTable('vip_plans')) {
            $emptyPerksJson = json_encode([], JSON_THROW_ON_ERROR);

            DB::table('vip_plans')
                ->whereIn('slug', ['vip-thang', 'vip-quy', 'vip-nam'])
                ->update([
                    'perks_json' => $emptyPerksJson,
                    'zero_withdrawal_fee' => false,
                    'updated_at' => $now,
                ]);

            DB::table('vip_plans')
                ->where('slug', 'vip-thang')
                ->update([
                    'original_price_vnd' => null,
                    'updated_at' => $now,
                ]);
        }

        try {
            Cache::forget('app_settings.current.v5');
            Cache::forget('growth.vip_plans.cache');
        } catch (Throwable) {
            // Cache backend may be unavailable during offline migration runs.
        }
    }

    public function down(): void
    {
        // Intentional no-op: rolling back should not silently re-enable monetization toggles
        // or restore duplicated/inaccurate VIP marketing copy on production.
    }
};
