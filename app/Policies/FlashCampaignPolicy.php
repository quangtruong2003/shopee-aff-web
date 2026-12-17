<?php

namespace App\Policies;

use App\Models\FlashCampaign;
use App\Models\User;

class FlashCampaignPolicy
{
    public function viewAny(User $user): bool
    {
        return (bool) $user->is_admin;
    }

    public function view(User $user, FlashCampaign $model): bool
    {
        return (bool) $user->is_admin;
    }

    public function create(User $user): bool
    {
        return (bool) $user->is_admin;
    }

    public function update(User $user, FlashCampaign $model): bool
    {
        return (bool) $user->is_admin;
    }

    public function delete(User $user, FlashCampaign $model): bool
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

    public function restore(User $user, FlashCampaign $model): bool
    {
        return false;
    }

    public function forceDelete(User $user, FlashCampaign $model): bool
    {
        return false;
    }
}
