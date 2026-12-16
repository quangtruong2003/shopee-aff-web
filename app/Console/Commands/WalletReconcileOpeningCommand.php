<?php

namespace App\Console\Commands;

use App\Services\WalletOpeningReconciliationService;
use DomainException;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\ModelNotFoundException;

class WalletReconcileOpeningCommand extends Command
{
    protected $signature = 'wallet:reconcile-opening
        {--user= : Target user ID}
        {--bucket=available : Balance bucket (available|pending)}
        {--mode= : Reconciliation mode (reverse-test-balance|retain-liability)}
        {--expected-opening= : Expected pre-ledger opening balance in VND}
        {--operation-id= : UUID idempotency key}
        {--approved-by= : Admin user ID (required with --apply)}
        {--actor= : Audit actor label}
        {--reason= : Audit reason (15-500 chars)}
        {--apply : Commit writes (default is dry-run)}';

    protected $description = 'Dry-run or apply an audited append-only opening-balance reconciliation without mutating historical ledger rows.';

    public function handle(WalletOpeningReconciliationService $service): int
    {
        $userRaw = $this->option('user');
        $expectedRaw = $this->option('expected-opening');
        $approvedRaw = $this->option('approved-by');

        if (! is_string($userRaw) || ! ctype_digit($userRaw) || (int) $userRaw <= 0) {
            $this->error('Option --user must be a positive integer.');

            return self::FAILURE;
        }

        if (! is_string($expectedRaw) || ! preg_match('/^-?[1-9][0-9]*$/D', $expectedRaw)) {
            $this->error('Option --expected-opening must be a non-zero integer.');

            return self::FAILURE;
        }

        $approvedBy = null;
        if ($approvedRaw !== null && $approvedRaw !== '') {
            if (! is_string($approvedRaw) || ! ctype_digit($approvedRaw) || (int) $approvedRaw <= 0) {
                $this->error('Option --approved-by must be a positive integer when provided.');

                return self::FAILURE;
            }
            $approvedBy = (int) $approvedRaw;
        }

        try {
            $result = $service->reconcile(
                userId: (int) $userRaw,
                bucket: (string) $this->option('bucket'),
                mode: (string) $this->option('mode'),
                expectedOpening: (int) $expectedRaw,
                operationId: (string) $this->option('operation-id'),
                actorLabel: (string) $this->option('actor'),
                reason: (string) $this->option('reason'),
                approvedBy: $approvedBy,
                apply: (bool) $this->option('apply'),
            );
        } catch (DomainException|ModelNotFoundException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->line(json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }
}
