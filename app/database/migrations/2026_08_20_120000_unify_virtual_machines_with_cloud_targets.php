<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('virtual_machines', function (Blueprint $table) {
            // Link a VM to an Infrastructure Target (Hyper-V, Proxmox, …).
            $table->foreignId('cloud_target_id')->nullable()
                ->constrained('cloud_targets')->nullOnDelete();
            $table->unique(['cloud_target_id', 'name'], 'virtual_machines_cloud_target_name_unique');

            // Relax public-cloud-only NOT NULL columns so target-managed VMs
            // (which have no VM group, cloud account, region or Azure image)
            // can live in the same canonical inventory.
            $table->unsignedBigInteger('vm_group_id')->nullable()->change();
            $table->unsignedBigInteger('cloud_account_id')->nullable()->change();
            $table->unsignedBigInteger('owner_user_id')->nullable()->change();
            $table->string('region')->nullable()->change();
            $table->string('resource_group_name')->nullable()->change();
            $table->string('size')->nullable()->default('Standard_B2s')->change();
            $table->string('image')->nullable()->default('Canonical:ubuntu-24_04-lts:server:latest')->change();
        });
    }

    public function down(): void
    {
        Schema::table('virtual_machines', function (Blueprint $table) {
            $table->dropUnique('virtual_machines_cloud_target_name_unique');
            $table->dropConstrainedForeignId('cloud_target_id');

            $table->unsignedBigInteger('vm_group_id')->nullable(false)->change();
            $table->unsignedBigInteger('cloud_account_id')->nullable(false)->change();
            $table->unsignedBigInteger('owner_user_id')->nullable(false)->change();
            $table->string('region')->nullable(false)->change();
            $table->string('resource_group_name')->nullable(false)->change();
            $table->string('size')->nullable(false)->default('Standard_B2s')->change();
            $table->string('image')->nullable(false)->default('Canonical:ubuntu-24_04-lts:server:latest')->change();
        });
    }
};
