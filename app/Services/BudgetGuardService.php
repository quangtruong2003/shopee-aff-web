<?php

namespace App\Services;

use App\Models\AppSetting;
use App\Models\BudgetBucket;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class BudgetGuardService
{
    private const TIMEZONE = 'Asia/Ho_Chi_Minh';

    /**
     * Atomically reserves `$amountVnd` from a single budget bucket.
     * Uses a conditional UPDATE (no SELECT FOR UPDATE after INSERT IGNORE) so two concurrent
     * requests for an already-existing bucket never deadlock upgrading S -> X locks.
     * Returns false without modifying spent_vnd if the cap would be breached.
     */
    public function consume(string $bucketKey, string $periodKey, int $amountVnd, int $capVnd): bool
    {
        if ($amountVnd < 0) {
            throw new InvalidArgumentException('Số tiền ngân sách tiêu thụ không được âm.');
        }

        if ($amountVnd === 0) {
            return true;
        }

        if ($capVnd <= 0 || $amountVnd > $capVnd) {
            return false;
        }

        return DB::transaction(function () use ($bucketKey, $periodKey, $amountVnd, $capVnd): bool {
            $this->ensureBucketExists($bucketKey, $periodKey, $capVnd);

            return $this->consumeAtomic($bucketKey, $periodKey, $amountVnd, $capVnd);
        });
    }

    /**
     * Atomically checks and consumes promo daily + monthly budgets (and optionally missions daily budget).
     * Locks buckets in deterministic key order to prevent deadlocks; if any cap would be exceeded,
     * zero buckets are mutated and false is returned.
     */
    public function consumePromoBudget(int $amountVnd, ?AppSetting $settings = null, bool $includeMissionsDaily = false): bool
    {
        if ($amountVnd < 0) {
            throw new InvalidArgumentException('Số tiền ngân sách tiêu thụ không được âm.');
        }

        if ($amountVnd === 0) {
            return true;
        }

        $cfg = $settings ?? AppSetting::current();
        $now = now(self::TIMEZONE);
        $dayKey = $now->format('Y-m-d');
        $monthKey = $now->format('Y-m');

        /** @var list<array{bucket_key: string, period_key: string, cap_vnd: int}> $requirements */
        $requirements = [];

        if ($includeMissionsDaily) {
            $requirements[] = [
                'bucket_key' => BudgetBucket::BUCKET_MISSIONS_DAILY,
                'period_key' => $dayKey,
                'cap_vnd' => $cfg->effectiveMissionsDailyBudgetVnd(),
            ];
        }

        $requirements[] = [
            'bucket_key' => BudgetBucket::BUCKET_PROMO_DAILY,
            'period_key' => $dayKey,
            'cap_vnd' => $cfg->effectivePromoDailyBudgetVnd(),
        ];

        $requirements[] = [
            'bucket_key' => BudgetBucket::BUCKET_PROMO_MONTHLY,
            'period_key' => $monthKey,
            'cap_vnd' => $cfg->effectivePromoMonthlyBudgetVnd(),
        ];

        foreach ($requirements as $req) {
            if ($req['cap_vnd'] <= 0 || $amountVnd > $req['cap_vnd']) {
                return false;
            }
        }

        // Deterministic sort order prevents cross-transaction deadlocks.
        usort($requirements, static fn (array $a, array $b): int => [$a['bucket_key'], $a['period_key']] <=> [$b['bucket_key'], $b['period_key']]);

        try {
            DB::transaction(function () use ($requirements, $amountVnd): void {
                foreach ($requirements as $req) {
                    $this->ensureBucketExists($req['bucket_key'], $req['period_key'], $req['cap_vnd']);
                    if (! $this->consumeAtomic($req['bucket_key'], $req['period_key'], $amountVnd, $req['cap_vnd'])) {
                        throw new BudgetCapExceededException('Budget cap would be exceeded.');
                    }
                }
            });
        } catch (BudgetCapExceededException) {
            return false;
        }

        return true;
    }

    /**
     * Refunds a previously consumed promo budget reservation into the recorded daily/monthly buckets.
     */
    public function refundPromoBudget(int $amountVnd, ?string $dayKey = null, ?string $monthKey = null): void
    {
        if ($amountVnd <= 0) {
            return;
        }

        /** @var list<array{bucket_key: string, period_key: string}> $targets */
        $targets = [];
        if ($dayKey !== null && trim($dayKey) !== '') {
            $targets[] = ['bucket_key' => BudgetBucket::BUCKET_PROMO_DAILY, 'period_key' => trim($dayKey)];
        }
        if ($monthKey !== null && trim($monthKey) !== '') {
            $targets[] = ['bucket_key' => BudgetBucket::BUCKET_PROMO_MONTHLY, 'period_key' => trim($monthKey)];
        }

        if ($targets === []) {
            return;
        }

        usort($targets, static fn (array $a, array $b): int => [$a['bucket_key'], $a['period_key']] <=> [$b['bucket_key'], $b['period_key']]);

        DB::transaction(function () use ($targets, $amountVnd): void {
            foreach ($targets as $target) {
                BudgetBucket::query()
                    ->where('bucket_key', $target['bucket_key'])
                    ->where('period_key', $target['period_key'])
                    ->update([
                        'spent_vnd' => DB::raw(
                            'CASE WHEN spent_vnd >= '.(int) $amountVnd
                            .' THEN spent_vnd - '.(int) $amountVnd.' ELSE 0 END'
                        ),
                        'updated_at' => now(),
                    ]);
            }
        });
    }

    public function remainingToday(string $bucketKey, int $capVnd): int
    {
        if ($capVnd <= 0) {
            return 0;
        }

        $now = now(self::TIMEZONE);
        $periodKey = $bucketKey === BudgetBucket::BUCKET_PROMO_MONTHLY
            ? $now->format('Y-m')
            : $now->format('Y-m-d');

        $spent = (int) (BudgetBucket::query()
            ->where('bucket_key', $bucketKey)
            ->where('period_key', $periodKey)
            ->value('spent_vnd') ?? 0);

        return max(0, $capVnd - $spent);
    }

    private function ensureBucketExists(string $bucketKey, string $periodKey, int $capVnd): void
    {
        if (BudgetBucket::query()
            ->where('bucket_key', $bucketKey)
            ->where('period_key', $periodKey)
            ->exists()) {
            return;
        }

        $now = now();
        BudgetBucket::query()->insertOrIgnore([
            'bucket_key' => $bucketKey,
            'period_key' => $periodKey,
            'spent_vnd' => 0,
            'cap_vnd' => max(0, $capVnd),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    private function consumeAtomic(string $bucketKey, string $periodKey, int $amountVnd, int $capVnd): bool
    {
        $affected = BudgetBucket::query()
            ->where('bucket_key', $bucketKey)
            ->where('period_key', $periodKey)
            ->whereRaw('spent_vnd + ? <= ?', [$amountVnd, $capVnd])
            ->update([
                'spent_vnd' => DB::raw('spent_vnd + '.(int) $amountVnd),
                'cap_vnd' => max(0, $capVnd),
                'updated_at' => now(),
            ]);

        return $affected === 1;
    }
}

final class BudgetCapExceededException extends \RuntimeException {}
