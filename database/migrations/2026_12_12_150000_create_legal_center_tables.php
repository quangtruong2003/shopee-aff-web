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
            $table->boolean('legal_registration_pending')->default(false);
        });
        Schema::create('legal_documents', function (Blueprint $table): void {
            $table->id();
            $table->string('kind', 24);
            $table->string('version', 32);
            $table->string('title');
            $table->json('sections');
            $table->timestamp('published_at')->nullable();
            $table->timestamp('effective_at')->nullable();
            $table->timestamps();
            $table->unique(['kind', 'version']);
        });
        Schema::create('legal_acceptances', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('legal_document_id')->constrained()->restrictOnDelete();
            $table->timestamp('accepted_at');
            $table->unique(['user_id', 'legal_document_id']);
        });
        Schema::create('privacy_requests', function (Blueprint $table): void {
            $table->id();
            $table->uuid('reference')->unique();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->string('kind', 32);
            $table->string('status', 24)->default('received');
            $table->text('message');
            $table->timestamp('response_due_at');
            $table->timestamp('completion_due_at')->nullable();
            $table->timestamp('first_response_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();
        });
        Schema::create('privacy_request_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('privacy_request_id')->constrained()->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->string('status', 24);
            $table->text('message');
            $table->timestamp('created_at');
        });
        foreach (require database_path('legal/initial-2026-12.php') as $kind => $document) {
            DB::table('legal_documents')->insert([
                'kind' => $kind, 'version' => '1.0', 'title' => $document['title'],
                'sections' => json_encode($document['sections'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                'published_at' => now(), 'effective_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('privacy_request_events');
        Schema::dropIfExists('privacy_requests');
        Schema::dropIfExists('legal_acceptances');
        Schema::dropIfExists('legal_documents');
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn('legal_registration_pending');
        });
    }
};
