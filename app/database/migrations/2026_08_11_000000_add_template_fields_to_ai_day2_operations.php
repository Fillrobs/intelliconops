<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_day2_operations', function (Blueprint $table) {
            $table->boolean('saved_as_template')->default(false)->after('error_message');
            $table->string('template_label')->nullable()->after('saved_as_template');
        });

        DB::statement('CREATE INDEX IF NOT EXISTS idx_ai_day2_ops_template
            ON ai_day2_operations (saved_as_template) WHERE saved_as_template = TRUE');
    }

    public function down(): void
    {
        Schema::table('ai_day2_operations', function (Blueprint $table) {
            $table->dropColumn('template_label');
            $table->dropColumn('saved_as_template');
        });
    }
};
