<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class WithdrawalOtpMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public string $otp,
        public int $amountVnd,
        public int $feeVnd,
        public int $netAmountVnd,
        public string $bankLabel,
        public string $maskedAccount,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Mã xác thực rút tiền — Hoàn Tiền Shopee');
    }

    public function content(): Content
    {
        return new Content(view: 'emails.withdrawal-otp');
    }
}
