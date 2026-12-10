<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('app_settings', function (Blueprint $table) {
            $table->text('telegram_bot_token')->nullable()->after('telegram_bot_username');
            $table->text('telegram_webhook_secret')->nullable()->after('telegram_bot_token');
            $table->string('telegram_webhook_url', 500)->nullable()->after('telegram_webhook_secret');
            $table->text('telegram_welcome_message')->nullable()->after('telegram_webhook_url');
            $table->string('google_client_id', 255)->nullable()->after('telegram_welcome_message');
            $table->text('google_client_secret')->nullable()->after('google_client_id');
            $table->string('google_redirect_uri', 500)->nullable()->after('google_client_secret');
        });
    }

    public function down(): void
    {
        Schema::table('app_settings', function (Blueprint $table) {
            $table->dropColumn([
                'telegram_bot_token',
                'telegram_webhook_secret',
                'telegram_webhook_url',
                'telegram_welcome_message',
                'google_client_id',
                'google_client_secret',
                'google_redirect_uri',
            ]);
        });
    }
};
