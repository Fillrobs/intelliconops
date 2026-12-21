<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('blueprints', function (Blueprint $table) {
            $table->jsonb('output_schema')->nullable()->after('schema');
        });

        Schema::table('blueprint_versions', function (Blueprint $table) {
            $table->jsonb('output_schema')->nullable()->after('schema');
        });

        Schema::table('request_snapshots', function (Blueprint $table) {
            $table->jsonb('output_schema')->nullable()->after('request_params');
        });

        $emptyContract = json_encode([
            'type' => 'object',
            'properties' => [],
            'required' => [],
            'additionalProperties' => false,
        ], JSON_THROW_ON_ERROR);
        DB::table('blueprints')->whereNull('output_schema')->update(['output_schema' => $emptyContract]);
        DB::table('blueprint_versions')->whereNull('output_schema')->update(['output_schema' => $emptyContract]);
        DB::table('request_snapshots')->whereNotNull('blueprint_id')->whereNull('output_schema')->update(['output_schema' => $emptyContract]);
    }

    public function down(): void
    {
        Schema::table('request_snapshots', function (Blueprint $table) {
            $table->dropColumn('output_schema');
        });

        Schema::table('blueprint_versions', function (Blueprint $table) {
            $table->dropColumn('output_schema');
        });

        Schema::table('blueprints', function (Blueprint $table) {
            $table->dropColumn('output_schema');
        });
    }
};
