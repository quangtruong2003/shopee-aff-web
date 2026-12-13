<?php

namespace App\Policies;

use App\Models\ConvertedLink;
use App\Models\User;

class ConvertedLinkPolicy
{
    public function viewAny(User $user): bool
    {
        return (bool) $user->is_admin;
    }

    public function view(User $user, ConvertedLink $model): bool
    {
        return (bool) $user->is_admin;
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, ConvertedLink $model): bool
    {
        return (bool) $user->is_admin;
    }

    public function delete(User $user, ConvertedLink $model): bool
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

    public function restore(User $user, ConvertedLink $model): bool
    {
        return false;
    }

    public function forceDelete(User $user, ConvertedLink $model): bool
    {
        return false;
    }
}
