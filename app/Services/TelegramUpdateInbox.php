<?php

namespace App\Services;

use App\Jobs\ProcessTelegramUpdate;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use RuntimeException;

class TelegramUpdateInbox
{
    public function recover(): void
    {
        // A crash after claiming may have caused an external effect. Never
        // replay it blindly; retain the deduplication key and clear payload.
        DB::table('telegram_updates')->where('status', 'processing')->where('updated_at', '<=', now()->subMinutes(5))
            ->update(['status' => 'uncertain', 'payload' => null, 'updated_at' => now()]);
        // A queued event older than Telegram's delivery window is stale.
        DB::table('telegram_updates')->where('status', 'queued')->where('created_at', '<=', now()->subHours(24))
            ->update(['status' => 'discarded', 'payload' => null, 'updated_at' => now()]);
        $cutoff = now()->subDays(30);
        foreach (['processed', 'failed', 'discarded', 'uncertain'] as $status) {
            DB::table('telegram_updates')->where('status', $status)->where('updated_at', '<=', $cutoff)->delete();
        }
        DB::table('telegram_mini_app_launches')->where('expires_at', '<=', now()->subMinutes(10))->delete();
        // Merge confirmation references a Mini App session for ten minutes.
        DB::table('telegram_mini_app_sessions')->where('expires_at', '<=', now()->subDays(7))->delete();
    }

    /** @param array<string, mixed> $update */
    public function accept(array $update, string $botToken): void
    {
        $updateId = $update['update_id'] ?? null;
        if (! is_int($updateId) || $updateId < 0 || $botToken === '') {
            throw new RuntimeException('Invalid Telegram update.');
        }

        // The inbox and database queue must commit together. The sync connection
        // remains available for the existing local test harness.
        $connection = config('queue.default');
        if (($connection === 'sync' && app()->isProduction()) || ($connection !== 'sync' && ($connection !== 'database'
            || (config('queue.connections.database.connection') ?? config('database.default')) !== config('database.default')
            || config('queue.connections.database.after_commit')))) {
            throw new RuntimeException('Telegram requires an atomic database queue.');
        }

        $id = DB::transaction(function () use ($update, $updateId, $botToken, $connection): ?int {
            $key = hash('sha256', $botToken);
            $inserted = DB::table('telegram_updates')->insertOrIgnore([
                'bot_key' => $key,
                'update_id' => $updateId,
                'payload' => Crypt::encryptString(json_encode($update, JSON_THROW_ON_ERROR)),
                'status' => 'queued',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            if ($inserted !== 1) {
                return null;
            }

            $id = DB::table('telegram_updates')->where('bot_key', $key)->where('update_id', $updateId)->value('id');
            if ($connection !== 'sync') {
                Queue::connection('database')->pushOn('interactions', new ProcessTelegramUpdate((int) $id));
            }

            return (int) $id;
        });

        if ($connection === 'sync' && $id !== null) {
            Queue::connection('sync')->push(new ProcessTelegramUpdate($id));
        }
    }
}
