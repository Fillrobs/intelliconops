<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint as SchemaBlueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('blueprint_versions', function (SchemaBlueprint $table) {
            $table->id();
            $table->foreignId('blueprint_id')->constrained()->cascadeOnDelete();
            $table->string('version');
            $table->string('status')->default('draft')->index();
            $table->jsonb('schema');
            $table->jsonb('defaults')->nullable();
            $table->jsonb('ui_hints')->nullable();
            $table->jsonb('day2_actions')->nullable();
            $table->text('change_log')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('published_at')->nullable();
            $table->timestamps();

            $table->unique(['blueprint_id', 'version']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('blueprint_versions');
    }
};
