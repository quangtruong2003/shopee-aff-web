<?php

namespace App\Policies;

use App\Models\Article;
use App\Models\User;

class ArticlePolicy
{
    public function viewAny(User $user): bool
    {
        return (bool) $user->is_admin;
    }

    public function view(User $user, Article $model): bool
    {
        return (bool) $user->is_admin;
    }

    public function create(User $user): bool
    {
        return (bool) $user->is_admin;
    }

    public function update(User $user, Article $model): bool
    {
        return (bool) $user->is_admin;
    }

    public function delete(User $user, Article $model): bool
    {
        return (bool) $user->is_admin;
    }

    public function restore(User $user, Article $model): bool
    {
        return false;
    }

    public function forceDelete(User $user, Article $model): bool
    {
        return false;
    }
}
