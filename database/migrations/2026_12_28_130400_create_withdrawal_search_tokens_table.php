<?php

use App\Models\Withdrawal;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create(Withdrawal::SEARCH_TOKEN_TABLE, function (Blueprint $table): void {
            $table->id();
            $table->foreignId('withdrawal_id')->constrained('withdrawals')->cascadeOnDelete();
            $table->string('scope', 8);
            $table->char('token', 64);
            $table->unique(['withdrawal_id', 'scope', 'token'], 'withdrawal_search_tokens_unique');
            $table->index(['scope', 'token', 'withdrawal_id'], 'withdrawal_search_tokens_lookup');
        });

        DB::table('withdrawals')
            ->select(['id', 'bank_account_number', 'bank_account_name'])
            ->chunkById(500, function ($rows): void {
                $inserts = [];

                foreach ($rows as $row) {
                    $accountNumber = $this->decryptOrNull($row->bank_account_number);
                    $accountName = $this->decryptOrNull($row->bank_account_name);

                    foreach (Withdrawal::searchTokenRows($accountNumber, $accountName) as $token) {
                        $inserts[] = [
                            'withdrawal_id' => $row->id,
                            'scope' => $token['scope'],
                            'token' => $token['token'],
                        ];
                    }

                    if (count($inserts) >= 1000) {
                        DB::table(Withdrawal::SEARCH_TOKEN_TABLE)->insertOrIgnore($inserts);
                        $inserts = [];
                    }
                }

                if ($inserts !== []) {
                    DB::table(Withdrawal::SEARCH_TOKEN_TABLE)->insertOrIgnore($inserts);
                }
            }, 'id', 'id');
    }

    public function down(): void
    {
        Schema::dropIfExists(Withdrawal::SEARCH_TOKEN_TABLE);
    }

    private function decryptOrNull(?string $ciphertext): ?string
    {
        if ($ciphertext === null || $ciphertext === '') {
            return null;
        }

        try {
            return Crypt::decryptString($ciphertext);
        } catch (DecryptException) {
            return null;
        }
    }
};
