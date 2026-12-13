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
        Schema::table('app_settings', function (Blueprint $table): void {
            $table->boolean('admin_operational_reauth_required')->default(false)->change();
        });
        DB::table('app_settings')->update(['admin_operational_reauth_required' => false]);
        Cache::forget('app_settings.current.v3');
    }

    public function down(): void
    {
        Schema::table('app_settings', function (Blueprint $table): void {
            $table->boolean('admin_operational_reauth_required')->default(true)->change();
        });
    }
};
