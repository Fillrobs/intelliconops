<?php

namespace App\Services;

use App\Enums\JobStatus;
use App\Jobs\ManageVirtualMachine;
use App\Jobs\ProvisionVirtualMachine;
use App\Models\AutomationRun;
use App\Models\Blueprint;
use App\Models\BlueprintExecutionDecision;
use App\Models\BlueprintVersion;
use App\Models\ProvisioningJob;
use App\Models\User;
use App\Support\Audit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class BlueprintExecutionReleaseService
{
    public function __construct(private readonly BlueprintSourceService $sources, private readonly BlueprintCatalogueAccess $catalogue) {}

    public function governed(ProvisioningJob $job): bool
    {
        if ($job->requestSnapshot?->blueprint_version_id !== null) {
            return true;
        }

        return isset($job->request['bundle_checksum']);
    }

    public function canDecide(ProvisioningJob $job, User $actor): bool
    {
        $version = $job->requestSnapshot?->blueprintVersion;
        $review = $version?->approvedReview;
        $group = $job->virtualMachine?->group;

        return $actor->active && $actor->hasPermission('blueprints.execute') && $review?->status === 'approved' && $group
            && ! $review->involvesContributor($actor)
            && ! $review->decisions()->where('decision', 'approved')->where('actor_id', $actor->id)->exists()
            && (int) $job->approved_by !== (int) $actor->id
            && $this->hasTargetAuthority($job, $version, $actor);
    }

    public function canOperationalDecide(ProvisioningJob $job, User $actor, string $permission): bool
    {
        return $actor->active && $actor->hasPermission($permission) && $job->virtualMachine
            && Gate::forUser($actor)->allows('view', $job->virtualMachine)
            && $this->workflowIsActive($job)
            && (int) $job->requested_by !== (int) $actor->id
            && (int) $job->executionDecision?->actor_id !== (int) $actor->id;
    }

    private function workflowIsActive(ProvisioningJob $job): bool
    {
        $stepRunId = $job->request['automation_step_run_id'] ?? null;
        $automationRunId = $job->request['automation_run_id'] ?? null;
        if ($automationRunId !== null) {
            $run = AutomationRun::find((int) $automationRunId);

            return $run !== null && ! in_array($run->status, [
                AutomationRun::FAILED, AutomationRun::CANCELLED, AutomationRun::SUCCEEDED,
            ], true);
        }
        if ($stepRunId === null) {
            return $job->automationStepRun === null;
        }
        $step = $job->automationStepRun;

        return $step && (int) $step->id === (int) $stepRunId
            && ! in_array($step->run->status, [AutomationRun::FAILED, AutomationRun::CANCELLED, AutomationRun::SUCCEEDED], true);
    }

    public function recordOperationalDecision(ProvisioningJob $job, User $actor, string $decision, ?string $comment, string $subjectType = 'request', ?string $subjectReference = null, ?string $planHash = null): void
    {
        if (! $this->governed($job)) {
            return;
        }
        $job->operationalDecisions()->create([
            'actor_id' => $actor->id,
            'actor_snapshot' => ['user_id' => $actor->id, 'name' => $actor->name, 'authority' => $actor->permissionResolution()['sources']],
            'subject_type' => $subjectType,
            'subject_reference' => $subjectReference ?? (string) $job->id,
            'request_checksum' => $this->sources->checksum($job->requestSnapshot->request_params),
            'plan_hash' => $planHash,
            'decision' => $decision,
            'comment' => filled($comment) ? trim($comment) : null,
        ]);
    }

    public function decide(ProvisioningJob $job, User $actor, string $decision, ?string $comment): BlueprintExecutionDecision
    {
        abort_unless(in_array($decision, ['released', 'declined'], true), 422);

        return DB::transaction(function () use ($job, $actor, $decision, $comment) {
            $locked = ProvisioningJob::query()->lockForUpdate()->findOrFail($job->id);
            abort_unless($locked->status === JobStatus::PendingRelease && $this->governed($locked), 409, 'This request is not waiting for operator release.');
            abort_unless($this->canDecide($locked, $actor), 403, 'A separate authorised operator must decide this execution.');
            $version = $this->verifyVersionAndRequest($locked);
            $entry = $locked->executionDecision()->create([
                'blueprint_version_id' => $version->id, 'actor_id' => $actor->id,
                'actor_snapshot' => ['user_id' => $actor->id, 'name' => $actor->name, 'authority' => $actor->permissionResolution()['sources']],
                'bundle_checksum' => $version->bundle_checksum,
                'request_checksum' => $this->sources->checksum($locked->requestSnapshot->request_params),
                'decision' => $decision, 'comment' => filled($comment) ? trim($comment) : null,
                'expires_at' => $decision === 'released' ? now()->addMinutes(max(1, (int) config('governance.release_ttl_minutes'))) : null,
            ]);
            $locked->update([
                'status' => $decision === 'released' ? JobStatus::Queued : JobStatus::Rejected,
                'finished_at' => $decision === 'declined' ? now() : null,
            ]);
            if ($decision === 'declined' && $locked->action === 'create') {
                $locked->virtualMachine->update(['status' => 'rejected']);
            }
            $locked->events()->create([
                'phase' => 'execution_release', 'level' => $decision === 'declined' ? 'warning' : 'info',
                'message' => "Execution {$decision} by {$actor->name}.", 'progress' => $decision === 'declined' ? 100 : 10,
                'context' => ['decision_id' => $entry->id, 'blueprint_version_id' => $version->id], 'created_at' => now(),
            ]);
            Audit::record('blueprint.execution_'.$decision, $locked, null, ['decision_id' => $entry->id, 'version_id' => $version->id], $actor->id);
            if ($locked->automationStepRun) {
                // The Workflow runner is responsible for dispatching and advancing linked steps.
                DB::afterCommit(fn () => app(AutomationWorkflowRunner::class)->advanceForJob($locked->id));
            } elseif (isset($locked->request['automation_run_id'])) {
                if ($decision === 'released') {
                    ProvisionVirtualMachine::dispatch($locked->id)->afterCommit();
                } else {
                    DB::afterCommit(fn () => app(AutomationWorkflowRunner::class)->advanceForJob($locked->id));
                }
            } elseif ($decision === 'released') {
                if ($locked->action === 'create') {
                    ProvisionVirtualMachine::dispatch($locked->id)->afterCommit();
                } else {
                    ManageVirtualMachine::dispatch($locked->id)->afterCommit();
                }
            }

            return $entry;
        });
    }

    public function verifyReleased(ProvisioningJob $job): void
    {
        if (! $this->governed($job)) {
            $blueprintId = $this->legacyBlueprintId($job);
            if ($blueprintId !== null) {
                $blueprint = Blueprint::find($blueprintId);
                abort_if(! $blueprint || $blueprint->catalogue_review_required || config('governance.require_approved_versions'), 409, 'This legacy request must be recreated against an independently approved Blueprint version.');
            }
            return;
        }
        $version = $this->verifyVersionAndRequest($job);
        abort_unless($this->workflowIsActive($job), 409, 'The governing Workflow is no longer active.');
        $decision = $job->executionDecision;
        abort_if($decision?->decision === 'released' && ! $decision->effectiveExpiry()->isFuture(), 409, 'The operator release has expired. Submit a new execution request.');
        abort_unless($decision?->decision === 'released' && $decision->actor && $decision->actor->active
            && $decision->actor->hasPermission('blueprints.execute') && (int) $decision->blueprint_version_id === (int) $version->id
            && hash_equals($decision->bundle_checksum, $version->bundle_checksum)
            && hash_equals($decision->request_checksum, $this->sources->checksum($job->requestSnapshot->request_params))
            && $this->hasTargetAuthority($job, $version, $decision->actor), 409, 'The approved execution release is missing or no longer valid.');
    }

    public function legacyBlueprintId(ProvisioningJob $job): ?int
    {
        if ($job->action !== 'create' && ! str_starts_with($job->action, 'blueprint.')) {
            return null;
        }
        $id = $job->requestSnapshot?->blueprint_id ?? $job->request['blueprint_id'] ?? null;
        if ($id === null && isset($job->request['blueprint_version_id'])) {
            $id = BlueprintVersion::find($job->request['blueprint_version_id'])?->blueprint_id;
        }

        return $id ?? $job->virtualMachine?->blueprint_id;
    }

    private function hasTargetAuthority(ProvisioningJob $job, BlueprintVersion $version, User $actor): bool
    {
        $vm = $job->virtualMachine;

        return $vm && $vm->group && ($job->action === 'create'
            ? $this->catalogue->canConsumeVersion($version, $vm->group, $actor)
            : $this->catalogue->canTarget($version, $vm, $actor));
    }

    private function verifyVersionAndRequest(ProvisioningJob $job): BlueprintVersion
    {
        $snapshot = $job->requestSnapshot;
        $version = $snapshot?->blueprintVersion;
        abort_unless($version && $version->approvedReview?->status === 'approved' && $version->status === 'published'
            && $version->blueprint->status !== 'retired' && $version->source_bundle !== null && is_string($version->bundle_checksum)
            && hash_equals($version->bundle_checksum, $snapshot->bundle_checksum ?? '')
            && hash_equals($version->bundle_checksum, $this->sources->checksum($version->source_bundle))
            && hash_equals($version->bundle_checksum, $version->approvedReview->bundle_checksum)
            && (int) $version->blueprint_id === (int) $snapshot->blueprint_id && $version->version === $snapshot->blueprint_version
            && $version->output_schema === $snapshot->output_schema, 409, 'The approved version or request snapshot no longer matches.');
        $snapshotVersion = clone $version;
        abort_unless(IacModuleSourceService::hasPins($version->source_bundle['spec']), 409, 'This version requires a newly reviewed OpenTofu module source checksum.');
        $snapshotVersion->source_bundle = null;
        $fields = array_flip(['schema', 'output_schema', 'defaults', 'ui_hints', 'day2_actions', 'workflow_definition', 'maintenance_actions']);
        abort_unless($this->sources->checksum(array_intersect_key($version->source_bundle['spec'], $fields)) === $this->sources->checksum(array_intersect_key($this->sources->fromVersion($snapshotVersion)['spec'], $fields)), 409, 'The version snapshot does not match its approved source.');
        abort_unless($job->virtualMachine?->cloudAccount?->enabled, 409, 'The target cloud account is disabled.');
        $vm = $job->virtualMachine;
        $params = $snapshot->request_params;
        abort_unless((int) $vm->vm_group_id === (int) ($snapshot->request_params['vm_group_id'] ?? 0)
            && (int) $vm->cloud_account_id === (int) ($snapshot->request_params['cloud_account_id'] ?? 0)
            && $vm->provider === data_get($version->source_bundle, 'spec.provider'), 409, 'The execution target changed after the request was recorded.');

        if ($job->action === 'create') {
            abort_unless((int) $vm->blueprint_id === (int) $version->blueprint_id
                && $version->workflow_definition === $snapshot->workflow_definition && $params === $job->request, 409, 'The provisioning request no longer matches the reviewed version.');
            // A successful provider operation can legitimately normalise the VM's observed fields.
            $providerCompleted = $job->workflowRun?->steps()->whereIn('step_type', ['provider', 'opentofu'])->where('status', 'succeeded')->exists();
            if (! $providerCompleted) {
                $fields = ['name', 'region', 'resource_group_name', 'size', 'image', 'os_disk_gb', 'network', 'metadata'];
                abort_unless(hash_equals($this->sources->checksum($vm->only($fields)), $this->sources->checksum(array_intersect_key($params, array_flip($fields)))), 409, 'The VM inputs changed after the request was recorded.');
            }
        } else {
            $this->verifyTargetedRequest($job, $version);
        }
        if ($snapshot->approval_required === 'yes') {
            $approval = $job->operationalDecisions()->where('subject_type', 'request')->where('decision', 'approved')->first();
            $approver = $approval?->actor_id ? User::find($approval->actor_id) : null;
            abort_unless($approval && $job->approved_by && $job->approved_at
                && $approver && $this->canOperationalDecide($job, $approver, 'jobs.approve')
                && hash_equals($approval->request_checksum, $this->sources->checksum($snapshot->request_params)), 409, 'The exact request requires a recorded operational approval.');
        }

        return $version;
    }

    private function verifyTargetedRequest(ProvisioningJob $job, BlueprintVersion $version): void
    {
        $snapshot = $job->requestSnapshot;
        $params = $snapshot->request_params;
        $vm = $job->virtualMachine;
        $workflow = $version->workflow_definition;
        if ($job->action !== BlueprintExecutionService::ACTION) {
            $key = $params['maintenance_action'] ?? null;
            $action = collect(data_get($version->source_bundle, 'spec.maintenance_actions', []))->firstWhere('key', $key);
            abort_unless($action && $job->action === 'blueprint.'.$key && (int) $vm->blueprint_id === (int) $version->blueprint_id, 409, 'The reviewed maintenance action is unavailable.');
            $workflow = $action['workflow_definition'];
        }
        $validator = app(BlueprintWorkflowValidator::class);
        abort_unless((int) ($params['target_vm_id'] ?? 0) === (int) $vm->id
            && ($params['external_id'] ?? null) === $vm->external_id
            && ($params['target_host'] ?? null) === ($vm->public_ip ?: $vm->private_ip)
            && is_array($params['blueprint_inputs'] ?? null)
            && hash_equals($this->sources->checksum($params['blueprint_inputs']), (string) ($params['input_checksum'] ?? ''))
            && $validator->checksum($workflow) === $snapshot->workflow_checksum
            && $validator->checksum($snapshot->workflow_definition) === $snapshot->workflow_checksum
            && hash_equals($this->sources->checksum($job->request), $this->sources->checksum(array_diff_key($params, array_flip(['blueprint_inputs', 'maintenance_action'])))), 409, 'The reviewed workflow, inputs or execution target changed.');

        abort_unless($this->workflowIsActive($job), 409, 'The execution is not linked to an active Workflow step.');
    }
}
