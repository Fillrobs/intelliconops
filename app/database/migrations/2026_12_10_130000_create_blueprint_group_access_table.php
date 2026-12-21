<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('blueprint_group_access', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('blueprint_id')->constrained()->cascadeOnDelete();
            $table->foreignId('vm_group_id')->constrained()->cascadeOnDelete();
            $table->json('allowed_roles');
            $table->timestamps();

            $table->unique(['blueprint_id', 'vm_group_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('blueprint_group_access');
    }
};
