<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // RBAC groups — distinct from VM/resource groups
        Schema::create('rbac_groups', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('slug')->unique();
            $table->text('description')->nullable();
            $table->foreignId('role_id')->constrained('roles')->restrictOnDelete();  // role granted to members
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        // User membership in RBAC groups
        Schema::create('rbac_group_user', function (Blueprint $table) {
            $table->foreignId('rbac_group_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->timestamps();
            $table->primary(['rbac_group_id', 'user_id']);
        });

        // Scope: which VM groups an RBAC group can see (nullable = all)
        Schema::create('rbac_group_vm_group', function (Blueprint $table) {
            $table->foreignId('rbac_group_id')->constrained()->cascadeOnDelete();
            $table->foreignId('vm_group_id')->constrained()->cascadeOnDelete();
            $table->primary(['rbac_group_id', 'vm_group_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rbac_group_vm_group');
        Schema::dropIfExists('rbac_group_user');
        Schema::dropIfExists('rbac_groups');
    }
};
