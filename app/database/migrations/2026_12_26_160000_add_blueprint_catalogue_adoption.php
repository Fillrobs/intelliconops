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
            $table->boolean('catalogue_review_required')->default(false);
        });
        Schema::table('blueprint_change_reviews', function (Blueprint $table) {
            $table->foreignId('adoption_version_id')->nullable()->constrained('blueprint_versions')->restrictOnDelete();
            $table->jsonb('source_provenance')->nullable();
        });
        DB::table('blueprints')->whereIn('id', DB::table('blueprint_versions')->whereNotNull('approved_review_id')->select('blueprint_id'))
            ->update(['catalogue_review_required' => true]);
    }

    public function down(): void
    {
        Schema::table('blueprint_change_reviews', function (Blueprint $table) {
            $table->dropConstrainedForeignId('adoption_version_id');
            $table->dropColumn('source_provenance');
        });
        Schema::table('blueprints', function (Blueprint $table) {
            $table->dropColumn('catalogue_review_required');
        });
    }
};
