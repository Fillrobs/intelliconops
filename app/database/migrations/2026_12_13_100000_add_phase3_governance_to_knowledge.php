<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('automation_knowledge_sources', function (Blueprint $table) {
            $table->string('data_classification', 32)->default('unknown');
            $table->string('policy_authority', 16)->default('advisory');
            $table->string('environment', 32)->nullable();
            $table->string('resource_type', 32)->nullable();
            $table->string('validator_key', 64)->nullable();
            $table->index(
                ['policy_authority', 'provider', 'os_family', 'environment', 'resource_type'],
                'automation_knowledge_policy_applicability_index',
            );
        });

        Schema::table('knowledge_source_revisions', function (Blueprint $table) {
            $table->string('data_classification', 32)->default('unknown');
            $table->string('policy_authority', 16)->default('advisory');
            $table->string('environment', 32)->nullable();
            $table->string('resource_type', 32)->nullable();
            $table->string('validator_key', 64)->nullable();
            $table->index(
                ['state', 'policy_authority', 'provider', 'os_family', 'environment', 'resource_type'],
                'knowledge_revision_policy_applicability_index',
            );
        });
    }

    public function down(): void
    {
        Schema::table('knowledge_source_revisions', function (Blueprint $table) {
            $table->dropIndex('knowledge_revision_policy_applicability_index');
            $table->dropColumn([
                'data_classification', 'policy_authority', 'environment', 'resource_type', 'validator_key',
            ]);
        });

        Schema::table('automation_knowledge_sources', function (Blueprint $table) {
            $table->dropIndex('automation_knowledge_policy_applicability_index');
            $table->dropColumn([
                'data_classification', 'policy_authority', 'environment', 'resource_type', 'validator_key',
            ]);
        });
    }
};
