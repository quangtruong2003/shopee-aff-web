<?php

namespace App\Services;

use App\Mail\WithdrawalOtpMail;
use App\Models\AppSetting;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mime\Address;

class TransactionalEmail
{
    private const DELIVERY_CACHE = 'email.resend.last_delivery';

    private const PROBE_CACHE = 'email.resend.last_probe';

    public const MAX_RESEND_KEYS = 5;

    public const RESEND_ENDPOINT = 'https://api.resend.com/emails';

    public const RESEND_TEST_RECIPIENT = 'delivered@resend.dev';

    /** @return array{status: string, at: string, http: ?int}|null */
    public function lastResendOutcome(): ?array
    {
        return Cache::get(self::DELIVERY_CACHE);
    }

    /** @return array<string, string> */
    public function savedResendKeyOptions(): array
    {
        $settings = AppSetting::current()->resend_api_keys ?? [];
        $options = [];

        foreach (['primary' => 'Key chính', 'backup' => 'Key dự phòng'] as $group => $label) {
            foreach ($settings[$group] ?? [] as $index => $key) {
                if (is_string($key) && trim($key) !== '') {
                    $options[$group.':'.$index] = $label.' #'.($index + 1);
                }
            }
        }

        return $options;
    }

    /** @return array{status: string, message: string, checked_at: string, credential_label: string}|null */
    public function lastResendProbe(string $selector): ?array
    {
        $credential = $this->resendCredential(AppSetting::current(), $selector);
        $probe = Cache::get(self::PROBE_CACHE);

        if ($credential === null
            || ! is_array($probe)
            || ! is_string($probe['fingerprint'] ?? null)
            || ($probe['selector'] ?? null) !== $selector
            || ! is_string($probe['status'] ?? null)
            || ! is_string($probe['checked_at'] ?? null)
            || ! hash_equals($this->probeFingerprint($credential), $probe['fingerprint'])) {
            return null;
        }

        return [
            'status' => $probe['status'],
            'message' => $this->probeMessage($probe['status']),
            'checked_at' => $probe['checked_at'],
            'credential_label' => $credential['label'],
        ];
    }

    /** @return array{status: string, message: string, checked_at: string, credential_label: ?string} */
    public function probeResend(string $selector): array
    {
        $setting = AppSetting::current(fresh: true);
        $credential = $this->resendCredential($setting, $selector);
        if ($credential === null) {
            $status = ($setting->resend_api_keys ?? []) === [] ? 'missing_credentials' : 'invalid_selection';

            return $this->probeResult($status);
        }

        $fingerprint = $this->probeFingerprint($credential);
        if (filter_var($credential['sender'], FILTER_VALIDATE_EMAIL) === false) {
            return $this->recordProbeResult('sender_not_verified', $fingerprint, $selector, $credential['label']);
        }

        try {
            $response = Http::acceptJson()
                ->withToken($credential['key'])
                ->withHeader('Idempotency-Key', (string) Str::uuid())
                ->connectTimeout(3)
                ->timeout(8)
                ->withoutRedirecting()
                ->post(self::RESEND_ENDPOINT, [
                    'from' => (new Address($credential['sender'], (string) config('mail.from.name')))->toString(),
                    'to' => [self::RESEND_TEST_RECIPIENT],
                    'subject' => 'Resend configuration test',
                    'text' => 'Admin email configuration test. This request does not exercise fallback credentials.',
                ]);
        } catch (ConnectionException) {
            return $this->recordProbeResult('network_error', $fingerprint, $selector, $credential['label']);
        } catch (\Throwable) {
            report(new \RuntimeException('Resend configuration probe failed.'));

            return $this->recordProbeResult('provider_error', $fingerprint, $selector, $credential['label']);
        }

        $status = $response->successful() && filled($response->json('id'))
            ? 'success'
            : $this->classifyProbeFailure($response);

        return $this->recordProbeResult($status, $fingerprint, $selector, $credential['label']);
    }

    public function forgetResendStatuses(): void
    {
        Cache::forget(self::PROBE_CACHE);
        Cache::forget(self::DELIVERY_CACHE);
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
        if (config('mail.default') === 'smtp') {
            Mail::raw($body, fn ($message) => $message->to($recipient)->subject($subject));

            return;
        }

        $keys = $this->resendKeys();
        if ($keys === []) {
            Mail::raw($body, fn ($message) => $message->to($recipient)->subject($subject));

            return;
        }

        $this->sendViaResend($keys, $recipient, $subject, ['text' => $body]);
    }

    public function withdrawalOtp(string $recipient, WithdrawalOtpMail $message): void
    {
        if (config('mail.default') === 'smtp') {
            Mail::to($recipient)->send($message);

            return;
        }

        $keys = $this->resendKeys();
        if ($keys === []) {
            Mail::to($recipient)->send($message);

            return;
        }

        $this->sendViaResend($keys, $recipient, (string) $message->envelope()->subject, ['html' => $message->render()]);
    }

    /** @return list<array{key: string, sender: string, group: string}> */
    private function resendKeys(?AppSetting $setting = null): array
    {
        $settings = ($setting ?? AppSetting::current())->resend_api_keys ?? [];
        $keys = [];
        foreach (['primary' => 'from_address', 'backup' => 'backup_from_address'] as $group => $address) {
            foreach ($settings[$group] ?? [] as $key) {
                $keys[] = ['key' => $key, 'sender' => (string) config('services.resend.'.$address), 'group' => $group];
            }
        }

        return $keys;
    }

    /** @return array{key: string, sender: string, group: string, label: string}|null */
    private function resendCredential(AppSetting $setting, string $selector): ?array
    {
        if (! preg_match('/\A(primary|backup):(\d+)\z/', $selector, $matches)) {
            return null;
        }

        $group = $matches[1];
        $index = (int) $matches[2];
        $key = $setting->resend_api_keys[$group][$index] ?? null;
        if (! is_string($key) || trim($key) === '') {
            return null;
        }

        return [
            'key' => $key,
            'sender' => (string) config('services.resend.'.($group === 'primary' ? 'from_address' : 'backup_from_address')),
            'group' => $group,
            'label' => ($group === 'primary' ? 'Key chính' : 'Key dự phòng').' #'.($index + 1),
        ];
    }

    /** @param array{key: string, sender: string, group: string, label: string} $credential */
    private function probeFingerprint(array $credential): string
    {
        return hash_hmac('sha256', $credential['key']."\0".$credential['sender'], (string) config('app.key'));
    }

    /** @return array{status: string, message: string, checked_at: string, credential_label: string} */
    private function recordProbeResult(string $status, string $fingerprint, string $selector, string $credentialLabel): array
    {
        $result = $this->probeResult($status, $credentialLabel);
        rescue(fn () => Cache::put(self::PROBE_CACHE, [
            'status' => $status,
            'checked_at' => $result['checked_at'],
            'fingerprint' => $fingerprint,
            'selector' => $selector,
        ], now()->addDays(7)), report: false);

        return $result;
    }

    /** @return array{status: string, message: string, checked_at: string, credential_label: ?string} */
    private function probeResult(string $status, ?string $credentialLabel = null): array
    {
        return [
            'status' => $status,
            'message' => $this->probeMessage($status),
            'checked_at' => now('Asia/Ho_Chi_Minh')->format('d/m/Y H:i'),
            'credential_label' => $credentialLabel,
        ];
    }

    private function probeMessage(string $status): string
    {
        return match ($status) {
            'success' => 'Resend đã chấp nhận yêu cầu kiểm tra.',
            'invalid_credentials' => 'API key Resend không hợp lệ hoặc không có quyền gửi.',
            'sender_not_verified' => 'Tên miền hoặc địa chỉ gửi chưa được xác minh cho key Resend này.',
            'throttled' => 'Resend đang giới hạn yêu cầu. Vui lòng thử lại sau.',
            'network_error' => 'Không kết nối được Resend. Vui lòng kiểm tra mạng rồi thử lại.',
            'missing_credentials' => 'Chưa có API key Resend đã lưu để kiểm tra.',
            'invalid_selection' => 'Chọn một API key Resend đã lưu để kiểm tra.',
            default => 'Resend từ chối yêu cầu kiểm tra. Hãy kiểm tra quyền key và cấu hình người gửi.',
        };
    }

    private function classifyProbeFailure(Response $response): string
    {
        $name = strtolower((string) $response->json('name'));
        $message = strtolower((string) $response->json('message'));

        if ($response->status() === 429 || str_contains($name, 'rate_limit') || str_contains($name, 'quota')) {
            return 'throttled';
        }

        if ($response->status() === 401
            || in_array($name, ['invalid_api_key', 'restricted_api_key'], true)
            || str_contains($message, 'api key is invalid')) {
            return 'invalid_credentials';
        }

        if (in_array($name, ['domain_not_verified', 'invalid_from_address'], true)
            || str_contains($message, 'domain')
            || str_contains($message, 'sender')
            || str_contains($message, 'from address')
            || str_contains($message, 'verified')) {
            return 'sender_not_verified';
        }

        return 'provider_error';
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
