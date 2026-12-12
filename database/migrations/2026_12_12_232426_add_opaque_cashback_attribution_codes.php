<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->string('attribution_code', 33)->nullable()->unique();
        });
        Schema::table('converted_links', function (Blueprint $table): void {
            $table->string('attribution_code', 33)->nullable()->unique();
        });
        Schema::table('cashback_orders', function (Blueprint $table): void {
            $table->boolean('attribution_review')->default(false)->index();
            $table->foreignId('attribution_reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('attribution_reviewed_at')->nullable();
            $table->text('attribution_review_note')->nullable();
        });

        DB::table('users')->whereNull('attribution_code')->select('id')->chunkById(500, function ($users): void {
            foreach ($users as $user) {
                DB::table('users')->where('id', $user->id)->whereNull('attribution_code')->update(['attribution_code' => 'a'.bin2hex(random_bytes(16))]);
            }
        });

        DB::table('cashback_orders')->whereNull('user_id')->whereNotNull('sub1')->whereNotIn('sub1', ['', 'guest'])->update(['attribution_review' => true]);
    }

    public function down(): void
    {
        throw new RuntimeException('Attribution history must not be downgraded.');
    }
};
