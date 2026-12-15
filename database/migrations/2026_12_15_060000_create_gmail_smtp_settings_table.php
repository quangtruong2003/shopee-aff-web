<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('gmail_smtp_settings', function (Blueprint $table): void {
            $table->unsignedTinyInteger('id')->primary();
            $table->string('email');
            $table->text('encrypted_password');
            $table->timestamp('accepted_at');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        if (DB::table('gmail_smtp_settings')->exists()) {
            throw new RuntimeException('Remove SMTP credentials explicitly before rolling back.');
        }
        Schema::dropIfExists('gmail_smtp_settings');
    }
};
