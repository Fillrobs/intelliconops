<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('blueprint_ai_generations', function (Blueprint $table) {
            $table->text('llm_request_snapshot')->nullable();
            $table->string('llm_request_checksum', 64)->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('blueprint_ai_generations', function (Blueprint $table) {
            $table->dropIndex(['llm_request_checksum']);
            $table->dropColumn(['llm_request_snapshot', 'llm_request_checksum']);
        });
    }
};
