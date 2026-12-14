<?php

namespace App\Services;

use App\Jobs\ProcessTelegramUpdate;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use RuntimeException;

class TelegramUpdateInbox
{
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
                Queue::connection('database')->push(new ProcessTelegramUpdate((int) $id));
            }

            return (int) $id;
        });

        if ($connection === 'sync' && $id !== null) {
            Queue::connection('sync')->push(new ProcessTelegramUpdate($id));
        }
    }
}
