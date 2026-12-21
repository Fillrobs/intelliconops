<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('virtual_machines', function (Blueprint $table) {
            $table->decimal('monthly_cost_estimate', 10, 4)->nullable()->after('lease_notified_at');
            $table->string('cost_currency', 5)->nullable()->default('USD')->after('monthly_cost_estimate');
            $table->jsonb('cost_breakdown')->nullable()->after('cost_currency');
        });
    }

    public function down(): void
    {
        Schema::table('virtual_machines', function (Blueprint $table) {
            $table->dropColumn(['monthly_cost_estimate', 'cost_currency', 'cost_breakdown']);
        });
    }
};
