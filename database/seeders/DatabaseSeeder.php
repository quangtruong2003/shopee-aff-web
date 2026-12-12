<?php

namespace Database\Seeders;

use App\Models\AppSetting;
use App\Models\User;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    public function run(): void
    {
        AppSetting::current();

        User::query()->firstOrCreate(
            ['email' => 'admin@shopee-aff.test'],
            [
                'name' => 'Admin',
                'password' => 'password',
            ]
        )->forceFill(['is_admin' => true])->save();
    }
}
