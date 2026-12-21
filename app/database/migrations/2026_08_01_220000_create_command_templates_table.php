<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('command_templates', function (Blueprint $table) {
            $table->id();
            $table->string('name')->unique();
            $table->string('label');
            $table->string('category')->default('general');
            $table->text('description')->nullable();
            $table->text('command');
            $table->jsonb('parameters')->nullable();
            $table->boolean('is_approved')->default(false);
            $table->boolean('requires_confirmation')->default(false);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
        });

        Schema::table('users', function (Blueprint $table) {
            $table->boolean('can_use_break_glass')->default(false)->after('role');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('command_templates');
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('can_use_break_glass');
        });
    }
};
