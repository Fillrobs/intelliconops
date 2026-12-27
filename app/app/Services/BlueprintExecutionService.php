<?php

namespace App\Services;

use App\Enums\GroupRole;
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
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class BlueprintExecutionService
{
    public const ACTION = 'blueprint.execute';

    public function __construct(
        private readonly BlueprintWorkflowValidator $workflowValidator,
        private readonly BlueprintOutputService $contracts,
        private readonly IdempotencyService $idempotency,
        private readonly KnowledgeScopeResolver $knowledgeScope,
        private readonly KnowledgePolicyEnforcer $policyEnforcer,
        private readonly BlueprintCatalogueAccess $catalogue,
    ) {}

    /** @return array{0: ProvisioningJob, 1: bool} */
    public function queue(
        BlueprintVersion $version,
        VirtualMachine $virtualMachine,
        array $inputs,
        User $user,
        bool $dispatch = true,
        bool $approvalRequired = false,
        ?ProvisioningJob $approvalEvidence = null,
        ?int $workflowStepRunId = null,
    ): array {
        $version->loadMissing('blueprint');
        $virtualMachine->loadMissing(['group.members', 'cloudAccount']);
        Gate::forUser($user)->authorize('manage', $virtualMachine);

        if (! $version->isExecutionEligible()) {
            $this->fail('This Blueprint version requires independent catalogue approval before execution.');
        }
        $governed = $version->approved_review_id !== null;
        if ($governed && ! $this->catalogue->canTarget($version, $virtualMachine, $user)) {
            $this->fail('The approved Blueprint version is not available to this VM group and requester.');
        }

        if ($version->status !== 'published' || (! $version->published_at && $version->approved_review_id === null)) {
            $this->fail('Only a published Blueprint version can be executed.');
        }
        if (! $version->blueprint || $version->blueprint->status === 'retired') {
            $this->fail('The Blueprint is retired or unavailable for new executions.');
        }
        if ($version->blueprint->provider !== $virtualMachine->provider) {
            $this->fail("This {$version->blueprint->provider} Blueprint cannot run against a {$virtualMachine->provider} VM.");
        }
        if (! $virtualMachine->cloudAccount?->enabled) {
            $this->fail('The target VM cloud account is disabled.');
        }
        if (! in_array($virtualMachine->status, ['running', 'configuration_failed'], true)) {
            $this->fail('A targeted Blueprint can run only against a running or configuration-failed VM.');
        }
        if (blank($virtualMachine->public_ip) && blank($virtualMachine->private_ip)) {
            $this->fail('The target VM has no reachable address for Blueprint execution.');
        }

        $workflow = $this->workflowValidator->validate($version->workflow_definition ?? []);
        $checksum = $this->workflowValidator->checksum($workflow);
        if (! hash_equals((string) $version->workflow_checksum, (string) $checksum)) {
            $this->fail('The published Blueprint workflow checksum is invalid.');
        }

        $resolvedInputs = $this->contracts->validateInputs([
            ...($version->defaults ?? []),
            ...$inputs,
        ], $version->schema ?? ['type' => 'object', 'properties' => [], 'required' => []]);
        $inputChecksum = hash('sha256', json_encode(
            $this->canonicalize($resolvedInputs),
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
        ));
        $policyEvidence = $this->policyEnforcer->enforce(
            $workflow,
            new PolicyApplicabilityContext(
                provider: $virtualMachine->provider,
                osFamily: $this->osFamily($virtualMachine),
                environment: $this->environment($virtualMachine, $resolvedInputs),
                resourceType: 'virtual_machine',
                overlayGroupIds: $this->knowledgeScope->policyOverlayGroupIds($user, (int) $virtualMachine->vm_group_id),
            ),
        );
        $canApprove = $user->hasPermission('jobs.approve')
            || $virtualMachine->group->roleFor($user) === GroupRole::Owner->value;
        $approvalSatisfied = $approvalEvidence
            && $approvalEvidence->virtual_machine_id === $virtualMachine->id
            && $approvalEvidence->action === self::ACTION
            && $approvalEvidence->status === JobStatus::Failed
            && (int) ($approvalEvidence->request['blueprint_version_id'] ?? 0) === $version->id
            && hash_equals((string) ($approvalEvidence->request['workflow_checksum'] ?? ''), $checksum)
            && hash_equals((string) ($approvalEvidence->request['input_checksum'] ?? ''), $inputChecksum)
            && $approvalEvidence->approved_by
            && $approvalEvidence->approved_at;
        $requiresApproval = ($version->blueprint->requires_approval || $approvalRequired)
            && ! $canApprove
            && ! $approvalSatisfied;
        if ($governed) {
            $requiresApproval = (bool) data_get($version->source_bundle, 'spec.requires_approval') || $approvalRequired;
            // A governed attempt always receives its own operator release and any required run approval.
            $canApprove = false;
            $approvalSatisfied = false;
        }
        $fingerprint = [
            'external_id' => $virtualMachine->external_id,
            'blueprint_id' => $version->blueprint_id,
            'blueprint_version_id' => $version->id,
            'blueprint_version' => $version->version,
            'workflow_checksum' => $checksum,
            'input_checksum' => $inputChecksum,
        ];
        if ($governed) {
            $fingerprint += [
                'bundle_checksum' => $version->bundle_checksum,
                'target_vm_id' => $virtualMachine->id,
                'vm_group_id' => $virtualMachine->vm_group_id,
                'cloud_account_id' => $virtualMachine->cloud_account_id,
                'target_host' => $virtualMachine->public_ip ?: $virtualMachine->private_ip,
                'automation_step_run_id' => $workflowStepRunId,
            ];
        }

        [$job, $created] = DB::transaction(function () use (
            $version, $virtualMachine, $user, $requiresApproval, $canApprove, $approvalSatisfied, $approvalEvidence,
            $fingerprint, $resolvedInputs, $workflow, $checksum, $policyEvidence, $governed
        ): array {
            [$job, $created] = $this->idempotency->firstOrCreate([
                'virtual_machine_id' => $virtualMachine->id,
                'requested_by' => $user->id,
                'approved_by' => $approvalSatisfied ? $approvalEvidence->approved_by : ($canApprove ? $user->id : null),
                'approved_at' => $approvalSatisfied ? $approvalEvidence->approved_at : ($canApprove ? now() : null),
                'action' => self::ACTION,
                'status' => $requiresApproval ? JobStatus::PendingApproval : ($governed ? JobStatus::PendingRelease : JobStatus::Queued),
                'request' => $fingerprint,
            ], $fingerprint);
            if (! $created) {
                return [$job, false];
            }

            RequestSnapshot::create([
                'provisioning_job_id' => $job->id,
                'virtual_machine_id' => $virtualMachine->id,
                'blueprint_id' => $version->blueprint_id,
                'blueprint_version' => $version->version,
                'blueprint_version_id' => $governed ? $version->id : null,
                'bundle_checksum' => $governed ? $version->bundle_checksum : null,
                'request_params' => [
                    ...$fingerprint,
                    'target_vm_id' => $virtualMachine->id,
                    'blueprint_inputs' => $resolvedInputs,
                ],
                'output_schema' => $version->output_schema,
                'workflow_definition' => $workflow,
                'workflow_checksum' => $checksum,
                'effective_policy' => [
                    'execution_mode' => 'existing_vm',
                    'blueprint_version_id' => $version->id,
                    'requires_approval' => $requiresApproval,
                    'approval_evidence_job_id' => $approvalSatisfied ? $approvalEvidence->id : null,
                    'group_role' => $virtualMachine->group->roleFor($user),
                    'user_role' => $user->role?->name,
                    'provider' => $virtualMachine->provider,
                    'knowledge_policy_evidence' => $policyEvidence,
                ],
                'approval_required' => $requiresApproval
                    ? 'yes'
                    : ($governed ? 'no' : ($approvalSatisfied ? 'reused-approval' : 'auto-approved')),
                'requested_by' => $user->id,
            ]);
            $job->events()->create([
                'phase' => $requiresApproval ? 'approval' : 'queue',
                'message' => $requiresApproval
                    ? "Blueprint {$version->blueprint->label} v{$version->version} is awaiting approval."
                    : ($governed ? 'Blueprint execution is awaiting independent operator release.' : "Blueprint {$version->blueprint->label} v{$version->version} queued against {$virtualMachine->name}."),
                'progress' => 5,
                'created_at' => now(),
            ]);
            Audit::record('blueprint.execution_requested', $job, null, [
                'virtual_machine_id' => $virtualMachine->id,
                'blueprint_id' => $version->blueprint_id,
                'blueprint_version_id' => $version->id,
                'blueprint_version' => $version->version,
                'workflow_checksum' => $checksum,
                'input_checksum' => $fingerprint['input_checksum'],
                'approval_required' => $requiresApproval,
                'approval_evidence_job_id' => $approvalSatisfied ? $approvalEvidence->id : null,
                'knowledge_policy_evidence' => $policyEvidence,
            ]);

            return [$job, true];
        });

        $expectedKey = $this->idempotency->key($virtualMachine->id, self::ACTION, $fingerprint);
        if (! $created && ! hash_equals($expectedKey, (string) $job->idempotency_key)) {
            $this->fail('A different Blueprint execution is already in progress for this VM.');
        }

        if ($dispatch && $created && ! $requiresApproval && ! $governed) {
            ManageVirtualMachine::dispatch($job->id);
        }

        return [$job, $created];
    }

    private function canonicalize(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        if (array_is_list($value)) {
            return array_map(fn (mixed $item) => $this->canonicalize($item), $value);
        }

        ksort($value, SORT_STRING);

        return array_map(fn (mixed $item) => $this->canonicalize($item), $value);
    }

    private function osFamily(VirtualMachine $virtualMachine): ?string
    {
        $metadata = is_array($virtualMachine->metadata) ? $virtualMachine->metadata : [];
        $explicit = $metadata['os_family'] ?? null;
        if (is_string($explicit) && in_array(mb_strtolower($explicit), ['linux', 'windows'], true)) {
            return mb_strtolower($explicit);
        }
        $image = mb_strtolower((string) $virtualMachine->image);
        if (str_contains($image, 'windows')) {
            return 'windows';
        }
        if (preg_match('/ubuntu|debian|rhel|centos|rocky|alma|linux/', $image) === 1) {
            return 'linux';
        }

        return null;
    }

    private function environment(VirtualMachine $virtualMachine, array $inputs): ?string
    {
        $metadata = is_array($virtualMachine->metadata) ? $virtualMachine->metadata : [];
        $value = $inputs['environment'] ?? $metadata['environment'] ?? null;

        return is_string($value) && trim($value) !== '' ? mb_strtolower(trim($value)) : null;
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['blueprint_execution' => $message]);
    }
}
