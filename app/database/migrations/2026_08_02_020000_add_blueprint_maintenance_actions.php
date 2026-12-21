<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint as SchemaBlueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('blueprints', function (SchemaBlueprint $table) {
            $table->jsonb('maintenance_actions')->nullable()->after('day2_actions');
        });
        Schema::table('blueprint_versions', function (SchemaBlueprint $table) {
            $table->jsonb('maintenance_actions')->nullable()->after('day2_actions');
        });

    }

    public function down(): void
    {
        Schema::table('blueprint_versions', function (SchemaBlueprint $table) {
            $table->dropColumn('maintenance_actions');
        });
        Schema::table('blueprints', function (SchemaBlueprint $table) {
            $table->dropColumn('maintenance_actions');
        });
    }
};
