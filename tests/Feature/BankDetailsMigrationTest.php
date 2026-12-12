<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Tests\TestCase;

class BankDetailsMigrationTest extends TestCase
{
    use DatabaseTruncation;

    #[RunInSeparateProcess]
    public function test_bank_encryption_migrates_legacy_data_and_preserves_ciphertext_when_retried(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->string('bank_account_number')->nullable()->change();
            $table->string('bank_account_name')->nullable()->change();
            $table->dropColumn('bank_changed_at');
        });
        $existing = User::factory()->create();
        $noBank = User::factory()->create();
        $legacy = ['bank_account_number' => '0001234567', 'bank_account_name' => 'SYNTHETIC ACCOUNT'];
        try {
            $row = DB::table('users')->where('id', $existing->id);
            $row->update($legacy);

            $migration = require database_path('migrations/2026_12_12_232048_encrypt_bank_details_and_track_changes.php');
            $migration->up();

            $encrypted = (array) $row->first(array_keys($legacy));
            foreach ($legacy as $field => $plaintext) {
                $this->assertNotSame($plaintext, $encrypted[$field]);
                $this->assertSame($plaintext, $existing->fresh()->getAttribute($field));
                $this->assertArrayNotHasKey($field, $existing->fresh()->toArray());
                $this->assertNull($noBank->fresh()->getAttribute($field));
            }
            $this->assertFalse($existing->fresh()->bankInCooldown());
            $migration->up();
            $this->assertSame($encrypted, (array) $row->first(array_keys($legacy)));

            $this->expectException(\RuntimeException::class);
            $migration->down();
        } finally {
            $existing->delete();
            $noBank->delete();
        }
    }
}
