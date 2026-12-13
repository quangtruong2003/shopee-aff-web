<?php

namespace App\Policies;

use App\Models\PrivacyRequest;
use App\Models\User;

class PrivacyRequestPolicy
{
    public function viewAny(User $user): bool
    {
        return (bool) $user->is_admin;
    }

    public function view(User $user, PrivacyRequest $model): bool
    {
        return (bool) $user->is_admin;
    }

    public function create(User $user): bool
    {
        return (bool) $user->is_admin;
    }

    public function update(User $user, PrivacyRequest $model): bool
    {
        return (bool) $user->is_admin;
    }

    public function delete(User $user, PrivacyRequest $model): bool
    {
        return (bool) $user->is_admin;
    }

    public function restore(User $user, PrivacyRequest $model): bool
    {
        return false;
    }

    public function forceDelete(User $user, PrivacyRequest $model): bool
    {
        return false;
    }
}
