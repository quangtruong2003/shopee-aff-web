<?php

namespace App\Services;

use App\Jobs\ConvertTelegramShoppingItem;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use RuntimeException;

class TelegramShoppingBulk
{
    public const MAX_ACTIVE_ITEMS = 20;

    public function __construct(private ShoppingService $shopping) {}

    public function start(User $user, array $urls, ?int $progressMessageId = null): string
    {
        $this->shopping->requireTerms($user);
        abort_unless($this->shopping->bulkEnabled(), 503);
        abort_unless(count($urls) >= 1 && count($urls) <= 10, 422);
        $connection = $this->queueConnection();
        $key = 'telegram-shopping-batches:'.$user->id;
        abort_if(RateLimiter::tooManyAttempts($key, 3), 429);
        RateLimiter::hit($key, 60);

        $batch = (string) Str::uuid();
        if ($progressMessageId !== null) {
            Cache::put(self::progressKey($batch), [
                'message_id' => $progressMessageId,
                'total' => count($urls),
                'results' => [],
            ], now()->addHours(24));
        }

        $ids = DB::transaction(function () use ($user, $urls, $connection, $batch): array {
            $user = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            CanonicalAccount::assertActive($user);

            $activeCount = DB::table('telegram_shopping_items')
                ->where('user_id', $user->id)
                ->whereIn('status', ['queued', 'processing'])
                ->where('expires_at', '>', now())
                ->count();
            abort_if($activeCount + count($urls) > self::MAX_ACTIVE_ITEMS, 429, 'Bạn đang có nhiều link chờ xử lý. Vui lòng đợi hoặc hủy bớt trước khi gửi thêm.');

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
                    Queue::connection('database')->pushOn('bulk', new ConvertTelegramShoppingItem($id));
                }
            }

            return $ids;
        });

        if ($connection === 'sync') {
            foreach ($ids as $id) {
                Queue::connection('sync')->push(new ConvertTelegramShoppingItem($id));
            }
        }

        return $batch;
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
                Queue::connection('database')->pushOn('bulk', new ConvertTelegramShoppingItem($id));
            }

            return true;
        });
        if ($accepted && $connection === 'sync') {
            Queue::connection('sync')->push(new ConvertTelegramShoppingItem($id));
        }

        return $accepted;
    }

    public function cancelBatch(User $user, string $batchId): int
    {
        return DB::transaction(function () use ($user, $batchId): int {
            $locked = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            CanonicalAccount::assertActive($locked);

            return DB::table('telegram_shopping_items')
                ->where('batch_id', $batchId)
                ->where('user_id', $locked->id)
                ->where('status', 'queued')
                ->update(['status' => 'discarded', 'input' => null, 'updated_at' => now()]);
        });
    }

    public function progressMessageId(string $batchId): ?int
    {
        $state = Cache::get(self::progressKey($batchId));

        return is_array($state) && is_int($state['message_id'] ?? null) ? $state['message_id'] : null;
    }

    public function updateProgressMessageId(string $batchId, int $messageId): void
    {
        $key = self::progressKey($batchId);
        Cache::lock('telegram:bulk:lock:'.$batchId, 10)->block(3, static function () use ($key, $messageId): void {
            $state = Cache::get($key);
            if (! is_array($state)) {
                $state = ['results' => []];
            }
            $state['message_id'] = $messageId;
            Cache::put($key, $state, now()->addHours(24));
        });
    }

    public function batchIdForItem(int $itemId): ?string
    {
        $batchId = DB::table('telegram_shopping_items')->where('id', $itemId)->value('batch_id');

        return is_string($batchId) && $batchId !== '' ? $batchId : null;
    }

    /**
     * @param  array<string, mixed>  $entry
     * @return array<string, mixed>|null
     */
    public function recordItemOutcome(string $batchId, int $position, array $entry): ?array
    {
        $key = self::progressKey($batchId);
        if (! Cache::has($key)) {
            return null;
        }

        return Cache::lock('telegram:bulk:lock:'.$batchId, 10)->block(3, static function () use ($key, $position, $entry): ?array {
            $state = Cache::get($key);
            if (! is_array($state)) {
                return null;
            }
            $results = is_array($state['results'] ?? null) ? $state['results'] : [];
            $results[$position] = $entry;
            ksort($results);
            $state['results'] = $results;
            Cache::put($key, $state, now()->addHours(24));

            return $state;
        });
    }

    /** @return array<string, mixed>|null */
    public function progressState(string $batchId): ?array
    {
        $state = Cache::get(self::progressKey($batchId));

        return is_array($state) ? $state : null;
    }

    private static function progressKey(string $batchId): string
    {
        return 'telegram:bulk:progress:'.$batchId;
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
