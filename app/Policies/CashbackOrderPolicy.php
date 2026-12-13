<?php

namespace App\Policies;

use App\Models\CashbackOrder;
use App\Models\User;

class CashbackOrderPolicy
{
    public function viewAny(User $user): bool
    {
        return (bool) $user->is_admin;
    }

    public function view(User $user, CashbackOrder $model): bool
    {
        return (bool) $user->is_admin;
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, CashbackOrder $model): bool
    {
        return (bool) $user->is_admin;
    }

    public function delete(User $user, CashbackOrder $model): bool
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

    public function restore(User $user, CashbackOrder $model): bool
    {
        return false;
    }

    public function forceDelete(User $user, CashbackOrder $model): bool
    {
        return false;
    }
}
