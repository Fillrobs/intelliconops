<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('knowledge_evaluation_runs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('dataset_version', 64);
            $table->string('split', 32);
            $table->json('modes');
            $table->string('configuration_hash', 64);
            $table->json('configuration_snapshot');
            $table->json('report');
            $table->timestamps();

            $table->index(['dataset_version', 'split', 'created_at'], 'knowledge_evaluation_dataset_split_time_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('knowledge_evaluation_runs');
    }
};
