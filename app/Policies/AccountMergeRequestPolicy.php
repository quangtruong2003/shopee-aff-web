<?php

namespace App\Policies;

use App\Models\AccountMergeRequest;
use App\Models\User;

class AccountMergeRequestPolicy
{
    public function viewAny(User $user): bool
    {
        return (bool) $user->is_admin;
    }

    public function view(User $user, AccountMergeRequest $model): bool
    {
        return (bool) $user->is_admin;
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, AccountMergeRequest $model): bool
    {
        return (bool) $user->is_admin && $model->status === 'review';
    }

    public function delete(User $user, AccountMergeRequest $model): bool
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

    public function restore(User $user, AccountMergeRequest $model): bool
    {
        return false;
    }

    public function forceDelete(User $user, AccountMergeRequest $model): bool
    {
        return false;
    }
}
