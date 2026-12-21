<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('blueprints', function (Blueprint $table) {
            $table->id();
            $table->string('name')->unique();
            $table->string('label');
            $table->string('category')->default('Compute');
            $table->text('description')->nullable();
            $table->string('version')->default('1.0.0');
            $table->string('status')->default('published')->index(); // draft, published, deprecated, retired
            $table->string('provider')->default('azure');
            $table->jsonb('schema')->nullable();     // JSON Schema for input form
            $table->jsonb('defaults')->nullable();    // default parameter values
            $table->jsonb('ui_hints')->nullable();    // UI layout hints (order, groups)
            $table->jsonb('day2_actions')->nullable(); // supported day-2 actions
            $table->boolean('requires_approval')->default(false);
            $table->string('icon')->nullable();
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('blueprints');
    }
};
