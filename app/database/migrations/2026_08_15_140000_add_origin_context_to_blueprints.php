<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('blueprints', function (Blueprint $table) {
            $table->jsonb('origin_context')->nullable()->after('description');
        });

        DB::table('blueprints')
            ->whereNull('origin_context')
            ->where('description', 'like', 'Draft converted from successful AI Day-2 operation %.')
            ->orderBy('id')
            ->each(function (object $blueprint): void {
                if (preg_match('/operation ([0-9a-f-]{36})\.$/i', (string) $blueprint->description, $matches) !== 1) {
                    return;
                }

                $operation = DB::table('ai_day2_operations')->where('id', $matches[1])->first();
                if (! $operation) {
                    return;
                }

                $vm = DB::table('virtual_machines')->where('id', $operation->vm_id)->first();
                $user = DB::table('users')->where('id', $operation->user_id)->first();
                $plan = is_string($operation->plan_json) ? json_decode($operation->plan_json, true) : (array) $operation->plan_json;
                $workflow = is_string($blueprint->workflow_definition) ? json_decode($blueprint->workflow_definition, true) : (array) $blueprint->workflow_definition;
                $artifactRequests = collect($plan['operations'] ?? [])
                    ->where('action', 'collect_vm_stats')
                    ->map(fn (array $planOperation) => [
                        'kind' => 'vm_facts',
                        'display_name' => $planOperation['spec']['filename'] ?? 'vm_stats.json',
                    ])->values()->all();
                if ($blueprint->status === 'draft' && $artifactRequests !== [] && is_array($workflow['steps'] ?? null)) {
                    foreach ($workflow['steps'] as &$step) {
                        if (($step['type'] ?? null) === 'ansible') {
                            $step['config']['artifact_requests'] = $artifactRequests;
                            break;
                        }
                    }
                    unset($step);
                }
                DB::table('blueprints')->where('id', $blueprint->id)->update([
                    'origin_context' => json_encode([
                        'type' => 'ai_day2',
                        'operation_id' => $operation->id,
                        'prompt' => $operation->original_prompt,
                        'vm_id' => $operation->vm_id,
                        'vm_name' => $vm->name ?? null,
                        'user_id' => $operation->user_id,
                        'user_name' => $user->name ?? null,
                        'created_at' => $operation->created_at,
                    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                    ...($blueprint->status === 'draft' ? [
                        'workflow_definition' => json_encode($workflow, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                    ] : []),
                ]);
            });
    }

    public function down(): void
    {
        Schema::table('blueprints', function (Blueprint $table) {
            $table->dropColumn('origin_context');
        });
    }
};
