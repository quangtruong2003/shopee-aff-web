<?php

use App\Support\VietnamBanks;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const REFERRAL_ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->string('referral_code', 16)->nullable()->unique();
            $table->foreignId('referred_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->index('referred_by_user_id');
            $table->string('referral_tier', 24)->default('bronze')->index();
            $table->boolean('referral_frozen')->default(false)->index();
            $table->string('referral_frozen_reason', 255)->nullable();
            $table->timestamp('referral_frozen_at')->nullable();
            $table->string('bank_account_hash', 64)->nullable()->index();
            $table->string('signup_ip_hash', 64)->nullable()->index();
            $table->string('signup_device_hash', 64)->nullable()->index();
        });

        Schema::table('cashback_orders', function (Blueprint $table): void {
            $table->bigInteger('boost_amount_vnd')->default(0);
            $table->string('boost_source', 64)->nullable();
            $table->boolean('margin_guardrail_applied')->default(false);
        });

        $this->backfillExistingUsers();
    }

    public function down(): void
    {
        Schema::table('cashback_orders', function (Blueprint $table): void {
            $table->dropColumn([
                'boost_amount_vnd',
                'boost_source',
                'margin_guardrail_applied',
            ]);
        });

        Schema::table('users', function (Blueprint $table): void {
            $table->dropForeign(['referred_by_user_id']);
            $table->dropIndex(['referred_by_user_id']);
            $table->dropUnique(['referral_code']);
            $table->dropIndex(['referral_tier']);
            $table->dropIndex(['referral_frozen']);
            $table->dropIndex(['bank_account_hash']);
            $table->dropIndex(['signup_ip_hash']);
            $table->dropIndex(['signup_device_hash']);
            $table->dropColumn([
                'referral_code',
                'referred_by_user_id',
                'referral_tier',
                'referral_frozen',
                'referral_frozen_reason',
                'referral_frozen_at',
                'bank_account_hash',
                'signup_ip_hash',
                'signup_device_hash',
            ]);
        });
    }

    private function backfillExistingUsers(): void
    {
        $appKey = (string) config('app.key', '');

        DB::table('users')
            ->select(['id', 'referral_code', 'bank_code', 'bank_account_number', 'bank_account_hash'])
            ->orderBy('id')
            ->chunkById(200, function ($users) use ($appKey): void {
                foreach ($users as $user) {
                    $updates = [];

                    if ($user->referral_code === null || trim((string) $user->referral_code) === '') {
                        $updates['referral_code'] = $this->generateUniqueReferralCode();
                    }

                    if ($user->bank_account_hash === null && $user->bank_code !== null && $user->bank_account_number !== null && $appKey !== '') {
                        $hash = $this->computeBankAccountHash((string) $user->bank_code, (string) $user->bank_account_number, $appKey);
                        if ($hash !== null) {
                            $updates['bank_account_hash'] = $hash;
                        }
                    }

                    if ($updates !== []) {
                        DB::table('users')->where('id', $user->id)->update($updates);
                    }
                }
            });
    }

    private function generateUniqueReferralCode(): string
    {
        $maxIndex = strlen(self::REFERRAL_ALPHABET) - 1;

        for ($attempt = 0; $attempt < 20; $attempt++) {
            $code = '';
            for ($i = 0; $i < 8; $i++) {
                $code .= self::REFERRAL_ALPHABET[random_int(0, $maxIndex)];
            }

            if (! DB::table('users')->where('referral_code', $code)->exists()) {
                return $code;
            }
        }

        throw new RuntimeException('Unable to generate a unique referral code during backfill.');
    }

    private function computeBankAccountHash(string $bankCode, string $rawAccountNumber, string $appKey): ?string
    {
        $normalizedBank = strtoupper(trim($bankCode));
        if ($normalizedBank === '') {
            return null;
        }

        $plainAccount = $rawAccountNumber;
        try {
            $plainAccount = Crypt::decryptString($rawAccountNumber);
        } catch (DecryptException) {
            // Fall back to raw value if not encrypted in legacy rows.
        }

        $normalizedAccount = VietnamBanks::normalizeAccountNumber((string) ($plainAccount ?? ''));
        if ($normalizedAccount === '') {
            return null;
        }

        return hash_hmac('sha256', $normalizedBank.'|'.$normalizedAccount, $appKey);
    }
};
