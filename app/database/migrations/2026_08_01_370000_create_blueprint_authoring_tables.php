<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('automation_knowledge_sources', function (Blueprint $table) {
            $table->id();
            $table->string('title');
            $table->string('slug')->unique();
            $table->string('category', 64);
            $table->string('provider', 32)->nullable();
            $table->string('os_family', 32)->nullable();
            $table->jsonb('tags')->nullable();
            $table->text('content');
            $table->string('checksum', 64);
            $table->boolean('is_approved')->default(false)->index();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->timestamps();

            $table->index(['provider', 'os_family', 'is_approved'], 'automation_knowledge_scope_index');
        });

        Schema::create('blueprint_ai_generations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('blueprint_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->string('generator', 64);
            $table->string('model')->nullable();
            $table->string('prompt_sha256', 64);
            $table->jsonb('knowledge_source_ids')->nullable();
            $table->string('output_checksum', 64)->nullable();
            $table->string('status', 24)->index();
            $table->jsonb('validation_errors')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('blueprint_ai_generations');
        Schema::dropIfExists('automation_knowledge_sources');
    }
};
