<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('virtual_machines', function (Blueprint $table) {
            $table->jsonb('desired_state')->nullable()->after('origin');
            $table->jsonb('observed_state')->nullable()->after('desired_state');
            $table->jsonb('last_applied_state')->nullable()->after('observed_state');
            $table->string('drift_status')->default('unknown')->index()->after('last_applied_state');
        });
    }

    public function down(): void
    {
        Schema::table('virtual_machines', function (Blueprint $table) {
            $table->dropColumn(['desired_state', 'observed_state', 'last_applied_state', 'drift_status']);
        });
    }
};
