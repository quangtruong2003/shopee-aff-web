<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['analytics_daily', 'analytics_monthly'] as $name) {
            Schema::create($name, function (Blueprint $table): void {
                $table->date('period');
                $table->string('metric', 24);
                $table->string('dimension', 32);
                $table->unsignedBigInteger('count')->default(0);
                $table->primary(['period', 'metric', 'dimension']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('analytics_monthly');
        Schema::dropIfExists('analytics_daily');
    }
};
