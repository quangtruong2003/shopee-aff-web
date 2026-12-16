<?php

namespace App\Services;

use App\Exceptions\ShopeeLinkException;
use App\Models\AppSetting;
use App\Models\CashbackOrder;
use App\Models\ConvertedLink;
use App\Models\LegalDocument;
use App\Models\PrivacyRequest;
use App\Models\TelegramLinkToken;
use App\Models\User;
use App\Models\Withdrawal;
use App\Support\VietnamBanks;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

class TelegramBotService
{
    private const URL_CANDIDATE_PATTERN = '/(?:https?:\/\/[^\s<>"\'`]+|(?<![\/\w@])(?:(?:www\.|m\.|s\.)?shopee\.[a-z.]+|(?:[a-z]{2}\.)?shp\.ee|shope\.ee|shopee\.ee)\/[^\s<>"\'`]+)/i';

    private const MAX_TELEGRAM_MESSAGE_LENGTH = 4096;

    public function __construct(
        private readonly ShopeeAffiliateService $shopeeService,
        private readonly WalletService $walletService,
        private readonly AddLiveTagClient $addLiveTag,
        private readonly AddLiveTagConversionSyncService $conversionSync,
    ) {}

    /**
     * Entry point for both Webhook and Long-Polling Telegram updates.
     *
     * @param  array<string, mixed>  $update
     */
    public function handleUpdate(array $update): void
    {
        if (isset($update['callback_query']) && is_array($update['callback_query'])) {
            $this->handleCallbackQuery($update['callback_query']);

            return;
        }

        $message = $update['message'] ?? null;
        if (! is_array($message)) {
            return;
        }

        $chat = $message['chat'] ?? null;
        $chatType = is_array($chat) ? ($chat['type'] ?? null) : null;
        $chatId = is_array($chat) ? ($chat['id'] ?? null) : null;

        // Strictly process private chats (DM) only; silently ignore groups/supergroups/channels.
        if ($chatType !== 'private' || $chatId === null) {
            return;
        }

        $from = $message['from'] ?? null;
        if (! is_array($from) || ! is_int($from['id'] ?? null) || $from['id'] < 1 || $from['id'] > 4503599627370495 || ! empty($from['is_bot'])) {
            return;
        }

        $telegramId = (int) $from['id'];
        if ($telegramId <= 0 || (string) $chatId !== (string) $telegramId) {
            return;
        }

        $telegramUsername = $this->normalizeUsername($from['username'] ?? null);
        $displayName = $this->buildDisplayName($from, $telegramId);
        $rawText = trim((string) ($message['text'] ?? $message['caption'] ?? ''));

        $parsedCommand = $this->parseCommand($rawText);

        // Handle `/start link_<token>` BEFORE auto-creating a Telegram stub user.
        if ($parsedCommand !== null && $parsedCommand['command'] === 'start' && str_starts_with($parsedCommand['args'], 'link_')) {
            $tokenString = trim(substr($parsedCommand['args'], 5));
            $this->handleLinkToken($chatId, $telegramId, $telegramUsername, $tokenString);

            return;
        }

        $user = $this->resolveOrCreateUser($telegramId, $telegramUsername, $displayName);
        $this->clearTelegramBlocked($user);

        if ($parsedCommand !== null) {
            $command = $parsedCommand['command'];
            $unrestricted = in_array($command, ['start', 'help', 'hotro', 'cancel', 'back', 'myid'], true);
            if (! $unrestricted && app(TelegramConversation::class)->available() && ! LegalDocument::hasAccepted($user)) {
                $this->handleStart($chatId, $user);

                return;
            }

            match ($command) {
                'start' => $parsedCommand['args'] === 'web' ? $this->handleWebMagicLogin($chatId, $user) : $this->handleStart($chatId, $user),
                'help' => $this->handleHelp($chatId, $user),
                'menu', 'cancel', 'back' => $this->handleReplyMenu($chatId, $user),
                'vi' => $this->handleWallet($chatId, $user),
                'don' => $this->handleOrders($chatId, $user, $parsedCommand['args']),
                'giaodich' => $this->handleFinanceHistory($chatId, $user, false, $parsedCommand['args']),
                'lenhrut' => $this->handleFinanceHistory($chatId, $user, true, $parsedCommand['args']),
                'rut' => $this->handleWithdraw($chatId, $user, $parsedCommand['args']),
                'lichsu' => $this->handleRecentLinks($chatId, $user),
                'deal' => $this->handleDeals($chatId, $user, $parsedCommand['args']),
                'voucher' => $this->handleShoppingVouchers($chatId, $parsedCommand['args']),
                'yeuthich' => $this->handleShoppingFavorites($chatId, $user),
                'gia' => $this->handlePriceHistoryCommand($chatId, $user, $parsedCommand['args']),
                'hotro' => $this->handleSupport($chatId, $user),
                'web' => $this->handleWebMagicLogin($chatId, $user),
                'myid' => $this->handleMyId($chatId, $user),
                'thongke' => $this->handleAdminStats($chatId, $user),
                'duyet' => $this->handleAdminPendingWithdrawals($chatId, $user),
                'bulk' => $this->handleAdminBulkCommand($chatId, $user, $parsedCommand['args']),
                'dongbo' => $this->handleAdminSyncCommand($chatId, $user, $parsedCommand['args']),
                'thitruong' => $this->handleAdminMarketCommand($chatId, $user, $parsedCommand['args']),
                'giolive' => $this->handleAdminLiveCartCommand($chatId, $user, $parsedCommand['args']),
                default => $this->handleUnknownCommand($chatId, $user),
            };

            return;
        }

        // Match persistent quick-reply keyboard taps cleanly without requiring `/` typing.
        if ($this->dispatchQuickButtonText($chatId, $user, $rawText)) {
            return;
        }

        if ($rawText === '') {
            $this->sendShopeeHint($chatId);

            return;
        }

        $shopeeUrls = $this->extractShopeeUrls($rawText);

        if ($shopeeUrls === []) {
            $this->sendShopeeHint($chatId);

            return;
        }

        $this->sendChatAction($chatId, 'typing');

        // Admin sending a post with 2+ Shopee links automatically triggers bulk caption replacement when enabled.
        if ($this->canUseAdminCommands($user) && count($shopeeUrls) >= 2) {
            $this->processAdminBulkText($chatId, $user, $rawText, null);

            return;
        }

        if (count($shopeeUrls) > 1) {
            if (app(ShoppingService::class)->bulkEnabled()) {
                $this->handleCustomerBulk($chatId, $user, $shopeeUrls);
            } else {
                $this->sendMessage($chatId, 'Đổi nhiều link đang tạm tắt. Vui lòng gửi từng link.');
            }

            return;
        }

        $this->handleSingleShopeeLink($chatId, $user, $rawText);
    }

    public function sendPhoto(
        int|string $chatId,
        string $photoUrl,
        string $caption,
        ?array $inlineKeyboard = null,
    ): array {
        $token = $this->botToken();
        if ($token === '') {
            return ['ok' => false, 'skipped' => true];
        }

        $payload = [
            'chat_id' => $chatId,
            'photo' => $photoUrl,
            'caption' => mb_substr($caption, 0, 1024),
            'parse_mode' => 'HTML',
        ];

        if (! empty($inlineKeyboard)) {
            $payload['reply_markup'] = [
                'inline_keyboard' => $inlineKeyboard,
            ];
        }

        $response = Http::timeout(10)->post($this->apiUrl('sendPhoto', $token), $payload);

        if (
            $response->status() === 400
            && ! empty($payload['reply_markup']['inline_keyboard'])
            && str_contains(strtoupper((string) $response->body()), 'BUTTON_URL_INVALID')
        ) {
            $fallback = $this->downgradeLocalInlineButtons($payload['caption'], $payload['reply_markup']['inline_keyboard']);
            $retryPayload = $payload;
            $retryPayload['caption'] = mb_substr($fallback['text'], 0, 1024);
            if ($fallback['keyboard'] !== []) {
                $retryPayload['reply_markup'] = ['inline_keyboard' => $fallback['keyboard']];
            } else {
                unset($retryPayload['reply_markup']);
            }
            $response = Http::timeout(10)->post($this->apiUrl('sendPhoto', $token), $retryPayload);
        }

        $json = $response->json();

        return is_array($json) ? $json : ['ok' => $response->successful(), 'status' => $response->status()];
    }

    /**
     * @param  array<int, array<int, array<string, mixed>>>|null  $inlineKeyboard
     * @return array<string, mixed>
     */
    public function sendMessage(
        int|string $chatId,
        string $text,
        ?array $inlineKeyboard = null,
        ?string $parseMode = 'HTML',
        bool $disableWebPagePreview = true,
        ?string $token = null,
    ): array {
        $token ??= $this->botToken();
        if ($token === '') {
            Log::warning('Telegram bot_token is empty; skipping sendMessage.');

            return ['ok' => false, 'skipped' => true];
        }

        $chunks = $this->splitMessageChunks($text);
        $lastResult = ['ok' => false];

        foreach ($chunks as $index => $chunk) {
            $payload = [
                'chat_id' => $chatId,
                'text' => $chunk,
                'disable_web_page_preview' => $disableWebPagePreview,
            ];

            if ($parseMode !== null && $parseMode !== '') {
                $payload['parse_mode'] = $parseMode;
            }

            if ($index === count($chunks) - 1 && ! empty($inlineKeyboard)) {
                $payload['reply_markup'] = [
                    'inline_keyboard' => $inlineKeyboard,
                ];
            }

            $response = Http::timeout(10)->post($this->apiUrl('sendMessage', $token), $payload);

            // Local dev fallback (e.g. APP_URL=http://localhost:8000): Telegram rejects localhost URLs inside inline_keyboard.
            if (
                $response->status() === 400
                && ! empty($payload['reply_markup']['inline_keyboard'])
                && str_contains(strtoupper((string) $response->body()), 'BUTTON_URL_INVALID')
            ) {
                $fallback = $this->downgradeLocalInlineButtons($chunk, $payload['reply_markup']['inline_keyboard']);
                $retryPayload = $payload;
                $retryPayload['text'] = $fallback['text'];
                if ($fallback['keyboard'] !== []) {
                    $retryPayload['reply_markup'] = ['inline_keyboard' => $fallback['keyboard']];
                } else {
                    unset($retryPayload['reply_markup']);
                }
                $response = Http::timeout(10)->post($this->apiUrl('sendMessage', $token), $retryPayload);
            }

            if ($response->failed()) {
                Log::warning('Telegram sendMessage failed', [
                    'status' => $response->status(),
                ]);
            }

            $json = $response->json();
            $lastResult = is_array($json) ? $json : ['ok' => $response->successful(), 'status' => $response->status()];
        }

        return $lastResult;
    }

    /**
     * @return array<string, mixed>
     */
    public function getUpdates(int $offset = 0, int $timeout = 25, int $limit = 100): array
    {
        $token = $this->botToken();
        if ($token === '') {
            return ['ok' => false, 'description' => 'TELEGRAM_BOT_TOKEN is not configured.'];
        }

        $safeTimeout = max(0, min(50, $timeout));
        $payload = [
            'timeout' => $safeTimeout,
            'limit' => max(1, min(100, $limit)),
            'allowed_updates' => ['message', 'callback_query'],
        ];

        if ($offset > 0) {
            $payload['offset'] = $offset;
        }

        $response = Http::timeout($safeTimeout + 10)->post($this->apiUrl('getUpdates', $token), $payload);
        $json = $response->json();

        return is_array($json) ? $json : ['ok' => false, 'status' => $response->status()];
    }

    /**
     * @return array<string, mixed>
     */
    public function getWebhookInfo(?string $token = null): array
    {
        $token ??= $this->botToken();
        if ($token === '') {
            return ['ok' => false, 'description' => 'TELEGRAM_BOT_TOKEN is not configured.'];
        }

        $response = Http::timeout(10)->get($this->apiUrl('getWebhookInfo', $token));
        $json = $response->json();

        return is_array($json) ? $json : ['ok' => false, 'status' => $response->status()];
    }

    /**
     * @return array<string, mixed>
     */
    public function setWebhook(string $url, ?string $secretToken = null, bool $dropPendingUpdates = false, ?string $token = null): array
    {
        $token ??= $this->botToken();
        if ($token === '') {
            return ['ok' => false, 'description' => 'TELEGRAM_BOT_TOKEN is not configured.'];
        }

        $payload = [
            'url' => $url,
            'allowed_updates' => ['message', 'callback_query'],
            'drop_pending_updates' => $dropPendingUpdates,
        ];

        if ($secretToken === null || trim($secretToken) === '') {
            return ['ok' => false, 'description' => 'TELEGRAM_WEBHOOK_SECRET is required.'];
        }

        $payload['secret_token'] = trim($secretToken);

        $response = Http::timeout(15)->post($this->apiUrl('setWebhook', $token), $payload);
        $json = $response->json();

        return is_array($json) ? $json : ['ok' => false, 'status' => $response->status()];
    }

    /**
     * @return array<string, mixed>
     */
    public function deleteWebhook(bool $dropPendingUpdates = false, ?string $token = null): array
    {
        $token ??= $this->botToken();
        if ($token === '') {
            return ['ok' => false, 'description' => 'TELEGRAM_BOT_TOKEN is not configured.'];
        }

        $response = Http::timeout(15)->post($this->apiUrl('deleteWebhook', $token), [
            'drop_pending_updates' => $dropPendingUpdates,
        ]);
        $json = $response->json();

        return is_array($json) ? $json : ['ok' => false, 'status' => $response->status()];
    }

    /**
     * @return array<string, mixed>
     */
    public function getMe(?string $token = null): array
    {
        $token ??= $this->botToken();
        if ($token === '') {
            return ['ok' => false, 'description' => 'Chưa cấu hình Telegram Bot Token.'];
        }

        $response = Http::timeout(10)->get($this->apiUrl('getMe', $token));
        $json = $response->json();

        return is_array($json) ? $json : ['ok' => false, 'status' => $response->status()];
    }

    /**
     * Registers the native Telegram slash-command menu for customers.
     *
     * @return array<string, mixed>
     */
    public function setMyCommands(?string $token = null): array
    {
        $token ??= $this->botToken();
        if ($token === '') {
            return ['ok' => false, 'description' => 'Chưa cấu hình Telegram Bot Token.'];
        }

        $response = Http::timeout(10)->post($this->apiUrl('setMyCommands', $token), [
            'commands' => [
                ['command' => 'start', 'description' => 'Hướng dẫn nhận hoàn tiền Shopee'],
                ['command' => 'menu', 'description' => 'Mở menu thao tác nhanh'],
                ['command' => 'vi', 'description' => 'Xem số dư Chờ duyệt & Khả dụng'],
                ['command' => 'don', 'description' => 'Xem đơn hàng hoàn tiền gần nhất'],
                ['command' => 'giaodich', 'description' => 'Xem lịch sử giao dịch ví gần đây'],
                ['command' => 'lenhrut', 'description' => 'Xem các lệnh rút tiền gần đây'],
                ['command' => 'rut', 'description' => 'Kiểm tra điều kiện & rút tiền'],
                ['command' => 'deal', 'description' => 'Săn deal Shopee hoàn tiền cao theo từ khóa'],
                ['command' => 'voucher', 'description' => 'Xem mã voucher Shopee tham khảo'],
                ['command' => 'yeuthich', 'description' => 'Xem danh sách sản phẩm yêu thích'],
                ['command' => 'gia', 'description' => 'Xem lịch sử biến động giá 90 ngày'],
                ['command' => 'lichsu', 'description' => 'Xem link Shopee vừa đổi gần đây'],
                ['command' => 'web', 'description' => 'Mở Website (tự đăng nhập 10 phút)'],
                ['command' => 'hotro', 'description' => 'Liên hệ CSKH / báo thiếu đơn'],
                ['command' => 'back', 'description' => 'Quay lại menu chính'],
                ['command' => 'cancel', 'description' => 'Hủy thao tác hiện tại'],
                ['command' => 'myid', 'description' => 'Xem Telegram ID & mã theo dõi'],
                ['command' => 'help', 'description' => 'Xem danh sách lệnh hỗ trợ'],
            ],
        ]);
        $json = $response->json();

        return is_array($json) ? $json : ['ok' => false, 'status' => $response->status()];
    }

    public function sendChatAction(int|string $chatId, string $action = 'typing'): void
    {
        $token = $this->botToken();
        if ($token === '') {
            return;
        }

        try {
            Http::timeout(4)->post($this->apiUrl('sendChatAction', $token), [
                'chat_id' => $chatId,
                'action' => $action,
            ]);
        } catch (Throwable) {
            // Non-critical UX hint; never interrupt link conversion.
        }
    }

    public function answerCallbackQuery(string $callbackQueryId, ?string $text = null, bool $showAlert = false): void
    {
        $token = $this->botToken();
        if ($token === '' || $callbackQueryId === '') {
            return;
        }

        $payload = ['callback_query_id' => $callbackQueryId];
        if ($text !== null && $text !== '') {
            $payload['text'] = mb_substr($text, 0, 190);
            $payload['show_alert'] = $showAlert;
        }

        try {
            Http::timeout(5)->post($this->apiUrl('answerCallbackQuery', $token), $payload);
        } catch (Throwable) {
            // Non-critical acknowledgement.
        }
    }

    /**
     * Sends a message with a persistent bottom Reply Keyboard (one-tap menu for customers).
     *
     * @param  array<int, array<int, string|array<string, mixed>>>  $keyboard
     * @return array<string, mixed>
     */
    public function sendReplyKeyboardMessage(int|string $chatId, string $text, array $keyboard): array
    {
        $token = $this->botToken();
        if ($token === '') {
            return ['ok' => false, 'skipped' => true];
        }

        $response = Http::timeout(10)->post($this->apiUrl('sendMessage', $token), [
            'chat_id' => $chatId,
            'text' => $text,
            'parse_mode' => 'HTML',
            'disable_web_page_preview' => true,
            'reply_markup' => [
                'keyboard' => $keyboard,
                'resize_keyboard' => true,
                'is_persistent' => true,
            ],
        ]);

        $json = $response->json();

        return is_array($json) ? $json : ['ok' => $response->successful(), 'status' => $response->status()];
    }

    /** @param array<int, array<int, array<string, mixed>>> $keyboard */
    public function replaceMenuMessage(int|string $chatId, ?int $messageId, string $text, array $keyboard): ?int
    {
        if ($messageId !== null) {
            $response = Http::timeout(8)->post($this->apiUrl('editMessageText'), [
                'chat_id' => $chatId,
                'message_id' => $messageId,
                'text' => $text,
                'parse_mode' => 'HTML',
                'disable_web_page_preview' => true,
                'reply_markup' => ['inline_keyboard' => $keyboard],
            ]);
            if ($response->successful() && $response->json('ok') === true) {
                return $messageId;
            }
            $description = strtolower((string) $response->json('description'));
            if (str_contains($description, 'message is not modified')) {
                return $messageId;
            }
            // Only fall back when Telegram definitively cannot edit this message.
            if ($response->status() !== 400 || (! str_contains($description, 'message to edit not found')
                && ! str_contains($description, "message can't be edited"))) {
                return null;
            }
        }

        $sent = $this->sendMessage($chatId, $text, $keyboard);
        $id = $sent['result']['message_id'] ?? null;

        return ($sent['ok'] ?? false) && is_int($id) && $id > 0 ? $id : null;
    }

    /**
     * @param  array<int, array<int, array<string, mixed>>>|null  $inlineKeyboard
     * @return array<string, mixed>
     */
    public function editMessageText(
        int|string $chatId,
        int $messageId,
        string $text,
        ?array $inlineKeyboard = null,
        ?string $parseMode = 'HTML',
        bool $disableWebPagePreview = true,
        ?string $token = null,
    ): array {
        $token ??= $this->botToken();
        if ($token === '') {
            return ['ok' => false, 'skipped' => true];
        }

        $payload = [
            'chat_id' => $chatId,
            'message_id' => $messageId,
            'text' => mb_substr($text, 0, self::MAX_TELEGRAM_MESSAGE_LENGTH),
            'disable_web_page_preview' => $disableWebPagePreview,
        ];

        if ($parseMode !== null && $parseMode !== '') {
            $payload['parse_mode'] = $parseMode;
        }

        if ($inlineKeyboard !== null) {
            $payload['reply_markup'] = [
                'inline_keyboard' => $inlineKeyboard,
            ];
        }

        $response = Http::timeout(10)->post($this->apiUrl('editMessageText', $token), $payload);

        if (
            $response->status() === 400
            && ! empty($payload['reply_markup']['inline_keyboard'])
            && str_contains(strtoupper((string) $response->body()), 'BUTTON_URL_INVALID')
        ) {
            $fallback = $this->downgradeLocalInlineButtons($payload['text'], $payload['reply_markup']['inline_keyboard']);
            $retryPayload = $payload;
            $retryPayload['text'] = mb_substr($fallback['text'], 0, self::MAX_TELEGRAM_MESSAGE_LENGTH);
            $retryPayload['reply_markup'] = ['inline_keyboard' => $fallback['keyboard']];
            $response = Http::timeout(10)->post($this->apiUrl('editMessageText', $token), $retryPayload);
        }

        $json = $response->json();

        return is_array($json) ? $json : ['ok' => $response->successful(), 'status' => $response->status()];
    }

    public function deleteMessage(int|string $chatId, int $messageId, ?string $token = null): void
    {
        $token ??= $this->botToken();
        if ($token === '') {
            return;
        }

        try {
            Http::timeout(5)->post($this->apiUrl('deleteMessage', $token), [
                'chat_id' => $chatId,
                'message_id' => $messageId,
            ]);
        } catch (Throwable) {
            // Non-critical cleanup.
        }
    }

    public function renderBulkProgress(int|string $chatId, string $batchId, ?int $messageId = null): void
    {
        $bulk = app(TelegramShoppingBulk::class);
        $messageId ??= $bulk->progressMessageId($batchId);
        $items = DB::table('telegram_shopping_items')
            ->where('batch_id', $batchId)
            ->orderBy('position')
            ->get(['id', 'position', 'total', 'status', 'attempts', 'input']);
        if ($items->isEmpty()) {
            return;
        }

        $state = $bulk->progressState($batchId) ?? [];
        $results = is_array($state['results'] ?? null) ? $state['results'] : [];
        $total = (int) ($items->first()->total ?? $items->count());
        $done = $items->where('status', 'done')->count();
        $failed = $items->where('status', 'failed')->count();
        $uncertain = $items->where('status', 'uncertain')->count();
        $discarded = $items->where('status', 'discarded')->count();
        $pending = $items->whereIn('status', ['queued', 'processing'])->count();

        $summaryParts = ["{$done}/{$total} thành công"];
        if ($failed > 0) {
            $summaryParts[] = "{$failed} lỗi";
        }
        if ($uncertain > 0) {
            $summaryParts[] = "{$uncertain} cần kiểm tra";
        }
        if ($discarded > 0) {
            $summaryParts[] = "{$discarded} đã hủy";
        }

        $header = $pending > 0
            ? "⏳ <b>Đang đổi nhiều link ({$done}/{$total})</b>"
            : '📦 <b>Kết quả đổi nhiều link</b> · '.implode(' · ', $summaryParts);
        $lines = [$header];
        $buttons = [];

        foreach ($items as $item) {
            $pos = (int) $item->position;
            $entry = is_array($results[$pos] ?? null) ? $results[$pos] : [];
            if ($item->status === 'done') {
                $title = mb_substr((string) ($entry['title'] ?? 'Sản phẩm Shopee'), 0, 50);
                $lines[] = "✅ #{$pos}. <b>{$this->escapeHtml($title)}</b>";
                if (! empty($entry['affiliate_link'])) {
                    $buttons[] = [['text' => "🛒 Mua ngay #{$pos}", 'url' => (string) $entry['affiliate_link']]];
                }
            } elseif ($item->status === 'failed') {
                $lines[] = "⚠️ #{$pos}. Không đổi được link.";
                if ($item->attempts < 3 && $item->input !== null) {
                    $buttons[] = [['text' => "🔄 Thử lại link #{$pos}", 'callback_data' => 'shop:retry:'.$item->id]];
                }
            } elseif ($item->status === 'uncertain') {
                $lines[] = "❓ #{$pos}. Chưa xác nhận kết quả — kiểm tra /lichsu.";
            } elseif ($item->status === 'discarded') {
                $lines[] = "❎ #{$pos}. Đã hủy.";
            } else {
                $lines[] = "⏳ #{$pos}. Đang chờ xử lý…";
            }
        }

        if ($items->where('status', 'queued')->isNotEmpty()) {
            $buttons[] = [['text' => '❌ Hủy các link đang chờ', 'callback_data' => 'shop:cancel:'.$batchId]];
        } elseif (app(TelegramConversation::class)->available()) {
            $buttons[] = [['text' => 'Mở lịch sử link', 'web_app' => ['url' => $this->appUrl('/telegram/mini-app?tab=explore&section=history')]]];
        }

        $text = implode("\n", $lines);
        if ($messageId !== null) {
            $edited = $this->editMessageText($chatId, $messageId, $text, $buttons);
            if (! empty($edited['ok'])) {
                return;
            }
            $description = strtolower((string) ($edited['description'] ?? ''));
            if (str_contains($description, 'message is not modified')) {
                return;
            }
            if (! str_contains($description, 'message to edit not found')
                && ! str_contains($description, "message can't be edited")) {
                return;
            }
        }

        $sent = $this->sendMessage($chatId, $text, $buttons);
        $newId = $sent['result']['message_id'] ?? null;
        if (! empty($sent['ok']) && is_int($newId) && $newId > 0) {
            $bulk->updateProgressMessageId($batchId, $newId);
        }
    }

    public function configureMiniAppMenu(int|string $chatId, string $url): void
    {
        try {
            Http::timeout(4)->post($this->apiUrl('setChatMenuButton'), [
                'chat_id' => $chatId,
                'menu_button' => ['type' => 'web_app', 'text' => 'Mở ứng dụng', 'web_app' => ['url' => $url]],
            ]);
        } catch (Throwable) {
            // The inline Web App button remains available.
        }
    }

    public function botToken(): string
    {
        return AppSetting::current()->effectiveTelegramBotToken();
    }

    private function apiUrl(string $method, ?string $token = null): string
    {
        $token ??= $this->botToken();

        return "https://api.telegram.org/bot{$token}/{$method}";
    }

    private function handleLinkToken(
        int|string $chatId,
        int $telegramId,
        ?string $telegramUsername,
        string $tokenString,
    ): void {
        $settings = AppSetting::current();
        if (TelegramRuntime::enabled('account_merge_enabled')) {
            $this->sendMessage($chatId, 'Mở mục Tài khoản liên kết trên website để tạo mã hợp nhất mới. Sau đó xác nhận trong Mini App.', [[['text' => 'Mở hồ sơ', 'url' => $this->appUrl('/profile/merge')]]]);

            return;
        }

        if ($tokenString === '') {
            $this->sendInvalidLinkTokenMessage($chatId);

            return;
        }

        $linkToken = TelegramLinkToken::findValid($tokenString, TelegramLinkToken::PURPOSE_LINK_TELEGRAM);
        if ($linkToken === null) {
            $this->sendInvalidLinkTokenMessage($chatId);

            return;
        }

        /** @var array{status: string, user?: User, existing_user?: User, web_user?: User} $outcome */
        $outcome = DB::transaction(function () use ($linkToken, $telegramId, $telegramUsername): array {
            /** @var User|null $webUser */
            $webUser = User::query()->whereKey($linkToken->user_id)->lockForUpdate()->first();
            if ($webUser === null || $webUser->merged_into_user_id !== null) {
                return ['status' => 'invalid'];
            }

            if ($webUser->telegram_id !== null && (int) $webUser->telegram_id === $telegramId) {
                if (! $linkToken->consume()) {
                    return ['status' => 'invalid'];
                }

                if ($telegramUsername !== null && $webUser->telegram_username !== $telegramUsername) {
                    $webUser->telegram_username = $telegramUsername;
                    $webUser->save();
                }

                return ['status' => 'already_linked', 'user' => $webUser];
            }

            if ($webUser->telegram_id !== null && (int) $webUser->telegram_id !== $telegramId) {
                return ['status' => 'web_already_bound', 'web_user' => $webUser];
            }

            /** @var User|null $existingTgUser */
            $existingTgUser = User::query()
                ->where('telegram_id', $telegramId)
                ->where('id', '!=', $webUser->id)
                ->lockForUpdate()
                ->first();

            if ($existingTgUser !== null) {
                if (! $this->isEmptyAutoCreatedTelegramStub($existingTgUser)) {
                    return [
                        'status' => 'conflict_has_data',
                        'existing_user' => $existingTgUser,
                        'web_user' => $webUser,
                    ];
                }

            }

            if (! $linkToken->consume()) {
                return ['status' => 'invalid'];
            }

            if ($existingTgUser !== null) {
                // Only a truly empty account may be removed. Existing link
                // attribution must remain intact until the explicit merge flow.
                $existingTgUser->telegramLinkTokens()->delete();
                $existingTgUser->delete();
            }

            $webUser->telegram_id = $telegramId;
            $webUser->telegram_username = $telegramUsername;
            $webUser->telegram_avatar_url = User::validatedAvatarUrl($existingTgUser?->telegram_avatar_url, 'telegram');
            $webUser->save();

            return ['status' => 'linked', 'user' => $webUser->fresh()];
        });

        if ($outcome['status'] === 'invalid') {
            $this->sendInvalidLinkTokenMessage($chatId);

            return;
        }

        if ($outcome['status'] === 'web_already_bound') {
            $supportHint = $this->buildSupportHint($settings);
            $this->sendMessage(
                $chatId,
                "⚠️ <b>Không thể liên kết tài khoản</b>\n\n"
                ."Tài khoản Website này đã được liên kết với một tài khoản Telegram khác.\n"
                ."{$supportHint}",
                [
                    [['text' => '👤 Mở trang Tài khoản', 'url' => $this->appUrl('/profile')]],
                ]
            );

            return;
        }

        if ($outcome['status'] === 'conflict_has_data') {
            /** @var User $existing */
            $existing = $outcome['existing_user'];
            /** @var User $webUser */
            $webUser = $outcome['web_user'];
            $supportHint = $this->buildSupportHint($settings);

            $this->sendMessage(
                $chatId,
                "⛔ <b>Không thể tự động gộp tài khoản Telegram này</b>\n\n"
                ."Tài khoản Telegram hiện tại (mã <code>{$existing->trackingCode()}</code>) đã phát sinh đơn hàng, số dư hoặc giao dịch (hoặc đã có đăng nhập riêng), nên hệ thống từ chối ghi đè vào tài khoản Web (mã <code>{$webUser->trackingCode()}</code>) để bảo toàn tiền hoàn của bạn.\n\n"
                ."{$supportHint}",
                $this->supportOrWalletKeyboard($settings)
            );

            return;
        }

        /** @var User $linkedUser */
        $linkedUser = $outcome['user'];
        $brandName = $this->escapeHtml($settings->brand_name);
        $nameEsc = $this->escapeHtml($linkedUser->name);
        $emailLine = $linkedUser->email ? '• Email: '.$this->escapeHtml(SecurityEmailDelivery::mask($linkedUser->email))."\n" : '';
        $headline = $outcome['status'] === 'already_linked'
            ? "✅ <b>Tài khoản Telegram đã được liên kết với {$brandName}!</b>"
            : "✅ <b>Liên kết Telegram với {$brandName} thành công!</b>";

        $this->sendMessage(
            $chatId,
            "{$headline}\n\n"
            ."• Thành viên: <b>{$nameEsc}</b>\n"
            .$emailLine
            ."• Mã theo dõi: <code>{$linkedUser->trackingCode()}</code>\n\n"
            .'Từ bây giờ bạn có thể dán trực tiếp link sản phẩm Shopee vào đây để nhận link hoàn tiền và nhận thông báo khi đơn về ví!',
            [
                [['text' => '💰 Xem ví & đơn hàng', 'url' => $this->appUrl('/wallet')]],
                [['text' => '🌐 Mở Website', 'url' => $this->appUrl()]],
            ]
        );
    }

    private function sendInvalidLinkTokenMessage(int|string $chatId): void
    {
        $this->sendMessage(
            $chatId,
            "⚠️ <b>Liên kết xác thực không hợp lệ hoặc đã hết hạn</b>\n\n"
            .'Mã liên kết Telegram chỉ có hiệu lực trong <b>10 phút</b> và chỉ sử dụng được 1 lần. '
            .'Vui lòng quay lại trang Tài khoản trên Website để tạo liên kết mới.',
            [
                [['text' => '🔗 Tạo lại liên kết trên Web', 'url' => $this->appUrl('/profile')]],
            ]
        );
    }

    private function isEmptyAutoCreatedTelegramStub(User $user): bool
    {
        if ($user->is_admin || $user->email !== null || $user->google_id !== null || $user->password !== null || $user->hasBankInfo() || $user->merged_into_user_id !== null || $user->withdrawal_locked
            || DB::table('shopping_favorites')->where('user_id', $user->id)->exists()
            || DB::table('account_merge_requests')->where(fn ($q) => $q->where('source_user_id', $user->id)->orWhere('target_user_id', $user->id))->exists()
            || DB::table('member_notifications')->where('user_id', $user->id)->exists()
            || DB::table('member_support_requests')->where('user_id', $user->id)->exists()
            || DB::table('member_notification_preferences')->where('user_id', $user->id)->exists()) {
            return false;
        }

        if ((int) $user->pending_balance !== 0 || (int) $user->available_balance !== 0) {
            return false;
        }

        if ($user->cashbackOrders()->exists() || $user->convertedLinks()->exists()) {
            return false;
        }

        if ($user->withdrawals()->exists()) {
            return false;
        }

        if (PrivacyRequest::query()->where('user_id', $user->id)->exists() || DB::table('legal_acceptances')->where('user_id', $user->id)->exists()) {
            return false;
        }

        if ($user->walletTransactions()->exists()) {
            return false;
        }

        return true;
    }

    private function resolveOrCreateUser(int $telegramId, ?string $telegramUsername, string $displayName): User
    {
        return app(TelegramAccountService::class)->resolve($telegramId, $telegramUsername, $displayName);
    }

    public function runMenuAction(int|string $chatId, User $user, string $action): void
    {
        match ($action) {
            'orders' => $this->handleOrders($chatId, $user),
            'wallet' => $this->handleWallet($chatId, $user),
            'deals' => $this->handleDeals($chatId, $user, ''),
            'history' => $this->handleRecentLinks($chatId, $user),
            'vouchers' => $this->handleShoppingVouchers($chatId),
            'withdraw' => $this->handleWithdraw($chatId, $user),
            'account' => $this->handleWebMagicLogin($chatId, $user),
            'support' => $this->handleSupport($chatId, $user),
            default => null,
        };
    }

    private function handleStart(int|string $chatId, User $user): void
    {
        $conversation = app(TelegramConversation::class);
        if ($conversation->available()) {
            $conversation->show($this, $chatId, $user);

            return;
        }

        $settings = AppSetting::current();
        $brandName = $this->escapeHtml($settings->brand_name);

        $adminLines = '';
        if ($this->canUseAdminCommands($user)) {
            $adminItems = [
                '• <code>/thongke</code> — Thống kê nhanh hệ thống',
                '• <code>/dongbo [ngày]</code> — Đồng bộ đơn hàng gần đây',
                '• <code>/thitruong &lt;từ khóa&gt;</code> — Phân tích thị trường Shopee',
                '• <code>/giolive [hot|rising|commission]</code> — Gợi ý giỏ Shopee Live',
                '• <code>/duyet</code> — Xem lệnh rút đang chờ duyệt VietQR',
                '• <code>/bulk &lt;sub2&gt; &lt;nội dung&gt;</code> — Đổi hàng loạt link giữ nguyên bài đăng',
            ];
            $adminLines = "\n\n🛠️ <b>Lệnh Quản trị:</b>\n".implode("\n", $adminItems);
        }

        $customWelcome = trim((string) ($settings->telegram_welcome_message ?? ''));
        if ($customWelcome !== '') {
            $rendered = strtr($this->escapeHtml($customWelcome), [
                '{brand}' => "<b>{$brandName}</b>",
                '{rate}' => 'theo điều kiện đơn hàng',
                '{code}' => "<code>{$user->trackingCode()}</code>",
                '{name}' => $this->escapeHtml((string) $user->name),
            ]);
            $text = $rendered.$adminLines;
        } else {
            $text = "👋 <b>Chào mừng bạn đến với {$brandName}!</b>\n\n"
                ."📌 <b>Hướng dẫn nhận hoàn tiền:</b>\n"
                ."1. Mở ứng dụng Shopee → chọn sản phẩm → <b>Chia sẻ</b> → <b>Sao chép đường dẫn</b>.\n"
                ."2. Dán link trực tiếp vào khung chat này.\n"
                ."3. Nhấn nút <b>🛒 Mở Shopee mua ngay</b> và thanh toán trong cùng phiên.\n\n"
                ."• Mã theo dõi của bạn: <code>{$user->trackingCode()}</code>\n\n"
                ."⚡ <b>Lệnh nhanh:</b>\n"
                ."• <code>/deal [từ khóa]</code> — Săn sản phẩm Shopee hoàn tiền cao\n"
                ."• <code>/gia &lt;link/ID&gt;</code> — Xem lịch sử biến động giá 90 ngày\n"
                ."• <code>/menu</code> — Bật bàn phím nút bấm 1 chạm\n"
                ."• <code>/vi</code> — Xem số dư Chờ duyệt & Khả dụng\n"
                ."• <code>/don</code> — Xem 5 đơn hoàn tiền gần nhất\n"
                ."• <code>/rut</code> — Kiểm tra điều kiện & rút tiền (hoặc <code>/rut 50000</code>)\n"
                ."• <code>/lichsu</code> — 5 link vừa đổi gần đây\n"
                ."• <code>/web</code> — Mở Website (tự đăng nhập 10 phút)\n"
                .'• <code>/hotro</code> — Hỗ trợ CSKH / báo thiếu đơn'
                .$adminLines;
        }

        $this->sendMessage($chatId, $text, [
            [['text' => '💰 Xem ví & đơn hàng', 'url' => $this->appUrl('/wallet')]],
            [['text' => '🌐 Mở Website', 'url' => $this->appUrl()]],
            [
                ['text' => '📱 Bật menu nhanh', 'callback_data' => 'menu:keyboard'],
                ['text' => '💬 Hỗ trợ', 'callback_data' => 'nav:support'],
            ],
        ]);
    }

    private function handleMyId(int|string $chatId, User $user): void
    {
        $role = $user->is_admin ? 'Quản trị viên (Admin)' : 'Thành viên';
        $username = $user->telegram_username ? '@'.$this->escapeHtml($user->telegram_username) : 'Chưa đặt';
        $adminTip = $user->is_admin
            ? "\n\n<i>Mẹo cho Admin: dán Telegram ID ở trên vào hồ sơ tài khoản Admin trong trang quản trị để nhận thông báo lệnh rút tiền.</i>"
            : '';

        $this->sendMessage(
            $chatId,
            "🆔 <b>Thông tin định danh Telegram</b>\n\n"
            ."• Telegram ID: <code>{$user->telegram_id}</code>\n"
            ."• Username: {$username}\n"
            ."• Mã hoàn tiền: <code>{$user->trackingCode()}</code>\n"
            ."• Vai trò: <b>{$role}</b>"
            .$adminTip
        );
    }

    private function handleHelp(int|string $chatId, User $user): void
    {
        $this->handleStart($chatId, $user);
    }

    private function handleUnknownCommand(int|string $chatId, User $user): void
    {
        $adminHint = $this->canUseAdminCommands($user) ? ', <code>/thongke</code>, <code>/bulk</code>' : '';

        $this->sendMessage(
            $chatId,
            "❓ Không nhận diện được lệnh này.\n\n"
            ."Các lệnh hỗ trợ: <code>/start</code>, <code>/vi</code>, <code>/don</code>, <code>/rut</code>, <code>/web</code>{$adminHint}.\n"
            .'Hoặc dán trực tiếp link sản phẩm Shopee vào đây để đổi link hoàn tiền!'
        );
    }

    private function handleWallet(int|string $chatId, User $user): void
    {
        $user = app(WalletHistoryService::class)->balanceSnapshot($user);
        $settings = AppSetting::current();
        $eligibility = $this->walletService->getWithdrawalEligibility($user);

        $pendingFmt = $this->formatVnd((int) $user->pending_balance);
        $availableFmt = $this->formatVnd((int) $user->available_balance);
        $minFmt = $this->formatVnd($eligibility['min_amount_vnd']);
        $subsequentFmt = $this->formatVnd((int) $settings->subsequent_withdrawal_min_vnd);

        $tierLine = $eligibility['is_first_withdrawal']
            ? "• Hạn mức rút lần đầu: <b>{$minFmt}</b> (từ lần 2 chỉ còn <b>{$subsequentFmt}</b>)"
            : "• Hạn mức rút hiện tại (từ lần 2): <b>{$minFmt}</b>";

        $statusLine = $this->formatEligibilityStatusLine($eligibility);

        $text = "💰 <b>Ví hoàn tiền của bạn</b>\n\n"
            ."• Chờ duyệt: <b>{$pendingFmt}</b>\n"
            ."• Khả dụng: <b>{$availableFmt}</b>\n"
            ."• Đang rút: <b>{$this->formatVnd((int) $user->held_balance)}</b>\n"
            ."{$tierLine}\n"
            ."• Mã theo dõi: <code>{$user->trackingCode()}</code>\n\n"
            .$statusLine;

        $this->sendMessage($chatId, $text, [
            [app(TelegramConversation::class)->available()
                ? ['text' => 'Mở ví', 'web_app' => ['url' => $this->appUrl('/telegram/mini-app?tab=wallet')]]
                : ['text' => '💰 Xem ví & Rút tiền', 'url' => $this->appUrl('/wallet')]],
            [['text' => 'Giao dịch ví', 'callback_data' => 'nav:ledger'], ['text' => 'Lệnh rút', 'callback_data' => 'nav:withdrawals']],
            [
                ['text' => '📦 Đơn hàng', 'callback_data' => 'nav:orders'],
                ['text' => '🔄 Làm mới', 'callback_data' => 'nav:wallet'],
            ],
        ]);
    }

    private function handleOrders(int|string $chatId, User $user, string $args = ''): void
    {
        $query = mb_substr(trim($args), 0, 100);
        $finance = app(TelegramFinanceReadService::class);
        $data = $finance->orders($user, Request::create('/', 'GET', ['q' => $query]), 5);
        $reconciledAt = $data['last_reconciled_at'] !== null
            ? Carbon::parse($data['last_reconciled_at'])->timezone('Asia/Ho_Chi_Minh')->format('H:i · d/m/Y')
            : 'Chưa có kỳ đối soát';
        $button = app(TelegramConversation::class)->available()
            ? ['text' => 'Mở danh sách đơn hàng', 'web_app' => ['url' => $this->appUrl('/telegram/mini-app?tab=orders')]]
            : ['text' => '📦 Xem tất cả đơn hàng', 'url' => $this->appUrl('/orders')];
        $lines = ['<b>Đơn hàng hoàn tiền gần đây</b>'];
        if ($data['items'] === []) {
            $lines[] = $query === '' ? 'Bạn chưa có đơn hàng hoàn tiền nào được ghi nhận.' : 'Không có đơn hàng phù hợp.';
            $lines[] = 'Mã theo dõi của bạn: <code>'.$this->escapeHtml($user->trackingCode()).'</code>';
        }
        foreach ($data['items'] as $order) {
            $label = count($order['statuses']) > 1 ? 'Nhiều trạng thái' : ($order['statuses'][0]['label'] ?? 'Chưa xác định');
            $name = mb_substr($order['name'], 0, 60);
            $lines[] = '<b>'.$this->escapeHtml($label).'</b> — <b>'.$this->formatVnd($order['cashback'])."</b>\n"
                .$this->escapeHtml($name).($order['item_count'] > 1 ? ' (+'.($order['item_count'] - 1).' sản phẩm)' : '')."\n"
                .'Mã đơn: <code>'.$this->escapeHtml($order['order_id']).'</code>';
        }
        $lines[] = 'Cập nhật đối soát lúc: <i>'.$this->escapeHtml($reconciledAt).'</i>';
        $lines[] = 'Dùng /don kèm mã đơn hoặc tên sản phẩm để tìm nhanh.';
        $this->sendMessage($chatId, implode("\n\n", $lines), [[$button]]);
    }

    private function handleFinanceHistory(int|string $chatId, User $user, bool $withdrawals, string $args = ''): void
    {
        $data = app(TelegramFinanceReadService::class)->ledger($user, Request::create('/', 'GET', [
            'tab' => $withdrawals ? 'withdrawals' : 'ledger', 'q' => mb_substr(trim($args), 0, 100),
        ]));
        $lines = [$withdrawals ? '<b>Lệnh rút tiền gần đây</b>' : '<b>Giao dịch ví gần đây</b>'];
        foreach (array_slice($data['items'], 0, 5) as $item) {
            $lines[] = $this->escapeHtml($item['label']).' — <b>'.$this->formatVnd($item['amount']).'</b>'
                .($withdrawals ? "\nMã lệnh: <code>".$this->escapeHtml($item['code']).'</code>' : "\n".($item['is_transfer'] ? 'Chờ duyệt → Khả dụng' : ($item['bucket'] === 'available' ? 'Ví khả dụng' : 'Ví chờ duyệt')).($item['reference'] ? ' · '.$this->escapeHtml($item['reference']) : ''))
                ."\n".($item['created_at'] ? Carbon::parse($item['created_at'])->timezone('Asia/Ho_Chi_Minh')->format('H:i · d/m/Y') : 'Chưa có thời gian');
        }
        if (count($lines) === 1) {
            $lines[] = 'Chưa có giao dịch phù hợp.';
        }
        $section = $withdrawals ? 'withdrawals' : 'ledger';
        $button = app(TelegramConversation::class)->available()
            ? ['text' => 'Xem lịch sử đầy đủ', 'web_app' => ['url' => $this->appUrl('/telegram/mini-app?tab=wallet&section='.$section)]]
            : ['text' => 'Xem lịch sử đầy đủ', 'url' => $this->appUrl('/wallet?tab='.$section)];
        $this->sendMessage($chatId, implode("\n\n", $lines), [[$button]]);
    }

    private function handleWithdraw(int|string $chatId, User $user, string $args = ''): void
    {
        if (app(TelegramConversation::class)->available() && TelegramRuntime::enabled('financial_writes_enabled')) {
            $this->sendMessage($chatId, '<b>Rút tiền an toàn</b>'."\n\nMở ứng dụng để kiểm tra hạn mức, ngân hàng và xác nhận bằng OTP email. Không gửi mã OTP hoặc thông tin ngân hàng vào chat.", [[['text' => 'Rút tiền trong ứng dụng', 'web_app' => ['url' => $this->appUrl('/telegram/mini-app?tab=wallet&section=payout')]]]]);

            return;
        }
        $eligibility = $this->walletService->getWithdrawalEligibility($user);
        $this->sendMessage(
            $chatId,
            "<b>Rút tiền an toàn trên Website</b>\n\n"
            ."Số dư khả dụng: <b>{$this->formatVnd($eligibility['available_balance'])}</b>\n"
            ."Hạn mức: <b>{$this->formatVnd($eligibility['min_amount_vnd'])}</b>\n"
            .$this->formatEligibilityStatusLine($eligibility)
            ."\n\nĐể bảo vệ tài khoản, vui lòng mở Website và xác nhận giao dịch tại Ví tiền.",
            [[['text' => 'Mở trang Rút tiền', 'url' => $this->appUrl('/wallet')]]],
        );
    }

    private function handleReplyMenu(int|string $chatId, User $user): void
    {
        $conversation = app(TelegramConversation::class);
        if ($conversation->available()) {
            $conversation->show($this, $chatId, $user);

            return;
        }

        $keyboard = [
            ['💰 Ví tiền', '🔥 Săn deal'],
            ['📦 Đơn hàng', '💸 Rút tiền'],
            ['🔗 Link gần đây', '🌐 Mở Web'],
            ['💬 Hỗ trợ'],
        ];

        if ($user->is_admin && $user->merged_into_user_id === null) {
            if ($this->canUseAdminCommands($user)) {
                $keyboard[] = ['📊 Thống kê', '🏦 Duyệt rút'];
                $keyboard[] = ['🔄 Đồng bộ đơn'];
            } else {
                $keyboard[] = ['🏦 Duyệt rút'];
            }
        }

        $this->sendReplyKeyboardMessage(
            $chatId,
            "📱 <b>Đã bật bàn phím thao tác nhanh!</b>\n"
            .'Bạn chỉ cần dán link sản phẩm Shopee vào khung chat hoặc chạm các nút menu bên dưới.',
            $keyboard
        );
    }

    private function handleRecentLinks(int|string $chatId, User $user): void
    {
        $links = ConvertedLink::query()
            ->where('user_id', $user->id)
            ->latest('id')
            ->limit(5)
            ->get();

        if ($links->isEmpty()) {
            $this->sendMessage(
                $chatId,
                "🔗 <b>Link Shopee vừa đổi gần đây</b>\n\n"
                .'Bạn chưa đổi link sản phẩm nào. Hãy dán 1 link Shopee vào đây để bắt đầu tích lũy hoàn tiền nhé!'
            );

            return;
        }

        $countries = config('shopee.countries', []);
        $lines = ["🔗 <b>5 sản phẩm bạn vừa đổi link gần đây</b>\n"];
        $buttons = [];

        foreach ($links as $idx => $link) {
            $num = $idx + 1;
            $time = $link->created_at?->copy()->timezone('Asia/Ho_Chi_Minh')->format('H:i · d/m') ?? '';
            $countryLabel = $countries[$link->country]['label'] ?? 'Việt Nam';
            $rawName = trim((string) ($link->product_name ?? ''));
            $hasRealName = $rawName !== '';

            $displayName = $hasRealName
                ? (mb_strlen($rawName) > 65 ? mb_substr($rawName, 0, 62).'...' : $rawName)
                : "Sản phẩm Shopee ({$countryLabel})";

            $priceChunk = $link->product_price_vnd
                ? ' · '.$this->formatVnd((int) $link->product_price_vnd)
                : '';
            $xtraTag = $link->is_xtra ? ' · ⚡Xtra' : '';

            $lines[] = "{$num}. <b>{$this->escapeHtml($displayName)}</b>\n"
                ."   🎁 Hoàn tiền{$priceChunk}{$xtraTag} · 🕒 {$time}";

            $btnLabel = $hasRealName
                ? '🛒 Mua lại #'.$num.' · '.(mb_strlen($rawName) > 26 ? mb_substr($rawName, 0, 24).'…' : $rawName)
                : "🛒 Mở lại sản phẩm #{$num} ({$time})";

            $buttons[] = [[
                'text' => $btnLabel,
                'url' => (string) $link->affiliate_link,
            ]];
        }

        if (app(TelegramConversation::class)->available()) {
            $buttons[] = [['text' => 'Lịch sử đầy đủ', 'web_app' => ['url' => $this->appUrl('/telegram/mini-app?tab=explore&section=history')]]];
        }
        $this->sendMessage($chatId, implode("\n\n", $lines), $buttons);
    }

    private function handleSupport(int|string $chatId, User $user): void
    {
        $settings = AppSetting::current();
        $reconciledAt = $settings->last_reconciled_at !== null
            ? $settings->last_reconciled_at->copy()->timezone('Asia/Ho_Chi_Minh')->format('H:i · d/m/Y')
            : 'Chưa có kỳ đối soát';

        $text = "💬 <b>Hỗ trợ CSKH &amp; Báo thiếu đơn</b>\n\n"
            ."• Mã thành viên của bạn: <code>{$user->trackingCode()}</code>\n"
            ."• Telegram ID: <code>{$user->telegram_id}</code>\n"
            ."• Kỳ đối soát gần nhất: <i>{$this->escapeHtml($reconciledAt)}</i>\n\n"
            ."📌 Nếu đơn đã đặt qua link hoàn tiền nhưng sau kỳ đối soát vẫn chưa lên, hãy gửi kèm <b>Mã thành viên</b> <code>{$user->trackingCode()}</code> + <b>Mã đơn hàng Shopee</b> cho CSKH để kiểm tra ngay.\n"
            .$this->buildSupportHint($settings);

        $keyboard = $this->supportOrWalletKeyboard($settings);
        if (app(TelegramConversation::class)->available()) {
            array_unshift($keyboard, [['text' => 'Gửi yêu cầu hỗ trợ', 'web_app' => ['url' => $this->appUrl('/telegram/mini-app?tab=profile&section=support')]]]);
        }
        $this->sendMessage($chatId, $text, $keyboard);
    }

    private function handleAdminPendingWithdrawals(int|string $chatId, User $user): void
    {
        if (! $this->authorizeAdminFinancialCommand($chatId, $user, '/duyet')) {
            return;
        }

        $pending = Withdrawal::query()
            ->with('user')
            ->where('status', Withdrawal::STATUS_PENDING)
            ->oldest('id')
            ->limit(5)
            ->get();

        if ($pending->isEmpty()) {
            $this->sendMessage($chatId, '✅ <b>Hiện không có lệnh rút tiền nào đang chờ duyệt.</b>');

            return;
        }

        $totalCount = Withdrawal::query()->where('status', Withdrawal::STATUS_PENDING)->count();
        $lines = ["🏦 <b>Lệnh rút đang chờ duyệt ({$totalCount} lệnh)</b>\n"];
        $buttons = [];

        foreach ($pending as $w) {
            $uName = $this->escapeHtml((string) ($w->user?->name ?? 'Thành viên'));
            $uCode = $w->user?->trackingCode() ?? "u{$w->user_id}";
            $bank = $this->escapeHtml(VietnamBanks::labelFor($w->bank_code));
            $lines[] = "• <b>{$this->escapeHtml($w->transfer_code)}</b> — <b>{$this->formatVnd((int) $w->net_amount_vnd)}</b>\n"
                ."  {$uName} (<code>{$uCode}</code>) · {$bank}";
            $buttons[] = [[
                'text' => "🔍 Mở VietQR {$w->transfer_code} ({$this->formatVnd((int) $w->net_amount_vnd)})",
                'url' => $this->appUrl("/admin/withdrawals/{$w->id}"),
            ]];
        }

        $buttons[] = [['text' => '📋 Mở danh sách lệnh rút', 'url' => $this->appUrl('/admin/withdrawals')]];

        $this->sendMessage($chatId, implode("\n", $lines), $buttons);
    }

    /**
     * @param  array<string, mixed>  $callbackQuery
     */
    private function handleCallbackQuery(array $callbackQuery): void
    {
        $callbackId = (string) ($callbackQuery['id'] ?? '');
        $data = trim((string) ($callbackQuery['data'] ?? ''));
        $from = $callbackQuery['from'] ?? null;
        $message = $callbackQuery['message'] ?? null;
        $chat = is_array($message) ? ($message['chat'] ?? null) : null;
        $chatType = is_array($chat) ? ($chat['type'] ?? null) : null;
        $chatId = is_array($chat) ? ($chat['id'] ?? null) : null;

        if ($chatType !== 'private' || $chatId === null || ! is_array($from) || ! is_int($from['id'] ?? null) || $from['id'] < 1 || $from['id'] > 4503599627370495 || ! empty($from['is_bot'])) {
            $this->answerCallbackQuery($callbackId);

            return;
        }

        $telegramId = (int) $from['id'];
        if ($telegramId <= 0 || (string) $chatId !== (string) $telegramId) {
            return;
        }

        $user = $this->resolveOrCreateUser(
            $telegramId,
            $this->normalizeUsername($from['username'] ?? null),
            $this->buildDisplayName($from, $telegramId),
        );
        $this->clearTelegramBlocked($user);

        if (str_starts_with($data, 'tf:')) {
            $conversation = app(TelegramConversation::class);
            if ($conversation->available()
                && is_int($message['message_id'] ?? null)
                && preg_match('/\Atf:([a-f0-9]{16}):(home|shop|wallet|orders|deals|vouchers|history|withdraw|account|support|accept|run_orders|run_wallet|run_deals|run_history|run_vouchers|run_withdraw|run_account|run_support)\z/', $data, $matches)) {
                $conversation->callback($this, $chatId, $user, $callbackId, $message['message_id'], $matches[1], $matches[2]);
            } else {
                $this->answerCallbackQuery($callbackId, 'Menu không còn khả dụng.');
            }

            return;
        }

        if (preg_match('/\Ashop:retry:(\d+)\z/', $data, $retry)) {
            try {
                $bulk = app(TelegramShoppingBulk::class);
                $itemId = (int) $retry[1];
                $accepted = $bulk->retry($user, $itemId);
                $this->answerCallbackQuery($callbackId, $accepted ? 'Đã tiếp nhận yêu cầu thử lại.' : 'Link đã được xử lý hoặc hết hạn.');
                if ($accepted && config('queue.default') !== 'sync') {
                    $batchId = $bulk->batchIdForItem($itemId);
                    if ($batchId !== null) {
                        $this->renderBulkProgress($chatId, $batchId, is_int($message['message_id'] ?? null) ? $message['message_id'] : null);
                    }
                }
            } catch (Throwable) {
                $this->answerCallbackQuery($callbackId, 'Chưa thể thử lại link này.', true);
            }

            return;
        }

        if (preg_match('/\Ashop:cancel:([0-9a-f-]{36})\z/i', $data, $cancel)) {
            try {
                $cancelled = app(TelegramShoppingBulk::class)->cancelBatch($user, $cancel[1]);
                $this->answerCallbackQuery($callbackId, $cancelled > 0 ? "Đã hủy {$cancelled} link đang chờ." : 'Không còn link nào đang chờ.');
                if ($cancelled > 0) {
                    $this->renderBulkProgress($chatId, $cancel[1], is_int($message['message_id'] ?? null) ? $message['message_id'] : null);
                }
            } catch (Throwable) {
                $this->answerCallbackQuery($callbackId, 'Chưa thể hủy yêu cầu này.', true);
            }

            return;
        }

        if (preg_match('/\Ashop:retry_single:([a-f0-9]{16})\z/', $data, $retrySingle)) {
            $cacheKey = 'telegram:retry:single:'.$user->id.':'.$retrySingle[1];
            $cachedInput = Cache::pull($cacheKey);
            if (! is_string($cachedInput) || trim($cachedInput) === '') {
                $this->answerCallbackQuery($callbackId, 'Yêu cầu thử lại đã hết hạn. Vui lòng gửi lại link.');

                return;
            }
            $this->answerCallbackQuery($callbackId, 'Đang thử lại...');
            $this->handleSingleShopeeLink($chatId, $user, $cachedInput);

            return;
        }

        if (preg_match('/\Ashop:(save|remove):(\d+)\z/', $data, $favorite)) {
            if (! LegalDocument::hasAccepted($user)) {
                $this->answerCallbackQuery($callbackId, 'Vui lòng chấp thuận điều khoản.', true);

                return;
            }
            try {
                $shopping = app(ShoppingService::class);
                if ($favorite[1] === 'save') {
                    $shopping->saveFavorite($user, (int) $favorite[2]);
                } else {
                    $shopping->removeFavorite($user, (int) $favorite[2]);
                }
                $this->answerCallbackQuery($callbackId, $favorite[1] === 'save' ? 'Đã lưu yêu thích' : 'Đã bỏ yêu thích');
            } catch (ModelNotFoundException) {
                $this->answerCallbackQuery($callbackId, 'Link không còn khả dụng.', true);
            }

            return;
        }

        if ($data === 'menu:keyboard') {
            if (! LegalDocument::hasAccepted($user)) {
                $this->answerCallbackQuery($callbackId, 'Vui lòng chấp thuận điều khoản.', true);
                $this->handleStart($chatId, $user);

                return;
            }
            $this->answerCallbackQuery($callbackId, 'Đã bật bàn phím nhanh');
            $this->handleReplyMenu($chatId, $user);

            return;
        }

        if ($data === 'nav:wallet') {
            if (! LegalDocument::hasAccepted($user)) {
                $this->answerCallbackQuery($callbackId, 'Vui lòng chấp thuận điều khoản.', true);
                $this->handleStart($chatId, $user);

                return;
            }
            $this->answerCallbackQuery($callbackId, 'Đang tải ví...');
            $this->handleWallet($chatId, $user);

            return;
        }

        if ($data === 'nav:orders') {
            if (! LegalDocument::hasAccepted($user)) {
                $this->answerCallbackQuery($callbackId, 'Vui lòng chấp thuận điều khoản.', true);
                $this->handleStart($chatId, $user);

                return;
            }
            $this->answerCallbackQuery($callbackId, 'Đang tải đơn hàng...');
            $this->handleOrders($chatId, $user);

            return;
        }

        if ($data === 'nav:ledger' || $data === 'nav:withdrawals') {
            if (! LegalDocument::hasAccepted($user)) {
                $this->answerCallbackQuery($callbackId, 'Vui lòng chấp thuận điều khoản.', true);
                $this->handleStart($chatId, $user);

                return;
            }
            $this->answerCallbackQuery($callbackId);
            $this->handleFinanceHistory($chatId, $user, $data === 'nav:withdrawals');

            return;
        }

        if ($data === 'nav:support') {
            $this->answerCallbackQuery($callbackId);
            $this->handleSupport($chatId, $user);

            return;
        }

        if ($data === 'withdraw:cancel') {
            $this->answerCallbackQuery($callbackId, 'Đã hủy yêu cầu');
            $this->sendMessage($chatId, '❎ Đã hủy yêu cầu rút tiền. Số dư ví của bạn không thay đổi.');

            return;
        }

        // Legacy buttons must not authorize financial writes.
        if (preg_match('/^withdraw:(?:ask|confirm):\d+$/', $data)) {
            if (! LegalDocument::hasAccepted($user)) {
                $this->answerCallbackQuery($callbackId, 'Vui lòng chấp thuận điều khoản.', true);
                $this->handleStart($chatId, $user);

                return;
            }
            $this->answerCallbackQuery($callbackId);
            $this->handleWithdraw($chatId, $user);

            return;
        }

        if (preg_match('/^price:(\d{5,20})$/', $data, $m)) {
            if (! LegalDocument::hasAccepted($user)) {
                $this->answerCallbackQuery($callbackId, 'Vui lòng chấp thuận điều khoản.', true);
                $this->handleStart($chatId, $user);

                return;
            }
            $this->answerCallbackQuery($callbackId, 'Đang tải lịch sử giá 90 ngày...');
            $this->sendPriceHistoryReport($chatId, $user, $m[1]);

            return;
        }

        if (preg_match('/^deal:convert:(\d+):(\d+)$/', $data, $m)) {
            if (! LegalDocument::hasAccepted($user)) {
                $this->answerCallbackQuery($callbackId, 'Vui lòng chấp thuận điều khoản.', true);
                $this->handleStart($chatId, $user);

                return;
            }
            $this->answerCallbackQuery($callbackId, 'Đang tạo link hoàn tiền...');
            $this->sendChatAction($chatId, 'typing');
            $this->handleSingleShopeeLink($chatId, $user, "https://shopee.vn/product/{$m[1]}/{$m[2]}");

            return;
        }

        if ($data === 'sync:cancel') {
            $this->answerCallbackQuery($callbackId, 'Đã hủy đồng bộ');
            $this->sendMessage($chatId, '❎ Đã hủy thao tác đồng bộ đơn hàng.');

            return;
        }

        if (preg_match('/^sync:confirm:\d{1,2}$/', $data)) {
            if (! $this->canUseAdminCommands($user)) {
                $this->answerCallbackQuery($callbackId, 'Lệnh quản trị qua Telegram hiện không khả dụng.', true);

                return;
            }

            $this->answerCallbackQuery($callbackId);
            $this->sendMessage($chatId, 'Vui lòng xác nhận đồng bộ đơn hàng trong trang quản trị.', [
                [['text' => 'Mở trang Import & Đồng bộ', 'url' => $this->appUrl('/admin/import-shopee-report')]],
            ]);

            return;
        }

        $this->answerCallbackQuery($callbackId);
    }

    private function dispatchQuickButtonText(int|string $chatId, User $user, string $rawText): bool
    {
        $known = ['🔥 Săn deal', '💰 Ví tiền', '📦 Đơn hàng', '💸 Rút tiền', '🔗 Link gần đây', '🌐 Mở Web', '💬 Hỗ trợ', '📊 Thống kê', '🏦 Duyệt rút', '🔄 Đồng bộ đơn'];
        if (! in_array($rawText, $known, true)) {
            return false;
        }
        if ($rawText !== '💬 Hỗ trợ' && app(TelegramConversation::class)->available() && ! LegalDocument::hasAccepted($user)) {
            $this->handleStart($chatId, $user);

            return true;
        }

        return match ($rawText) {
            '🔥 Săn deal' => (function () use ($chatId, $user): bool {
                $this->handleDeals($chatId, $user, '');

                return true;
            })(),
            '💰 Ví tiền' => (function () use ($chatId, $user): bool {
                $this->handleWallet($chatId, $user);

                return true;
            })(),
            '📦 Đơn hàng' => (function () use ($chatId, $user): bool {
                $this->handleOrders($chatId, $user);

                return true;
            })(),
            '💸 Rút tiền' => (function () use ($chatId, $user): bool {
                $this->handleWithdraw($chatId, $user);

                return true;
            })(),
            '🔗 Link gần đây' => (function () use ($chatId, $user): bool {
                $this->handleRecentLinks($chatId, $user);

                return true;
            })(),
            '🌐 Mở Web' => (function () use ($chatId, $user): bool {
                $this->handleWebMagicLogin($chatId, $user);

                return true;
            })(),
            '💬 Hỗ trợ' => (function () use ($chatId, $user): bool {
                $this->handleSupport($chatId, $user);

                return true;
            })(),
            '📊 Thống kê' => (function () use ($chatId, $user): bool {
                $this->handleAdminStats($chatId, $user);

                return true;
            })(),
            '🏦 Duyệt rút' => (function () use ($chatId, $user): bool {
                $this->handleAdminPendingWithdrawals($chatId, $user);

                return true;
            })(),
            '🔄 Đồng bộ đơn' => (function () use ($chatId, $user): bool {
                $this->handleAdminSyncCommand($chatId, $user, '7');

                return true;
            })(),
            default => false,
        };
    }

    private function handleWebMagicLogin(int|string $chatId, User $user): void
    {
        $ttlMinutes = AppSetting::current()->effectiveTelegramLinkTokenTtlMinutes();
        $token = TelegramLinkToken::issue($user, TelegramLinkToken::PURPOSE_MAGIC_LOGIN, $ttlMinutes);
        $magicUrl = $this->appUrl('/auth/telegram/magic/'.$token->plainToken);

        $this->sendMessage(
            $chatId,
            "🔐 <b>Đăng nhập nhanh vào Website</b>\n\n"
            ."Nhấn nút bên dưới để mở Website và tự động đăng nhập vào tài khoản <code>{$user->trackingCode()}</code> của bạn.\n"
            ."• Hiệu lực: <b>{$ttlMinutes} phút</b> (dùng 1 lần).\n"
            .'• Bạn có thể vào mục Tài khoản để thêm Email & mật khẩu nếu muốn đăng nhập trên thiết bị khác.',
            [
                [['text' => "🔐 Mở Web (tự đăng nhập {$ttlMinutes} phút)", 'url' => $magicUrl]],
            ]
        );
    }

    private function handleSingleShopeeLink(int|string $chatId, User $user, string $rawText): void
    {
        if (! LegalDocument::hasAccepted($user)) {
            $this->handleStart($chatId, $user);

            return;
        }
        $ack = $this->sendMessage($chatId, '⏳ Đang xử lý link Shopee...');
        $ackMessageId = ($ack['ok'] ?? false) && is_int($ack['result']['message_id'] ?? null)
            ? (int) $ack['result']['message_id']
            : null;
        try {
            $result = app(ShoppingService::class)->convertRaw($user, $rawText, ConvertedLink::SOURCE_TELEGRAM);
        } catch (ShopeeLinkException $e) {
            $retryButtons = $this->singleRetryKeyboard($user, $rawText);
            $errorText = "⚠️ <b>Không thể đổi link Shopee này</b>\n\n"
                .$this->escapeHtml($e->getMessage())."\n\n"
                .'Mẹo: Mở trang sản phẩm trên app Shopee → <b>Chia sẻ</b> → <b>Sao chép đường dẫn</b> rồi dán lại vào đây.';
            if ($ackMessageId !== null) {
                $edited = $this->editMessageText($chatId, $ackMessageId, $errorText, $retryButtons);
                if (! empty($edited['ok'])) {
                    return;
                }
            }
            $this->sendMessage($chatId, $errorText, $retryButtons);

            return;
        } catch (HttpException $e) {
            $errorText = $e->getStatusCode() === 429
                ? 'Bạn đã đạt giới hạn đổi link. Vui lòng thử lại sau.'
                : 'Chưa thể đổi link. Vui lòng thử lại sau.';
            $retryButtons = $e->getStatusCode() === 429 ? null : $this->singleRetryKeyboard($user, $rawText);
            if ($ackMessageId !== null) {
                $edited = $this->editMessageText($chatId, $ackMessageId, $errorText, $retryButtons);
                if (! empty($edited['ok'])) {
                    return;
                }
            }
            $this->sendMessage($chatId, $errorText, $retryButtons);

            return;
        }

        $this->sendShoppingResult($chatId, $result, null, $ackMessageId);
    }

    /** @return array<int, array<int, array<string, string>>> */
    private function singleRetryKeyboard(User $user, string $rawText): array
    {
        $token = bin2hex(random_bytes(8));
        Cache::put('telegram:retry:single:'.$user->id.':'.$token, mb_substr($rawText, 0, 2048), now()->addMinutes(10));

        return [[['text' => '🔄 Thử lại', 'callback_data' => 'shop:retry_single:'.$token]]];
    }

    public function sendShoppingResult(int|string $chatId, array $result, ?string $progress = null, ?int $ackMessageId = null): void
    {
        $countries = config('shopee.countries', []);
        $countryLabel = $countries[$result['country'] ?? 'vn']['label'] ?? 'Việt Nam';
        $productName = trim((string) ($result['product_name'] ?? ''));
        $displayTitle = $productName !== ''
            ? $productName
            : "Sản phẩm Shopee ({$countryLabel})";

        $detailLines = ["🛍️ <b>{$this->escapeHtml($displayTitle)}</b>"];

        if (! empty($result['is_xtra']) || ! empty($result['category_name'])) {
            $badges = [];
            if (! empty($result['is_xtra'])) {
                $badges[] = '⚡ Hoa hồng Xtra';
            }
            if (! empty($result['category_name'])) {
                $badges[] = '🏷️ '.$this->escapeHtml((string) $result['category_name']);
            }
            $detailLines[] = implode(' · ', $badges);
        }

        if (! empty($result['shop_name'])) {
            $detailLines[] = '🏪 Gian hàng: <b>'.$this->escapeHtml((string) $result['shop_name']).'</b>';
        }

        if (! empty($result['product_price_vnd'])) {
            $priceLine = '💵 Giá bán: <b>'.$this->formatVnd((int) $result['product_price_vnd']).'</b>';
            if (! empty($result['estimated_cashback_vnd'])) {
                $priceLine .= ' · Hoàn dự kiến: <b>~'.$this->formatVnd((int) $result['estimated_cashback_vnd']).'</b>';
            }
            $detailLines[] = $priceLine;
        }

        if (! empty($result['product_rating']) || ! empty($result['product_sales'])) {
            $meta = [];
            if (! empty($result['product_rating'])) {
                $meta[] = '⭐ '.number_format((float) $result['product_rating'], 1);
            }
            if (! empty($result['product_sales'])) {
                $meta[] = 'Đã bán '.number_format((int) $result['product_sales'], 0, ',', '.');
            }
            $detailLines[] = implode(' · ', $meta);
        }

        // Clean customer-facing Shopee product card — never exposes raw an_redir URL or robotic Shop/Item IDs.
        $text = ($progress !== null ? '<b>'.$this->escapeHtml($progress)."</b>\n" : '')."✅ <b>Link hoàn tiền Shopee đã sẵn sàng!</b>\n\n"
            .implode("\n", $detailLines)."\n\n"
            .'💡 <i>Lưu ý: Bấm nút bên dưới để mở Shopee và đặt hàng ngay trong cùng phiên mua sắm để đơn được ghi nhận hoàn tiền chính xác.</i>';

        $buttons = [
            [['text' => '🛒 Mở Shopee mua ngay', 'url' => $result['affiliate_link']]],
            [['text' => '💰 Xem ví & đơn hàng', 'url' => $this->appUrl('/wallet')]],
        ];

        if (
            AppSetting::current()->isShopeeDataApiConfigured()
            && ($result['country'] ?? 'vn') === 'vn'
            && ctype_digit((string) ($result['item_id'] ?? ''))
        ) {
            $buttons[] = [
                ['text' => '📈 Lịch sử giá 90 ngày', 'callback_data' => "price:{$result['item_id']}"],
            ];
        }

        if (app(TelegramConversation::class)->available()) {
            $buttons[1] = [['text' => 'Mở ví', 'web_app' => ['url' => $this->appUrl('/telegram/mini-app?tab=wallet')]]];
            $buttons[] = [['text' => 'Lưu yêu thích', 'callback_data' => 'shop:save:'.$result['converted_link_id']]];
            if (mb_strlen($result['affiliate_link']) <= 256) {
                $buttons[] = [['text' => 'Sao chép link', 'copy_text' => ['text' => $result['affiliate_link']]]];
            } else {
                $buttons[] = [['text' => 'Sao chép link trong ứng dụng', 'web_app' => ['url' => $this->appUrl('/telegram/mini-app?tab=explore&section=history')]]];
            }
            $buttons[] = [['text' => 'Xem voucher', 'web_app' => ['url' => $this->appUrl('/telegram/mini-app?tab=explore&section=vouchers')]]];
        }
        if (! empty($result['data_warning'])) {
            $text .= "\n\nDữ liệu sản phẩm có thể chưa được cập nhật.";
        }

        $productImage = trim((string) ($result['product_image'] ?? ''));
        if ($productImage !== '' && filter_var($productImage, FILTER_VALIDATE_URL)) {
            $photoRes = $this->sendPhoto($chatId, $productImage, $text, $buttons);
            if (! empty($photoRes['ok'])) {
                if ($ackMessageId !== null) {
                    $this->deleteMessage($chatId, $ackMessageId);
                }

                return;
            }
        }

        if ($ackMessageId !== null) {
            $edited = $this->editMessageText($chatId, $ackMessageId, $text, $buttons);
            if (! empty($edited['ok'])) {
                return;
            }
        }

        $this->sendMessage($chatId, $text, $buttons);
    }

    private function handleDeals(int|string $chatId, User $user, string $args): void
    {
        $settings = AppSetting::current();
        if (! $settings->isShopeeDataApiConfigured()) {
            $this->sendMessage(
                $chatId,
                "⚠️ <b>Tính năng Săn deal chưa sẵn sàng</b>\n\nHệ thống dữ liệu sản phẩm hiện chưa sẵn sàng. Vui lòng thử lại sau."
            );

            return;
        }

        $this->sendChatAction($chatId, 'typing');
        $keyword = trim($args);
        $rate = $user->effectiveCashbackRate($settings);

        $feed = $this->addLiveTag->getOffers('product', [
            'keyword' => $keyword,
            'sortType' => 2,
            'page' => 1,
            'limit' => 5,
        ], $settings);

        if (! $feed['ok']) {
            $this->sendMessage($chatId, '⚠️ <b>Không tải được danh sách deal:</b> '.$this->escapeHtml((string) ($feed['error'] ?? 'Lỗi tạm thời.')));

            return;
        }

        if ($feed['items'] === []) {
            $this->sendMessage(
                $chatId,
                $keyword !== ''
                    ? "🔍 Không tìm thấy sản phẩm hoàn cao cho từ khóa <b>{$this->escapeHtml($keyword)}</b>.\nThử từ khóa khác ngắn hơn như <code>/deal tai nghe</code> hoặc <code>/deal gia dụng</code>."
                    : '🔍 Hiện chưa có sản phẩm ưu đãi nổi bật. Hãy thử tìm theo từ khóa như <code>/deal tai nghe</code>.'
            );

            return;
        }

        $header = $keyword !== ''
            ? "🔥 <b>Top deal hoàn cao cho \"{$this->escapeHtml($keyword)}\"</b>"
            : '🔥 <b>Top sản phẩm Shopee hoàn tiền cao</b>';
        $lines = [$header."\n"];
        $buttons = [];
        $buttonRow = [];

        foreach (array_slice($feed['items'], 0, 5) as $idx => $item) {
            $num = $idx + 1;
            $name = trim((string) ($item['name'] ?? 'Sản phẩm Shopee'));
            if (mb_strlen($name) > 64) {
                $name = mb_substr($name, 0, 61).'…';
            }
            $price = (int) ($item['price_vnd'] ?? 0);
            $commRate = (float) ($item['commission_rate'] ?? 0);
            $estCashback = ($price > 0 && $commRate > 0 && $rate > 0)
                ? (int) floor($price * ($commRate / 100) * ($rate / 100))
                : 0;

            $meta = [];
            if ($price > 0) {
                $meta[] = $this->formatVnd($price);
            }
            if ($estCashback > 0) {
                $meta[] = 'Hoàn ~<b>'.$this->formatVnd($estCashback).'</b>';
            }
            if (! empty($item['rating'])) {
                $meta[] = '⭐ '.number_format((float) $item['rating'], 1);
            }

            $lines[] = "{$num}. <b>{$this->escapeHtml($name)}</b>\n   ".implode(' · ', $meta);

            if (! empty($item['shop_id']) && ! empty($item['item_id'])) {
                $buttonRow[] = [
                    'text' => "🛒 Tạo link #{$num}",
                    'callback_data' => "deal:convert:{$item['shop_id']}:{$item['item_id']}",
                ];
                if (count($buttonRow) === 2) {
                    $buttons[] = $buttonRow;
                    $buttonRow = [];
                }
            }
        }

        if ($buttonRow !== []) {
            $buttons[] = $buttonRow;
        }

        $dealsUrl = $keyword !== ''
            ? $this->appUrl('/san-deal-shopee?tab=products&q='.rawurlencode($keyword))
            : $this->appUrl('/san-deal-shopee');
        $buttons[] = [app(TelegramConversation::class)->available()
            ? ['text' => 'Xem thêm deal', 'web_app' => ['url' => $this->appUrl('/telegram/mini-app?tab=explore&section=deals')]]
            : ['text' => '🌐 Xem thêm trên Săn deal Web', 'url' => $dealsUrl]];

        $lines[] = "\n💡 <i>Bấm nút <b>Tạo link #1–#5</b> bên dưới để nhận ảnh và link hoàn tiền ngay.</i>";
        $this->sendMessage($chatId, implode("\n\n", $lines), $buttons);
    }

    private function handlePriceHistoryCommand(int|string $chatId, User $user, string $args): void
    {
        $clean = trim($args);
        if ($clean === '') {
            $this->sendMessage(
                $chatId,
                "📈 <b>Tra cứu lịch sử biến động giá 90 ngày</b>\n\n"
                ."Cú pháp: <code>/gia &lt;link Shopee hoặc item_id&gt;</code>\n"
                .'Ví dụ: <code>/gia https://s.shopee.vn/5VXYfhicoc</code> hoặc <code>/gia 1589295236</code>'
            );

            return;
        }

        $this->sendChatAction($chatId, 'typing');
        $itemId = '';

        if (ctype_digit($clean) && strlen($clean) >= 5 && strlen($clean) <= 20) {
            $itemId = $clean;
        } else {
            try {
                $extracted = $this->shopeeService->extractUrl($clean);
                $resolved = $this->shopeeService->resolveUrl($extracted);
                $itemId = (string) ($resolved['item_id'] ?? '');
            } catch (ShopeeLinkException $e) {
                $this->sendMessage($chatId, '⚠️ <b>Không đọc được sản phẩm:</b> '.$this->escapeHtml($e->getMessage()));

                return;
            }
        }

        $this->sendPriceHistoryReport($chatId, $user, $itemId);
    }

    private function sendPriceHistoryReport(int|string $chatId, User $user, string $itemId): void
    {
        $settings = AppSetting::current();
        if (! $settings->isShopeeDataApiConfigured()) {
            $this->sendMessage($chatId, '⚠️ Tính năng tra cứu lịch sử giá hiện chưa sẵn sàng. Vui lòng thử lại sau.');

            return;
        }

        $type = $user->is_admin ? 'both' : 'price';
        $res = $this->addLiveTag->getPriceCommissionHistory($itemId, $type, 90, changesOnly: true, settings: $settings);

        if (! $res['ok']) {
            $this->sendMessage($chatId, '⚠️ <b>Không tải được lịch sử giá:</b> '.$this->escapeHtml((string) ($res['error'] ?? 'Lỗi tạm thời.')));

            return;
        }

        $price = $res['price'] ?? null;
        $chart = is_array($price['chart'] ?? null) ? $price['chart'] : null;
        $labels = is_array($chart['labels'] ?? null) ? $chart['labels'] : [];
        $prices = is_array($chart['price'] ?? null) ? $chart['price'] : [];
        $stats = is_array($price['stats'] ?? null) ? $price['stats'] : [];
        $allTime = is_array($price['allTime'] ?? null) ? $price['allTime'] : [];

        if ($labels === [] || $prices === []) {
            $this->sendMessage($chatId, "📈 Chưa có dữ liệu lịch sử giá 90 ngày cho sản phẩm <code>{$this->escapeHtml($itemId)}</code>.");

            return;
        }

        $minPrice = (int) round((float) ($stats['min'] ?? min($prices)));
        $maxPrice = (int) round((float) ($stats['max'] ?? max($prices)));
        $avgPrice = (int) round((float) ($stats['avg'] ?? (array_sum($prices) / count($prices))));
        $lastPrice = (int) round((float) ($stats['last'] ?? end($prices)));
        $isLowest = ! empty($stats['isLowest']);

        $lines = [
            '📈 <b>Lịch sử giá 90 ngày</b>'.($isLowest ? ' · 🔥 <b>Đang giá thấp nhất!</b>' : ''),
            "• Hiện tại: <b>{$this->formatVnd($lastPrice)}</b>",
            "• Thấp nhất 90N: <b>{$this->formatVnd($minPrice)}</b>".(! empty($stats['minDate']) ? ' ('.$this->escapeHtml((string) $stats['minDate']).')' : ''),
            "• Trung bình 90N: <b>{$this->formatVnd($avgPrice)}</b>",
            "• Cao nhất 90N: <b>{$this->formatVnd($maxPrice)}</b>".(! empty($stats['maxDate']) ? ' ('.$this->escapeHtml((string) $stats['maxDate']).')' : ''),
        ];

        if (! empty($allTime['minPrice'])) {
            $lines[] = '• Đáy mọi thời đại: <b>'.$this->formatVnd((int) round((float) $allTime['minPrice'])).'</b>';
        }

        $totalPoints = count($labels);
        $startIdx = max(0, $totalPoints - 5);
        $pointLines = [];
        for ($i = $totalPoints - 1; $i >= $startIdx; $i--) {
            $dt = $this->escapeHtml((string) $labels[$i]);
            $pv = $this->formatVnd((int) round((float) ($prices[$i] ?? 0)));
            $disc = (int) ($chart['discountPercent'][$i] ?? 0);
            $pointLines[] = "  · {$dt}: <b>{$pv}</b>".($disc > 0 ? " (-{$disc}%)" : '');
        }
        $lines[] = "\n🗓️ <b>Mốc đổi giá gần nhất:</b>\n".implode("\n", $pointLines);

        if ($user->is_admin && is_array($res['commission']['stats'] ?? null)) {
            $cs = $res['commission']['stats'];
            $cMin = rtrim(rtrim(number_format((float) ($cs['minTotalRatePercent'] ?? 0), 2, ',', ''), '0'), ',');
            $cLast = rtrim(rtrim(number_format((float) ($cs['lastTotalRatePercent'] ?? 0), 2, ',', ''), '0'), ',');
            $cMax = rtrim(rtrim(number_format((float) ($cs['maxTotalRatePercent'] ?? 0), 2, ',', ''), '0'), ',');
            $lines[] = "\n🛠️ <b>Hoa hồng 90N (Admin):</b> Thấp <b>{$cMin}%</b> · Hiện tại <b>{$cLast}%</b> · Cao <b>{$cMax}%</b>";
        }

        $this->sendMessage($chatId, implode("\n", $lines));
    }

    private function handleAdminSyncCommand(int|string $chatId, User $user, string $args): void
    {
        if (! $this->authorizeAdminFinancialCommand($chatId, $user, '/dongbo')) {
            return;
        }

        $days = ctype_digit(trim($args)) ? max(1, min(30, (int) trim($args))) : 7;
        $from = now('Asia/Ho_Chi_Minh')->subDays($days)->format('Y-m-d');
        $to = now('Asia/Ho_Chi_Minh')->format('Y-m-d');

        $this->sendChatAction($chatId, 'typing');
        $dry = $this->conversionSync->dryRun(['from' => $from, 'to' => $to]);
        if (! $dry['ok'] || ! is_array($dry['preview'])) {
            $this->sendMessage($chatId, '⚠️ <b>Không thể xem trước đồng bộ AddLiveTag:</b> '.$this->escapeHtml((string) ($dry['error'] ?? 'Lỗi không xác định.')));

            return;
        }

        $p = $dry['preview'];
        $s = $dry['summary'];
        $delta = (int) ($p['total_delta_vnd'] ?? 0);
        $deltaText = ($delta >= 0 ? '+' : '').$this->formatVnd($delta);

        $text = "🔄 <b>Xem trước đồng bộ đơn AddLiveTag ({$days} ngày: {$from} → {$to})</b>\n\n"
            .'• Tổng dòng đơn hàng: <b>'.number_format((int) $p['total_rows'])."</b>\n"
            ."• Đơn mới: <b>{$p['inserted_rows']}</b> · Cập nhật: <b>{$p['updated_rows']}</b> · Hủy: <b>{$p['cancelled_rows']}</b> · Clawback: <b>{$p['clawback_rows']}</b>\n"
            ."• Hoa hồng ròng (sau MCN): <b>{$this->formatVnd((int) $p['total_net_commission_vnd'])}</b>\n"
            ."• Biến động tiền hoàn (Delta): <b>{$deltaText}</b>\n"
            .'• GMV: <b>'.$this->formatVnd((int) round((float) ($s['gmv'] ?? 0))).'</b> · Click: <b>'.number_format((int) ($s['clicks'] ?? 0)).'</b>';

        $this->sendMessage($chatId, $text."\n\nXác nhận trên trang quản trị.", [
            [['text' => 'Mở trang Import & Đồng bộ', 'url' => $this->appUrl('/admin/import-shopee-report')]],
        ]);
    }

    private function handleAdminMarketCommand(int|string $chatId, User $user, string $args): void
    {
        if (! $this->authorizeAdminFinancialCommand($chatId, $user, '/thitruong')) {
            return;
        }

        $q = trim($args);
        if ($q === '') {
            $this->sendMessage($chatId, "🔍 <b>Phân tích thị trường Shopee (Admin)</b>\nCú pháp: <code>/thitruong &lt;từ khóa&gt;</code>\nVí dụ: <code>/thitruong kem chống nắng</code>");

            return;
        }

        $this->sendChatAction($chatId, 'typing');
        $res = $this->addLiveTag->searchMarket($q, ['limit' => 5, 'sort' => 'revenue_all']);
        if (! $res['ok']) {
            $this->sendMessage($chatId, '⚠️ <b>Phân tích thị trường thất bại:</b> '.$this->escapeHtml((string) ($res['error'] ?? 'Lỗi không xác định.')));

            return;
        }

        $m = $res['market'] ?? [];
        $hhi = (float) ($m['hhi'] ?? 0);
        $hhiNote = $hhi < 0.15 ? 'phân tán' : ($hhi < 0.25 ? 'trung bình' : 'tập trung cao');

        $lines = [
            "🔍 <b>Thị trường: {$this->escapeHtml($q)}</b>",
            '• Quy mô: <b>'.number_format((int) ($m['totalProducts'] ?? 0)).'</b> SP · <b>'.number_format((int) ($m['totalShops'] ?? 0)).'</b> shop · Có đơn: <b>'.number_format(((float) ($m['sellThroughRate'] ?? 0)) * 100, 1).'%</b>',
            '• Doanh thu lũy kế: <b>'.$this->formatVnd((int) round((float) ($m['totalRevenue'] ?? 0))).'</b> ('.number_format((int) ($m['totalSold'] ?? 0)).' bán)',
            '• Giá TB: <b>'.$this->formatVnd((int) round((float) ($m['avgPrice'] ?? 0))).'</b> · HH TB: <b>'.number_format(((float) ($m['avgCommissionRate'] ?? 0)) * 100, 1).'%</b> (Max '.number_format(((float) ($m['maxCommissionRate'] ?? 0)) * 100, 1).'%)',
            '• HHI: <b>'.number_format($hhi, 4)."</b> ({$hhiNote}) · Blue Ocean: <b>".number_format((float) ($m['blueOceanScore'] ?? 0), 1).'/100</b>',
        ];

        $products = array_slice(is_array($res['products'] ?? null) ? $res['products'] : [], 0, 5);
        if ($products !== []) {
            $lines[] = "\n🏆 <b>Top sản phẩm dẫn đầu:</b>";
            foreach ($products as $i => $p) {
                $name = mb_substr(trim((string) ($p['productName'] ?? '-')), 0, 52);
                $priceFmt = $this->formatVnd((int) round((float) ($p['price'] ?? 0)));
                $commFmt = number_format(((float) ($p['commissionRate'] ?? 0)) * 100, 1).'%';
                $sold30 = number_format((int) ($p['sold30d'] ?? $p['sales'] ?? 0));
                $lines[] = ($i + 1).". {$this->escapeHtml($name)} — {$priceFmt} · HH {$commFmt} · {$sold30} bán";
            }
        }

        $this->sendMessage($chatId, implode("\n", $lines), [
            [['text' => '🛠️ Mở Công cụ AddLiveTag', 'url' => $this->appUrl('/admin/addlivetag-tools')]],
        ]);
    }

    private function handleAdminLiveCartCommand(int|string $chatId, User $user, string $args): void
    {
        if (! $this->authorizeAdminFinancialCommand($chatId, $user, '/giolive')) {
            return;
        }

        $tokens = preg_split('/\s+/', trim($args), 2) ?: [];
        $first = strtolower(trim((string) ($tokens[0] ?? '')));
        $mode = in_array($first, ['hot', 'rising', 'commission'], true) ? $first : 'hot';
        $keyword = in_array($first, ['hot', 'rising', 'commission'], true)
            ? trim((string) ($tokens[1] ?? ''))
            : trim($args);

        $this->sendChatAction($chatId, 'typing');
        $res = $this->addLiveTag->suggestLiveCart([
            'mode' => $mode,
            'q' => $keyword,
            'limit' => 5,
        ]);

        if (! $res['ok']) {
            $this->sendMessage($chatId, '⚠️ <b>Lấy gợi ý giỏ Live thất bại:</b> '.$this->escapeHtml((string) ($res['error'] ?? 'Lỗi không xác định.')));

            return;
        }

        $modeLabel = match ($mode) {
            'rising' => 'Đang tăng tốc (rising)',
            'commission' => 'Hoa hồng cao (commission)',
            default => 'Bán chạy nhất (hot)',
        };

        $lines = [
            "🎥 <b>Gợi ý giỏ Shopee Live — {$modeLabel}</b>".($keyword !== '' ? " ({$this->escapeHtml($keyword)})" : ''),
            '• Kho mẫu: <b>'.number_format((int) ($res['poolSize'] ?? 0)).'</b> SP'.(! empty($res['dataAsOf']) ? ' · Mốc: '.$this->escapeHtml((string) $res['dataAsOf']) : ''),
        ];

        $items = array_slice(is_array($res['items'] ?? null) ? $res['items'] : [], 0, 5);
        foreach ($items as $i => $item) {
            $name = mb_substr(trim((string) ($item['name'] ?? '-')), 0, 52);
            $priceFmt = $this->formatVnd((int) round((float) ($item['price'] ?? 0)));
            $commFmt = number_format(((float) ($item['commissionRate'] ?? 0)) * 100, 1).'%';
            $sold7 = number_format((int) ($item['sold7d'] ?? 0));
            $lines[] = ($i + 1).". <b>{$this->escapeHtml($name)}</b>\n   {$priceFmt} · HH {$commFmt} · 7N: {$sold7} bán · Điểm ".number_format((float) ($item['score'] ?? 0), 1);
        }

        $this->sendMessage($chatId, implode("\n\n", $lines), [
            [['text' => '🎥 Mở giỏ Live đầy đủ & Copy cụm link', 'url' => $this->appUrl('/admin/addlivetag-tools')]],
        ]);
    }

    private function sendShopeeHint(int|string $chatId): void
    {
        $this->sendMessage(
            $chatId,
            "🛍️ <b>Hãy gửi link sản phẩm Shopee cho mình nhé!</b>\n\n"
            ."Cách lấy link nhanh trên ứng dụng Shopee:\n"
            ."1. Mở sản phẩm bạn muốn mua\n"
            ."2. Nhấn nút <b>Chia sẻ</b> → chọn <b>Sao chép đường dẫn</b>\n"
            ."3. Dán thẳng vào khung chat này\n\n"
            .'Hoặc dùng các lệnh: <code>/vi</code> · <code>/don</code> · <code>/rut</code> · <code>/web</code>'
        );
    }

    private function handleAdminStats(int|string $chatId, User $user): void
    {
        if (! $this->authorizeAdminFinancialCommand($chatId, $user, '/thongke')) {
            return;
        }

        $todayStart = now()->startOfDay();
        $sevenDaysStart = now()->subDays(6)->startOfDay();
        $monthStart = now()->startOfMonth();

        $todayWeb = ConvertedLink::query()
            ->where('created_at', '>=', $todayStart)
            ->where('source', ConvertedLink::SOURCE_WEB)
            ->count();
        $todayTg = ConvertedLink::query()
            ->where('created_at', '>=', $todayStart)
            ->where('source', ConvertedLink::SOURCE_TELEGRAM)
            ->count();
        $todayTotal = $todayWeb + $todayTg;

        $sevenDayWeb = ConvertedLink::query()
            ->where('created_at', '>=', $sevenDaysStart)
            ->where('source', ConvertedLink::SOURCE_WEB)
            ->count();
        $sevenDayTg = ConvertedLink::query()
            ->where('created_at', '>=', $sevenDaysStart)
            ->where('source', ConvertedLink::SOURCE_TELEGRAM)
            ->count();
        $sevenDayTotal = $sevenDayWeb + $sevenDayTg;

        $monthOrderTotals = CashbackOrder::query()
            ->where('payout_status', '!=', CashbackOrder::PAYOUT_CANCELLED)
            ->where(function ($query) use ($monthStart): void {
                $query->where('ordered_at', '>=', $monthStart)
                    ->orWhere(function ($fallback) use ($monthStart): void {
                        $fallback->whereNull('ordered_at')
                            ->where('created_at', '>=', $monthStart);
                    });
            })
            ->selectRaw('COALESCE(SUM(net_commission_vnd), 0) as total_net_commission, COALESCE(SUM(cashback_amount_vnd), 0) as total_user_cashback')
            ->first();

        $monthCommission = (int) ($monthOrderTotals->total_net_commission ?? 0);
        $monthCashback = (int) ($monthOrderTotals->total_user_cashback ?? 0);
        $monthNetProfit = $monthCommission - $monthCashback;

        $pendingWithdrawals = Withdrawal::query()
            ->where('status', Withdrawal::STATUS_PENDING)
            ->selectRaw('COUNT(*) as total_count, COALESCE(SUM(amount_vnd), 0) as total_amount')
            ->first();

        $pendingWithdrawCount = (int) ($pendingWithdrawals->total_count ?? 0);
        $pendingWithdrawAmount = (int) ($pendingWithdrawals->total_amount ?? 0);

        $clawbackCount = CashbackOrder::query()
            ->where('has_clawback', true)
            ->count();

        $text = "📊 <b>Thống kê hệ thống (Admin)</b>\n\n"
            ."🔗 <b>Lượt đổi link:</b>\n"
            ."• Hôm nay: <b>{$todayTotal}</b> (Web: {$todayWeb} · TG: {$todayTg})\n"
            ."• 7 ngày qua: <b>{$sevenDayTotal}</b> (Web: {$sevenDayWeb} · TG: {$sevenDayTg})\n\n"
            ."💵 <b>Tài chính tháng này:</b>\n"
            ."• Hoa hồng ròng Shopee: <b>{$this->formatVnd($monthCommission)}</b>\n"
            ."• Hoàn tiền cho khách: <b>{$this->formatVnd($monthCashback)}</b>\n"
            ."• Lãi ròng ước tính: <b>{$this->formatVnd($monthNetProfit)}</b>\n\n"
            ."🏦 <b>Lệnh rút chờ duyệt:</b> <b>{$pendingWithdrawCount}</b> lệnh · <b>{$this->formatVnd($pendingWithdrawAmount)}</b>\n"
            ."🚨 <b>Cảnh báo Clawback:</b> <b>{$clawbackCount}</b> đơn";

        $this->sendMessage($chatId, $text, [
            [['text' => '🛠️ Mở trang Quản trị', 'url' => $this->appUrl('/admin')]],
        ]);
    }

    private function handleCustomerBulk(int|string $chatId, User $user, array $urls): void
    {
        $urls = array_values(array_unique($urls));
        if ($urls === [] || count($urls) > 10) {
            $this->sendMessage($chatId, 'Gửi từ 1 đến 10 link Shopee để đổi hàng loạt.');

            return;
        }
        if (! LegalDocument::hasAccepted($user)) {
            $this->handleStart($chatId, $user);

            return;
        }
        $ack = $this->sendMessage($chatId, '⏳ Đang tiếp nhận '.count($urls).' link Shopee...');
        $ackMessageId = ($ack['ok'] ?? false) && is_int($ack['result']['message_id'] ?? null)
            ? (int) $ack['result']['message_id']
            : null;
        try {
            $batchId = app(TelegramShoppingBulk::class)->start($user, $urls, $ackMessageId);
        } catch (HttpException $exception) {
            $errorText = $exception->getStatusCode() === 429
                ? 'Bạn đã đạt giới hạn đổi nhiều link. Vui lòng thử lại sau.'
                : 'Đổi nhiều link chưa khả dụng.';
            if ($ackMessageId !== null) {
                $this->editMessageText($chatId, $ackMessageId, $errorText);
            } else {
                $this->sendMessage($chatId, $errorText);
            }

            return;
        } catch (Throwable $exception) {
            Log::warning('Telegram shopping batch acceptance failed', ['exception_class' => $exception::class]);
            $errorText = 'Chưa thể tiếp nhận yêu cầu đổi nhiều link. Vui lòng thử lại sau.';
            if ($ackMessageId !== null) {
                $this->editMessageText($chatId, $ackMessageId, $errorText);
            } else {
                $this->sendMessage($chatId, $errorText);
            }

            return;
        }

        if (config('queue.default') !== 'sync') {
            $this->renderBulkProgress($chatId, $batchId, $ackMessageId);
        }
    }

    private function handleShoppingVouchers(int|string $chatId, string $keyword = ''): void
    {
        $feed = app(ShoppingService::class)->vouchers(mb_substr($keyword, 0, 120));
        $lines = ['<b>Voucher Shopee tham khảo</b>'];
        foreach (array_slice($feed['items']->all(), 0, 5) as $item) {
            $status = $item['stale'] || $item['status'] === 'unknown' ? 'Chưa xác minh hiệu lực' : ($item['status'] === 'upcoming' ? 'Sắp bắt đầu' : 'Trong thời gian công bố');
            $lines[] = $this->escapeHtml(mb_substr($item['title'], 0, 100))."\n".($item['code'] !== '' ? '<code>'.$this->escapeHtml($item['code']).'</code> · ' : '').$status;
        }
        if (count($lines) === 1) {
            $lines[] = 'Chưa có voucher để hiển thị.';
        }
        $lines[] = 'Kiểm tra điều kiện áp dụng trên Shopee.';
        $buttons = app(TelegramConversation::class)->available() ? [[['text' => 'Xem thêm voucher', 'web_app' => ['url' => $this->appUrl('/telegram/mini-app?tab=explore&section=vouchers')]]]] : null;
        $this->sendMessage($chatId, implode("\n\n", $lines), $buttons);
    }

    private function handleShoppingFavorites(int|string $chatId, User $user): void
    {
        $feed = app(ShoppingService::class)->favorites($user);
        $lines = ['<b>Sản phẩm yêu thích</b>'];
        $buttons = [];
        foreach (array_slice($feed['items']->all(), 0, 5) as $i => $item) {
            $num = $i + 1;
            $lines[] = $num.'. '.$this->escapeHtml(mb_substr($item['product_name'], 0, 100));
            $buttons[] = [
                ['text' => 'Mở Shopee #'.$num, 'url' => $item['affiliate_link']],
                ['text' => 'Bỏ lưu #'.$num, 'callback_data' => 'shop:remove:'.$item['id']],
            ];
        }
        if (count($lines) === 1) {
            $lines[] = 'Chưa có sản phẩm yêu thích. Lưu từ kết quả đổi link.';
        }
        if (app(TelegramConversation::class)->available()) {
            $buttons[] = [['text' => 'Quản lý yêu thích', 'web_app' => ['url' => $this->appUrl('/telegram/mini-app?tab=explore&section=favorites')]]];
        }
        $this->sendMessage($chatId, implode("\n\n", $lines), $buttons);
    }

    private function handleAdminBulkCommand(int|string $chatId, User $user, string $args): void
    {
        if (! $user->is_admin) {
            if (app(ShoppingService::class)->bulkEnabled()) {
                $this->handleCustomerBulk($chatId, $user, $this->extractShopeeUrls($args));

                return;
            }
            $this->sendMessage($chatId, '⛔ Lệnh <code>/bulk</code> chỉ dành cho Quản trị viên.');

            return;
        }

        if (! $this->authorizeAdminFinancialCommand($chatId, $user, '/bulk')) {
            return;
        }

        if ($args === '') {
            $this->sendMessage(
                $chatId,
                "📝 <b>Hướng dẫn dùng /bulk (Admin)</b>\n\n"
                ."Cú pháp: <code>/bulk &lt;sub2&gt; &lt;nội dung bài đăng chứa link Shopee&gt;</code>\n"
                ."Ví dụ:\n"
                ."<code>/bulk flashsale Deal hot hôm nay:\nhttps://shopee.vn/product/123/456</code>\n\n"
                .'Hoặc bạn có thể dán thẳng bài đăng chứa từ 2 link Shopee trở lên, Bot sẽ tự đổi toàn bộ link và giữ nguyên nội dung.'
            );

            return;
        }

        $campaign = null;
        $bulkText = $args;

        if (preg_match('/^([^\s]+)\s+([\s\S]+)$/', $args, $match)) {
            $firstToken = trim($match[1]);
            if (! $this->shopeeService->isShopeeUrl($firstToken) && ! preg_match('/^https?:\/\//i', $firstToken)) {
                $campaign = $firstToken;
                $bulkText = $match[2];
            }
        }

        $this->processAdminBulkText($chatId, $user, $bulkText, $campaign);
    }

    private function processAdminBulkText(int|string $chatId, User $user, string $text, ?string $campaign): void
    {
        try {
            $result = $this->shopeeService->convertBulkText(
                text: $text,
                user: $user,
                source: ConvertedLink::SOURCE_TELEGRAM,
                campaign: $campaign,
            );
        } catch (ShopeeLinkException $e) {
            $this->sendMessage(
                $chatId,
                "⚠️ <b>Lỗi đổi link hàng loạt:</b>\n".$this->escapeHtml($e->getMessage())
            );

            return;
        }

        if ($result['converted_count'] === 0) {
            $detail = '';
            if ($result['failed_count'] > 0) {
                $firstError = $result['failed'][0]['error'] ?? 'Link không hợp lệ';
                $detail = "\n• Lý do: ".$this->escapeHtml($firstError);
            }

            $this->sendMessage(
                $chatId,
                "⚠️ Không tìm thấy link sản phẩm Shopee hợp lệ nào để chuyển đổi.{$detail}"
            );

            return;
        }

        // Send replaced caption verbatim in plain text (no parse_mode) so Admin can copy-paste straight to posts.
        $this->sendMessage(
            chatId: $chatId,
            text: $result['text'],
            inlineKeyboard: null,
            parseMode: null,
            disableWebPagePreview: true,
        );

        if ($result['failed_count'] > 0) {
            $failedLines = array_map(
                fn (array $item): string => '• '.$this->escapeHtml($item['url']).' — '.$this->escapeHtml($item['error']),
                array_slice($result['failed'], 0, 5),
            );

            $this->sendMessage(
                $chatId,
                "⚠️ <b>Đã đổi {$result['converted_count']} link, bỏ qua {$result['failed_count']} link lỗi:</b>\n"
                .implode("\n", $failedLines)
            );
        }
    }

    /**
     * @return array{command: string, args: string}|null
     */
    private function parseCommand(string $text): ?array
    {
        if (! str_starts_with($text, '/')) {
            return null;
        }

        if (! preg_match('/^\/([a-zA-Z0-9_]+)(?:@[a-zA-Z0-9_]+)?(?:\s+([\s\S]*))?$/', $text, $match)) {
            return null;
        }

        return [
            'command' => strtolower($match[1]),
            'args' => trim((string) ($match[2] ?? '')),
        ];
    }

    /**
     * @return array<int, string>
     */
    private function extractShopeeUrls(string $text): array
    {
        if (! preg_match_all(self::URL_CANDIDATE_PATTERN, $text, $matches)) {
            return [];
        }

        $found = [];
        foreach ($matches[0] as $raw) {
            $cleaned = rtrim($raw, '),.;!?');
            if ($this->shopeeService->isShopeeUrl($cleaned)) {
                $found[] = $cleaned;
            }
        }

        return $found;
    }

    /**
     * @param  array<string, mixed>  $eligibility
     */
    private function formatEligibilityStatusLine(array $eligibility): string
    {
        if ($eligibility['needs_verification'] ?? false) {
            return 'Vui lòng liên kết Google hoặc Telegram trong phần Tài khoản trên website trước khi rút tiền.';
        }
        if ($eligibility['is_locked']) {
            return '🔒 <b>Tài khoản đang tạm khóa rút tiền.</b> Vui lòng liên hệ CSKH để được hỗ trợ.';
        }

        if ($eligibility['has_pending_withdrawal']) {
            return '⏳ Bạn đang có <b>1 lệnh rút tiền chờ duyệt</b>. Vui lòng đợi Admin xử lý xong.';
        }

        if ($eligibility['can_withdraw']) {
            return '✅ <b>Đủ điều kiện rút tiền ngay!</b>';
        }

        if ($eligibility['available_balance'] < 0) {
            return '⚠️ Số dư khả dụng đang âm do điều chỉnh truy thu đơn hàng.';
        }

        $shortfallFmt = $this->formatVnd((int) $eligibility['shortfall_vnd']);
        $progress = (int) $eligibility['progress_percent'];

        return "📈 Tiến độ mở khóa rút tiền: <b>{$progress}%</b> (cần thêm <b>{$shortfallFmt}</b> khả dụng).";
    }

    private function buildSupportHint(AppSetting $settings): string
    {
        $supportUrl = trim((string) ($settings->support_url ?? ''));
        if ($supportUrl !== '') {
            return 'Vui lòng liên hệ CSKH để được hỗ trợ kiểm tra: '.$this->escapeHtml($supportUrl);
        }

        return 'Vui lòng liên hệ bộ phận CSKH của hệ thống để được hỗ trợ kiểm tra.';
    }

    /**
     * @return array<int, array<int, array<string, string>>>
     */
    private function supportOrWalletKeyboard(AppSetting $settings): array
    {
        $rows = [];
        $supportUrl = trim((string) ($settings->support_url ?? ''));
        if ($supportUrl !== '' && preg_match('/^https?:\/\//i', $supportUrl)) {
            $rows[] = [['text' => '💬 Liên hệ CSKH', 'url' => $supportUrl]];
        }

        $rows[] = [['text' => '💰 Xem ví & đơn hàng', 'url' => $this->appUrl('/wallet')]];

        return $rows;
    }

    private function normalizeUsername(mixed $raw): ?string
    {
        if (! is_string($raw)) {
            return null;
        }

        $clean = ltrim(trim($raw), '@');

        return $clean !== '' ? mb_substr($clean, 0, 64) : null;
    }

    /**
     * @param  array<string, mixed>  $from
     */
    private function buildDisplayName(array $from, int $telegramId): string
    {
        $parts = array_filter([
            is_string($from['first_name'] ?? null) ? trim($from['first_name']) : '',
            is_string($from['last_name'] ?? null) ? trim($from['last_name']) : '',
        ], static fn (string $part): bool => $part !== '');

        if ($parts !== []) {
            return mb_substr(implode(' ', $parts), 0, 255);
        }

        $username = $this->normalizeUsername($from['username'] ?? null);
        if ($username !== null) {
            return '@'.$username;
        }

        return 'Telegram #'.$telegramId;
    }

    private function appUrl(string $path = ''): string
    {
        $base = rtrim((string) config('app.url', 'http://localhost'), '/');

        if ($path === '' || $path === '/') {
            return $base;
        }

        return $base.'/'.ltrim($path, '/');
    }

    private function clearTelegramBlocked(User $user): void
    {
        DB::table('member_notification_preferences')
            ->where('user_id', $user->id)
            ->where('telegram_blocked', true)
            ->update(['telegram_blocked' => false, 'updated_at' => now()]);
    }

    private function canUseAdminCommands(User $user): bool
    {
        return $user->is_admin
            && $user->merged_into_user_id === null
            && (bool) config('services.telegram.admin_commands_enabled', false);
    }

    private function authorizeAdminFinancialCommand(int|string $chatId, User $user, string $command): bool
    {
        if (! $user->is_admin || $user->merged_into_user_id !== null) {
            $this->sendMessage($chatId, "⛔ Lệnh <code>{$command}</code> chỉ dành cho Quản trị viên.");

            return false;
        }

        if (! (bool) config('services.telegram.admin_commands_enabled', false)) {
            $this->sendMessage($chatId, "⛔ Lệnh quản trị <code>{$command}</code> qua Telegram hiện đang tắt. Vui lòng thao tác trên trang Quản trị Web.");

            return false;
        }

        return true;
    }

    private function formatVnd(int $amount): string
    {
        return number_format($amount, 0, ',', '.').' đ';
    }

    private function escapeHtml(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * Splits overly long responses cleanly on line boundaries to respect Telegram's 4096-char limit.
     *
     * @return array<int, string>
     */
    private function splitMessageChunks(string $text): array
    {
        if (mb_strlen($text) <= self::MAX_TELEGRAM_MESSAGE_LENGTH) {
            return [$text];
        }

        $chunks = [];
        $current = '';

        foreach (explode("\n", $text) as $line) {
            $candidate = $current === '' ? $line : $current."\n".$line;
            if (mb_strlen($candidate) <= self::MAX_TELEGRAM_MESSAGE_LENGTH) {
                $current = $candidate;

                continue;
            }

            if ($current !== '') {
                $chunks[] = $current;
                $current = '';
            }

            while (mb_strlen($line) > self::MAX_TELEGRAM_MESSAGE_LENGTH) {
                $chunks[] = mb_substr($line, 0, self::MAX_TELEGRAM_MESSAGE_LENGTH);
                $line = mb_substr($line, self::MAX_TELEGRAM_MESSAGE_LENGTH);
            }

            $current = $line;
        }

        if ($current !== '') {
            $chunks[] = $current;
        }

        return $chunks !== [] ? $chunks : [$text];
    }

    /**
     * Keeps public HTTPS buttons (like Shopee an_redir) and moves local/invalid URLs into text lines.
     *
     * @param  array<int, array<int, array<string, mixed>>>  $keyboard
     * @return array{text: string, keyboard: array<int, array<int, array<string, mixed>>>}
     */
    private function downgradeLocalInlineButtons(string $text, array $keyboard): array
    {
        $keptRows = [];
        $fallbackLines = [];

        foreach ($keyboard as $row) {
            $keptRow = [];
            foreach ($row as $button) {
                $url = isset($button['url']) ? trim((string) $button['url']) : '';
                $host = strtolower((string) parse_url($url, PHP_URL_HOST));
                $isLocal = $host === ''
                    || $host === 'localhost'
                    || $host === '127.0.0.1'
                    || $host === '::1'
                    || str_ends_with($host, '.test')
                    || str_ends_with($host, '.local')
                    || ! str_starts_with(strtolower($url), 'https://');

                if ($url !== '' && $isLocal) {
                    $label = $this->escapeHtml((string) ($button['text'] ?? 'Liên kết'));
                    $fallbackLines[] = "• {$label}: <code>{$this->escapeHtml($url)}</code>";
                } else {
                    $keptRow[] = $button;
                }
            }

            if ($keptRow !== []) {
                $keptRows[] = $keptRow;
            }
        }

        if ($fallbackLines !== []) {
            $text .= "\n\n".implode("\n", $fallbackLines);
        }

        return [
            'text' => $text,
            'keyboard' => $keptRows,
        ];
    }
}
