<?php

namespace Tests;

use App\Models\AppSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function actingAsVerifiedAdmin(User $user): static
    {
        return $this->actingAs($user, 'admin')->withSession(['admin.authentication' => [
            'id' => $user->getAuthIdentifier(),
            'password' => hash('sha256', (string) $user->getAuthPassword()),
            'authenticated_at' => now()->timestamp,
            'last_activity_at' => now()->timestamp,
            'expires' => now()->addMinutes(AppSetting::current()->sessionLifetimeMinutes())->timestamp,
        ]]);
    }
}
