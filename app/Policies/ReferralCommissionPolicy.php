<?php

namespace App\Policies;

use App\Models\ReferralCommission;
use App\Models\User;

class ReferralCommissionPolicy
{
    public function viewAny(User $user): bool
    {
        return (bool) $user->is_admin;
    }

    public function view(User $user, ReferralCommission $model): bool
    {
        return (bool) $user->is_admin;
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, ReferralCommission $model): bool
    {
        return (bool) $user->is_admin;
    }

    public function delete(User $user, ReferralCommission $model): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }

    public function forceDeleteAny(User $user): bool
    {
        return false;
    }

    public function restoreAny(User $user): bool
    {
        return false;
    }

    public function reorder(User $user): bool
    {
        return false;
    }

    public function restore(User $user, ReferralCommission $model): bool
    {
        return false;
    }

    public function forceDelete(User $user, ReferralCommission $model): bool
    {
        return false;
    }
}
