<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('virtual_machines', function (Blueprint $table) {
            $table->string('origin')->default('managed')->index()->after('status');
            $table->timestamp('last_discovered_at')->nullable()->after('last_synced_at');
        });

        Schema::table('cloud_accounts', function (Blueprint $table) {
            $table->timestamp('last_discovered_at')->nullable()->after('updated_at');
            $table->unsignedInteger('discovered_resource_count')->default(0)->after('last_discovered_at');
        });
    }

    public function down(): void
    {
        Schema::table('virtual_machines', function (Blueprint $table) {
            $table->dropColumn(['origin', 'last_discovered_at']);
        });

        Schema::table('cloud_accounts', function (Blueprint $table) {
            $table->dropColumn(['last_discovered_at', 'discovered_resource_count']);
        });
    }
};
