<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;

class TelegramRuntime
{
    public const QUEUE_CRITICAL = 'critical';

    public const QUEUE_INTERACTIONS = 'interactions';

    public const QUEUE_NOTIFICATIONS = 'notifications';

    public const QUEUE_BULK = 'bulk';

    public const FLAGS = [
        'mini_app_enabled',
        'shopping_bulk_enabled',
        'financial_writes_enabled',
        'withdrawals_enabled',
        'account_merge_enabled',
        'price_alerts_enabled',
        'order_notifications_enabled',
        'outbox_enabled',
    ];

    public static function enabled(string $flag): bool
    {
        return in_array($flag, self::FLAGS, true) && (bool) config('services.telegram.'.$flag)
            && ! DB::table('telegram_runtime_flags')->where('name', $flag)->where('paused', true)->exists();
    }

    // Production must never downgrade to legacy Telegram/Google withdrawal
    // verification. Keep old fixture paths available in non-production only.
    public static function emailRequired(): bool
    {
        return app()->isProduction() || (bool) config('services.telegram.financial_writes_enabled');
    }

    public static function withdrawalAvailable(): bool
    {
        return self::enabled('withdrawals_enabled')
            && (! self::emailRequired() || SecurityEmailDelivery::transportAvailable());
    }

    public static function miniAppPayoutAvailable(): bool
    {
        return self::enabled('financial_writes_enabled') && self::withdrawalAvailable();
    }

    public static function pause(User $admin, string $flag, bool $paused, string $reason): void
    {
        abort_unless($admin->fresh()?->is_admin, 403);
        abort_unless(in_array($flag, self::FLAGS, true) && mb_strlen(trim($reason)) >= 10 && mb_strlen($reason) <= 500, 422);
        DB::transaction(function () use ($admin, $flag, $paused, $reason): void {
            DB::table('telegram_runtime_flags')->updateOrInsert(['name' => $flag], ['paused' => $paused, 'updated_at' => now()]);
            DB::table('telegram_operations_audit')->insert(['actor_id' => $admin->id, 'action' => $paused ? 'pause' : 'resume', 'subject' => $flag, 'reason' => trim($reason), 'created_at' => now()]);
        });
    }
}
