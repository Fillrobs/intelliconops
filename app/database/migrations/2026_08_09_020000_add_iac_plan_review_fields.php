<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('iac_runs', function (Blueprint $table) {
            $table->string('risk_level', 16)->nullable()->index()->after('replace_count');
            $table->timestamp('plan_expires_at')->nullable()->index()->after('risk_level');
        });
    }

    public function down(): void
    {
        Schema::table('iac_runs', function (Blueprint $table) {
            $table->dropColumn(['risk_level', 'plan_expires_at']);
        });
    }
};
