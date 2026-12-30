<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('converted_links', function (Blueprint $table): void {
            $table->string('shortlink_provider', 48)->nullable()->after('short_code')->index();
        });
    }

    public function down(): void
    {
        Schema::table('converted_links', function (Blueprint $table): void {
            $table->dropIndex(['shortlink_provider']);
            $table->dropColumn('shortlink_provider');
        });
    }
};
