<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('virtual_machines', function (Blueprint $table) {
            $table->timestamp('lease_expires_at')->nullable()->index()->after('last_discovered_at');
            $table->timestamp('lease_notified_at')->nullable()->after('lease_expires_at');
        });
    }

    public function down(): void
    {
        Schema::table('virtual_machines', function (Blueprint $table) {
            $table->dropColumn(['lease_expires_at', 'lease_notified_at']);
        });
    }
};
