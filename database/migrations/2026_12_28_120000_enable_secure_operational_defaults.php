<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('app_settings')) {
            return;
        }

        $hasProfileReauth = Schema::hasColumn('app_settings', 'profile_reauth_required');
        $hasBankCooldown = Schema::hasColumn('app_settings', 'bank_cooldown_hours');
        $hasOperationalReauth = Schema::hasColumn('app_settings', 'admin_operational_reauth_required');

        Schema::table('app_settings', function (Blueprint $table) use ($hasProfileReauth, $hasBankCooldown, $hasOperationalReauth): void {
            if ($hasProfileReauth) {
                $table->boolean('profile_reauth_required')->default(true)->change();
            }

            if ($hasBankCooldown) {
                $table->unsignedInteger('bank_cooldown_hours')->default(24)->change();
            }

            if ($hasOperationalReauth) {
                $table->boolean('admin_operational_reauth_required')->default(true)->change();
            }
        });

        $updates = [];

        if ($hasProfileReauth) {
            $updates['profile_reauth_required'] = true;
        }

        if ($hasBankCooldown) {
            $updates['bank_cooldown_hours'] = 24;
        }

        if ($hasOperationalReauth) {
            $updates['admin_operational_reauth_required'] = true;
        }

        if ($updates !== []) {
            DB::table('app_settings')->update($updates);
        }

        Cache::forget('app_settings.current.v5');
    }

    public function down(): void
    {
        if (! Schema::hasTable('app_settings')) {
            return;
        }

        $hasProfileReauth = Schema::hasColumn('app_settings', 'profile_reauth_required');
        $hasBankCooldown = Schema::hasColumn('app_settings', 'bank_cooldown_hours');
        $hasOperationalReauth = Schema::hasColumn('app_settings', 'admin_operational_reauth_required');

        Schema::table('app_settings', function (Blueprint $table) use ($hasProfileReauth, $hasBankCooldown, $hasOperationalReauth): void {
            if ($hasProfileReauth) {
                $table->boolean('profile_reauth_required')->default(false)->change();
            }

            if ($hasBankCooldown) {
                $table->unsignedInteger('bank_cooldown_hours')->default(0)->change();
            }

            if ($hasOperationalReauth) {
                $table->boolean('admin_operational_reauth_required')->default(false)->change();
            }
        });

        Cache::forget('app_settings.current.v5');
    }
};
