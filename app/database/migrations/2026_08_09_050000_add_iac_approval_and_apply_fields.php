<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('iac_runs', function (Blueprint $table) {
            $table->foreignUuid('source_plan_run_id')->nullable()->after('iac_deployment_id')
                ->constrained('iac_runs')->nullOnDelete();
            $table->string('approval_status', 32)->nullable()->after('status')->index();
            $table->foreignId('approved_by')->nullable()->after('started_by')
                ->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable()->after('approved_by');
            $table->foreignId('rejected_by')->nullable()->after('approved_at')
                ->constrained('users')->nullOnDelete();
            $table->timestamp('rejected_at')->nullable()->after('rejected_by');
        });

        Schema::table('iac_resources', function (Blueprint $table) {
            $table->boolean('sensitive_attributes_removed')->default(false)
                ->after('sanitized_attributes');
        });
    }

    public function down(): void
    {
        Schema::table('iac_resources', function (Blueprint $table) {
            $table->dropColumn('sensitive_attributes_removed');
        });

        Schema::table('iac_runs', function (Blueprint $table) {
            $table->dropConstrainedForeignId('approved_by');
            $table->dropConstrainedForeignId('rejected_by');
            $table->dropForeign(['source_plan_run_id']);
            $table->dropColumn([
                'source_plan_run_id', 'approval_status', 'approved_at', 'rejected_at',
            ]);
        });
    }
};
