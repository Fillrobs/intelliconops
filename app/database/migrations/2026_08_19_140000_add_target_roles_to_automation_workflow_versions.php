<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('automation_workflow_versions', function (Blueprint $table) {
            $table->jsonb('target_roles')->nullable()->after('input_schema');
        });
    }

    public function down(): void
    {
        Schema::table('automation_workflow_versions', function (Blueprint $table) {
            $table->dropColumn('target_roles');
        });
    }
};
