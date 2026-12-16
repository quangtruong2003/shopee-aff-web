<?php

namespace App\Jobs;

use App\Services\TelegramBotService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class ProcessTelegramUpdate implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 80;

    public function __construct(public int $inboxId)
    {
        $this->onQueue('interactions');
    }

    public function handle(TelegramBotService $bot): void
    {
        // Once a handler starts, do not replay ambiguous side effects (e.g. an
        // external message or conversion). An interrupted claim is auditable.
        $claimed = DB::table('telegram_updates')->where('id', $this->inboxId)->where('status', 'queued')
            ->update(['status' => 'processing', 'updated_at' => now()]);
        if ($claimed !== 1) {
            return;
        }

        $row = DB::table('telegram_updates')->where('id', $this->inboxId)->first();
        try {
            if (! hash_equals($row->bot_key, hash('sha256', $bot->botToken()))) {
                $this->finish('discarded');

                return;
            }
            $update = json_decode(Crypt::decryptString($row->payload), true, 64, JSON_THROW_ON_ERROR);
            $bot->handleUpdate($update);
            $this->finish('processed');
        } catch (Throwable $exception) {
            $this->finish('failed');
            Log::error('Telegram update processing failed', ['inbox_id' => $this->inboxId, 'exception_class' => $exception::class]);
        }
    }

    private function finish(string $status): void
    {
        DB::table('telegram_updates')->where('id', $this->inboxId)->where('status', 'processing')
            ->update(['status' => $status, 'payload' => null, 'updated_at' => now()]);
    }
}
