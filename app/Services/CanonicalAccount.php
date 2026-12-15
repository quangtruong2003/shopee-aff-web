<?php

namespace App\Services;

use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;

class CanonicalAccount
{
    public static function assertActive(User $user): void
    {
        if ($user->merged_into_user_id !== null) {
            throw new DomainException('Tài khoản đã hợp nhất. Vui lòng đăng nhập lại.');
        }
    }

    public static function resolve(User $user, bool $lock = false): User
    {
        if (! $lock) {
            if ($user->merged_into_user_id === null) {
                return $user;
            }
            $alias = DB::table('attribution_aliases')
                ->where('source_user_id', $user->id)
                ->where('canonical_user_id', $user->merged_into_user_id)
                ->where('attribution_code', $user->attribution_code)
                ->first();
            if (! $alias) {
                throw new DomainException('Attribution alias không hợp lệ.');
            }
            $canonical = User::query()->whereKey($alias->canonical_user_id)->firstOrFail();
            self::assertActive($canonical);

            return $canonical;
        }

        // Acquire multi-user locks in ascending ID order before locking attribution_aliases.
        $snapshot = User::query()->whereKey($user->id)->first(['id', 'merged_into_user_id']);
        if ($snapshot === null) {
            User::query()->whereKey($user->id)->firstOrFail();
        }

        $ids = array_values(array_unique(array_filter([
            (int) $user->id,
            $snapshot->merged_into_user_id !== null ? (int) $snapshot->merged_into_user_id : null,
        ])));
        sort($ids);
        $locked = User::query()->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        /** @var User $lockedUser */
        $lockedUser = $locked->get($user->id) ?? User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();

        if ($lockedUser->merged_into_user_id === null) {
            return $lockedUser;
        }

        $canonicalId = (int) $lockedUser->merged_into_user_id;
        /** @var User $canonical */
        $canonical = $locked->get($canonicalId) ?? User::query()->whereKey($canonicalId)->lockForUpdate()->firstOrFail();

        $alias = DB::table('attribution_aliases')
            ->where('source_user_id', $lockedUser->id)
            ->where('canonical_user_id', $canonicalId)
            ->where('attribution_code', $lockedUser->attribution_code)
            ->lockForUpdate()
            ->first();
        if (! $alias) {
            throw new DomainException('Attribution alias không hợp lệ.');
        }
        self::assertActive($canonical);

        return $canonical;
    }

    public static function ledgerOwners(User $user): array
    {
        self::assertActive($user);

        return [$user->id, ...DB::table('attribution_aliases')->where('canonical_user_id', $user->id)->pluck('source_user_id')->all()];
    }
}
