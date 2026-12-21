<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('blueprint_ai_generations', function (Blueprint $table) {
            $table->jsonb('iac_module_refs')->nullable()->after('knowledge_source_ids');
        });
    }

    public function down(): void
    {
        Schema::table('blueprint_ai_generations', function (Blueprint $table) {
            $table->dropColumn('iac_module_refs');
        });
    }
};
