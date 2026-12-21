<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Superseded by the unified virtual_machines inventory (see
        // unify_virtual_machines_with_cloud_targets migration).
        Schema::dropIfExists('cloud_target_resources');
    }

    public function down(): void
    {
        // Recreated by the earlier create_cloud_target_resources migration.
    }
};
