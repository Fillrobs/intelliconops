<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('knowledge_retrieval_events', function (Blueprint $table): void {
            $table->string('trigger_type', 48)->nullable()->after('intent');
            $table->string('trigger_id', 64)->nullable()->after('trigger_type');
            $table->string('trigger_label', 160)->nullable()->after('trigger_id');
            $table->index(['trigger_type', 'created_at'], 'knowledge_retrieval_trigger_time_index');
        });
    }

    public function down(): void
    {
        Schema::table('knowledge_retrieval_events', function (Blueprint $table): void {
            $table->dropIndex('knowledge_retrieval_trigger_time_index');
            $table->dropColumn(['trigger_type', 'trigger_id', 'trigger_label']);
        });
    }
};
