<?php

namespace App\Services;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

class GmailSmtp
{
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
        $mailer = Mail::build([
            'transport' => 'smtp',
            'scheme' => 'smtps',
            'host' => 'smtp.gmail.com',
            'port' => 465,
            'username' => $sender,
            'password' => $password,
            'timeout' => 15,
        ]);
        $sent = $mailer->raw($body, fn ($message) => $message->from($sender, 'Hoàn tiền Shopee')->to($recipient)->subject($subject));
        if ($sent === null) {
            throw new RuntimeException('SMTP did not accept the message.');
        }
    }

    public function verifyAndSave(string $email, string $password): void
    {
        $this->sendUsing($email, $password, $email, 'Kiểm tra SMTP – Hoàn tiền Shopee', 'Gmail SMTP đã chấp nhận email kiểm tra. Không có mã OTP hoặc thông tin tài khoản trong email này.');
        DB::table('gmail_smtp_settings')->upsert([[
            'id' => 1, 'email' => $email, 'encrypted_password' => Crypt::encryptString($password),
            'accepted_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]], ['id'], ['email', 'encrypted_password', 'accepted_at', 'updated_at']);
    }

    public function send(string $recipient, string $subject, string $body): void
    {
        if (! Schema::hasTable('gmail_smtp_settings')) {
            throw new RuntimeException('Gmail SMTP unavailable.');
        }
        $row = DB::table('gmail_smtp_settings')->where('id', 1)->first();
        if (! $row) {
            throw new RuntimeException('Gmail SMTP unavailable.');
        }
        $this->sendUsing($row->email, Crypt::decryptString($row->encrypted_password), $recipient, $subject, $body);
    }
}
