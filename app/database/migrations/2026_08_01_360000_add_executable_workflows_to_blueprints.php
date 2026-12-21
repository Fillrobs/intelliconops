<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('blueprints', function (Blueprint $table) {
            $table->jsonb('workflow_definition')->nullable()->after('day2_actions');
        });

        Schema::table('blueprint_versions', function (Blueprint $table) {
            $table->jsonb('workflow_definition')->nullable()->after('day2_actions');
            $table->string('workflow_checksum', 64)->nullable()->after('workflow_definition');
        });

        Schema::table('request_snapshots', function (Blueprint $table) {
            $table->jsonb('workflow_definition')->nullable()->after('request_params');
            $table->string('workflow_checksum', 64)->nullable()->after('workflow_definition');
        });

        Schema::table('workflow_steps', function (Blueprint $table) {
            $table->string('step_key', 64)->nullable()->after('name');
            $table->string('step_type', 32)->nullable()->after('phase');
            $table->jsonb('definition')->nullable()->after('inputs');
            $table->unsignedSmallInteger('max_attempts')->default(1)->after('attempts');
            $table->unsignedSmallInteger('timeout_seconds')->default(600)->after('max_attempts');
            $table->string('failure_behavior', 24)->default('fail')->after('timeout_seconds');
        });
    }

    public function down(): void
    {
        Schema::table('workflow_steps', function (Blueprint $table) {
            $table->dropColumn(['step_key', 'step_type', 'definition', 'max_attempts', 'timeout_seconds', 'failure_behavior']);
        });

        Schema::table('request_snapshots', function (Blueprint $table) {
            $table->dropColumn(['workflow_definition', 'workflow_checksum']);
        });

        Schema::table('blueprint_versions', function (Blueprint $table) {
            $table->dropColumn(['workflow_definition', 'workflow_checksum']);
        });

        Schema::table('blueprints', function (Blueprint $table) {
            $table->dropColumn('workflow_definition');
        });
    }
};
