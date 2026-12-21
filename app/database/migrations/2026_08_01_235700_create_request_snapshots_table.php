<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('request_snapshots', function (Blueprint $table) {
            $table->id();
            $table->foreignId('provisioning_job_id')->constrained()->cascadeOnDelete();
            $table->foreignId('virtual_machine_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('blueprint_id')->nullable()->constrained()->nullOnDelete();
            $table->string('blueprint_version')->nullable();
            $table->jsonb('request_params');          // the submitted parameters
            $table->jsonb('effective_policy')->nullable(); // policy decisions at request time
            $table->string('approval_required')->default('no'); // yes, no, auto-approved
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('request_snapshots');
    }
};
