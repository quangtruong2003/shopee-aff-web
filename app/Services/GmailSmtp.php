<?php

namespace App\Services;

use App\Models\AppSetting;
use Illuminate\Mail\Message;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

class GmailSmtp
{
    /**
     * @return ?array{email: string, accepted_at: string}
     */
    public function status(): ?array
    {
        if (! Schema::hasTable('gmail_smtp_settings')) {
            return null;
        }
        $row = DB::table('gmail_smtp_settings')->where('id', 1)->first();

        return $row ? ['email' => $row->email, 'accepted_at' => $row->accepted_at] : null;
    }

    // Use an isolated mailer each time, so a running queue worker observes
    // credential rotation and never caches the App Password in config.
    public function sendUsing(string $sender, string $password, string $recipient, string $subject, string $body): void
    {
        $lines = array_values(array_filter(
            array_map('trim', preg_split('/\R+/', $body) ?: []),
            static fn (string $line): bool => $line !== '',
        ));

        $this->sendTemplateUsing($sender, $password, $recipient, $subject, [
            'heading' => $subject,
            'lines' => $lines !== [] ? $lines : [$body],
        ]);
    }

    /**
     * @param  array{heading: string, greeting?: ?string, lines: list<string>, actionLabel?: ?string, actionUrl?: ?string, outro?: ?string}  $template
     */
    public function sendTemplateUsing(string $sender, string $password, string $recipient, string $subject, array $template): void
    {
        $config = [
            'transport' => 'smtp',
            'scheme' => 'smtps',
            'host' => 'smtp.gmail.com',
            'port' => 465,
            'username' => $sender,
            'password' => $password,
            'timeout' => 15,
        ];

        $localDomain = $this->localDomain();
        if ($localDomain !== null) {
            $config['local_domain'] = $localDomain;
        }

        $settings = Schema::hasTable('app_settings') ? AppSetting::current() : null;
        $senderName = $this->senderName($settings);
        $siteUrl = rtrim((string) config('app.url'), '/');
        $data = [
            'siteName' => $senderName,
            'brandColor' => $settings?->effectiveBrandPrimaryColor() ?: AppSetting::DEFAULT_BRAND_PRIMARY_COLOR,
            'brandSlogan' => trim((string) ($settings?->brand_slogan ?? '')),
            'brandLogoUrl' => $siteUrl !== '' ? $siteUrl.'/brand/favicon-192.png' : '',
            'heading' => $template['heading'],
            'greeting' => $template['greeting'] ?? null,
            'lines' => $template['lines'],
            'actionLabel' => $template['actionLabel'] ?? null,
            'actionUrl' => $template['actionUrl'] ?? null,
            'outro' => $template['outro'] ?? null,
        ];

        $mailer = Mail::build($config);
        $sent = $mailer->send(
            ['html' => 'emails.transactional', 'text' => 'emails.transactional-text'],
            $data,
            static function (Message $message) use ($sender, $senderName, $recipient, $subject): void {
                $message
                    ->from($sender, $senderName)
                    ->replyTo($sender, $senderName)
                    ->to($recipient)
                    ->subject($subject);
            },
        );
        if ($sent === null) {
            throw new RuntimeException('SMTP did not accept the message.');
        }
    }

    public function verifyAndSave(string $email, string $password): void
    {
        $this->sendTemplateUsing($email, $password, $email, 'Xác nhận kết nối gửi email', [
            'heading' => 'Kết nối gửi email đã sẵn sàng',
            'lines' => [
                'Hệ thống vừa gửi email kiểm tra để xác nhận cấu hình SMTP hoạt động bình thường.',
                'Bạn có thể bỏ qua hoặc lưu trữ email này.',
            ],
        ]);
        DB::table('gmail_smtp_settings')->upsert([[
            'id' => 1, 'email' => $email, 'encrypted_password' => Crypt::encryptString($password),
            'accepted_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]], ['id'], ['email', 'encrypted_password', 'accepted_at', 'updated_at']);
    }

    public function send(string $recipient, string $subject, string $body): void
    {
        $row = DB::table('gmail_smtp_settings')->where('id', 1)->first();
        if (! $row) {
            throw new RuntimeException('Gmail SMTP unavailable.');
        }
        $this->sendUsing($row->email, Crypt::decryptString($row->encrypted_password), $recipient, $subject, $body);
    }

    /**
     * @param  array{heading: string, greeting?: ?string, lines: list<string>, actionLabel?: ?string, actionUrl?: ?string, outro?: ?string}  $template
     */
    public function sendTemplate(string $recipient, string $subject, array $template): void
    {
        $row = DB::table('gmail_smtp_settings')->where('id', 1)->first();
        if (! $row) {
            throw new RuntimeException('Gmail SMTP unavailable.');
        }
        $this->sendTemplateUsing($row->email, Crypt::decryptString($row->encrypted_password), $recipient, $subject, $template);
    }

    private function localDomain(): ?string
    {
        $host = parse_url((string) config('app.url'), PHP_URL_HOST);

        return is_string($host) && $host !== '' ? $host : null;
    }

    private function senderName(?AppSetting $settings = null): string
    {
        $settings ??= Schema::hasTable('app_settings') ? AppSetting::current() : null;
        $brand = trim((string) ($settings?->brand_name ?? ''));
        if ($brand !== '') {
            return $brand;
        }

        $host = $this->localDomain();
        if ($host !== null && ! in_array($host, ['localhost', '127.0.0.1'], true) && ! str_ends_with($host, '.test')) {
            return $host;
        }

        return trim((string) config('seo.site_name', 'Mua Sắm Hoàn Tiền')) ?: 'Mua Sắm Hoàn Tiền';
    }
}
