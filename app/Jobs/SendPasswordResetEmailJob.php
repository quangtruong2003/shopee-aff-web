<?php

namespace App\Jobs;

use App\Services\GmailSmtp;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class SendPasswordResetEmailJob implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var array<int, int> */
    public array $backoff = [10, 60, 180];

    /**
     * @param  array{heading: string, greeting?: ?string, lines: list<string>, actionLabel?: ?string, actionUrl?: ?string, outro?: ?string}  $template
     */
    public function __construct(
        public string $recipient,
        public string $subject,
        public array $template,
    ) {}

    public function handle(GmailSmtp $smtp): void
    {
        $smtp->sendTemplate($this->recipient, $this->subject, $this->template);
    }
}
