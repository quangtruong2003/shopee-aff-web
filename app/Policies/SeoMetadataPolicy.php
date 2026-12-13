<?php

namespace App\Policies;

use App\Models\SeoMetadata;
use App\Models\User;

class SeoMetadataPolicy
{
    public function viewAny(User $user): bool
    {
        return (bool) $user->is_admin;
    }

    public function view(User $user, SeoMetadata $model): bool
    {
        return (bool) $user->is_admin;
    }

    public function create(User $user): bool
    {
        return (bool) $user->is_admin;
    }

    public function update(User $user, SeoMetadata $model): bool
    {
        return (bool) $user->is_admin;
    }

    public function delete(User $user, SeoMetadata $model): bool
    {
        return (bool) $user->is_admin;
    }

    public function restore(User $user, SeoMetadata $model): bool
    {
        return false;
    }

    public function forceDelete(User $user, SeoMetadata $model): bool
    {
        return false;
    }
}
