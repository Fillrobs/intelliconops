<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('blueprints')
            ->where('status', 'draft')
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
                $plan = is_string($operation->plan_json) ? json_decode($operation->plan_json, true) : (array) $operation->plan_json;
                $workflow = is_string($blueprint->workflow_definition) ? json_decode($blueprint->workflow_definition, true) : (array) $blueprint->workflow_definition;
                $artifactRequests = collect($plan['operations'] ?? [])
                    ->where('action', 'collect_vm_stats')
                    ->map(fn (array $planOperation) => [
                        'kind' => 'vm_facts',
                        'display_name' => $planOperation['spec']['filename'] ?? 'vm_stats.json',
                    ])->values()->all();
                if ($artifactRequests === [] || ! is_array($workflow['steps'] ?? null)) {
                    return;
                }
                foreach ($workflow['steps'] as &$step) {
                    if (($step['type'] ?? null) === 'ansible') {
                        $step['config']['artifact_requests'] = $artifactRequests;
                        break;
                    }
                }
                unset($step);
                DB::table('blueprints')->where('id', $blueprint->id)->update([
                    'workflow_definition' => json_encode($workflow, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                ]);
            });
    }

    public function down(): void
    {
        // Artifact requests are part of the canonical workflow once present;
        // do not remove operator-reviewed workflow data during rollback.
    }
};
