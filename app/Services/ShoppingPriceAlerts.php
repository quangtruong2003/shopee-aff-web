<?php

namespace App\Services;

use App\Models\AppSetting;
use App\Models\LegalDocument;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class ShoppingPriceAlerts
{
    public function __construct(private AddLiveTagClient $data, private TelegramBotService $bot) {}

    public function check(): void
    {
        if (! TelegramRuntime::enabled('price_alerts_enabled')) {
            return;
        }
        $settings = AppSetting::current();
        if (! $settings->isShopeeDataApiConfigured() || $this->bot->botToken() === '') {
            return;
        }

        $unchecked = DB::table('shopping_favorites as f')->join('users as u', 'u.id', '=', 'f.user_id')
            ->where('f.price_alert_enabled', true)->where('f.country', 'vn')->whereNotNull('u.telegram_id')->whereNull('u.merged_into_user_id')
            ->whereNull('f.price_checked_at')
            ->orderBy('f.id')->limit(10)
            ->get(['f.*', 'u.telegram_id']);

        $remaining = 10 - $unchecked->count();
        $stale = $remaining > 0
            ? DB::table('shopping_favorites as f')->join('users as u', 'u.id', '=', 'f.user_id')
                ->where('f.price_alert_enabled', true)->where('f.country', 'vn')->whereNotNull('u.telegram_id')->whereNull('u.merged_into_user_id')
                ->where('f.price_checked_at', '<=', now()->subHour())
                ->orderBy('f.price_checked_at')->orderBy('f.id')->limit($remaining)
                ->get(['f.*', 'u.telegram_id'])
            : collect();

        $favorites = $unchecked->concat($stale);
        $deadline = microtime(true) + 40;
        foreach ($favorites as $favorite) {
            if (microtime(true) > $deadline) {
                break;
            }
            try {
                $this->checkFavorite($favorite, $settings);
            } catch (Throwable $e) {
                Log::warning('Shopping price check interrupted', ['favorite_id' => $favorite->id, 'exception_class' => $e::class]);
            }
        }
    }

    private function checkFavorite(object $favorite, AppSetting $settings): void
    {
        $user = User::query()->whereKey($favorite->user_id)->where('telegram_id', $favorite->telegram_id)->first();
        $query = DB::table('shopping_favorites')->where('id', $favorite->id)->where('price_alert_enabled', true);
        // Claim a bounded observation slot before outbound I/O.
        if ($user === null || ! LegalDocument::hasAccepted($user) || (clone $query)
            ->where(fn ($q) => $q->whereNull('price_checked_at')->orWhere('price_checked_at', '<=', now()->subHour()))
            ->update(['price_checked_at' => now()]) !== 1) {
            return;
        }
        $result = $this->data->getProductData($favorite->item_id, $settings);
        $product = $result['data'] ?? null;
        $price = $product['product_price_vnd'] ?? null;
        if (! ($result['ok'] ?? false) || ! is_array($product) || ! is_int($price) || $price <= 0
            || AddLiveTagClient::isStaleProduct($product) || ! empty($result['warning']) || ! empty($product['warning'])) {
            return;
        }
        $productName = (string) ($product['product_name'] ?? 'Sản phẩm Shopee');
        $changed = DB::transaction(function () use ($query, $favorite, $price, $user, $productName): bool {
            $row = (clone $query)->lockForUpdate()->first();
            if ($row === null || $row->price_checked_at === null || $row->last_price_vnd != $favorite->last_price_vnd) {
                return false;
            }
            $query->update(['last_price_vnd' => $price]);

            // First observation establishes a baseline; only subsequent decreases notify.
            $drop = $row->last_price_vnd !== null && $price < (int) $row->last_price_vnd;
            if ($drop && MemberNotificationOutbox::configured()) {
                app(MemberNotificationOutbox::class)->emit(
                    $user,
                    'price_drop',
                    $row->id.':'.$row->price_checked_at,
                    [
                        'amount' => $price,
                        'old_amount' => (int) $row->last_price_vnd,
                        'product' => $productName,
                    ],
                    (int) $row->id,
                );
            }

            return $drop;
        });
        if (MemberNotificationOutbox::configured() || ! $changed || ! TelegramRuntime::enabled('price_alerts_enabled') || ! (clone $query)->exists()
            || ! User::query()->whereKey($user->id)->where('telegram_id', $favorite->telegram_id)->exists()) {
            return;
        }
        $name = htmlspecialchars(mb_substr((string) ($product['product_name'] ?? 'Sản phẩm yêu thích'), 0, 160), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        // At-most-once notification attempt for an observed drop. Ambiguous
        // Telegram delivery is not retried automatically.
        $this->bot->sendMessage($favorite->telegram_id, "<b>Sản phẩm yêu thích giảm giá</b>\n".$name."\n"
            .number_format((int) $favorite->last_price_vnd, 0, ',', '.').' đ → '.number_format($price, 0, ',', '.')." đ\n"
            .'Kiểm tra giá thực tế trên Shopee.', [[['text' => 'Xem sản phẩm yêu thích', 'web_app' => ['url' => rtrim((string) config('app.url'), '/').'/telegram/mini-app?tab=explore&section=favorites']]]]);
    }
}
