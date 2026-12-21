<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cost_line_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cloud_account_id')->constrained()->cascadeOnDelete();
            $table->date('usage_date')->index();
            $table->string('service_name');
            $table->string('service_category')->nullable();
            $table->string('resource_id')->nullable()->index();
            $table->string('resource_name')->nullable();
            $table->string('resource_group')->nullable();
            $table->string('region')->nullable();
            $table->string('meter')->nullable();
            $table->string('unit_of_measure')->nullable();
            $table->decimal('quantity', 16, 6)->default(0);
            $table->decimal('cost_usd', 14, 6)->default(0);
            $table->string('currency', 5)->default('USD');
            $table->jsonb('tags')->nullable();
            $table->timestamps();

            $table->index(['cloud_account_id', 'usage_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cost_line_items');
    }
};
