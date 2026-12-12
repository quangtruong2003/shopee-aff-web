<?php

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
        Schema::table('users', function (Blueprint $table): void {
            $table->text('bank_account_number')->nullable()->change();
            $table->text('bank_account_name')->nullable()->change();
        });
        Schema::table('withdrawals', function (Blueprint $table): void {
            $table->text('bank_account_number')->change();
            $table->text('bank_account_name')->change();
        });
        if (! Schema::hasColumn('users', 'bank_changed_at')) {
            Schema::table('users', function (Blueprint $table): void {
                $table->timestamp('bank_changed_at')->nullable();
            });
        }

        DB::transaction(function (): void {
            foreach (['users', 'withdrawals'] as $table) {
                DB::table($table)->select(['id', 'bank_account_number', 'bank_account_name'])->chunkById(500, function ($rows) use ($table): void {
                    foreach ($rows as $row) {
                        $updates = [];
                        foreach (['bank_account_number', 'bank_account_name'] as $column) {
                            if ($row->{$column} === null) {
                                continue;
                            }
                            try {
                                Crypt::decryptString($row->{$column});
                            } catch (DecryptException) {
                                $updates[$column] = Crypt::encryptString($row->{$column});
                            }
                        }
                        if ($updates !== []) {
                            DB::table($table)->where('id', $row->id)->update($updates);
                        }
                    }
                });
            }
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Bank encryption requires a forward-compatible release or a tested backup restore; plaintext downgrade is prohibited.');
    }
};
