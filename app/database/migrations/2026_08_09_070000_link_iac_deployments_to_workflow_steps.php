<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('iac_deployments', function (Blueprint $table) {
            $table->foreignId('workflow_step_id')->nullable()->unique()
                ->after('blueprint_id')->constrained('workflow_steps')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('iac_deployments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('workflow_step_id');
        });
    }
};
