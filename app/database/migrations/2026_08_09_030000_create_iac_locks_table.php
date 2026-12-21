<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('iac_locks', function (Blueprint $table) {
            $table->foreignUuid('iac_deployment_id')->primary()->constrained('iac_deployments')->cascadeOnDelete();
            $table->foreignUuid('iac_run_id')->constrained('iac_runs')->cascadeOnDelete();
            $table->string('operation', 32);
            $table->foreignId('locked_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('acquired_at');
            $table->timestamp('expires_at')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('iac_locks');
    }
};
