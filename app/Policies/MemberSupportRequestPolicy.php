<?php

namespace App\Policies;

use App\Models\MemberSupportRequest;
use App\Models\User;

class MemberSupportRequestPolicy
{
    public function viewAny(User $user): bool
    {
        return (bool) $user->is_admin;
    }

    public function view(User $user, MemberSupportRequest $model): bool
    {
        return (bool) $user->is_admin;
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, MemberSupportRequest $model): bool
    {
        return (bool) $user->is_admin;
    }

    public function delete(User $user, MemberSupportRequest $model): bool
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

    public function restore(User $user, MemberSupportRequest $model): bool
    {
        return false;
    }

    public function forceDelete(User $user, MemberSupportRequest $model): bool
    {
        return false;
    }
}
