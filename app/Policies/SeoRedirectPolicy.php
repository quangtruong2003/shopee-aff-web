<?php

namespace App\Policies;

use App\Models\SeoRedirect;
use App\Models\User;

class SeoRedirectPolicy
{
    public function viewAny(User $user): bool
    {
        return (bool) $user->is_admin;
    }

    public function view(User $user, SeoRedirect $model): bool
    {
        return (bool) $user->is_admin;
    }

    public function create(User $user): bool
    {
        return (bool) $user->is_admin;
    }

    public function update(User $user, SeoRedirect $model): bool
    {
        return (bool) $user->is_admin;
    }

    public function delete(User $user, SeoRedirect $model): bool
    {
        return (bool) $user->is_admin;
    }

    public function restore(User $user, SeoRedirect $model): bool
    {
        return false;
    }

    public function forceDelete(User $user, SeoRedirect $model): bool
    {
        return false;
    }
}
