<?php

namespace App\Services;

use App\Mail\WithdrawalOtpMail;
use App\Models\AppSetting;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mime\Address;

class TransactionalEmail
{
    private const DELIVERY_CACHE = 'email.resend.last_delivery';

    public const MAX_RESEND_KEYS = 5;

    public const RESEND_ENDPOINT = 'https://api.resend.com/emails';

    /** @return array{status: string, at: string, http: ?int}|null */
    public function lastResendOutcome(): ?array
    {
        return Cache::get(self::DELIVERY_CACHE);
    }

    private function recordResendOutcome(string $status, ?int $http = null): void
    {
        rescue(fn () => Cache::put(self::DELIVERY_CACHE, ['status' => $status, 'at' => now('Asia/Ho_Chi_Minh')->format('d/m/Y H:i'), 'http' => $http], now()->addDays(7)), report: false);
    }

    public function available(): bool
    {
        $transport = config('mail.mailers.'.config('mail.default').'.transport');

        return $this->resendKeys() !== []
            || (is_string($transport) && ! in_array($transport, ['log', 'array', 'failover', 'roundrobin'], true));
    }

    public function text(string $recipient, string $subject, string $body): void
    {
        $keys = $this->resendKeys();
        if ($keys === []) {
            Mail::raw($body, fn ($message) => $message->to($recipient)->subject($subject));

            return;
        }

        $this->sendViaResend($keys, $recipient, $subject, ['text' => $body]);
    }

    public function withdrawalOtp(string $recipient, WithdrawalOtpMail $message): void
    {
        $keys = $this->resendKeys();
        if ($keys === []) {
            Mail::to($recipient)->send($message);

            return;
        }

        $this->sendViaResend($keys, $recipient, (string) $message->envelope()->subject, ['html' => $message->render()]);
    }

    /** @return list<array{key: string, sender: string, group: string}> */
    private function resendKeys(): array
    {
        $settings = AppSetting::current()->resend_api_keys ?? [];
        $keys = [];
        foreach (['primary' => 'from_address', 'backup' => 'backup_from_address'] as $group => $address) {
            foreach ($settings[$group] ?? [] as $key) {
                $keys[] = ['key' => $key, 'sender' => (string) config('services.resend.'.$address), 'group' => $group];
            }
        }

        return $keys;
    }

    /**
     * @param  list<array{key: string, sender: string, group: string}>  $keys
     * @param  array{text?: string, html?: string}  $body
     */
    private function sendViaResend(array $keys, string $recipient, string $subject, array $body): void
    {
        $idempotencyKey = (string) Str::uuid();

        foreach ($keys as $credential) {
            $sender = new Address($credential['sender'], (string) config('mail.from.name'));
            $payload = ['from' => $sender->toString(), 'to' => [$recipient], 'subject' => $subject, ...$body];
            try {
                $response = Http::acceptJson()
                    ->withToken($credential['key'])
                    ->withHeader('Idempotency-Key', $idempotencyKey.'-'.$credential['group'])
                    ->connectTimeout(3)
                    ->timeout(8)
                    ->withoutRedirecting()
                    ->post(self::RESEND_ENDPOINT, $payload);
            } catch (ConnectionException) {
                $this->recordResendOutcome('Không kết nối được Resend');
                throw new TransportException('Resend did not confirm email delivery.');
            }

            if ($response->successful() && is_string($response->json('id')) && $response->json('id') !== '') {
                $this->recordResendOutcome('Resend đã tiếp nhận email', $response->status());

                return;
            }

            $status = $response->status();
            $error = $response->json('name');
            $reason = (string) $response->json('message');
            $rejectedCredential = $status === 401
                || ($status === 400 && $error === 'validation_error' && rtrim($reason, '.') === 'API key is invalid')
                || ($status === 403 && $error === 'restricted_api_key');
            $unverifiedDomain = $status === 403 && $error === 'validation_error'
                && str_contains($reason, 'domain is not verified');
            $this->recordResendOutcome(match (true) {
                $unverifiedDomain => 'Tên miền gửi chưa được xác minh',
                $rejectedCredential => 'Khóa gửi bị từ chối',
                $status === 429 => 'Resend đang giới hạn gửi',
                default => 'Resend từ chối nội dung hoặc yêu cầu gửi',
            }, $status);
            if (! $rejectedCredential && ! $unverifiedDomain) {
                throw new TransportException('Resend did not accept the email.');
            }
        }

        throw new TransportException('Resend rejected the configured credentials.');
    }
}
