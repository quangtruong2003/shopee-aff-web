<?php

namespace App\Jobs;

use App\Exceptions\ShopeeLinkException;
use App\Models\ConvertedLink;
use App\Models\User;
use App\Services\ShoppingService;
use App\Services\TelegramBotService;
use App\Services\TelegramShoppingBulk;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

class ConvertTelegramShoppingItem implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 80;

    public function __construct(public int $itemId)
    {
        $this->onQueue('bulk');
    }

    public function handle(ShoppingService $shopping, TelegramBotService $bot): void
    {
        $query = DB::table('telegram_shopping_items')->where('id', $this->itemId);
        if ((clone $query)->where('status', 'queued')->where('expires_at', '>', now())->update([
            'status' => 'processing', 'attempts' => DB::raw('attempts + 1'), 'updated_at' => now(),
        ]) !== 1) {
            return;
        }

        $item = $query->first();
        $user = User::query()->whereKey($item->user_id)->where('telegram_id', $item->telegram_id)->first();
        if ($user === null || ! $shopping->bulkEnabled()) {
            (clone $query)->where('status', 'processing')->update(['status' => 'discarded', 'input' => null, 'updated_at' => now()]);

            return;
        }

        $bulk = app(TelegramShoppingBulk::class);
        $progressMessageId = $bulk->progressMessageId((string) $item->batch_id);
        $prefix = '<b>Link '.$item->position.'/'.$item->total.'</b>';

        try {
            $result = $shopping->convertRaw($user, Crypt::decryptString($item->input), ConvertedLink::SOURCE_TELEGRAM);
            $finished = (clone $query)->where('status', 'processing')->update(['status' => 'done', 'input' => null, 'updated_at' => now()]);
            if ($finished === 1 && User::query()->whereKey($user->id)->where('telegram_id', $item->telegram_id)->exists()) {
                try {
                    if ($progressMessageId !== null) {
                        $bulk->recordItemOutcome((string) $item->batch_id, (int) $item->position, [
                            'item_id' => (int) $item->id,
                            'status' => 'done',
                            'title' => (string) ($result['product_name'] ?: 'Sản phẩm Shopee'),
                            'affiliate_link' => (string) $result['affiliate_link'],
                        ]);
                        $bot->renderBulkProgress($item->telegram_id, (string) $item->batch_id, $progressMessageId);
                    } else {
                        $bot->sendShoppingResult($item->telegram_id, $result, 'Link '.$item->position.'/'.$item->total);
                    }
                } catch (Throwable $exception) {
                    Log::warning('Telegram shopping delivery uncertain', ['item_id' => $this->itemId, 'exception_class' => $exception::class]);
                }
            }
        } catch (ShopeeLinkException|ValidationException|HttpException) {
            $retry = $item->attempts < 3;
            (clone $query)->where('status', 'processing')->update(['status' => 'failed', 'input' => $retry ? $item->input : null, 'updated_at' => now()]);
            if ($progressMessageId !== null) {
                $bulk->recordItemOutcome((string) $item->batch_id, (int) $item->position, [
                    'item_id' => (int) $item->id,
                    'status' => 'failed',
                    'can_retry' => $retry,
                ]);
                try {
                    $bot->renderBulkProgress($item->telegram_id, (string) $item->batch_id, $progressMessageId);
                } catch (Throwable $exception) {
                    Log::warning('Telegram shopping delivery uncertain', ['item_id' => $this->itemId, 'exception_class' => $exception::class]);
                }
            } else {
                $this->notify($bot, $item->telegram_id, $prefix.' · Không đổi được link. Kiểm tra đường dẫn hoặc thử lại sau.',
                    $retry ? [[['text' => 'Thử lại link này', 'callback_data' => 'shop:retry:'.$item->id]]] : []);
            }
        } catch (Throwable $exception) {
            // Unknown failures may have persisted the conversion: do not blindly
            // retry, and direct the member to the canonical link history.
            (clone $query)->where('status', 'processing')->update(['status' => 'uncertain', 'input' => null, 'updated_at' => now()]);
            Log::warning('Telegram shopping item interrupted', ['item_id' => $item->id, 'exception_class' => $exception::class]);
            if ($progressMessageId !== null) {
                $bulk->recordItemOutcome((string) $item->batch_id, (int) $item->position, [
                    'item_id' => (int) $item->id,
                    'status' => 'uncertain',
                    'can_retry' => false,
                ]);
                try {
                    $bot->renderBulkProgress($item->telegram_id, (string) $item->batch_id, $progressMessageId);
                } catch (Throwable) {
                    // Best-effort progress edit.
                }
            } else {
                $this->notify($bot, $item->telegram_id, $prefix.' · Chưa xác nhận được kết quả. Kiểm tra /lichsu trước khi thử lại.', []);
            }
        }
    }

    private function notify(TelegramBotService $bot, int $chatId, string $message, array $keyboard): void
    {
        if (! DB::table('telegram_shopping_items')->where('id', $this->itemId)->whereExists(function ($query) use ($chatId): void {
            $query->selectRaw('1')->from('users')->whereColumn('users.id', 'telegram_shopping_items.user_id')->where('users.telegram_id', $chatId);
        })->exists()) {
            return;
        }
        try {
            $bot->sendMessage($chatId, $message, $keyboard);
        } catch (Throwable $exception) {
            Log::warning('Telegram shopping delivery uncertain', ['item_id' => $this->itemId, 'exception_class' => $exception::class]);
        }
    }
}
