<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('automation_knowledge_sources', function (Blueprint $table) {
            $table->string('source_type', 32)->default('manual_standard')->after('category');
            $table->foreignId('owner_user_id')->nullable()->after('source_type')->constrained('users')->restrictOnDelete();
            $table->foreignId('rbac_group_id')->nullable()->after('owner_user_id')->constrained('rbac_groups')->restrictOnDelete();
            $table->timestamp('valid_from')->nullable()->after('rbac_group_id');
            $table->timestamp('valid_until')->nullable()->after('valid_from');
            $table->index(
                ['is_approved', 'rbac_group_id', 'provider', 'os_family'],
                'automation_knowledge_governed_scope_index',
            );
        });

        DB::table('automation_knowledge_sources')->update([
            'owner_user_id' => DB::raw('created_by'),
        ]);

        DB::table('knowledge_source_revisions')->update([
            'source_type' => 'manual_standard',
        ]);
    }

    public function down(): void
    {
        Schema::table('automation_knowledge_sources', function (Blueprint $table) {
            $table->dropIndex('automation_knowledge_governed_scope_index');
            $table->dropConstrainedForeignId('rbac_group_id');
            $table->dropConstrainedForeignId('owner_user_id');
            $table->dropColumn(['source_type', 'valid_from', 'valid_until']);
        });
    }
};
