<?php

namespace App\Console\Commands;

use App\Models\AppSetting;
use App\Services\GmailSmtp;
use App\Services\LedgerIntegrity;
use App\Services\TelegramRuntime;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class TelegramReadinessCommand extends Command
{
    protected $signature = 'telegram:readiness
        {--strict : Exit nonzero for missing dark-launch production prerequisites}
        {--cutover : Also require live Telegram First financial writes to be configured and active}';

    protected $description = 'Read-only Telegram First operational preflight (no secrets or member records)';

    public function handle(LedgerIntegrity $ledger): int
    {
        $settings = AppSetting::current(true);
        $mailer = config('mail.mailers.'.config('mail.default').'.transport');
        $queue = config('queue.default');
        $mismatches = $ledger->mismatchedCount();

        $checks = [
            'https_origin' => str_starts_with((string) config('app.url'), 'https://'),
            'bot_configured' => $settings->effectiveTelegramBotToken() !== '' && filled($settings->effectiveTelegramBotUsername()),
            'webhook_secret_configured' => $settings->effectiveTelegramWebhookSecret() !== '',
            'mail_transport_configured' => app(GmailSmtp::class)->status() !== null || in_array($mailer, ['smtp', 'sendmail', 'ses', 'ses-v2', 'postmark', 'mailgun', 'resend'], true),
            'atomic_database_queue' => $queue === 'database' && (config('queue.connections.database.connection') ?? config('database.default')) === config('database.default')
                && ! config('queue.connections.database.after_commit') && (int) config('queue.connections.database.retry_after') > 80,
            'shared_cache' => config('cache.default') === 'database' || config('cache.default') === 'redis',
            'ledger_totals_match' => $mismatches === 0,
            'email_payout_policy' => TelegramRuntime::emailRequired(),
        ];

        $financialConfigured = (bool) config('services.telegram.financial_writes_enabled');
        $financialActive = Schema::hasTable('telegram_runtime_flags')
            ? TelegramRuntime::enabled('financial_writes_enabled')
            : $financialConfigured;

        $cutoverChecks = [
            'financial_rollout_configured' => $financialConfigured,
            'financial_writes_active' => $financialActive,
        ];

        $this->line(json_encode([
            'checks' => $checks,
            'cutover_checks' => $cutoverChecks,
            'ledger_mismatches' => $mismatches,
            'queue_pending' => DB::table('jobs')->count(),
            'queue_failed' => DB::table('failed_jobs')->count(),
            'flags' => collect(TelegramRuntime::FLAGS)->mapWithKeys(fn ($flag) => [$flag => (Schema::hasTable('telegram_runtime_flags') ? TelegramRuntime::enabled($flag) : (bool) config('services.telegram.'.$flag))])->all(),
            'limits' => 'Configuration and aggregate checks only; actual email delivery, device tests, restore and external latency require separate evidence.',
        ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

        $strictFailed = ($this->option('strict') || $this->option('cutover')) && in_array(false, $checks, true);
        $cutoverFailed = $this->option('cutover') && in_array(false, $cutoverChecks, true);

        return ($strictFailed || $cutoverFailed) ? self::FAILURE : self::SUCCESS;
    }
}
