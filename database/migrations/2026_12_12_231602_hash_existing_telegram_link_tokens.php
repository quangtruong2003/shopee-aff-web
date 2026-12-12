<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('telegram_link_tokens')->select(['id', 'token'])->chunkById(500, function ($tokens): void {
            foreach ($tokens as $token) {
                if (preg_match('/^[a-f0-9]{32}$/D', $token->token)) {
                    DB::table('telegram_link_tokens')->where('id', $token->id)->update(['token' => hash('sha256', $token->token)]);
                }
            }
        });
    }

    public function down(): void
    {
        // Hashes cannot be reversed. Old application versions require newly issued links.
    }
};
