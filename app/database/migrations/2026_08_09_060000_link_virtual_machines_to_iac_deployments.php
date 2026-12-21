<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('virtual_machines', function (Blueprint $table) {
            $table->foreignUuid('iac_deployment_id')->nullable()->unique()
                ->after('blueprint_id')->constrained('iac_deployments')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('virtual_machines', function (Blueprint $table) {
            $table->dropConstrainedForeignId('iac_deployment_id');
        });
    }
};
