<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('request_snapshots', function (Blueprint $table) {
            $table->foreignId('blueprint_version_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('bundle_checksum', 64)->nullable();
        });
        Schema::create('blueprint_execution_decisions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('provisioning_job_id')->unique()->constrained()->restrictOnDelete();
            $table->foreignId('blueprint_version_id')->constrained()->restrictOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->jsonb('actor_snapshot');
            $table->string('bundle_checksum', 64);
            $table->string('request_checksum', 64);
            $table->string('decision', 24);
            $table->text('comment')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('blueprint_execution_decisions');
        Schema::table('request_snapshots', function (Blueprint $table) {
            $table->dropConstrainedForeignId('blueprint_version_id');
            $table->dropColumn('bundle_checksum');
        });
    }
};
