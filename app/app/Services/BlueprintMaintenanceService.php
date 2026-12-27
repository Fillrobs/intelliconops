<?php

namespace App\Services;

use App\Enums\JobStatus;
use App\Jobs\ManageVirtualMachine;
use App\Models\BlueprintVersion;
use App\Models\ProvisioningJob;
use App\Models\RequestSnapshot;
use App\Models\User;
use App\Models\VirtualMachine;
use App\Services\Knowledge\KnowledgeScopeResolver;
use App\Services\Knowledge\Policy\KnowledgePolicyEnforcer;
use App\Services\Knowledge\Policy\PolicyApplicabilityContext;
use App\Support\Audit;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class BlueprintMaintenanceService
{
    public function __construct(
        private readonly BlueprintWorkflowValidator $workflowValidator,
        private readonly IdempotencyService $idempotency,
        private readonly BlueprintCatalogueAccess $catalogue,
        private readonly BlueprintSourceService $sources,
        private readonly BlueprintOutputService $contracts,
        private readonly KnowledgeScopeResolver $knowledgeScope,
        private readonly KnowledgePolicyEnforcer $policyEnforcer,
    ) {}

    public function availableActions(VirtualMachine $virtualMachine): array
    {
        if (! $virtualMachine->blueprint_id || ! $virtualMachine->blueprint || $virtualMachine->blueprint->status === 'retired') {
            return [];
        }

        $version = $this->sourceVersion($virtualMachine, $this->sourceSnapshot($virtualMachine));

        return array_values($version?->maintenance_actions ?? []);
    }

    /** @return array{0: ProvisioningJob, 1: bool} */
    public function queue(VirtualMachine $virtualMachine, string $actionKey, User $user): array
    {
        $sourceSnapshot = $this->sourceSnapshot($virtualMachine);
        $version = $this->sourceVersion($virtualMachine, $sourceSnapshot);
        $action = collect($version?->maintenance_actions ?? [])->first(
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

        $governed = $version->approved_review_id !== null;
        $blueprintInputs = $sourceSnapshot?->request_params['blueprint_inputs'] ?? [];
        if ($governed) {
            if (collect($workflow['steps'])->contains(fn (array $step) => ($step['type'] ?? null) === 'opentofu')) {
                throw ValidationException::withMessages(['maintenance_action' => 'OpenTofu maintenance requires the governed plan and apply execution path.']);
            }
            if (! $this->catalogue->canTarget($version, $virtualMachine, $user)
                || ! in_array($virtualMachine->status, ['running', 'configuration_failed'], true)
                || blank($virtualMachine->public_ip ?: $virtualMachine->private_ip)) {
                throw ValidationException::withMessages(['maintenance_action' => 'The approved maintenance action is not available for this target and requester.']);
            }
            // Older governed Day-1 snapshots recorded provider inputs directly. Recover only
            // declared fields actually recorded in that immutable request, never live VM defaults.
            if (! array_key_exists('blueprint_inputs', $sourceSnapshot->request_params)) {
                $recorded = $sourceSnapshot->request_params;
                $recorded = array_merge($recorded, $recorded['network'] ?? []);
                $blueprintInputs = array_intersect_key($recorded, $version->schema['properties'] ?? []);
            }
            $blueprintInputs = $this->contracts->validateInputs($blueprintInputs, $version->schema);
        } elseif ($blueprintInputs === []) {
            throw ValidationException::withMessages([
                'maintenance_action' => 'The original immutable blueprint inputs are unavailable for this VM.',
            ]);
        }

        $actionName = "blueprint.{$actionKey}";
        $fingerprint = [
            'external_id' => $virtualMachine->external_id,
            'action' => $actionName,
            'blueprint_version' => $version->version,
            'workflow_checksum' => $checksum,
        ];
        $policyEvidence = null;
        if ($governed) {
            $fingerprint += [
                'blueprint_version_id' => $version->id,
                'bundle_checksum' => $version->bundle_checksum,
                'input_checksum' => $this->sources->checksum($blueprintInputs),
                'target_vm_id' => $virtualMachine->id,
                'vm_group_id' => $virtualMachine->vm_group_id,
                'cloud_account_id' => $virtualMachine->cloud_account_id,
                'target_host' => $virtualMachine->public_ip ?: $virtualMachine->private_ip,
            ];
            $environment = $blueprintInputs['environment'] ?? $virtualMachine->metadata['environment'] ?? null;
            $policyEvidence = $this->policyEnforcer->enforce($workflow, new PolicyApplicabilityContext(
                provider: $virtualMachine->provider,
                osFamily: str_contains(strtolower($virtualMachine->image ?? ''), 'windows') ? 'windows' : 'linux',
                environment: is_string($environment) ? $environment : null,
                resourceType: 'virtual_machine',
                overlayGroupIds: $this->knowledgeScope->policyOverlayGroupIds($user, (int) $virtualMachine->vm_group_id),
            ));
        }
        $requiresApproval = $governed && (bool) data_get($version->source_bundle, 'spec.requires_approval');
        $initialStatus = $requiresApproval ? JobStatus::PendingApproval : ($governed ? JobStatus::PendingRelease : JobStatus::Queued);

        return DB::transaction(function () use ($virtualMachine, $user, $version, $actionName, $actionKey, $action, $fingerprint, $blueprintInputs, $workflow, $checksum, $governed, $requiresApproval, $initialStatus, $policyEvidence) {
        [$job, $created] = $this->idempotency->firstOrCreate([
            'virtual_machine_id' => $virtualMachine->id,
            'requested_by' => $user->id,
            'approved_by' => $governed ? null : $user->id,
            'approved_at' => $governed ? null : now(),
            'action' => $actionName,
            'status' => $initialStatus,
            'request' => $fingerprint,
        ], $fingerprint);

        if (! $created) {
            if ($governed && ! hash_equals($this->idempotency->key($virtualMachine->id, $actionName, $fingerprint), (string) $job->idempotency_key)) {
                throw ValidationException::withMessages(['maintenance_action' => 'A different maintenance execution is already in progress.']);
            }
            return [$job, false];
        }

        RequestSnapshot::create([
            'provisioning_job_id' => $job->id,
            'virtual_machine_id' => $virtualMachine->id,
            'blueprint_id' => $virtualMachine->blueprint_id,
            'blueprint_version' => $version->version,
            'blueprint_version_id' => $governed ? $version->id : null,
            'bundle_checksum' => $governed ? $version->bundle_checksum : null,
            'request_params' => [
                ...$fingerprint,
                'blueprint_inputs' => $blueprintInputs,
                'maintenance_action' => $actionKey,
            ],
            'output_schema' => $version->output_schema,
            'workflow_definition' => $workflow,
            'workflow_checksum' => $checksum,
            'effective_policy' => [
                'approval' => $governed ? 'independent operator release' : 'authorized VM manager',
                'action_label' => $action['label'] ?? $actionKey,
                'requires_approval' => $requiresApproval,
                'knowledge_policy_evidence' => $policyEvidence,
            ],
            'approval_required' => $requiresApproval ? 'yes' : ($governed ? 'no' : 'auto-approved'),
            'requested_by' => $user->id,
        ]);
        $job->events()->create([
            'phase' => $requiresApproval ? 'approval' : ($governed ? 'execution_release' : 'queue'),
            'message' => ($action['label'] ?? $actionKey).($requiresApproval ? ' awaiting operational approval.' : ($governed ? ' awaiting operator release.' : ' queued.')),
            'progress' => 5,
            'created_at' => now(),
        ]);
        Audit::record('vm.blueprint_maintenance.requested', $virtualMachine, null, [
            'job_id' => $job->id,
            'action' => $actionKey,
            'blueprint_version' => $version->version,
            'workflow_checksum' => $checksum,
        ]);
        if (! $governed) {
            ManageVirtualMachine::dispatch($job->id)->afterCommit();
        }

        return [$job, true];
        });
    }

    private function sourceSnapshot(VirtualMachine $vm): ?RequestSnapshot
    {
        return RequestSnapshot::query()->where('virtual_machine_id', $vm->id)
            ->whereNotNull('blueprint_version')->whereHas('job', fn ($query) => $query->where('action', 'create')->where('status', JobStatus::Succeeded->value))
            ->latest('id')->first();
    }

    private function sourceVersion(VirtualMachine $vm, ?RequestSnapshot $snapshot): ?BlueprintVersion
    {
        if (! $vm->blueprint || $vm->blueprint->status === 'retired') {
            return null;
        }
        $version = $snapshot?->blueprintVersion ?? $vm->blueprint->versions()
            ->where('version', $snapshot?->blueprint_version ?? $vm->blueprint->requestableVersion()?->version)->first();
        if (! $version || ! $version->isExecutionEligible() || (int) $version->blueprint_id !== (int) $vm->blueprint_id) {
            return null;
        }
        if ($version->approved_review_id !== null && ($version->approvedReview?->status !== 'approved'
            || (int) $snapshot?->blueprint_version_id !== (int) $version->id
            || ! hash_equals((string) $version->bundle_checksum, (string) $snapshot?->bundle_checksum))) {
            return null;
        }

        return $version;
    }
}
