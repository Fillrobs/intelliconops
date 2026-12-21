<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_day2_artifacts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('ai_day2_operation_id');
            $table->foreignId('vm_id')->constrained('virtual_machines')->cascadeOnDelete();
            $table->foreignId('owner_user_id')->constrained('users')->cascadeOnDelete();
            $table->string('kind', 32);
            $table->unsignedSmallInteger('schema_version')->default(1);
            $table->string('disk', 64);
            $table->string('storage_key', 512)->unique();
            $table->string('display_name', 128);
            $table->string('mime_type', 128)->default('application/json');
            $table->unsignedBigInteger('size_bytes');
            $table->char('sha256', 64);
            $table->jsonb('metadata_json')->nullable();
            $table->timestampTz('collected_at');
            $table->timestampTz('expires_at')->nullable()->index();
            $table->timestampsTz();

            $table->foreign('ai_day2_operation_id')->references('id')->on('ai_day2_operations')->cascadeOnDelete();
            $table->index(['ai_day2_operation_id', 'kind']);
            $table->index(['vm_id', 'owner_user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_day2_artifacts');
    }
};
