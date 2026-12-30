<?php

namespace App\Services;

use App\Exceptions\ShopeeLinkException;
use App\Models\AppSetting;
use App\Models\CashbackOrder;
use App\Models\ConvertedLink;
use App\Models\LegalDocument;
use App\Models\PrivacyRequest;
use App\Models\Referral;
use App\Models\ReferralCommission;
use App\Models\TelegramLinkToken;
use App\Models\User;
use App\Models\Withdrawal;
use App\Support\VietnamBanks;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;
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
        private readonly OrderHistoryService $orderHistory,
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
        if (! is_array($from) || empty($from['id']) || ! empty($from['is_bot'])) {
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

        $referralCode = null;
        if ($parsedCommand !== null && $parsedCommand['command'] === 'start' && str_starts_with($parsedCommand['args'], 'ref_')) {
            $candidate = strtoupper(trim(substr($parsedCommand['args'], 4)));
            if ($candidate !== '' && preg_match('/^[A-Z0-9]{4,16}$/', $candidate) === 1) {
                $referralCode = $candidate;
            }
        }

        $user = $this->resolveOrCreateUser($telegramId, $telegramUsername, $displayName, $referralCode);

        if ($parsedCommand !== null) {
            match ($parsedCommand['command']) {
                'start' => $parsedCommand['args'] === 'web' ? $this->handleWebMagicLogin($chatId, $user) : $this->handleStart($chatId, $user),
                'help' => $this->handleHelp($chatId, $user),
                'menu' => $this->handleReplyMenu($chatId, $user),
                'vi' => $this->handleWallet($chatId, $user),
                'don' => $this->handleOrders($chatId, $user, $parsedCommand['args']),
                'rut' => $this->handleWithdraw($chatId, $user, $parsedCommand['args']),
                'lichsu' => $this->handleRecentLinks($chatId, $user),
                'deal' => $this->handleDeals($chatId, $user, $parsedCommand['args']),
                'gia' => $this->handlePriceHistoryCommand($chatId, $user, $parsedCommand['args']),
                'moi' => $this->handleInvite($chatId, $user),
                'diemdanh' => $this->handleCheckin($chatId, $user),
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

        // Admin sending a post with 2+ Shopee links automatically triggers bulk caption replacement.
        if ($user->is_admin && count($shopeeUrls) >= 2) {
            $this->processAdminBulkText($chatId, $user, $rawText, null);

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

        $commands = [
            ['command' => 'start', 'description' => 'Hướng dẫn nhận hoàn tiền mua sắm'],
            ['command' => 'deal', 'description' => 'Săn deal hoàn tiền cao theo từ khóa'],
            ['command' => 'gia', 'description' => 'Xem lịch sử biến động giá 90 ngày'],
            ['command' => 'menu', 'description' => 'Bật bàn phím nút bấm nhanh'],
            ['command' => 'vi', 'description' => 'Xem số dư Chờ duyệt & Khả dụng'],
            ['command' => 'don', 'description' => 'Xem 5 đơn gần nhất hoặc chi tiết 1 đơn (/don mã đơn)'],
            ['command' => 'rut', 'description' => 'Rút tiền về ngân hàng VietQR'],
            ['command' => 'lichsu', 'description' => 'Xem 5 link mua sắm vừa đổi gần đây'],
        ];

        if (AppSetting::current()->isReferralEnabled()) {
            $commands[] = ['command' => 'moi', 'description' => 'Mời bạn bè cùng nhận hoàn tiền'];
        }

        $commands = array_merge($commands, [
            ['command' => 'web', 'description' => 'Mở Website (tự đăng nhập 10 phút)'],
            ['command' => 'hotro', 'description' => 'Liên hệ CSKH / báo thiếu đơn'],
            ['command' => 'myid', 'description' => 'Xem Telegram ID & mã theo dõi'],
            ['command' => 'help', 'description' => 'Xem danh sách lệnh hỗ trợ'],
        ]);

        $response = Http::timeout(10)->post($this->apiUrl('setMyCommands', $token), [
            'commands' => $commands,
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
            if ($webUser === null) {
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

                // Safely transfer harmless converted_links, legal acceptances, and remove the empty Telegram stub.
                $existingTgUser->convertedLinks()->update(['user_id' => $webUser->id]);
                $existingTgUser->telegramLinkTokens()->delete();
                $acceptances = DB::table('legal_acceptances')
                    ->where('user_id', $existingTgUser->id)
                    ->get(['legal_document_id', 'accepted_at']);
                foreach ($acceptances as $acceptance) {
                    DB::table('legal_acceptances')->insertOrIgnore([
                        'user_id' => $webUser->id,
                        'legal_document_id' => $acceptance->legal_document_id,
                        'accepted_at' => $acceptance->accepted_at,
                    ]);
                }
                DB::table('legal_acceptances')->where('user_id', $existingTgUser->id)->delete();
                $existingTgUser->delete();
            }

            if (! $linkToken->consume()) {
                return ['status' => 'invalid'];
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
        $emailLine = $linkedUser->email
            ? "• Email: <code>{$this->escapeHtml($linkedUser->email)}</code>\n"
            : '';
        $headline = $outcome['status'] === 'already_linked'
            ? "✅ <b>Tài khoản Telegram đã được liên kết với {$brandName}!</b>"
            : "✅ <b>Liên kết Telegram với {$brandName} thành công!</b>";

        $this->sendMessage(
            $chatId,
            "{$headline}\n\n"
            ."• Thành viên: <b>{$nameEsc}</b>\n"
            .$emailLine
            ."• Mã theo dõi: <code>{$linkedUser->trackingCode()}</code>\n\n"
            .'Từ bây giờ bạn có thể dán trực tiếp link sản phẩm vào đây để nhận link hoàn tiền và nhận thông báo khi đơn về ví!',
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
        if ($user->is_admin || $user->email !== null || $user->google_id !== null) {
            return false;
        }

        if ((int) $user->pending_balance !== 0 || (int) $user->available_balance !== 0) {
            return false;
        }

        if ($user->cashbackOrders()->exists()) {
            return false;
        }

        if ($user->withdrawals()->exists()) {
            return false;
        }

        // Legal acceptances alone are transferred safely during merge; other legal history still blocks.
        if (PrivacyRequest::query()->where('user_id', $user->id)->exists()) {
            return false;
        }

        if ($user->walletTransactions()->exists()) {
            return false;
        }

        return true;
    }

    private function resolveOrCreateUser(
        int $telegramId,
        ?string $telegramUsername,
        string $displayName,
        ?string $referralCode = null,
    ): User {
        $existing = User::query()->where('telegram_id', $telegramId)->first();
        if ($existing !== null) {
            if ($telegramUsername !== null && $existing->telegram_username !== $telegramUsername) {
                $existing->telegram_username = $telegramUsername;
                $existing->save();
            }

            return $existing;
        }

        try {
            $createdUser = User::create([
                'name' => $displayName,
                'email' => null,
                'password' => null,
                'telegram_id' => $telegramId,
                'telegram_username' => $telegramUsername,
            ]);

            if ($createdUser->wasRecentlyCreated) {
                // Terms are only recorded after the customer explicitly consents in the bot or on the website.
                $createdUser->forceFill(['legal_registration_pending' => true])->save();
            }

            if ($referralCode !== null && $createdUser->wasRecentlyCreated && class_exists(ReferralService::class)) {
                try {
                    app(ReferralService::class)->bindOnSignup($createdUser, $referralCode, null, 'telegram');
                } catch (Throwable $exception) {
                    Log::warning('Telegram referral bindOnSignup failed.', [
                        'user_id' => $createdUser->id,
                        'exception_class' => $exception::class,
                    ]);
                }
            }

            return $createdUser;
        } catch (QueryException) {
            /** @var User $concurrent */
            $concurrent = User::query()->where('telegram_id', $telegramId)->firstOrFail();

            return $concurrent;
        }
    }

    private function handleStart(int|string $chatId, User $user): void
    {
        $settings = AppSetting::current();
        $brandName = $this->escapeHtml($settings->brand_name);

        $adminLines = $user->is_admin
            ? "\n\n🛠️ <b>Lệnh Quản trị:</b>\n"
                ."• <code>/thongke</code> — Thống kê nhanh hệ thống\n"
                ."• <code>/duyet</code> — Xem lệnh rút đang chờ duyệt VietQR\n"
                ."• <code>/dongbo [ngày]</code> — Đồng bộ đơn từ AddLiveTag API\n"
                ."• <code>/thitruong &lt;từ khóa&gt;</code> — Phân tích thị trường mua sắm\n"
                ."• <code>/giolive [hot|rising|commission]</code> — Gợi ý giỏ mua sắm trực tiếp\n"
                .'• <code>/bulk &lt;sub2&gt; &lt;nội dung&gt;</code> — Đổi hàng loạt link giữ nguyên bài đăng'
            : '';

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
                ."1. Mở ứng dụng mua sắm → chọn sản phẩm → <b>Chia sẻ</b> → <b>Sao chép đường dẫn</b>.\n"
                ."2. Dán link trực tiếp vào khung chat này.\n"
                ."3. Nhấn nút <b>🛒 Mở Shopee</b> và thanh toán trong cùng phiên.\n\n"
                ."• Mã theo dõi của bạn: <code>{$user->trackingCode()}</code>\n\n"
                ."⚡ <b>Lệnh nhanh:</b>\n"
                ."• <code>/deal [từ khóa]</code> — Săn sản phẩm hoàn tiền cao\n"
                ."• <code>/gia &lt;link/ID&gt;</code> — Xem lịch sử biến động giá 90 ngày\n"
                ."• <code>/menu</code> — Bật bàn phím nút bấm 1 chạm\n"
                ."• <code>/vi</code> — Xem số dư Chờ duyệt & Khả dụng\n"
                ."• <code>/don [mã đơn]</code> — Xem 5 đơn gần nhất hoặc chi tiết 1 đơn\n"
                ."• <code>/rut</code> — Kiểm tra điều kiện & rút tiền (hoặc <code>/rut 50000</code>)\n"
                ."• <code>/lichsu</code> — 5 link vừa đổi gần đây\n"
                .($settings->isReferralEnabled() ? "• <code>/moi</code> — Mời bạn bè cùng nhận hoàn tiền\n" : '')
                ."• <code>/web</code> — Mở Website (tự đăng nhập 10 phút)\n"
                .'• <code>/hotro</code> — Hỗ trợ CSKH / báo thiếu đơn'
                .$adminLines;
        }

        $buttons = [
            [['text' => '💰 Xem ví & đơn hàng', 'url' => $this->appUrl('/wallet')]],
            [['text' => '🌐 Mở Website', 'url' => $this->appUrl()]],
            [
                ['text' => '📱 Bật menu nhanh', 'callback_data' => 'menu:keyboard'],
                ['text' => '💬 Hỗ trợ', 'callback_data' => 'nav:support'],
            ],
        ];

        if (! LegalDocument::hasAccepted($user)) {
            $text .= "\n\n📜 <b>Điều khoản sử dụng &amp; Chính sách bảo mật</b>\n"
                .'Trước khi sử dụng dịch vụ qua Bot, vui lòng đọc kỹ Điều khoản sử dụng và Chính sách bảo mật. '
                .'Nhấn nút bên dưới để xác nhận bạn đã đọc và đồng ý.';
            $buttons[] = [
                ['text' => '📄 Điều khoản sử dụng', 'url' => $this->appUrl('/dieu-khoan-su-dung')],
                ['text' => '🔐 Chính sách bảo mật', 'url' => $this->appUrl('/chinh-sach-bao-mat')],
            ];
            $buttons[] = [
                ['text' => '✅ Tôi đã đọc và đồng ý', 'callback_data' => 'legal:accept'],
            ];
        }

        $this->sendMessage($chatId, $text, $buttons);
    }

    private function handleMyId(int|string $chatId, User $user): void
    {
        $role = $user->is_admin ? 'Quản trị viên (Admin)' : 'Thành viên';
        $username = $user->telegram_username ? '@'.$this->escapeHtml($user->telegram_username) : 'Chưa đặt';

        $this->sendMessage(
            $chatId,
            "🆔 <b>Thông tin định danh Telegram</b>\n\n"
            ."• Telegram ID: <code>{$user->telegram_id}</code>\n"
            ."• Username: {$username}\n"
            ."• Mã hoàn tiền: <code>{$user->trackingCode()}</code>\n"
            ."• Vai trò: <b>{$role}</b>\n\n"
            .'<i>Mẹo cho Admin: dán Telegram ID ở trên vào hồ sơ tài khoản Admin trong trang quản trị Filament để nhận thông báo lệnh rút tiền và dùng lệnh <code>/thongke</code>, <code>/bulk</code>.</i>'
        );
    }

    private function handleHelp(int|string $chatId, User $user): void
    {
        $this->handleStart($chatId, $user);
    }

    private function handleUnknownCommand(int|string $chatId, User $user): void
    {
        $referralHint = AppSetting::current()->isReferralEnabled() ? ', <code>/moi</code>' : '';
        $adminHint = $user->is_admin ? ', <code>/thongke</code>, <code>/bulk</code>' : '';

        $this->sendMessage(
            $chatId,
            "❓ Không nhận diện được lệnh này.\n\n"
            ."Các lệnh hỗ trợ: <code>/start</code>, <code>/vi</code>, <code>/don</code>, <code>/rut</code>{$referralHint}, <code>/web</code>{$adminHint}.\n"
            .'Hoặc dán trực tiếp link sản phẩm vào đây để đổi link hoàn tiền!'
        );
    }

    private function handleInvite(int|string $chatId, User $user): void
    {
        $settings = AppSetting::current();
        if (! $settings->isReferralEnabled()) {
            $this->sendMessage(
                $chatId,
                "ℹ️ <b>Chương trình mời bạn bè hiện chưa mở.</b>\n\nBạn vẫn có thể dán trực tiếp link sản phẩm vào đây để đổi link nhận hoàn tiền miễn phí nhé!"
            );

            return;
        }

        if (trim((string) ($user->referral_code ?? '')) === '') {
            $user->forceFill(['referral_code' => User::generateReferralCode()])->save();
        }

        $code = (string) $user->referral_code;
        $webShortLink = $this->appUrl('/r/'.$code);
        $botUsername = $settings->effectiveTelegramBotUsername();
        $telegramDeepLink = $botUsername !== null ? "https://t.me/{$botUsername}?start=ref_{$code}" : null;

        $totalInvited = Referral::query()
            ->where('referrer_id', $user->id)
            ->count();

        $qualifiedCount = Referral::query()
            ->where('referrer_id', $user->id)
            ->where('status', Referral::STATUS_QUALIFIED)
            ->count();

        $commissionStats = ReferralCommission::query()
            ->toBase()
            ->where('referrer_id', $user->id)
            ->selectRaw(
                'COALESCE(SUM(CASE WHEN status IN (?, ?) THEN commission_vnd ELSE 0 END), 0) as pending_holding_vnd',
                [ReferralCommission::STATUS_PENDING, ReferralCommission::STATUS_HOLDING],
            )
            ->selectRaw(
                'COALESCE(SUM(CASE WHEN status = ? THEN commission_vnd ELSE 0 END), 0) as available_vnd',
                [ReferralCommission::STATUS_AVAILABLE],
            )
            ->first();

        $pendingHoldingVnd = (int) ($commissionStats->pending_holding_vnd ?? 0);
        $availableVnd = (int) ($commissionStats->available_vnd ?? 0);
        $tierLabel = ReferralCommission::tierLabelFor((string) ($user->referral_tier ?: ReferralCommission::TIER_BRONZE));

        $lines = [
            "🤝 <b>Mời bạn bè — Nhận hoa hồng giới thiệu</b>\n",
            "• Mã giới thiệu của bạn: <code>{$this->escapeHtml($code)}</code>",
            "• Link chia sẻ Web: <code>{$this->escapeHtml($webShortLink)}</code>",
        ];

        if ($telegramDeepLink !== null) {
            $lines[] = "• Link mời qua Telegram: <code>{$this->escapeHtml($telegramDeepLink)}</code>";
        }

        $lines[] = "\n📊 <b>Thống kê nhanh:</b>";
        $lines[] = "• Hạng cộng tác viên: <b>{$this->escapeHtml($tierLabel)}</b>";
        $lines[] = "• Bạn bè đã mời: <b>{$totalInvited}</b> (Đủ điều kiện: <b>{$qualifiedCount}</b>)";
        $lines[] = "• Hoa hồng đã cộng ví: <b>{$this->formatVnd($availableVnd)}</b>";
        $lines[] = "• Hoa hồng chờ duyệt / tạm giữ: <b>{$this->formatVnd($pendingHoldingVnd)}</b>";
        $lines[] = "\n💡 <i>Gửi link trên cho bạn bè — khi bạn bè đăng ký và mua sắm online hoàn tiền hợp lệ, hoa hồng sẽ tự động ghi nhận cho bạn!</i>";

        $buttons = [
            [['text' => '🤝 Mở trang Mời bạn bè', 'url' => $this->appUrl('/moi-ban')]],
        ];

        if ($telegramDeepLink !== null) {
            $shareText = "Mua sắm online nhận hoàn tiền tự động cùng {$settings->brand_name}!";
            $buttons[] = [[
                'text' => '📤 Chia sẻ ngay trên Telegram',
                'url' => 'https://t.me/share/url?url='.rawurlencode($telegramDeepLink).'&text='.rawurlencode($shareText),
            ]];
        }

        $this->sendMessage($chatId, implode("\n", $lines), $buttons);
    }

    private function handleCheckin(int|string $chatId, User $user): void
    {
        $settings = AppSetting::current();
        if (! $settings->isMissionsEnabled()) {
            $this->sendMessage(
                $chatId,
                "ℹ️ <b>Tính năng điểm danh hiện không còn áp dụng.</b>\n\nBạn hãy dán trực tiếp link sản phẩm vào đây để nhận hoàn tiền cho đơn hàng của mình nhé!"
            );

            return;
        }

        $checkinService = app(CheckinMissionService::class);

        try {
            $result = $checkinService->performCheckin($user, 'telegram');
        } catch (RuntimeException $exception) {
            $state = $checkinService->getCheckinState($user);

            if ($state['checked_in_today']) {
                $todayCheckin = $state['today_checkin'];
                $rewardTag = $todayCheckin !== null && (int) $todayCheckin->reward_vnd > 0
                    ? ' (+'.$this->formatVnd((int) $todayCheckin->reward_vnd).')'
                    : '';

                $this->sendMessage(
                    $chatId,
                    "✅ <b>Bạn đã điểm danh hôm nay rồi!</b>\n\n"
                    ."• Chuỗi hiện tại: <b>Ngày {$state['current_streak']}/7</b>{$rewardTag}\n"
                    ."• Ngày mai sẽ là mốc <b>Ngày {$state['next_streak_day']}/7</b> — nhớ quay lại giữ chuỗi nhé!",
                    [
                        [['text' => '🎯 Xem điểm danh & Nhiệm vụ', 'url' => $this->appUrl('/nhiem-vu')]],
                    ],
                );

                return;
            }

            $this->sendMessage(
                $chatId,
                "⚠️ <b>Chưa thể điểm danh lúc này</b>\n\n".$this->escapeHtml($exception->getMessage()),
            );

            return;
        }

        $lines = [
            "🎉 <b>Điểm danh thành công — Chuỗi ngày {$result['streak_day']}/7!</b>\n",
        ];

        if ($result['reward_vnd'] > 0) {
            $lines[] = "• Thưởng tiền mặt: <b>+{$this->formatVnd($result['reward_vnd'])}</b> (đã cộng ví Khả dụng)";
        } elseif ($result['budget_fallback_used']) {
            $lines[] = '• Quỹ thưởng tiền mặt hôm nay đã đầy — bạn được tặng <b>Vé tăng +3% hoàn tiền (hiệu lực 24 giờ)</b> thay thế!';
        }

        if ($result['milestone_boost_percent'] > 0) {
            $lines[] = "• Quà mốc ngày {$result['streak_day']}: <b>Vé tăng +{$result['milestone_boost_percent']}% hoàn tiền (hiệu lực 24 giờ)</b>";
        }

        $nextDay = ($result['streak_day'] % 7) + 1;
        $lines[] = "\n📅 Quay lại vào ngày mai để nhận mốc <b>Ngày {$nextDay}/7</b> nhé!";

        $this->sendMessage($chatId, implode("\n", $lines), [
            [['text' => '🎯 Xem điểm danh & Nhiệm vụ', 'url' => $this->appUrl('/nhiem-vu')]],
            [['text' => '💰 Xem ví của bạn', 'url' => $this->appUrl('/wallet')]],
        ]);
    }

    private function handleWallet(int|string $chatId, User $user): void
    {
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
            ."{$tierLine}\n"
            ."• Mã theo dõi: <code>{$user->trackingCode()}</code>\n\n"
            .$statusLine;

        $this->sendMessage($chatId, $text, [
            [['text' => '💰 Xem ví & Rút tiền', 'url' => $this->appUrl('/wallet')]],
            [
                ['text' => '📦 Đơn hàng', 'callback_data' => 'nav:orders'],
                ['text' => '🔄 Làm mới', 'callback_data' => 'nav:wallet'],
            ],
        ]);
    }

    private function handleOrders(int|string $chatId, User $user, string $args = ''): void
    {
        $orderId = trim($args);
        if ($orderId !== '') {
            $this->handleOrderDetail($chatId, $user, $orderId);

            return;
        }

        $settings = AppSetting::current();
        $orders = CashbackOrder::query()
            ->where('user_id', $user->id)
            ->orderByDesc('ordered_at')
            ->orderByDesc('id')
            ->limit(5)
            ->get();

        $reconciledAt = $settings->last_reconciled_at !== null
            ? $settings->last_reconciled_at->copy()->timezone(config('app.timezone', 'UTC'))->format('H:i d/m/Y')
            : 'Chưa có kỳ đối soát';

        if ($orders->isEmpty()) {
            $this->sendMessage(
                $chatId,
                "📦 <b>Đơn hàng hoàn tiền gần đây</b>\n\n"
                ."Bạn chưa có đơn hàng hoàn tiền nào được ghi nhận.\n"
                ."• Mã theo dõi của bạn: <code>{$user->trackingCode()}</code>\n"
                ."• Cập nhật đối soát lúc: <i>{$this->escapeHtml($reconciledAt)}</i>\n\n"
                .'Hãy dán link sản phẩm vào đây và đặt hàng qua nút <b>🛒 Mở Shopee</b> nhé!',
                [
                    [['text' => '📦 Xem trang Đơn hàng', 'url' => $this->appUrl('/orders')]],
                ]
            );

            return;
        }

        $lines = ["📦 <b>5 đơn hàng hoàn tiền gần nhất</b>\n"];

        foreach ($orders as $order) {
            $emoji = $this->payoutStatusEmoji($order->payout_status);
            $label = $this->escapeHtml($order->payoutStatusLabel());
            $itemTitle = trim((string) ($order->item_name ?? ''));
            if ($itemTitle === '') {
                $itemTitle = $order->item_id ? "Sản phẩm #{$order->item_id}" : "Đơn #{$order->order_id}";
            }
            if (mb_strlen($itemTitle) > 60) {
                $itemTitle = mb_substr($itemTitle, 0, 57).'...';
            }

            $itemEsc = $this->escapeHtml($itemTitle);
            $orderIdEsc = $this->escapeHtml($order->order_id);
            $cashbackFmt = $this->formatVnd((int) $order->cashback_amount_vnd);
            $clawbackTag = $order->has_clawback ? ' ⚠️ <i>Truy thu</i>' : '';

            $lines[] = "{$emoji} <b>{$label}</b> — <b>{$cashbackFmt}</b>{$clawbackTag}\n"
                ."   {$itemEsc}\n"
                ."   Mã đơn: <code>{$orderIdEsc}</code>";
        }

        $lines[] = "\n🕒 Cập nhật đối soát lúc: <i>{$this->escapeHtml($reconciledAt)}</i>";
        $lines[] = '💡 Gõ <code>/don &lt;mã đơn&gt;</code> để xem chi tiết một đơn.';

        $this->sendMessage($chatId, implode("\n", $lines), [
            [['text' => '📦 Xem tất cả đơn hàng', 'url' => $this->appUrl('/orders')]],
        ]);
    }

    private function handleOrderDetail(int|string $chatId, User $user, string $orderId): void
    {
        $orderId = trim($orderId);
        if ($orderId === '' || mb_strlen($orderId) > 64) {
            $this->sendOrderNotFound($chatId, $orderId);

            return;
        }

        /** @var Collection<int, CashbackOrder>|null $group */
        $group = $this->orderHistory->items($user, [$orderId], true)->get($orderId);
        if (! $group instanceof Collection || $group->isEmpty()) {
            $this->sendOrderNotFound($chatId, $orderId);

            return;
        }

        $orderIdEsc = $this->escapeHtml($orderId);
        $lines = [
            "📦 <b>Chi tiết đơn hàng</b> <code>#{$orderIdEsc}</code>",
            $group->count().' sản phẩm',
        ];
        $eventEntries = [];
        $lastSyncedAt = null;

        foreach ($group->take(10) as $item) {
            array_push($lines, ...$this->orderDetailItemLines($item));
            foreach (is_array($item->buyer_events ?? null) ? $item->buyer_events : [] as $event) {
                if (is_array($event)) {
                    $eventEntries[] = ['item' => $this->orderDetailItemLabel($item), 'event' => $event];
                }
            }
            if ($item->last_synced_at !== null && ($lastSyncedAt === null || $item->last_synced_at->greaterThan($lastSyncedAt))) {
                $lastSyncedAt = $item->last_synced_at;
            }
        }

        if ($group->count() > 10) {
            $lines[] = '… và '.($group->count() - 10).' sản phẩm khác (xem đầy đủ trên web).';
        }

        if ($eventEntries !== []) {
            usort($eventEntries, static fn (array $a, array $b): int => strcmp(
                (string) ($a['event']['occurred_at'] ?? ''),
                (string) ($b['event']['occurred_at'] ?? ''),
            ));
            $lines[] = '';
            $lines[] = '🕒 <b>Lịch sử cập nhật gần nhất</b>';
            foreach (array_slice($eventEntries, -5) as $entry) {
                $line = $this->orderDetailEventLine($entry['event'], $entry['item']);
                if ($line !== null) {
                    $lines[] = $line;
                }
            }
            if (count($eventEntries) > 5) {
                $lines[] = '… và '.(count($eventEntries) - 5).' cập nhật khác (xem đầy đủ trên web).';
            }
        }

        if ($lastSyncedAt !== null) {
            $lines[] = '';
            $lines[] = '🔄 Đồng bộ gần nhất: <i>'.$this->escapeHtml($lastSyncedAt->copy()->timezone('Asia/Ho_Chi_Minh')->format('H:i d/m/Y')).'</i>';
        }

        $this->sendMessage($chatId, implode("\n", $lines), [
            [['text' => '🌐 Mở chi tiết trên Web', 'url' => $this->appUrl('/orders/detail?order_id='.rawurlencode($orderId))]],
            [['text' => '📦 Xem tất cả đơn hàng', 'url' => $this->appUrl('/orders')]],
        ]);
    }

    private function sendOrderNotFound(int|string $chatId, string $orderId): void
    {
        $id = mb_substr(trim($orderId), 0, 64);
        $text = "❌ <b>Không tìm thấy đơn hàng</b>\n\n";
        $text .= $id !== ''
            ? 'Mã đơn <code>'.$this->escapeHtml($id).'</code> không thuộc tài khoản của bạn hoặc chưa được đồng bộ.'
            : 'Vui lòng nhập mã đơn hàng cần xem.';

        $this->sendMessage($chatId, $text, [
            [['text' => '📦 Xem đơn hàng của tôi', 'url' => $this->appUrl('/orders')]],
        ]);
    }

    /**
     * @return list<string>
     */
    private function orderDetailItemLines(CashbackOrder $item): array
    {
        $lines = ['', '• <b>'.$this->escapeHtml($this->orderDetailItemLabel($item)).'</b>'];

        $shopeeLabel = filled($item->shopee_status) ? $item->shopeeStatusLabel() : null;
        $itemStatus = $item->itemStatusLabel();
        $statusParts = ['Hoàn tiền: '.$this->escapeHtml($item->payoutStatusLabel())];
        if ($shopeeLabel !== null) {
            $statusParts[] = 'Sàn: '.$this->escapeHtml($shopeeLabel);
        }
        if ($itemStatus !== null && ($shopeeLabel === null || mb_strtolower($itemStatus) !== mb_strtolower($shopeeLabel))) {
            $statusParts[] = 'Sản phẩm: '.$this->escapeHtml($itemStatus);
        }
        $lines[] = '  '.implode(' · ', $statusParts);

        $qty = max(1, (int) ($item->quantity ?? 1));
        $lines[] = '  SL: '.$qty
            .' · Giá trị: '.$this->formatVnd((int) $item->order_amount_vnd)
            .' · Hoàn tiền: <b>'.$this->formatVnd((int) $item->cashback_amount_vnd).'</b>';

        $boost = max(0, (int) ($item->boost_amount_vnd ?? 0));
        if ($boost > 0) {
            $source = $item->boostSourceLabel();
            $lines[] = '  Thưởng thêm: <b>+'.$this->formatVnd($boost).'</b>'
                .($source !== null ? ' ('.$this->escapeHtml($source).')' : '');
        }

        $remaining = (int) ($item->remaining ?? 0);
        if ($remaining > 0 && in_array($item->payout_status, ['pending', 'ready'], true)) {
            $lines[] = '  Còn chờ: '.$this->formatVnd($remaining);
        }

        $unlocked = (int) $item->unlocked_amount_vnd;
        if ($unlocked > 0) {
            $lines[] = '  Đã cộng ví: '.$this->formatVnd($unlocked);
        }

        $showInvalidReason = filled($item->invalid_reason)
            && (in_array($item->payout_status, ['cancelled', 'clawback'], true) || in_array($item->shopeeStatusCode(), ['cancelled', 'invalid'], true));
        if ($showInvalidReason) {
            $lines[] = '  Lý do: '.$this->escapeHtml((string) $item->invalid_reason);
        }

        $timeParts = [];
        if ($item->ordered_at !== null) {
            $timeParts[] = 'Đặt: '.$item->ordered_at->copy()->timezone('Asia/Ho_Chi_Minh')->format('H:i d/m/Y');
        }
        if ($item->completed_at !== null) {
            $timeParts[] = 'Hoàn thành: '.$item->completed_at->copy()->timezone('Asia/Ho_Chi_Minh')->format('H:i d/m/Y');
        }
        if ($item->unlocked_at !== null) {
            $timeParts[] = 'Cộng ví: '.$item->unlocked_at->copy()->timezone('Asia/Ho_Chi_Minh')->format('H:i d/m/Y');
        }
        if ($timeParts !== []) {
            $lines[] = '  '.implode(' · ', $timeParts);
        }

        return $lines;
    }

    private function orderDetailItemLabel(CashbackOrder $item): string
    {
        $name = trim((string) ($item->item_name ?? ''));
        if ($name === '') {
            $name = $item->item_id ? 'Sản phẩm #'.$item->item_id : 'Sản phẩm';
        }
        if (mb_strlen($name) > 80) {
            $name = mb_substr($name, 0, 77).'...';
        }

        return $name;
    }

    /**
     * @param  array<string, mixed>  $event
     */
    private function orderDetailEventLine(array $event, string $itemLabel): ?string
    {
        $label = trim((string) ($event['label'] ?? ''));
        if ($label === '') {
            $label = 'Cập nhật đơn hàng';
        }

        $parts = [];
        $fromShopee = (string) ($event['from_shopee_status_label'] ?? '');
        $toShopee = (string) ($event['to_shopee_status_label'] ?? '');
        if ($toShopee !== '') {
            $transition = $fromShopee !== '' && $fromShopee !== $toShopee
                ? $fromShopee.' → '.$toShopee
                : $toShopee;
            $parts[] = 'Sàn: '.$this->escapeHtml($transition);
        }

        $fromItem = (string) ($event['from_item_status_label'] ?? '');
        $toItem = (string) ($event['to_item_status_label'] ?? '');
        if ($toItem !== '' && $toItem !== $toShopee) {
            $transition = $fromItem !== '' && $fromItem !== $toItem
                ? $fromItem.' → '.$toItem
                : $toItem;
            $parts[] = 'Sản phẩm: '.$this->escapeHtml($transition);
        }

        $fromPayout = (string) ($event['from_payout_status_label'] ?? '');
        $toPayout = (string) ($event['to_payout_status_label'] ?? '');
        if ($toPayout !== '' && $fromPayout !== '' && $fromPayout !== $toPayout) {
            $parts[] = 'Hoàn tiền: '.$this->escapeHtml($fromPayout).' → '.$this->escapeHtml($toPayout);
        }

        $delta = (int) ($event['cashback_delta_vnd'] ?? 0);
        if ($delta !== 0) {
            $parts[] = ($delta > 0 ? '+' : '−').$this->formatVnd(abs($delta));
        }

        $time = ! empty($event['occurred_at'])
            ? Carbon::parse((string) $event['occurred_at'])->timezone('Asia/Ho_Chi_Minh')->format('H:i d/m/Y')
            : null;

        $line = '• '.($time !== null ? '<i>'.$this->escapeHtml($time).'</i> · ' : '')
            .'<b>'.$this->escapeHtml($label).'</b> · '.$this->escapeHtml($itemLabel);

        return $parts !== [] ? $line.' · '.implode(' · ', $parts) : $line;
    }

    private function handleWithdraw(int|string $chatId, User $user, string $args = ''): void
    {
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
        $keyboard = [
            ['💰 Ví tiền', '🔥 Săn deal'],
            ['📦 Đơn hàng', '💸 Rút tiền'],
            ['🔗 Link gần đây', '🌐 Mở Web'],
            ['💬 Hỗ trợ'],
        ];

        if ($user->is_admin) {
            $keyboard[] = ['📊 Thống kê', '🏦 Duyệt rút'];
            $keyboard[] = ['🔄 Đồng bộ đơn'];
        }

        $this->sendReplyKeyboardMessage(
            $chatId,
            "📱 <b>Đã bật bàn phím thao tác nhanh!</b>\n"
            .'Bạn chỉ cần dán link sản phẩm vào khung chat hoặc chạm các nút menu bên dưới.',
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
                "🔗 <b>Link mua sắm vừa đổi gần đây</b>\n\n"
                .'Bạn chưa đổi link sản phẩm nào. Hãy dán 1 link mua sắm vào đây để bắt đầu tích lũy hoàn tiền nhé!'
            );

            return;
        }

        $countries = config('shopee.countries', []);
        $lines = ["🔗 <b>5 sản phẩm bạn vừa đổi link gần đây</b>\n"];
        $buttons = [];

        foreach ($links as $idx => $link) {
            $num = $idx + 1;
            $time = $link->created_at?->copy()->timezone(config('app.timezone', 'Asia/Ho_Chi_Minh'))->format('H:i d/m') ?? '';
            $countryLabel = $countries[$link->country]['label'] ?? 'Việt Nam';
            $rawName = trim((string) ($link->product_name ?? ''));
            $hasRealName = $rawName !== '';

            $displayName = $hasRealName
                ? (mb_strlen($rawName) > 65 ? mb_substr($rawName, 0, 62).'...' : $rawName)
                : "Sản phẩm ({$countryLabel})";

            $priceChunk = $link->product_price_vnd
                ? ' · ₫'.number_format((int) $link->product_price_vnd, 0, ',', '.')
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

        $this->sendMessage($chatId, implode("\n\n", $lines), $buttons);
    }

    private function handleSupport(int|string $chatId, User $user): void
    {
        $settings = AppSetting::current();
        $reconciledAt = $settings->last_reconciled_at !== null
            ? $settings->last_reconciled_at->copy()->timezone(config('app.timezone', 'UTC'))->format('H:i d/m/Y')
            : 'Chưa có kỳ đối soát';

        $text = "💬 <b>Hỗ trợ CSKH &amp; Báo thiếu đơn</b>\n\n"
            ."• Mã thành viên của bạn: <code>{$user->trackingCode()}</code>\n"
            ."• Telegram ID: <code>{$user->telegram_id}</code>\n"
            ."• Kỳ đối soát gần nhất: <i>{$this->escapeHtml($reconciledAt)}</i>\n\n"
            ."📌 Nếu đơn đã đặt qua link hoàn tiền nhưng sau kỳ đối soát vẫn chưa lên, hãy gửi kèm <b>Mã thành viên</b> <code>{$user->trackingCode()}</code> + <b>Mã đơn hàng</b> cho CSKH để kiểm tra ngay.\n"
            .$this->buildSupportHint($settings);

        $this->sendMessage($chatId, $text, $this->supportOrWalletKeyboard($settings));
    }

    private function handleAdminPendingWithdrawals(int|string $chatId, User $user): void
    {
        if (! $user->is_admin) {
            $this->sendMessage($chatId, '⛔ Lệnh <code>/duyet</code> chỉ dành cho Quản trị viên.');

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

        if ($chatType !== 'private' || $chatId === null || ! is_array($from) || empty($from['id']) || ! empty($from['is_bot'])) {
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

        if ($data === 'menu:keyboard') {
            $this->answerCallbackQuery($callbackId, 'Đã bật bàn phím nhanh');
            $this->handleReplyMenu($chatId, $user);

            return;
        }

        if ($data === 'legal:accept') {
            $accepted = DB::transaction(function () use ($user): bool {
                $locked = User::query()->whereKey($user->id)->lockForUpdate()->first();
                if ($locked === null) {
                    return false;
                }
                LegalDocument::recordAcceptance($locked, LegalDocument::current('terms')->id);
                if ($locked->legal_registration_pending) {
                    $locked->forceFill(['legal_registration_pending' => false])->save();
                }

                return true;
            });
            $this->answerCallbackQuery($callbackId, $accepted ? 'Đã ghi nhận chấp thuận' : 'Không tìm thấy tài khoản');
            if ($accepted) {
                $this->sendMessage($chatId, "✅ <b>Cảm ơn bạn!</b>\nChúng tôi đã ghi nhận bạn đồng ý với Điều khoản sử dụng và đã đọc Chính sách bảo mật.");
            }

            return;
        }

        if ($data === 'nav:wallet') {
            $this->answerCallbackQuery($callbackId, 'Đang tải ví...');
            $this->handleWallet($chatId, $user);

            return;
        }

        if ($data === 'nav:orders') {
            $this->answerCallbackQuery($callbackId, 'Đang tải đơn hàng...');
            $this->handleOrders($chatId, $user);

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
            $this->answerCallbackQuery($callbackId);
            $this->handleWithdraw($chatId, $user);

            return;
        }

        if (preg_match('/^price:(\d{5,20})$/', $data, $m)) {
            $this->answerCallbackQuery($callbackId, 'Đang tải lịch sử giá 90 ngày...');
            $this->sendPriceHistoryReport($chatId, $user, $m[1]);

            return;
        }

        if (preg_match('/^deal:convert:(\d+):(\d+)$/', $data, $m)) {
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
            if (! $user->is_admin) {
                $this->answerCallbackQuery($callbackId, 'Chỉ dành cho Quản trị viên', true);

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
        try {
            $result = $this->shopeeService->convertForUser(
                input: $rawText,
                user: $user,
                source: ConvertedLink::SOURCE_TELEGRAM,
            );
        } catch (ShopeeLinkException $e) {
            $this->sendMessage(
                $chatId,
                "⚠️ <b>Không thể đổi link mua sắm này</b>\n\n"
                .$this->escapeHtml($e->getMessage())."\n\n"
                .'Mẹo: Mở trang sản phẩm trên ứng dụng mua sắm → <b>Chia sẻ</b> → <b>Sao chép đường dẫn</b> rồi dán lại vào đây.'
            );

            return;
        }

        $countries = config('shopee.countries', []);
        $countryLabel = $countries[$result['country'] ?? 'vn']['label'] ?? 'Việt Nam';
        $productName = trim((string) ($result['product_name'] ?? ''));
        $displayTitle = $productName !== ''
            ? $productName
            : "Sản phẩm ({$countryLabel})";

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
            $priceLine = '💵 Giá bán: <b>₫'.number_format((int) $result['product_price_vnd'], 0, ',', '.').'</b>';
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
        $text = "✅ <b>Link hoàn tiền mua sắm đã sẵn sàng!</b>\n\n"
            .implode("\n", $detailLines)."\n\n"
            .'💡 <i>Lưu ý: Bấm nút bên dưới để mở Shopee và đặt hàng ngay trong cùng phiên mua sắm để đơn được ghi nhận hoàn tiền chính xác.</i>';

        $buttons = [
            [['text' => '🛒 Mở Shopee', 'url' => $result['affiliate_link']]],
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

        $productImage = trim((string) ($result['product_image'] ?? ''));
        if ($productImage !== '' && filter_var($productImage, FILTER_VALIDATE_URL)) {
            $photoRes = $this->sendPhoto($chatId, $productImage, $text, $buttons);
            if (! empty($photoRes['ok'])) {
                return;
            }
        }

        $this->sendMessage($chatId, $text, $buttons);
    }

    private function handleDeals(int|string $chatId, User $user, string $args): void
    {
        $settings = AppSetting::current();
        if (! $settings->isShopeeDataApiConfigured() && ! app(ShopeePortalApiClient::class)->available($settings)) {
            $this->sendMessage(
                $chatId,
                "⚠️ <b>Tính năng Săn deal chưa sẵn sàng</b>\n\nAdmin chưa cấu hình nguồn dữ liệu Shopee."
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
            Log::warning('Telegram deals lookup failed.', ['error' => (string) ($feed['error'] ?? '')]);
            $this->sendMessage($chatId, '⚠️ <b>Không tải được danh sách deal.</b> Vui lòng thử lại sau ít phút.');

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
            : '🔥 <b>Top sản phẩm hoàn tiền cao</b>';
        $lines = [$header."\n"];
        $buttons = [];
        $buttonRow = [];

        foreach (array_slice($feed['items'], 0, 5) as $idx => $item) {
            $num = $idx + 1;
            $name = trim((string) ($item['name'] ?? 'Sản phẩm'));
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
                $meta[] = '₫'.number_format($price, 0, ',', '.');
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
            ? $this->appUrl('/san-deal?tab=products&q='.rawurlencode($keyword))
            : $this->appUrl('/san-deal');
        $buttons[] = [['text' => '🌐 Xem thêm trên Săn deal Web', 'url' => $dealsUrl]];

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
                ."Cú pháp: <code>/gia &lt;link mua sắm hoặc item_id&gt;</code>\n"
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
            $this->sendMessage($chatId, '⚠️ Hệ thống chưa cấu hình AddLiveTag API Key để tra cứu lịch sử giá.');

            return;
        }

        $type = $user->is_admin ? 'both' : 'price';
        $res = $this->addLiveTag->getPriceCommissionHistory($itemId, $type, 90, changesOnly: true, settings: $settings);

        if (! $res['ok']) {
            Log::warning('Telegram price history lookup failed.', [
                'item_id' => $itemId,
                'error' => (string) ($res['error'] ?? ''),
            ]);
            $this->sendMessage($chatId, '⚠️ <b>Không tải được lịch sử giá.</b> Vui lòng thử lại sau ít phút.');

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
        if (! $user->is_admin) {
            $this->sendMessage($chatId, '⛔ Lệnh <code>/dongbo</code> chỉ dành cho Quản trị viên.');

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
        if (! $user->is_admin) {
            $this->sendMessage($chatId, '⛔ Lệnh <code>/thitruong</code> chỉ dành cho Quản trị viên.');

            return;
        }

        $q = trim($args);
        if ($q === '') {
            $this->sendMessage($chatId, "🔍 <b>Phân tích thị trường mua sắm (Admin)</b>\nCú pháp: <code>/thitruong &lt;từ khóa&gt;</code>\nVí dụ: <code>/thitruong kem chống nắng</code>");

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
            [['text' => '🛠️ Mở Công cụ Shopee', 'url' => $this->appUrl('/admin/addlivetag-tools')]],
        ]);
    }

    private function handleAdminLiveCartCommand(int|string $chatId, User $user, string $args): void
    {
        if (! $user->is_admin) {
            $this->sendMessage($chatId, '⛔ Lệnh <code>/giolive</code> chỉ dành cho Quản trị viên.');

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
            "🎥 <b>Gợi ý giỏ mua sắm trực tiếp — {$modeLabel}</b>".($keyword !== '' ? " ({$this->escapeHtml($keyword)})" : ''),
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
            "🛍️ <b>Hãy gửi link sản phẩm cho mình nhé!</b>\n\n"
            ."Cách lấy link nhanh trên ứng dụng mua sắm:\n"
            ."1. Mở sản phẩm bạn muốn mua\n"
            ."2. Nhấn nút <b>Chia sẻ</b> → chọn <b>Sao chép đường dẫn</b>\n"
            ."3. Dán thẳng vào khung chat này\n\n"
            .'Hoặc dùng các lệnh: <code>/vi</code> · <code>/don</code> · <code>/rut</code> · <code>/web</code>'
        );
    }

    private function handleAdminStats(int|string $chatId, User $user): void
    {
        if (! $user->is_admin) {
            $this->sendMessage($chatId, '⛔ Lệnh <code>/thongke</code> chỉ dành cho Quản trị viên.');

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
            ."• Hoa hồng ròng đối tác: <b>{$this->formatVnd($monthCommission)}</b>\n"
            ."• Hoàn tiền cho khách: <b>{$this->formatVnd($monthCashback)}</b>\n"
            ."• Lãi ròng ước tính: <b>{$this->formatVnd($monthNetProfit)}</b>\n\n"
            ."🏦 <b>Lệnh rút chờ duyệt:</b> <b>{$pendingWithdrawCount}</b> lệnh · <b>{$this->formatVnd($pendingWithdrawAmount)}</b>\n"
            ."🚨 <b>Cảnh báo Clawback:</b> <b>{$clawbackCount}</b> đơn";

        $this->sendMessage($chatId, $text, [
            [['text' => '🛠️ Mở trang Quản trị', 'url' => $this->appUrl('/admin')]],
        ]);
    }

    private function handleAdminBulkCommand(int|string $chatId, User $user, string $args): void
    {
        if (! $user->is_admin) {
            $this->sendMessage($chatId, '⛔ Lệnh <code>/bulk</code> chỉ dành cho Quản trị viên.');

            return;
        }

        if ($args === '') {
            $this->sendMessage(
                $chatId,
                "📝 <b>Hướng dẫn dùng /bulk (Admin)</b>\n\n"
                ."Cú pháp: <code>/bulk &lt;sub2&gt; &lt;nội dung bài đăng chứa link mua sắm&gt;</code>\n"
                ."Ví dụ:\n"
                ."<code>/bulk flashsale Deal hot hôm nay:\nhttps://shopee.vn/product/123/456</code>\n\n"
                .'Hoặc bạn có thể dán thẳng bài đăng chứa từ 2 link mua sắm trở lên, Bot sẽ tự đổi toàn bộ link và giữ nguyên nội dung.'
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
                "⚠️ Không tìm thấy link sản phẩm hợp lệ nào để chuyển đổi.{$detail}"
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

        if (! ($eligibility['has_bank_info'] ?? true)) {
            return '🏦 Bạn chưa cập nhật tài khoản ngân hàng nhận tiền. Vào trang Hồ sơ để thêm trước khi rút.';
        }

        if ($eligibility['bank_in_cooldown'] ?? false) {
            return '⏳ Tài khoản nhận tiền vừa thay đổi và đang tạm khóa rút tiền theo thời hạn bảo mật.';
        }

        if (! ($eligibility['has_verification_method'] ?? true)) {
            return 'Vui lòng liên kết Google hoặc Telegram trong phần Tài khoản trên website trước khi rút tiền.';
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

    private function payoutStatusEmoji(string $status): string
    {
        return match ($status) {
            CashbackOrder::PAYOUT_PENDING => '🟡',
            CashbackOrder::PAYOUT_READY => '🔵',
            CashbackOrder::PAYOUT_UNLOCKED => '🟢',
            CashbackOrder::PAYOUT_CANCELLED => '⚪',
            CashbackOrder::PAYOUT_CLAWBACK => '🔴',
            default => '▫️',
        };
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

    private function formatVnd(int $amount): string
    {
        return number_format($amount, 0, ',', '.').'đ';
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
