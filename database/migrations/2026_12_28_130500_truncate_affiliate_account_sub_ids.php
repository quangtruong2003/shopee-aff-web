<?php

use App\Models\AffiliateAccount;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $columns = ['default_sub1', 'default_sub2', 'default_sub3'];

        DB::table('affiliate_accounts')
            ->select(['id', ...$columns])
            ->chunkById(500, function ($rows) use ($columns): void {
                foreach ($rows as $row) {
                    $updates = [];
                    foreach ($columns as $column) {
                        $value = $row->{$column};
                        if (! is_string($value) || mb_strlen($value) <= AffiliateAccount::MAX_SUB_ID_LENGTH) {
                            continue;
                        }

                        $updates[$column] = mb_substr($value, 0, AffiliateAccount::MAX_SUB_ID_LENGTH);
                    }

                    if ($updates !== []) {
                        DB::table('affiliate_accounts')->where('id', $row->id)->update($updates);
                    }
                }
            }, 'id', 'id');
    }

    public function down(): void
    {
        // Truncated sub IDs cannot be restored; shortening is required by Shopee's 50-character limit.
    }
};
