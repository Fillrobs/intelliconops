<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('automation_composition_plans', function (Blueprint $table): void {
            $table->string('environment', 32)->nullable()->after('os_family');
        });
    }

    public function down(): void
    {
        Schema::table('automation_composition_plans', function (Blueprint $table): void {
            $table->dropColumn('environment');
        });
    }
};
