<?php

namespace App\Policies;

use App\Models\User;
use App\Models\VipSubscription;

class VipSubscriptionPolicy
{
    public function viewAny(User $user): bool
    {
        return (bool) $user->is_admin;
    }

    public function view(User $user, VipSubscription $model): bool
    {
        return (bool) $user->is_admin;
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, VipSubscription $model): bool
    {
        return (bool) $user->is_admin;
    }

    public function delete(User $user, VipSubscription $model): bool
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

    public function restore(User $user, VipSubscription $model): bool
    {
        return false;
    }

    public function forceDelete(User $user, VipSubscription $model): bool
    {
        return false;
    }
}
