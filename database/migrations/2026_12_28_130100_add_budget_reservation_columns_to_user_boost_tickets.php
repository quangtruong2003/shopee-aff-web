<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('user_boost_tickets')) {
            return;
        }

        Schema::table('user_boost_tickets', function (Blueprint $table): void {
            if (! Schema::hasColumn('user_boost_tickets', 'budget_reserved_vnd')) {
                $table->unsignedBigInteger('budget_reserved_vnd')->default(0);
            }
            if (! Schema::hasColumn('user_boost_tickets', 'budget_refunded_vnd')) {
                $table->unsignedBigInteger('budget_refunded_vnd')->default(0);
            }
            if (! Schema::hasColumn('user_boost_tickets', 'applied_bonus_vnd')) {
                $table->unsignedBigInteger('applied_bonus_vnd')->default(0);
            }
            if (! Schema::hasColumn('user_boost_tickets', 'budget_day_key')) {
                $table->string('budget_day_key', 10)->nullable();
            }
            if (! Schema::hasColumn('user_boost_tickets', 'budget_month_key')) {
                $table->string('budget_month_key', 7)->nullable();
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('user_boost_tickets')) {
            return;
        }

        Schema::table('user_boost_tickets', function (Blueprint $table): void {
            $table->dropColumn([
                'budget_reserved_vnd',
                'budget_refunded_vnd',
                'applied_bonus_vnd',
                'budget_day_key',
                'budget_month_key',
            ]);
        });
    }
};
