<?php

namespace App\Services;

use App\Models\Blueprint;
use App\Models\BlueprintValidationRun;
use App\Models\User;
use Illuminate\Support\Str;

class BlueprintStudioValidationService
{
    public function __construct(
        private readonly BlueprintSourceService $sourceService,
        private readonly BlueprintDefinitionValidator $definitionValidator,
        private readonly BlueprintWorkflowValidator $workflowValidator,
        private readonly IacBlueprintStandardizer $iacStandardizer,
        private readonly CloudWorker $worker,
    ) {}

    public function run(Blueprint $blueprint, User $user): BlueprintValidationRun
    {
        $source = $this->sourceService->fromBlueprint($blueprint);
        $checksum = $this->sourceService->checksum($source);
        $run = BlueprintValidationRun::create([
            'uuid' => (string) Str::uuid(),
            'blueprint_id' => $blueprint->id,
            'blueprint_revision' => $blueprint->revision,
            'bundle_checksum' => $checksum,
            'requested_by' => $user->id,
            'status' => 'running',
            'started_at' => now(),
        ]);
        $checks = [];

        try {
            $this->definitionValidator->validateOutputSchema(
                $blueprint->output_schema ?? $this->definitionValidator->emptyOutputSchema()
            );
            $checks[] = ['key' => 'output_contract', 'name' => 'Blueprint output contract', 'status' => 'pass', 'message' => 'Declared outputs form a closed, deterministic JSON object contract.'];

            $wf = $blueprint->workflow_definition ?? [];
            $hasSteps = ! empty($wf['steps'] ?? null);
            if ($hasSteps) {
                $this->iacStandardizer->validate([
                    'requires_approval' => $blueprint->requires_approval,
                    'schema' => $blueprint->schema,
                    'defaults' => $blueprint->defaults,
                    'workflow_definition' => $wf,
                ], $blueprint->provider);
                $this->workflowValidator->validate($wf);
                $externalIngress = collect(data_get($wf, 'network.ingress', []))
                    ->contains(fn (array $rule) => ($rule['source'] ?? null) !== 'VirtualNetwork');
                if ($externalIngress && ! (bool) data_get($blueprint->defaults, 'public_ip', false)) {
                    throw new \RuntimeException('Managed external ingress requires defaults.public_ip=true.');
                }
                $checks[] = ['key' => 'workflow_contract', 'name' => 'Provisioning workflow contract', 'status' => 'pass', 'message' => 'Workflow structure and policy passed.'];
                $checks = [...$checks, ...$this->workerChecks('provisioning', $wf)];
            } else {
                $checks[] = ['key' => 'workflow_contract', 'name' => 'Provisioning workflow contract', 'status' => 'pass', 'message' => 'No post-provision workflow — compute-only blueprint.'];
            }

            foreach ($this->sourceService->validateMaintenanceActions($blueprint->maintenance_actions ?? []) as $action) {
                $checks[] = ['key' => 'maintenance_'.$action['key'], 'name' => $action['label'], 'status' => 'pass', 'message' => 'Maintenance workflow contract passed.'];
                $checks = [...$checks, ...$this->workerChecks('maintenance_'.$action['key'], $action['workflow_definition'])];
            }

            $passed = collect($checks)->every(fn ($check) => ($check['status'] ?? null) === 'pass');
            $run->update([
                'status' => $passed ? 'passed' : 'failed',
                'checks' => $checks,
                'finished_at' => now(),
            ]);
            $blueprint->update([
                'bundle_checksum' => $checksum,
                'validation_status' => $passed ? 'passed' : 'failed',
                'validated_at' => now(),
                'validated_by' => $user->id,
            ]);
        } catch (\Throwable $exception) {
            $run->update([
                'status' => 'failed',
                'checks' => $checks,
                'error_code' => class_basename($exception),
                'error_message' => str($exception->getMessage())->limit(2000),
                'finished_at' => now(),
            ]);
            $blueprint->update(['validation_status' => 'failed', 'validated_at' => now(), 'validated_by' => $user->id]);
        }

        return $run->fresh();
    }

    private function workerChecks(string $prefix, array $workflow): array
    {
        $result = $this->worker->validateWorkflow($workflow);

        return collect($result['checks'] ?? [])->map(fn ($check) => [
            'key' => $prefix.'_'.($check['key'] ?? str($check['name'] ?? 'check')->slug('_')),
            'name' => ucfirst(str_replace('_', ' ', $prefix)).' — '.($check['name'] ?? $check['key'] ?? 'Worker validation'),
            'status' => $check['status'] ?? 'fail',
            'message' => $check['message'] ?? 'No validation detail returned.',
        ])->all();
    }
}
