<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('blueprint_execution_decisions', function (Blueprint $table) {
            $table->timestampTz('expires_at')->nullable();
        });

        Schema::create('worker_execution_grants', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('provisioning_job_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('blueprint_version_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('blueprint_execution_decision_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('operation_key')->nullable()->unique();
            $table->string('endpoint', 100);
            $table->string('authority', 24);
            $table->string('body_checksum', 64);
            $table->jsonb('claims');
            $table->timestampTz('expires_at')->index();
            $table->timestampTz('consumed_at')->nullable();
            $table->timestampTz('response_received_at')->nullable();
            $table->unsignedSmallInteger('response_status')->nullable();
            $table->timestamps();
        });

        DB::table('roles')->insertOrIgnore([
            'name' => 'blueprint_revoker', 'label' => 'Blueprint Revoker',
            'permissions' => json_encode(['blueprints.view_any', 'blueprints.view', 'blueprints.review', 'blueprints.revoke'], JSON_THROW_ON_ERROR),
            'is_system' => false, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('worker_execution_grants');
        Schema::table('blueprint_execution_decisions', function (Blueprint $table) {
            $table->dropColumn('expires_at');
        });
    }
};
