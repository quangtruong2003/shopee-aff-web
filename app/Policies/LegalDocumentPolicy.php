<?php

namespace App\Policies;

use App\Models\LegalDocument;
use App\Models\User;

class LegalDocumentPolicy
{
    public function viewAny(User $user): bool
    {
        return (bool) $user->is_admin;
    }

    public function view(User $user, LegalDocument $model): bool
    {
        return (bool) $user->is_admin;
    }

    public function create(User $user): bool
    {
        return (bool) $user->is_admin;
    }

    public function update(User $user, LegalDocument $model): bool
    {
        return (bool) $user->is_admin && $model->published_at === null;
    }

    public function delete(User $user, LegalDocument $model): bool
    {
        return (bool) $user->is_admin && $model->published_at === null;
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

    public function restore(User $user, LegalDocument $model): bool
    {
        return false;
    }

    public function forceDelete(User $user, LegalDocument $model): bool
    {
        return false;
    }
}
