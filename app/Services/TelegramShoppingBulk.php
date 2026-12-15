<?php

namespace App\Services;

use App\Jobs\ConvertTelegramShoppingItem;
use App\Models\User;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use RuntimeException;

class TelegramShoppingBulk
{
    public function __construct(private ShoppingService $shopping) {}

    public function start(User $user, array $urls): void
    {
        $this->shopping->requireTerms($user);
        abort_unless($this->shopping->bulkEnabled(), 503);
        abort_unless(count($urls) >= 1 && count($urls) <= 10, 422);
        $connection = $this->queueConnection();
        $key = 'telegram-shopping-batches:'.$user->id;
        abort_if(RateLimiter::tooManyAttempts($key, 3), 429);
        RateLimiter::hit($key, 60);

        $ids = DB::transaction(function () use ($user, $urls, $connection): array {
            $user = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            CanonicalAccount::assertActive($user);
            $batch = (string) Str::uuid();
            $ids = [];
            foreach ($urls as $i => $url) {
                $id = DB::table('telegram_shopping_items')->insertGetId([
                    'user_id' => $user->id, 'telegram_id' => $user->telegram_id,
                    'batch_id' => $batch, 'position' => $i + 1, 'total' => count($urls),
                    'input' => Crypt::encryptString($url), 'status' => 'queued',
                    'expires_at' => now()->addHours(24), 'created_at' => now(), 'updated_at' => now(),
                ]);
                $ids[] = $id;
                if ($connection === 'database') {
                    Queue::connection('database')->push(new ConvertTelegramShoppingItem($id));
                }
            }

            return $ids;
        });

        if ($connection === 'sync') {
            foreach ($ids as $id) {
                Queue::connection('sync')->push(new ConvertTelegramShoppingItem($id));
            }
        }
    }

    public function retry(User $user, int $id): bool
    {
        $this->shopping->requireTerms($user);
        abort_unless($this->shopping->bulkEnabled(), 503);
        $connection = $this->queueConnection();
        $accepted = DB::transaction(function () use ($user, $id, $connection): bool {
            $user = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            CanonicalAccount::assertActive($user);
            $count = DB::table('telegram_shopping_items')->where('id', $id)
                ->where('user_id', $user->id)->where('telegram_id', $user->telegram_id)
                ->where('status', 'failed')->where('attempts', '<', 3)->where('expires_at', '>', now())
                ->whereNotNull('input')->update(['status' => 'queued', 'updated_at' => now()]);
            if ($count !== 1) {
                return false;
            }
            if ($connection === 'database') {
                Queue::connection('database')->push(new ConvertTelegramShoppingItem($id));
            }

            return true;
        });
        if ($accepted && $connection === 'sync') {
            Queue::connection('sync')->push(new ConvertTelegramShoppingItem($id));
        }

        return $accepted;
    }

    private function queueConnection(): string
    {
        $connection = config('queue.default');
        if (($connection === 'sync' && ! app()->isProduction()) || ($connection === 'database'
            && (config('queue.connections.database.connection') ?? config('database.default')) === config('database.default')
            && ! config('queue.connections.database.after_commit'))) {
            return $connection;
        }

        throw new RuntimeException('Telegram shopping requires an atomic database queue.');
    }

    public function prune(): void
    {
        DB::table('telegram_shopping_items')->where('status', 'processing')->where('updated_at', '<=', now()->subMinutes(5))
            ->update(['status' => 'uncertain', 'input' => null, 'updated_at' => now()]);
        DB::table('telegram_shopping_items')->where('expires_at', '<=', now())->delete();
    }
}
