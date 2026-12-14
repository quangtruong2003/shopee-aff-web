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
        if ($lock) {
            $user = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
        }
        if ($user->merged_into_user_id === null) {
            return $user;
        }
        $query = DB::table('attribution_aliases');
        if ($lock) {
            $query->lockForUpdate();
        }
        $alias = $query->where('source_user_id', $user->id)->where('canonical_user_id', $user->merged_into_user_id)->where('attribution_code', $user->attribution_code)->first();
        if (! $alias) {
            throw new DomainException('Attribution alias không hợp lệ.');
        }
        $query = User::query()->whereKey($alias->canonical_user_id);
        $canonical = ($lock ? $query->lockForUpdate() : $query)->firstOrFail();
        self::assertActive($canonical);

        return $canonical;
    }

    public static function ledgerOwners(User $user): array
    {
        self::assertActive($user);

        return [$user->id, ...DB::table('attribution_aliases')->where('canonical_user_id', $user->id)->pluck('source_user_id')->all()];
    }
}
