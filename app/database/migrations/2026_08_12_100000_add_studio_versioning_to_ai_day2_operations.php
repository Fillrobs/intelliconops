<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_day2_operations', function (Blueprint $table) {
            $table->uuid('series_id')->nullable()->after('id')->index();
            $table->unsignedInteger('revision')->default(1)->after('series_id');
            $table->string('change_note', 500)->nullable()->after('revision');
            $table->string('content_checksum', 64)->nullable()->after('change_note');
            $table->string('validation_status', 16)->default('unvalidated')->after('content_checksum');
            $table->text('validation_message')->nullable()->after('validation_status');
            $table->timestamp('validated_at')->nullable()->after('validation_message');
        });

        DB::table('ai_day2_operations')->orderBy('created_at')->get()->each(function ($operation): void {
            $plan = is_string($operation->plan_json) ? $operation->plan_json : json_encode($operation->plan_json);
            DB::table('ai_day2_operations')->where('id', $operation->id)->update([
                'series_id' => $operation->id,
                'content_checksum' => hash('sha256', implode("\n", [
                    $operation->original_prompt ?? '',
                    $operation->ai_summary ?? '',
                    $plan ?: '',
                    $operation->generated_ansible ?? '',
                ])),
            ]);
        });
    }

    public function down(): void
    {
        Schema::table('ai_day2_operations', function (Blueprint $table) {
            $table->dropIndex(['series_id']);
            $table->dropColumn([
                'series_id', 'revision', 'change_note', 'content_checksum',
                'validation_status', 'validation_message', 'validated_at',
            ]);
        });
    }
};
