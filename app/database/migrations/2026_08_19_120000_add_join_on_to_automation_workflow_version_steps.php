<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('automation_workflow_version_steps', function (Blueprint $table) {
            $table->jsonb('join_on')->nullable()->after('aggregate_inputs');
        });
    }

    public function down(): void
    {
        Schema::table('automation_workflow_version_steps', function (Blueprint $table) {
            $table->dropColumn('join_on');
        });
    }
};
