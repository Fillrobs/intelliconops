<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('catalogue_promotion_batches', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('manifest_checksum', 64)->index();
            $table->unsignedSmallInteger('artifact_version');
            $table->string('source_environment', 64);
            $table->string('source_release_sha', 64);
            $table->string('status', 24)->index();
            $table->jsonb('summary');
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('applied_at');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('catalogue_promotion_batches');
    }
};
