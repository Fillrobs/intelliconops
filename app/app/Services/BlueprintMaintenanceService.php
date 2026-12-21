<?php

namespace App\Services;

use App\Enums\JobStatus;
use App\Jobs\ManageVirtualMachine;
use App\Models\BlueprintVersion;
use App\Models\ProvisioningJob;
use App\Models\RequestSnapshot;
use App\Models\User;
use App\Models\VirtualMachine;
use App\Support\Audit;
use Illuminate\Validation\ValidationException;

class BlueprintMaintenanceService
{
    public function __construct(
        private readonly BlueprintWorkflowValidator $workflowValidator,
        private readonly IdempotencyService $idempotency,
    ) {}

    public function availableActions(VirtualMachine $virtualMachine): array
    {
        if (! $virtualMachine->blueprint_id || ! $virtualMachine->blueprint) {
            return [];
        }

        $sourceVersion = RequestSnapshot::query()
            ->where('virtual_machine_id', $virtualMachine->id)
            ->whereNotNull('blueprint_version')
            ->whereHas('job', fn ($query) => $query
                ->where('action', 'create')
                ->where('status', JobStatus::Succeeded->value))
            ->latest('id')
            ->value('blueprint_version')
            ?? $virtualMachine->blueprint->requestableVersion()?->version;
        $version = BlueprintVersion::query()
            ->where('blueprint_id', $virtualMachine->blueprint_id)
            ->where('version', $sourceVersion)
            ->where('status', 'published')
            ->first();

        return array_values($version?->maintenance_actions ?? []);
    }

    /** @return array{0: ProvisioningJob, 1: bool} */
    public function queue(VirtualMachine $virtualMachine, string $actionKey, User $user): array
    {
        $action = collect($this->availableActions($virtualMachine))->first(
            fn (array $candidate) => ($candidate['key'] ?? null) === $actionKey
        );
        if (! $action) {
            throw ValidationException::withMessages([
                'maintenance_action' => 'This maintenance action is not available for the VM blueprint.',
            ]);
        }

        $workflow = $this->workflowValidator->validate($action['workflow_definition'] ?? []);
        $checksum = $this->workflowValidator->checksum($workflow);
        if (! hash_equals((string) ($action['workflow_checksum'] ?? ''), (string) $checksum)) {
            throw ValidationException::withMessages([
                'maintenance_action' => 'The maintenance workflow checksum is invalid.',
            ]);
        }

        $sourceSnapshot = RequestSnapshot::query()
            ->where('virtual_machine_id', $virtualMachine->id)
            ->whereHas('job', fn ($query) => $query
                ->where('action', 'create')
                ->where('status', JobStatus::Succeeded->value))
            ->latest('id')
            ->first();
        $blueprintInputs = $sourceSnapshot?->request_params['blueprint_inputs'] ?? [];
        if ($blueprintInputs === []) {
            throw ValidationException::withMessages([
                'maintenance_action' => 'The original immutable blueprint inputs are unavailable for this VM.',
            ]);
        }

        $actionName = "blueprint.{$actionKey}";
        $version = $sourceSnapshot?->blueprint_version
            ?? $virtualMachine->blueprint->requestableVersion()?->version
            ?? $virtualMachine->blueprint->version;
        $fingerprint = [
            'external_id' => $virtualMachine->external_id,
            'action' => $actionName,
            'blueprint_version' => $version,
            'workflow_checksum' => $checksum,
        ];
        [$job, $created] = $this->idempotency->firstOrCreate([
            'virtual_machine_id' => $virtualMachine->id,
            'requested_by' => $user->id,
            'approved_by' => $user->id,
            'approved_at' => now(),
            'action' => $actionName,
            'status' => JobStatus::Queued,
            'request' => $fingerprint,
        ], $fingerprint);

        if (! $created) {
            return [$job, false];
        }

        RequestSnapshot::create([
            'provisioning_job_id' => $job->id,
            'virtual_machine_id' => $virtualMachine->id,
            'blueprint_id' => $virtualMachine->blueprint_id,
            'blueprint_version' => $version,
            'request_params' => [
                ...$fingerprint,
                'blueprint_inputs' => $blueprintInputs,
                'maintenance_action' => $actionKey,
            ],
            'output_schema' => $virtualMachine->blueprint->requestableVersion()?->output_schema,
            'workflow_definition' => $workflow,
            'workflow_checksum' => $checksum,
            'effective_policy' => [
                'approval' => 'authorized VM manager',
                'action_label' => $action['label'] ?? $actionKey,
            ],
            'approval_required' => 'auto-approved',
            'requested_by' => $user->id,
        ]);
        $job->events()->create([
            'phase' => 'queue',
            'message' => ($action['label'] ?? $actionKey).' queued.',
            'progress' => 5,
            'created_at' => now(),
        ]);
        Audit::record('vm.blueprint_maintenance.requested', $virtualMachine, null, [
            'job_id' => $job->id,
            'action' => $actionKey,
            'blueprint_version' => $version,
            'workflow_checksum' => $checksum,
        ]);
        ManageVirtualMachine::dispatch($job->id);

        return [$job, true];
    }
}
