<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_day2_operations', function (Blueprint $table) {
            $table->string('operation_mode', 24)->default('change')->after('risk_level');
            $table->jsonb('rag_context_json')->nullable()->after('plan_json');
            $table->jsonb('rollback_plan_json')->nullable()->after('generated_opentofu');
            $table->text('generated_rollback')->nullable()->after('rollback_plan_json');
            $table->uuid('parent_operation_id')->nullable()->after('series_id');
            $table->string('artifact_path', 1000)->nullable()->after('generated_rollback');
            $table->string('artifact_commit', 64)->nullable()->after('artifact_path');

            $table->foreign('parent_operation_id')
                ->references('id')->on('ai_day2_operations')->nullOnDelete();
            $table->index(['vm_id', 'operation_mode']);
        });
    }

    public function down(): void
    {
        Schema::table('ai_day2_operations', function (Blueprint $table) {
            $table->dropForeign(['parent_operation_id']);
            $table->dropIndex(['vm_id', 'operation_mode']);
            $table->dropColumn([
                'operation_mode', 'rag_context_json', 'rollback_plan_json', 'generated_rollback',
                'parent_operation_id', 'artifact_path', 'artifact_commit',
            ]);
        });
    }
};
