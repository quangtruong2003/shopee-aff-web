<?php

namespace App\Policies;

use App\Models\AffiliateAccount;
use App\Models\User;

class AffiliateAccountPolicy
{
    public function viewAny(User $user): bool
    {
        return (bool) $user->is_admin;
    }

    public function view(User $user, AffiliateAccount $model): bool
    {
        return (bool) $user->is_admin;
    }

    public function create(User $user): bool
    {
        return (bool) $user->is_admin;
    }

    public function update(User $user, AffiliateAccount $model): bool
    {
        return (bool) $user->is_admin;
    }

    public function delete(User $user, AffiliateAccount $model): bool
    {
        return (bool) $user->is_admin;
    }

    public function deleteAny(User $user): bool
    {
        return (bool) $user->is_admin;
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

    public function restore(User $user, AffiliateAccount $model): bool
    {
        return false;
    }

    public function forceDelete(User $user, AffiliateAccount $model): bool
    {
        return false;
    }
}
