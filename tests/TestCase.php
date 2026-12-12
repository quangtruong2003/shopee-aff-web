<?php

namespace Tests;

use App\Models\User;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function actingAsVerifiedAdmin(User $user): static
    {
        return $this->actingAs($user, 'admin')->withSession(['admin.authentication' => [
            'id' => $user->getAuthIdentifier(),
            'password' => hash('sha256', (string) $user->getAuthPassword()),
            'expires' => now()->addMinutes(30)->timestamp,
        ]]);
    }
}
