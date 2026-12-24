<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('converted_links', function (Blueprint $table): void {
            $table->string('short_code', 16)->nullable()->unique()->after('attribution_code');
        });
    }

    public function down(): void
    {
        Schema::table('converted_links', function (Blueprint $table): void {
            $table->dropUnique(['short_code']);
            $table->dropColumn('short_code');
        });
    }
};
