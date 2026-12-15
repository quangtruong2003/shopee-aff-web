<?php

namespace App\Services;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;

class SecurityEmailDelivery
{
    public function send(string $email, string $purpose, string $otp, string $context = ''): void
    {
        try {
            $gmail = app(GmailSmtp::class);
            if ($gmail->status() !== null) {
                $gmail->send($email, 'Hoàn tiền Shopee – '.$purpose, "Mã xác thực {$purpose}: {$otp}\n{$context}\nMã dùng một lần, tối đa 5 phút. Không chia sẻ mã với bất kỳ ai.");

                return;
            }
            $mailer = (string) config('mail.default');
            $transport = config('mail.mailers.'.$mailer.'.transport');
            // Never fall back to log/array or a composite containing a log transport.
            if (! in_array($transport, ['smtp', 'sendmail', 'ses', 'ses-v2', 'postmark', 'mailgun', 'resend'], true)
                && ! (app()->environment('testing') && $transport === 'array')) {
                throw new \RuntimeException('Security email transport unavailable.');
            }
            $sent = Mail::mailer($mailer)->raw("Mã xác thực {$purpose}: {$otp}\n{$context}\nMã dùng một lần, tối đa 5 phút. Không chia sẻ mã với bất kỳ ai.", function ($message) use ($email, $purpose): void {
                $message->to($email)->subject('Hoàn tiền Shopee – '.$purpose);
            });
            if ($sent === null) {
                throw new \RuntimeException('Security email not accepted.');
            }
        } catch (\Throwable $e) {
            Log::warning('Security email delivery failed.', ['exception_class' => $e::class]);
            throw ValidationException::withMessages(['otp' => 'Không gửi được email xác thực. Vui lòng thử lại sau.']);
        }
    }

    public static function transportAvailable(): bool
    {
        if (app(GmailSmtp::class)->status() !== null) {
            return true;
        }

        $mailer = (string) config('mail.default');
        $transport = config('mail.mailers.'.$mailer.'.transport');

        // Never fall back to log/array or a composite containing a log transport.
        return in_array($transport, ['smtp', 'sendmail', 'ses', 'ses-v2', 'postmark', 'mailgun', 'resend'], true)
            || (app()->environment('testing') && $transport === 'array');
    }

    public static function mask(string $email): string
    {
        if (! str_contains($email, '@')) {
            return '•••';
        }
        [$local, $domain] = explode('@', $email, 2);

        return mb_substr($local, 0, 1).'•••@'.$domain;
    }

    public static function code(): string
    {
        return app(OtpCodeGenerator::class)->generate();
    }
}
