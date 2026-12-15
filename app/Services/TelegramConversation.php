<?php

namespace App\Services;

use App\Models\AppSetting;
use App\Models\LegalDocument;
use App\Models\User;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class TelegramConversation
{
    public function available(): bool
    {
        return TelegramRuntime::enabled('mini_app_enabled')
            && str_starts_with((string) config('app.url'), 'https://');
    }

    public function show(TelegramBotService $bot, int|string $chatId, User $user, string $screen = 'home'): void
    {
        $this->locked($chatId, function () use ($bot, $chatId, $user, $screen): void {
            $state = $this->state($user);
            $this->render($bot, $chatId, $user, $state, $screen);
        });
    }

    public function callback(TelegramBotService $bot, int|string $chatId, User $user, string $callbackId, int $messageId, string $version, string $screen): void
    {
        $this->locked($chatId, function () use ($bot, $chatId, $user, $callbackId, $messageId, $version, $screen): void {
            $state = $this->state($user);
            if ($state === null || (int) $state->message_id !== $messageId
                || ! hash_equals($state->version, $version) || $state->expires_at <= now()->toDateTimeString()) {
                $bot->answerCallbackQuery($callbackId, 'Menu đã hết hạn. Gõ /menu để mở lại.');

                return;
            }

            if (str_starts_with($screen, 'run_')) {
                $action = substr($screen, 4);
                if ($state->screen !== $action || ! LegalDocument::hasAccepted($user)) {
                    $bot->answerCallbackQuery($callbackId, 'Menu đã thay đổi. Vui lòng mở lại.');

                    return;
                }
                // Invalidate the action before dispatch. A duplicate/stale tap
                // cannot repeat side effects even after a worker restart.
                DB::table('telegram_conversations')->where('telegram_id', $user->telegram_id)->where('version', $version)->update(['version' => bin2hex(random_bytes(8)), 'updated_at' => now()]);
                $bot->answerCallbackQuery($callbackId);
                $bot->runMenuAction($chatId, $user, $action);
                $this->render($bot, $chatId, $user->fresh(), $this->state($user), $action);

                return;
            }

            if ($screen === 'accept') {
                if ($state->screen !== 'onboarding' || (int) $state->terms_document_id !== LegalDocument::current('terms')->id) {
                    $bot->answerCallbackQuery($callbackId, 'Điều khoản đã cập nhật. Vui lòng đọc lại.');
                    $this->render($bot, $chatId, $user, $state, 'onboarding');

                    return;
                }
                DB::transaction(function () use ($user, $state): void {
                    $current = User::query()->whereKey($user->id)->where('telegram_id', $user->telegram_id)->lockForUpdate()->firstOrFail();
                    LegalDocument::recordAcceptance($current, (int) $state->terms_document_id);
                    if ($current->legal_registration_pending) {
                        $current->forceFill(['legal_registration_pending' => false])->save();
                    }
                });
                $screen = 'home';
            }

            $bot->answerCallbackQuery($callbackId);
            $this->render($bot, $chatId, $user->fresh(), $state, $screen);
        }, static function () use ($bot, $callbackId): void {
            $bot->answerCallbackQuery($callbackId, 'Đang xử lý thao tác trước, vui lòng thử lại sau vài giây.');
        });
    }

    private function state(User $user): ?object
    {
        return DB::table('telegram_conversations')->where('telegram_id', $user->telegram_id)->where('user_id', $user->id)->first();
    }

    private function locked(int|string $chatId, callable $callback, ?callable $onTimeout = null): void
    {
        try {
            Cache::lock('telegram:conversation:'.$chatId, 30)->block(3, $callback);
        } catch (LockTimeoutException) {
            // Another menu action is in progress; no stale action is applied.
            if ($onTimeout !== null) {
                $onTimeout();
            }
        }
    }

    private function render(TelegramBotService $bot, int|string $chatId, User $user, ?object $state, string $screen): void
    {
        $terms = LegalDocument::current('terms');
        $accepted = LegalDocument::hasAccepted($user);
        if (! $accepted) {
            $screen = 'onboarding';
        } elseif ($screen === 'onboarding') {
            $screen = 'home';
        }
        $version = bin2hex(random_bytes(8));
        $button = static fn (string $text, string $target): array => ['text' => $text, 'callback_data' => 'tf:'.$version.':'.$target];
        $app = fn (string $text, string $tab): array => ['text' => $text, 'web_app' => ['url' => $this->url($tab)]];
        $balance = '0 đ';
        $pending = '0 đ';
        $held = '0 đ';
        if (in_array($screen, ['home', 'wallet'], true)) {
            $user = app(WalletHistoryService::class)->balanceSnapshot($user);
            $balance = number_format((int) $user->available_balance, 0, ',', '.').' đ';
            $pending = number_format((int) $user->pending_balance, 0, ',', '.').' đ';
            $held = number_format((int) $user->held_balance, 0, ',', '.').' đ';
        }
        $name = htmlspecialchars($user->name, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $brand = htmlspecialchars(AppSetting::current()->brand_name, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        if ($screen === 'onboarding') {
            $text = "<b>Chào bạn đến với {$brand}</b>\n\n"
                ."1. Gửi link sản phẩm Shopee vào chat.\n"
                ."2. Mua hàng qua link hoàn tiền được tạo.\n"
                ."3. Nhận tiền khi đơn đủ điều kiện đối soát.\n\n"
                ."Không cần email hay mật khẩu để bắt đầu.\n"
                ."Mã theo dõi: <code>{$user->trackingCode()}</code>\n\n"
                ."Vui lòng đọc và chấp thuận điều khoản sử dụng (v{$terms->version}).";
            $keyboard = [[$app('Đọc điều khoản', 'terms')], [$button('Đồng ý và bắt đầu', 'accept')]];
        } elseif ($screen === 'home') {
            $text = "<b>Chào {$name}</b>\n\nSố dư khả dụng: <b>{$balance}</b>\nChờ duyệt: {$pending}\nĐang rút: {$held}\n\nGửi link Shopee bất kỳ lúc nào để nhận link hoàn tiền.";
            $keyboard = [
                [$app('Mở ứng dụng', 'home')],
                [$button('Đổi link', 'shop'), $button('Ví tiền', 'wallet')],
                [$button('Đơn hàng', 'orders'), $button('Săn deal', 'deals')],
                [$button('Voucher', 'vouchers'), $button('Lịch sử link', 'history')],
                [$button('Rút tiền', 'withdraw'), $button('Tài khoản', 'account')],
                [$app('Yêu thích', 'explore&section=favorites'), $button('Hỗ trợ', 'support')],
            ];
        } else {
            [$text, $keyboard] = match ($screen) {
                'shop' => ["<b>Đổi link hoàn tiền</b>\n\nSao chép đường dẫn sản phẩm từ Shopee rồi gửi trực tiếp vào chat này.", [[$app('Đổi link trong ứng dụng', 'explore')]]],
                'wallet' => ["<b>Ví tiền</b>\n\nKhả dụng: <b>{$balance}</b>\nChờ duyệt: {$pending}\nĐang rút: {$held}", [[$app('Mở ví', 'wallet')]]],
                'orders' => ["<b>Đơn hàng</b>\n\nDùng /don để xem các đơn gần đây và kết quả đối soát.", [[$app('Mở đơn hàng', 'orders')]]],
                'deals' => ["<b>Săn deal</b>\n\nDùng /deal hoặc /deal kèm từ khóa để tìm sản phẩm.", [[$app('Khám phá', 'explore&section=deals')]]],
                'vouchers' => ["<b>Voucher</b>\n\nXem mã voucher tham khảo, kiểm tra điều kiện trên Shopee.", [[$app('Xem voucher', 'explore&section=vouchers')]]],
                'history' => ["<b>Lịch sử link</b>\n\nDùng /lichsu để xem các link đã đổi gần đây.", [[$app('Lịch sử đầy đủ', 'explore&section=history')]]],
                'withdraw' => TelegramRuntime::enabled('financial_writes_enabled')
                    ? ["<b>Rút tiền</b>\n\nKiểm tra lệnh và xác nhận OTP email trong ứng dụng.", [[$app('Rút tiền', 'wallet&section=payout')]]]
                    : ["<b>Rút tiền</b>\n\nDùng /rut để kiểm tra điều kiện hiện tại. Rút tiền trong Mini App chưa được mở.", [[$app('Mở ví', 'wallet')]]],
                'account' => ["<b>Tài khoản</b>\n\n{$name}\nMã theo dõi: <code>{$user->trackingCode()}</code>\n\nDùng /web nếu muốn đăng nhập cùng tài khoản trên website.", [[$app('Mở cá nhân', 'profile')]]],
                'support' => ["<b>Hỗ trợ</b>\n\nDùng /hotro nếu cần trợ giúp hoặc báo thiếu đơn. Không gửi mật khẩu, OTP hay thông tin ngân hàng qua chat.", []],
                default => ["<b>Menu</b>\n\nGõ /menu để về trang chính.", []],
            };
            $actionLabel = match ($screen) {
                'orders' => 'Xem đơn gần đây',
                'wallet' => 'Xem ví và giao dịch trong chat',
                'deals' => 'Xem deal nổi bật',
                'vouchers' => 'Xem voucher trong chat',
                'history' => 'Xem lịch sử link',
                'withdraw' => 'Kiểm tra điều kiện rút',
                'account' => 'Đăng nhập website',
                'support' => 'Liên hệ hỗ trợ',
                default => null,
            };
            if ($actionLabel !== null) {
                $keyboard[] = [$button($actionLabel, 'run_'.$screen)];
            }
            $keyboard[] = [$button('Quay lại trang chính', 'home')];
        }

        $oldId = $state?->message_id ? (int) $state->message_id : null;
        $messageId = $bot->replaceMenuMessage($chatId, $oldId, $text, $keyboard);
        if ($messageId === null) {
            return;
        }

        DB::table('telegram_conversations')->updateOrInsert(['telegram_id' => $user->telegram_id], [
            'user_id' => $user->id,
            'message_id' => $messageId,
            'screen' => $screen,
            'terms_document_id' => $screen === 'onboarding' ? $terms->id : null,
            'version' => $version,
            'onboarded_at' => $accepted ? ($state?->onboarded_at ?? now()) : null,
            'expires_at' => now()->addMinutes(30),
            'created_at' => $state?->created_at ?? now(),
            'updated_at' => now(),
        ]);
        if ($state === null) {
            $bot->configureMiniAppMenu($chatId, $this->url('home'));
        }
    }

    private function url(string $tab): string
    {
        return rtrim((string) config('app.url'), '/').'/telegram/mini-app?tab='.$tab;
    }
}
