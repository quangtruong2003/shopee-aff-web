<?php

namespace App\Services;

use App\Models\AppSetting;
use App\Models\BudgetBucket;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class BudgetGuardService
{
    private const TIMEZONE = 'Asia/Ho_Chi_Minh';

    /**
     * Atomically reserves `$amountVnd` from a single budget bucket using row-level locking.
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
            $bucket = $this->lockOrCreateBucket($bucketKey, $periodKey, $capVnd);

            if ((int) $bucket->spent_vnd + $amountVnd > $capVnd) {
                return false;
            }

            $bucket->spent_vnd = (int) $bucket->spent_vnd + $amountVnd;
            $bucket->cap_vnd = $capVnd;
            $bucket->save();

            return true;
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

        return DB::transaction(function () use ($requirements, $amountVnd): bool {
            /** @var list<array{bucket: BudgetBucket, cap_vnd: int}> $locked */
            $locked = [];

            foreach ($requirements as $req) {
                $bucket = $this->lockOrCreateBucket($req['bucket_key'], $req['period_key'], $req['cap_vnd']);
                if ((int) $bucket->spent_vnd + $amountVnd > $req['cap_vnd']) {
                    return false;
                }

                $locked[] = ['bucket' => $bucket, 'cap_vnd' => $req['cap_vnd']];
            }

            foreach ($locked as $entry) {
                $entry['bucket']->spent_vnd = (int) $entry['bucket']->spent_vnd + $amountVnd;
                $entry['bucket']->cap_vnd = $entry['cap_vnd'];
                $entry['bucket']->save();
            }

            return true;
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

    private function lockOrCreateBucket(string $bucketKey, string $periodKey, int $capVnd): BudgetBucket
    {
        $bucket = BudgetBucket::query()
            ->where('bucket_key', $bucketKey)
            ->where('period_key', $periodKey)
            ->lockForUpdate()
            ->first();

        if ($bucket !== null) {
            return $bucket;
        }

        try {
            DB::transaction(static function () use ($bucketKey, $periodKey, $capVnd): void {
                BudgetBucket::query()->create([
                    'bucket_key' => $bucketKey,
                    'period_key' => $periodKey,
                    'spent_vnd' => 0,
                    'cap_vnd' => max(0, $capVnd),
                ]);
            });
        } catch (UniqueConstraintViolationException) {
            // Another concurrent transaction won the initial bucket insert; lock it below.
        }

        return BudgetBucket::query()
            ->where('bucket_key', $bucketKey)
            ->where('period_key', $periodKey)
            ->lockForUpdate()
            ->firstOrFail();
    }
}
