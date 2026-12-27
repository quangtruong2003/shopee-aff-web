<?php

namespace App\Jobs;

use App\Services\GmailSmtp;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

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
        public string $token,
        public string $subject,
        public array $template,
        public string $rateKey,
        public string $globalRateKey,
    ) {}

    public function handle(GmailSmtp $smtp): void
    {
        $smtp->sendTemplate($this->recipient, $this->subject, $this->template);
    }

    public function failed(Throwable $exception): void
    {
        Log::warning('auth.password_reset.send_failed', [
            'exception_class' => $exception::class,
        ]);

        $table = (string) config('auth.passwords.users.table', 'password_reset_tokens');
        $row = DB::table($table)->where('email', $this->recipient)->first();
        if (! $row || ! Hash::check($this->token, (string) $row->token)) {
            return;
        }

        DB::table($table)->where('email', $this->recipient)->delete();
        foreach ([$this->rateKey, $this->globalRateKey] as $key) {
            if (RateLimiter::attempts($key) > 0) {
                RateLimiter::decrement($key, 3600);
            }
        }
    }
}
