<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('virtual_machines', function (Blueprint $table) {
            $table->dropUnique(['cloud_account_id', 'name']);
            $table->index(['cloud_account_id', 'name']);
            $table->unique(['cloud_account_id', 'external_id']);
        });
    }

    public function down(): void
    {
        Schema::table('virtual_machines', function (Blueprint $table) {
            $table->dropUnique(['cloud_account_id', 'external_id']);
            $table->dropIndex(['cloud_account_id', 'name']);
            $table->unique(['cloud_account_id', 'name']);
        });
    }
};
