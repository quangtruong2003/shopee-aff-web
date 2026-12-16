<?php

namespace App\Services;

use App\Jobs\DeliverMemberNotificationJob;
use App\Models\AppSetting;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Throwable;

class MemberNotificationOutbox
{
    public const OPTIONAL = ['order' => 'orders', 'wallet' => 'wallet'];

    public const CRITICAL_KINDS = [
        'withdrawal_pending',
        'withdrawal_paid',
        'withdrawal_rejected',
        'bank_changed',
        'account_merged',
        'email_verified',
    ];

    private const FORBIDDEN_PATTERN = '/[<>%]|https?:|\btg:|(?:t\.me|telegram\.me)\/|@[a-zA-Z0-9_]{3,}|\bwww\.|\b[a-z0-9-]+\.(?:com|vn|net|org|online|xyz|top|io|me|app|site|info|shop|click|ly|co|gg|cc|vip|link|ru|to|gl|be|sh|bit|pro|store|live|fun|icu|pw|tk|ml|ga|cf)\b|\botp\b|mật khẩu|password|(?:mất|thu hồi) tiền hoàn|phần trăm|tỷ lệ|hoa hồng|commission|clawback|cashback_rate/iu';

    public const TEMPLATES = [
        'order' => 'Đơn Shopee {code} đã được ghi nhận. Hoàn tiền dự kiến: {amount} đ. Xem đơn hàng trong ứng dụng.',
        'wallet' => 'Tiền hoàn đơn {code} đã về ví khả dụng: {amount} đ.',
        'withdrawal_pending' => 'Tạo lệnh rút tiền {code} thành công. Số tiền rút: {amount} đ. Trạng thái: Chờ xử lý.',
        'withdrawal_paid' => 'Lệnh rút tiền {code} đã được chuyển khoản. Thực nhận: {amount} đ.',
        'withdrawal_rejected' => 'Lệnh rút tiền {code} bị từ chối. Đã hoàn lại {amount} đ vào ví khả dụng. Xem chi tiết trong ứng dụng.',
        'bank_changed' => 'Thông tin tài khoản nhận tiền đã thay đổi. Nếu không phải bạn, hãy liên hệ hỗ trợ ngay.',
        'account_merged' => 'Đã hợp nhất tài khoản. Số dư và link cũ được giữ lại. Vui lòng mở lại ứng dụng.',
        'support_updated' => 'Yêu cầu hỗ trợ {code} đã được cập nhật. Mở mục hỗ trợ để xem phản hồi.',
        'price_drop' => 'Sản phẩm yêu thích {product} giảm giá từ {old_amount} đ xuống {amount} đ. Kiểm tra giá thực tế trên Shopee.',
        'email_verified' => 'Email tài khoản đã được xác minh. Nếu không phải bạn, hãy liên hệ hỗ trợ ngay.',
    ];

    // Rollout selector, not a maintenance switch: pausing delivery must never bypass the outbox.
    public static function configured(): bool
    {
        return (bool) config('services.telegram.outbox_enabled');
    }

    public static function template(string $kind): string
    {
        $default = self::TEMPLATES[$kind] ?? throw new \InvalidArgumentException('Unknown notification kind.');
        $body = DB::table('member_notification_templates')->where('kind', $kind)->value('body');

        return is_string($body) && self::validTemplate($kind, $body) ? $body : $default;
    }

    public static function validTemplate(string $kind, string $body): bool
    {
        $normalized = self::normalizeForFilter($body);
        if (! isset(self::TEMPLATES[$kind]) || mb_strlen(trim($body)) < 10 || mb_strlen($body) > 500
            || preg_match(self::FORBIDDEN_PATTERN, $normalized)) {
            return false;
        }
        preg_match_all('/\{[a-z_]+\}/', self::TEMPLATES[$kind], $expected);
        preg_match_all('/\{[a-z_]+\}/', $body, $actual);
        sort($expected[0]);
        sort($actual[0]);

        return $expected[0] === $actual[0] && ! preg_match('/[{}]/', preg_replace('/\{[a-z_]+\}/', '', $body));
    }

    public static function sanitizeProductName(mixed $raw): string
    {
        if (! is_string($raw)) {
            return 'Sản phẩm Shopee';
        }
        $clean = strip_tags(html_entity_decode($raw, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $clean = self::normalizeForFilter($clean);
        $clean = preg_replace('/https?:\/\/\S+|\btg:\S*|(?:t\.me|telegram\.me)\/\S+|\bwww\.\S+/iu', '', $clean) ?? '';
        $clean = preg_replace('/@[a-zA-Z0-9_]{3,}|\b[a-z0-9-]+\.(?:com|vn|net|org|online|xyz|top|io|me|app|site|info|shop|click|ly|co|gg|cc|vip|link|ru|to|gl|be|sh|bit|pro|store|live|fun|icu|pw|tk|ml|ga|cf)(?:\/\S*)?\b/iu', '', $clean) ?? '';
        $clean = preg_replace('/[<>%{}]/u', '', $clean) ?? '';
        $clean = trim(preg_replace('/\s+/u', ' ', $clean) ?? '');

        return $clean !== '' ? mb_substr($clean, 0, 80) : 'Sản phẩm Shopee';
    }

    private static function normalizeForFilter(string $value): string
    {
        $normalized = class_exists(\Normalizer::class)
            ? (\Normalizer::normalize($value, \Normalizer::FORM_KC) ?: $value)
            : $value;

        return strtr($normalized, [
            '．' => '.',
            '。' => '.',
            '｡' => '.',
            '／' => '/',
            '⁄' => '/',
            '＠' => '@',
            '：' => ':',
            '％' => '%',
        ]);
    }

    public function preferences(User $user): array
    {
        $p = DB::table('member_notification_preferences')->where('user_id', $user->id)->first();

        return ['orders' => (bool) ($p->orders ?? true), 'wallet' => (bool) ($p->wallet ?? true), 'email_fallback' => (bool) ($p->email_fallback ?? false), 'telegram_blocked' => (bool) ($p->telegram_blocked ?? false)];
    }

    public function emit(User $user, string $kind, string $event, array $data = [], ?int $contextId = null): void
    {
        $template = self::template($kind);
        $vars = [];
        if (str_contains($template, '{code}')) {
            $code = (string) ($data['code'] ?? '');
            // Do not permit arbitrary HTML, message text, or internal data.
            $vars['{code}'] = preg_match('/^[a-zA-Z0-9_-]{1,80}$/D', $code) ? $code : '—';
        }
        if (str_contains($template, '{amount}')) {
            if (! is_int($data['amount'] ?? null) || $data['amount'] < 0) {
                throw new \InvalidArgumentException('Invalid notification amount.');
            }
            $vars['{amount}'] = number_format($data['amount'], 0, ',', '.');
        }
        if (str_contains($template, '{old_amount}')) {
            if (! is_int($data['old_amount'] ?? null) || $data['old_amount'] < 0) {
                throw new \InvalidArgumentException('Invalid notification old_amount.');
            }
            $vars['{old_amount}'] = number_format($data['old_amount'], 0, ',', '.');
        }
        if (str_contains($template, '{product}')) {
            $vars['{product}'] = self::sanitizeProductName($data['product'] ?? null);
        }
        $body = strtr($template, $vars);
        $p = $this->preferences($user);
        $optional = self::OPTIONAL[$kind] ?? null;
        $status = $optional && (! $p[$optional] || ! TelegramRuntime::enabled('order_notifications_enabled')) ? 'suppressed' : 'queued';
        $key = hash('sha256', $kind.':'.$event.':'.$user->id);
        $notificationId = null;
        try {
            $notificationId = (int) DB::table('member_notifications')->insertGetId([
                'user_id' => $user->id, 'event_key' => $key,
                'kind' => $kind, 'body' => $body, 'context_id' => $contextId, 'telegram_id' => $user->telegram_id, 'status' => $status,
                'next_attempt_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);
        } catch (UniqueConstraintViolationException $e) {
            if (! DB::table('member_notifications')->where('event_key', $key)->exists()) {
                throw $e;
            }
        }

        if ($notificationId !== null && $status === 'queued' && config('queue.default') !== 'sync') {
            $queue = in_array($kind, self::CRITICAL_KINDS, true) ? 'critical' : 'notifications';
            DeliverMemberNotificationJob::dispatch($notificationId, $queue)->afterCommit();
        }
    }

    public function drain(int $limit = 15): void
    {
        // A worker killed after sending cannot prove delivery. Never resend that event automatically.
        DB::table('member_notifications')->where('status', 'sending')->where('claimed_at', '<=', now()->subMinutes(2))
            ->update(['status' => 'uncertain', 'updated_at' => now()]);
        if (! TelegramRuntime::enabled('outbox_enabled')) {
            return;
        }
        $max = min(30, max(1, $limit));
        $now = now();
        $criticalIds = DB::table('member_notifications')->where('status', 'queued')->where('next_attempt_at', '<=', $now)
            ->whereIn('kind', self::CRITICAL_KINDS)->orderBy('id')->limit($max)->pluck('id');
        $remaining = $max - $criticalIds->count();
        $otherIds = $remaining > 0
            ? DB::table('member_notifications')->where('status', 'queued')->where('next_attempt_at', '<=', $now)
                ->whereNotIn('kind', self::CRITICAL_KINDS)->orderBy('id')->limit($remaining)->pluck('id')
            : collect();
        $ids = $criticalIds->concat($otherIds);
        if ($ids->isEmpty()) {
            return;
        }
        $botToken = AppSetting::current(true)->effectiveTelegramBotToken();
        $deadline = microtime(true) + 35;
        foreach ($ids as $id) {
            if (microtime(true) >= $deadline) {
                break;
            }
            $this->deliver((int) $id, $botToken);
        }
    }

    public function pruneOld(int $days = 90): int
    {
        $cutoff = now()->subDays(max(7, $days));
        $deleted = 0;
        foreach (['delivered', 'email_delivered', 'suppressed', 'failed'] as $status) {
            for ($chunk = 0; $chunk < 20; $chunk++) {
                $removed = DB::table('member_notifications')
                    ->where('status', $status)
                    ->where('updated_at', '<=', $cutoff)
                    ->limit(5000)
                    ->delete();
                $deleted += $removed;
                if ($removed < 5000) {
                    break;
                }
            }
        }

        return $deleted;
    }

    public function deliver(int $id, ?string $botToken = null): void
    {
        if (! TelegramRuntime::enabled('outbox_enabled')) {
            return;
        }
        $row = DB::transaction(function () use ($id): ?object {
            $row = DB::table('member_notifications')->where('id', $id)->lockForUpdate()->first();
            if (! $row || $row->status !== 'queued' || $row->next_attempt_at > now()->toDateTimeString()) {
                return null;
            }
            DB::table('member_notifications')->where('id', $id)->update(['status' => 'sending', 'attempts' => $row->attempts + 1, 'claimed_at' => now(), 'updated_at' => now()]);
            $row->attempts++;

            return $row;
        });
        if (! $row) {
            return;
        }
        $user = User::find($row->user_id);
        if (! $user || $user->merged_into_user_id !== null) {
            $this->finish($id, 'suppressed');

            return;
        }
        $p = $this->preferences($user);
        $optional = self::OPTIONAL[$row->kind] ?? null;
        if ($optional && (! $p[$optional] || ! TelegramRuntime::enabled('order_notifications_enabled'))) {
            $this->finish($id, 'suppressed');

            return;
        }
        if ($row->kind === 'price_drop' && (! TelegramRuntime::enabled('price_alerts_enabled') || ! DB::table('shopping_favorites')->where('id', $row->context_id)->where('user_id', $user->id)->where('price_alert_enabled', true)->exists())) {
            $this->finish($id, 'suppressed');

            return;
        }
        // Bind the event to the Telegram identity present at creation.
        if ($row->telegram_id && (string) $row->telegram_id !== (string) $user->telegram_id) {
            $this->finish($id, 'suppressed');

            return;
        }
        $token = $botToken ?? AppSetting::current(true)->effectiveTelegramBotToken();
        if (! $row->telegram_id || $p['telegram_blocked'] || $token === '') {
            $this->fallback($id, $user, $row->body);

            return;
        }
        try {
            $response = Http::connectTimeout(3)->timeout(8)->post('https://api.telegram.org/bot'.$token.'/sendMessage', ['chat_id' => $row->telegram_id, 'text' => $row->body, 'disable_web_page_preview' => true]);
            if ($response->successful() && $response->json('ok') === true) {
                $this->finish($id, 'delivered');
            } elseif ($response->status() === 429 && $row->attempts < 3) {
                $delay = max(10, (int) $response->json('parameters.retry_after', 60));
                // Very long server cooldowns are not shortened.
                if ($delay > 3600) {
                    $this->finish($id, 'failed');

                    return;
                }
                DB::table('member_notifications')->where('id', $id)->where('status', 'sending')->update(['status' => 'queued', 'next_attempt_at' => now()->addSeconds($delay), 'updated_at' => now()]);
            } elseif ($response->status() === 403) {
                DB::transaction(function () use ($user, $row): void {
                    $locked = User::query()->whereKey($user->id)->lockForUpdate()->first();
                    if ($locked && (string) $locked->telegram_id === (string) $row->telegram_id) {
                        DB::table('member_notification_preferences')->updateOrInsert(['user_id' => $user->id], ['telegram_blocked' => true, 'updated_at' => now()]);
                    }
                });
                $this->fallback($id, $user, $row->body);
            } elseif ($response->status() >= 500 || $response->successful()) {
                $this->finish($id, 'uncertain');
            } else {
                $this->finish($id, 'failed');
            }
        } catch (Throwable) {
            $this->finish($id, 'uncertain');
        }
    }

    private function fallback(int $id, User $user, string $body): void
    {
        $user = $user->fresh();
        if (! $user) {
            $this->finish($id, 'suppressed');

            return;
        }
        $p = $this->preferences($user);
        if (! $p['email_fallback'] || ! $user->email_verified_at || ! $user->email || $user->merged_into_user_id !== null) {
            $this->finish($id, 'in_app');

            return;
        }
        try {
            $gmail = app(GmailSmtp::class);
            if ($gmail->status() !== null) {
                $gmail->send($user->email, 'Thông báo Hoàn tiền Shopee', $body);
                $this->finish($id, 'email_delivered');

                return;
            }
            $mailer = (string) config('mail.default');
            $transport = config('mail.mailers.'.$mailer.'.transport');
            if (! in_array($transport, ['smtp', 'sendmail', 'ses', 'ses-v2', 'postmark', 'mailgun', 'resend'], true) && ! (app()->environment('testing') && $transport === 'array')) {
                $this->finish($id, 'in_app');

                return;
            }
            $sent = Mail::mailer($mailer)->raw($body, fn ($message) => $message->to($user->email)->subject('Thông báo Hoàn tiền Shopee'));
            $this->finish($id, $sent === null ? 'uncertain' : 'email_delivered');
        } catch (Throwable) {
            $this->finish($id, 'uncertain');
        }
    }

    private function finish(int $id, string $status): void
    {
        DB::table('member_notifications')->where('id', $id)->where('status', 'sending')->update([
            'status' => $status, 'delivered_at' => in_array($status, ['delivered', 'email_delivered'], true) ? now() : null, 'updated_at' => now(),
        ]);
    }
}
