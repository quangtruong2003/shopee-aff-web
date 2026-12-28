<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('users', 'session_epoch')) {
            Schema::table('users', function (Blueprint $table): void {
                $table->unsignedInteger('session_epoch')->default(0);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('users', 'session_epoch')) {
            Schema::table('users', function (Blueprint $table): void {
                $table->dropColumn('session_epoch');
            });
        }
    }
};
