<?php

namespace App\Services;

use App\Models\Blueprint;
use App\Models\BlueprintValidationRun;
use App\Models\User;
use Illuminate\Support\Facades\DB;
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

        return $this->runSource($blueprint, $user, $source, true);
    }

    public function runAdoption(Blueprint $blueprint, User $user, array $source): BlueprintValidationRun
    {
        return $this->runSource($blueprint, $user, $source, false);
    }

    private function runSource(Blueprint $blueprint, User $user, array $source, bool $updateDraft): BlueprintValidationRun
    {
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
            if (! $updateDraft) {
                $this->sourceService->validateSource($source);
                $checks[] = ['key' => 'source_contract', 'name' => 'Adoption source contract', 'status' => 'pass', 'message' => 'The exact version source satisfies the current definition contract.'];
            }
            $spec = $source['spec'];
            $this->definitionValidator->validateOutputSchema(
                $spec['output_schema']
            );
            $checks[] = ['key' => 'output_contract', 'name' => 'Blueprint output contract', 'status' => 'pass', 'message' => 'Declared outputs form a closed, deterministic JSON object contract.'];

            $wf = $spec['workflow_definition'] ?? [];
            $hasSteps = ! empty($wf['steps'] ?? null);
            if ($hasSteps) {
                $this->iacStandardizer->validate([
                    'requires_approval' => $spec['requires_approval'],
                    'schema' => $spec['schema'],
                    'defaults' => $spec['defaults'],
                    'workflow_definition' => $wf,
                ], $spec['provider']);
                $this->workflowValidator->validate($wf);
                $externalIngress = collect(data_get($wf, 'network.ingress', []))
                    ->contains(fn (array $rule) => ($rule['source'] ?? null) !== 'VirtualNetwork');
                if ($externalIngress && ! (bool) data_get($spec['defaults'], 'public_ip', false)) {
                    throw new \RuntimeException('Managed external ingress requires defaults.public_ip=true.');
                }
                $checks[] = ['key' => 'workflow_contract', 'name' => 'Provisioning workflow contract', 'status' => 'pass', 'message' => 'Workflow structure and policy passed.'];
                $checks = [...$checks, ...$this->workerChecks('provisioning', $wf)];
            } else {
                $checks[] = ['key' => 'workflow_contract', 'name' => 'Provisioning workflow contract', 'status' => 'pass', 'message' => 'No post-provision workflow — compute-only blueprint.'];
            }

            foreach ($this->sourceService->validateMaintenanceActions($spec['maintenance_actions']) as $action) {
                $checks[] = ['key' => 'maintenance_'.$action['key'], 'name' => $action['label'], 'status' => 'pass', 'message' => 'Maintenance workflow contract passed.'];
                $checks = [...$checks, ...$this->workerChecks('maintenance_'.$action['key'], $action['workflow_definition'])];
            }

            $checks = [...$checks, ...app(IacModuleSourceService::class)->verifySpec($spec)];

            $passed = collect($checks)->every(fn ($check) => ($check['status'] ?? null) === 'pass');
            $run->update([
                'status' => $passed ? 'passed' : 'failed',
                'checks' => $checks,
                'finished_at' => now(),
            ]);
            if ($updateDraft) {
                $this->updateCurrentRevision($blueprint, $run, $user, $passed ? 'passed' : 'failed');
            }
        } catch (\Throwable $exception) {
            $run->update([
                'status' => 'failed',
                'checks' => $checks,
                'error_code' => class_basename($exception),
                'error_message' => str($exception->getMessage())->limit(2000),
                'finished_at' => now(),
            ]);
            if ($updateDraft) {
                $this->updateCurrentRevision($blueprint, $run, $user, 'failed');
            }
        }

        return $run->fresh();
    }

    private function updateCurrentRevision(Blueprint $blueprint, BlueprintValidationRun $run, User $user, string $status): void
    {
        DB::transaction(function () use ($blueprint, $run, $user, $status) {
            $locked = Blueprint::query()->lockForUpdate()->findOrFail($blueprint->id);
            if ($locked->status !== 'draft' || $locked->hasPendingReview()
                || (int) $locked->revision !== (int) $run->blueprint_revision
                || ! hash_equals($run->bundle_checksum, $this->sourceService->checksum($this->sourceService->fromBlueprint($locked)))) {
                return;
            }
            $locked->update(['bundle_checksum' => $run->bundle_checksum, 'validation_status' => $status, 'validated_at' => now(), 'validated_by' => $user->id]);
        });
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
