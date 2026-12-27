<?php

namespace App\Http\Controllers;

use App\Enums\GroupRole;
use App\Enums\JobStatus;
use App\Jobs\ProvisionVirtualMachine;
use App\Models\ProvisioningJob;
use App\Models\VmGroup;
use App\Services\AutomationWorkflowApprovalService;
use App\Services\AutomationWorkflowRunner;
use App\Services\AutomationWorkflowRunService;
use App\Services\BlueprintExecutionReleaseService;
use App\Services\BuildPreflight;
use App\Services\CloudWorker;
use App\Services\IacDeploymentManager;
use App\Services\IdempotencyService;
use App\Services\VmSizeCatalog;
use App\Support\Audit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class ProvisioningJobController extends Controller
{
    public function index(Request $request)
    {
        $groupIds = $request->user()->visibleVmGroupIds()
            ?? VmGroup::query()->pluck('id');

        return view('jobs.index', [
            'jobs' => ProvisioningJob::with(['virtualMachine.group', 'requester'])
                ->whereHas('virtualMachine', fn ($q) => $q->whereIn('vm_group_id', $groupIds))
                ->latest()->paginate(30),
        ]);
    }

    public function show(Request $request, ProvisioningJob $job)
    {
        $job->load([
            'virtualMachine.group.members',
            'virtualMachine.cloudAccount',
            'requester',
            'approver',
            'events',
            'resources',
            'workflowRun.steps.iacDeployment.runs',
            'automationStepRun.run',
            'automationStepAttempt.stepRun.run',
        ]);
        $this->authorize('view', $job->virtualMachine);
        $linkedAutomationRun = $job->automationStepRun?->run
            ?? $job->automationStepAttempt?->stepRun?->run;
        $returnToWorkflow = (int) $request->query('workflow_run') === $linkedAutomationRun?->id
            ? $linkedAutomationRun
            : null;
        $groupRole = $job->virtualMachine->group->roleFor(request()->user());
        $canApprove = request()->user()->hasPermission('jobs.approve') || $groupRole === GroupRole::Owner->value;
        $canManageJob = $canApprove;
        $releaseService = app(BlueprintExecutionReleaseService::class);
        $governed = $releaseService->governed($job);
        $canViewEvidence = $governed && $request->user()->hasPermission('governance.evidence.view');
        if ($canViewEvidence) {
            $job->load(['executionObservations', 'workerExecutionGrants']);
        }
        $canReject = $canApprove;
        if ($governed) {
            $independent = (int) $job->requested_by !== (int) $request->user()->id
                && (int) $job->executionDecision?->actor_id !== (int) $request->user()->id;
            $canApprove = $independent && $request->user()->hasPermission('jobs.approve');
            $canReject = $independent && $request->user()->hasPermission('jobs.reject');
        }
        $canRelease = $governed && $job->status === JobStatus::PendingRelease && $releaseService->canDecide($job, $request->user());
        $canRetry = ! $governed && $canApprove
            && $job->status === JobStatus::Failed
            && $job->action === 'create'
            && $job->virtualMachine->status !== 'deleted';
        $canEditParameters = $canRetry;
        $canCancel = $canApprove && in_array($job->status, [JobStatus::Queued, JobStatus::Running], true);
        $canReconcile = $canApprove
            && $job->virtualMachine->provider === 'azure'
            && filled($job->virtualMachine->external_id)
            && $job->virtualMachine->status !== 'deleted';

        // Resume only makes sense when the provider created the VM but
        // a post-provisioning workflow step failed.
        $canResume = ! $governed && $canApprove
            && $job->status === JobStatus::Failed
            && $job->action === 'create'
            && filled($job->virtualMachine->external_id)
            && $job->workflowRun
            && $job->workflowRun->steps()->where('status', 'failed')->exists();

        // Compensate: only show resources created by THIS job that still need cleanup.
        // Exclude resources that were already deleted by a subsequent compensate job.
        $compensableResources = $job->resources->filter(
            fn ($r) => $r->created_by_job && $r->status !== 'deleted'
        );
        $canCompensate = $canApprove
            && $job->status === JobStatus::Failed
            && $job->action === 'create'
            && $compensableResources->isNotEmpty();

        return view('jobs.show', compact(
            'job', 'canApprove', 'canManageJob', 'canRetry', 'canEditParameters',
            'canCancel', 'canReconcile', 'canResume', 'canCompensate', 'compensableResources',
            'returnToWorkflow', 'governed', 'canRelease', 'canReject', 'canViewEvidence',
        ));
    }

    public function executionDecision(Request $request, ProvisioningJob $job, string $decision, BlueprintExecutionReleaseService $release)
    {
        $token = $request->attributes->get('api_token');
        abort_if($token && ! $token->hasPermission('blueprints.execute'), 403);
        $data = $request->validate(['comment' => ['nullable', 'string', 'max:2000']]);
        $entry = $release->decide($job, $request->user(), $decision, $data['comment'] ?? null);

        return $request->expectsJson() || $request->is('api/*')
            ? response()->json(['id' => $entry->id, 'decision' => $entry->decision])
            : back()->with('success', 'Blueprint execution '.$decision.'.');
    }

    public function evidence(Request $request, ProvisioningJob $job, \App\Services\BlueprintExecutionEvidenceService $evidence)
    {
        $this->authorize('view', $job->virtualMachine);
        $token = $request->attributes->get('api_token');
        abort_unless($request->user()->hasPermission('governance.evidence.view') && (! $token || $token->hasPermission('governance.evidence.view')), 403);
        $export = $request->routeIs('jobs.evidence.export') || $request->is('api/jobs/*/evidence/export');
        if ($export) {
            abort_unless($request->user()->hasPermission('governance.evidence.export') && (! $token || $token->hasPermission('governance.evidence.export')), 403);
        }
        abort_unless(app(BlueprintExecutionReleaseService::class)->governed($job), 404, 'No governed Blueprint execution is recorded for this job.');
        Audit::record($export ? 'blueprint.evidence_exported' : 'blueprint.evidence_viewed', $job);
        $response = response()->json($evidence->manifest($job));
        if ($export) {
            $response->headers->set('Content-Disposition', 'attachment; filename="blueprint-evidence-'.$job->id.'.json"');
        }

        return $response;
    }

    public function cancel(
        Request $request,
        ProvisioningJob $job,
        CloudWorker $worker,
        AutomationWorkflowRunner $automationWorkflows,
        AutomationWorkflowRunService $workflowRuns,
    ) {
        $job->load(['virtualMachine.group.members', 'workflowRun.steps', 'automationStepRun.run']);
        $this->authorizeJobOperation($request, $job);
        abort_unless(in_array($job->status, [JobStatus::Queued, JobStatus::Running], true), 409, 'Only queued or running jobs can be cancelled.');

        $data = $request->validate(['reason' => ['nullable', 'string', 'max:500']]);
        $reason = trim($data['reason'] ?? '') ?: "Cancelled by {$request->user()->name}.";

        if ($job->automationStepRun) {
            $workflowRuns->cancel($job->automationStepRun->run, $request->user(), $reason);
            $signalled = $worker->cancelAutomation($job->id);

            return back()->with('success', $signalled
                ? 'Workflow cancelled and the active Blueprint process was stopped.'
                : 'Workflow cancelled. No active automation process was found.');
        }

        DB::transaction(function () use ($job, $reason) {
            $job->update([
                'status' => JobStatus::Cancelled,
                'error' => $reason,
                'finished_at' => now(),
            ]);

            if ($job->workflowRun) {
                $job->workflowRun->steps->where('status', 'running')->each(fn ($step) => $step->cancel($reason));
                $job->workflowRun->steps->where('status', 'pending')->each(fn ($step) => $step->skip('Job was cancelled before this step ran.'));
                $job->workflowRun->finish('cancelled');
            }

            $job->virtualMachine->update([
                'status' => filled($job->virtualMachine->external_id) ? 'configuration_cancelled' : 'cancelled',
            ]);
            $job->events()->create([
                'level' => 'warning',
                'phase' => 'cancelled',
                'message' => $reason,
                'progress' => 100,
                'created_at' => now(),
            ]);
            Audit::record('job.cancelled', $job, null, ['reason' => $reason]);
        });

        $signalled = $worker->cancelAutomation($job->id);
        $automationWorkflows->advanceForJob($job->id);

        return back()->with('success', $signalled
            ? 'Job cancelled and the active automation step was stopped.'
            : 'Job cancelled. No active automation process was found.');
    }

    public function reconcile(Request $request, ProvisioningJob $job, CloudWorker $worker)
    {
        $job->load(['virtualMachine.cloudAccount', 'virtualMachine.group.members', 'workflowRun.steps', 'resources']);
        $this->authorizeJobOperation($request, $job);
        $vm = $job->virtualMachine;
        abort_unless($vm->provider === 'azure' && filled($vm->external_id), 409, 'This job has no Azure VM to reconcile.');

        try {
            $result = $worker->detectDrift($vm->cloudAccount, [
                'external_id' => $vm->external_id,
                'resource_group_name' => $vm->resource_group_name,
                'name' => $vm->name,
            ], $vm->desired_state ?: $vm->last_applied_state);
        } catch (\Throwable $exception) {
            report($exception);

            return back()->with('error', 'Azure reconciliation could not complete: '.$exception->getMessage());
        }

        $error = (string) ($result['error'] ?? '');
        $missing = ($result['ok'] ?? true) === false
            && (str_contains(strtolower($error), 'not found') || str_contains(strtolower($error), 'deleted outside'));

        if ($missing) {
            $worker->cancelAutomation($job->id);
            $message = "Azure VM '{$vm->name}' no longer exists. It was deleted outside IntelliconOps.";
            DB::transaction(function () use ($job, $vm, $message, $result) {
                if (in_array($job->status, [JobStatus::Queued, JobStatus::Running], true)) {
                    $job->update([
                        'status' => JobStatus::Failed,
                        'error' => $message,
                        'provider_error_code' => 'ExternalResourceDeleted',
                        'provider_error' => ['provider' => 'azure', 'code' => 'ExternalResourceDeleted', 'message' => $message, 'details' => $result],
                        'finished_at' => now(),
                    ]);
                }
                if ($job->workflowRun) {
                    $job->workflowRun->steps->where('status', 'running')->each(fn ($step) => $step->fail($message));
                    $job->workflowRun->steps->where('status', 'pending')->each(fn ($step) => $step->skip('Azure VM was deleted before this step ran.'));
                    $job->workflowRun->finish('failed');
                }
                $vm->update([
                    'status' => 'deleted',
                    'private_ip' => null,
                    'public_ip' => null,
                    'observed_state' => ['status' => 'deleted', 'reason' => 'Deleted outside IntelliconOps'],
                    'drift_status' => 'drifted',
                    'last_synced_at' => now(),
                    'last_discovered_at' => now(),
                ]);
                $job->resources()->where('resource_type', 'virtual_machine')->update(['status' => 'deleted']);
                $job->events()->create([
                    'level' => 'error',
                    'phase' => 'reconcile',
                    'message' => $message,
                    'progress' => 100,
                    'context' => ['provider_result' => $result],
                    'created_at' => now(),
                ]);
                Audit::record('vm.external_deletion_reconciled', $vm, null, ['job_id' => $job->id]);
            });

            return back()->with('warning', $message.' The local job and VM state have been reconciled.');
        }

        if (($result['ok'] ?? false) === true) {
            $observed = $result['observed_state'] ?? [];
            $vm->update([
                'status' => $observed['status'] ?? $vm->status,
                'private_ip' => $observed['private_ip'] ?? $vm->private_ip,
                'public_ip' => $observed['public_ip'] ?? $vm->public_ip,
                'observed_state' => $observed,
                'drift_status' => $result['drift_status'] ?? 'unknown',
                'last_synced_at' => now(),
                'last_discovered_at' => now(),
            ]);
            $job->events()->create([
                'phase' => 'reconcile',
                'message' => 'Azure confirmed that the VM still exists; local observed state was refreshed.',
                'progress' => 100,
                'created_at' => now(),
            ]);
            Audit::record('vm.reconciled', $vm, null, ['job_id' => $job->id, 'drift_status' => $vm->drift_status]);

            return back()->with('success', 'Azure state reconciled successfully.');
        }

        return back()->with('error', $error ?: 'Azure reconciliation returned an unknown result.');
    }

    public function approve(
        Request $request,
        ProvisioningJob $job,
        IacDeploymentManager $iacManager,
        AutomationWorkflowRunner $automationWorkflows,
        AutomationWorkflowApprovalService $workflowApprovals,
    ) {
        $job->load(['virtualMachine.group.members', 'automationStepRun']);
        abort_unless($job->status === JobStatus::PendingApproval, 409);
        $group = $job->virtualMachine->group;
        abort_unless(
            $request->user()->hasPermission('jobs.approve') || $group->roleFor($request->user()) === GroupRole::Owner->value,
            403
        );
        $release = app(BlueprintExecutionReleaseService::class);
        $governed = $release->governed($job);
        $data = $request->validate(['comment' => ['nullable', 'string', 'max:2000']]);
        if (! $governed) {
            $release->verifyReleased($job);
        }
        if ($governed) {
            $this->authorize('view', $job->virtualMachine);
            abort_unless($request->user()->hasPermission('jobs.approve'), 403);
            abort_if((int) $job->requested_by === (int) $request->user()->id || (int) $job->executionDecision?->actor_id === (int) $request->user()->id, 403, 'An independent approver is required.');
        }
        if ($job->automationStepRun) {
            $run = $workflowApprovals->approve($job->automationStepRun, $request->user(), $data['comment'] ?? null);

            return redirect()
                ->route('workflows.runs.show', $run)
                ->with('success', $governed ? 'Workflow step approved and awaiting independent operator release.' : 'Workflow step approved and execution resumed.');
        }

        $iacStep = $job->workflowRun?->steps()->where('step_type', 'opentofu')
            ->where('status', 'waiting_approval')->first();
        if ($iacStep) {
            abort_if($governed && ! $request->user()->hasPermission('iac.apply'), 403);
            $deployment = $iacStep->iacDeployment()->firstOrFail();
            $plan = $deployment->runs()->where('operation', 'plan')->where('approval_status', 'awaiting_approval')
                ->latest('created_at')->firstOrFail();
            $outcome = $iacManager->approve($deployment, $plan, $request->user(), comment: $data['comment'] ?? null);
            abort_if(! $outcome['ok'], 409, $outcome['message'] ?? 'The OpenTofu plan cannot be approved.');
            $job->update([
                'status' => JobStatus::Running,
                'approved_by' => $request->user()->id,
                'approved_at' => now(),
            ]);
            $job->workflowRun->update(['status' => 'applying']);
            $job->events()->create([
                'phase' => 'iac_approval',
                'message' => "OpenTofu plan approved by {$request->user()->name}; the exact saved plan is queued for apply.",
                'progress' => 40,
                'context' => ['deployment_id' => $deployment->id, 'plan_id' => $plan->id],
                'created_at' => now(),
            ]);
            Audit::record('blueprint.iac_plan_approved', $job, null, [
                'deployment_id' => $deployment->id,
                'plan_id' => $plan->id,
                'comment' => $data['comment'] ?? null,
            ]);

            return back()->with('success', 'OpenTofu plan approved. The exact saved plan has been queued for apply.');
        }

        if ($governed) {
            DB::transaction(function () use ($job, $request, $data) {
                $locked = ProvisioningJob::query()->lockForUpdate()->findOrFail($job->id);
                abort_unless($locked->status === JobStatus::PendingApproval, 409);
                $locked->update(['status' => JobStatus::PendingRelease, 'approved_by' => $request->user()->id, 'approved_at' => now()]);
                app(BlueprintExecutionReleaseService::class)->recordOperationalDecision($locked, $request->user(), 'approved', $data['comment'] ?? null);
                $locked->events()->create(['phase' => 'approval', 'message' => 'Operational request approved by '.$request->user()->name.'. Awaiting operator release.', 'progress' => 10, 'context' => ['comment' => $data['comment'] ?? null], 'created_at' => now()]);
                Audit::record('job.approved', $locked, null, ['comment' => $data['comment'] ?? null]);
            });

            return back()->with('success', 'Build approved and awaiting operator release.');
        }

        $job->update([
            'status' => JobStatus::Queued,
            'approved_by' => $request->user()->id,
            'approved_at' => now(),
        ]);
        $job->events()->create([
            'phase' => 'approval',
            'message' => "Approved by {$request->user()->name}.",
            'progress' => 10,
            'created_at' => now(),
        ]);
        Audit::record('job.approved', $job);
        if (! $automationWorkflows->advanceForJob($job->id)) {
            ProvisionVirtualMachine::dispatch($job->id);
        }

        return back()->with('success', 'Build approved and queued.');
    }

    public function reject(
        Request $request,
        ProvisioningJob $job,
        IacDeploymentManager $iacManager,
        AutomationWorkflowRunner $automationWorkflows,
        AutomationWorkflowApprovalService $workflowApprovals,
    ) {
        $job->load(['virtualMachine.group.members', 'automationStepRun']);
        abort_unless($job->status === JobStatus::PendingApproval, 409);
        $group = $job->virtualMachine->group;
        $governed = app(BlueprintExecutionReleaseService::class)->governed($job);
        if ($governed) {
            abort_unless(app(BlueprintExecutionReleaseService::class)->canOperationalDecide($job, $request->user(), 'jobs.reject'), 403, 'An independent approver is required.');
        } else {
            abort_unless($request->user()->hasPermission('jobs.approve') || $group->roleFor($request->user()) === GroupRole::Owner->value, 403);
        }
        $data = $request->validate(['reason' => [$governed ? 'nullable' : 'required', 'string', 'max:1000']]);
        $data['reason'] = filled($data['reason'] ?? null) ? $data['reason'] : 'Declined by '.$request->user()->name.'.';
        if ($job->automationStepRun) {
            $run = $workflowApprovals->reject($job->automationStepRun, $request->user(), $data['reason']);

            return redirect()
                ->route('workflows.runs.show', $run)
                ->with('success', 'Workflow step rejected and the Workflow stopped.');
        }
        $iacStep = $job->workflowRun?->steps()->where('step_type', 'opentofu')
            ->where('status', 'waiting_approval')->first();
        if ($iacStep) {
            $deployment = $iacStep->iacDeployment()->firstOrFail();
            $plan = $deployment->runs()->where('operation', 'plan')->where('approval_status', 'awaiting_approval')
                ->latest('created_at')->firstOrFail();
            $outcome = $iacManager->reject($deployment, $plan, $request->user(), $data['reason']);
            abort_if(! $outcome['ok'], 409, $outcome['message'] ?? 'The OpenTofu plan cannot be rejected.');
            $automationWorkflows->advanceForJob($job->id);

            return back()->with('success', 'OpenTofu plan rejected. No infrastructure changes were made.');
        }
        DB::transaction(function () use ($job, $request, $data, $governed) {
        $job = ProvisioningJob::query()->lockForUpdate()->findOrFail($job->id);
        abort_unless($job->status === JobStatus::PendingApproval, 409);
        $job->update([
            'status' => JobStatus::Rejected,
            'approved_by' => $request->user()->id,
            'finished_at' => now(),
            'error' => $data['reason'],
        ]);
        if (! $governed || $job->action === 'create') {
            $job->virtualMachine->update(['status' => 'rejected']);
        }
        app(BlueprintExecutionReleaseService::class)->recordOperationalDecision($job, $request->user(), 'declined', $data['reason']);
        $job->events()->create([
            'level' => 'warning',
            'phase' => 'approval',
            'message' => "Rejected: {$data['reason']}",
            'progress' => 100,
            'created_at' => now(),
        ]);
        Audit::record('job.rejected', $job, null, $data);
        });
        $automationWorkflows->advanceForJob($job->id);

        return back()->with('success', 'Build request rejected.');
    }

    public function retry(Request $request, ProvisioningJob $job, BuildPreflight $preflight, IdempotencyService $idempotency)
    {
        abort_if(app(BlueprintExecutionReleaseService::class)->governed($job), 409, 'Submit a new governed request for retry.');
        $job->load('virtualMachine.cloudAccount', 'virtualMachine.group.members', 'requestSnapshot');
        abort_unless($job->status === JobStatus::Failed, 409, 'Only failed jobs can be retried.');
        abort_if($job->virtualMachine->status === 'deleted', 409, 'A VM deleted outside IntelliconOps cannot be retried from its previous workflow. Submit a new build request instead.');

        $group = $job->virtualMachine->group;
        abort_unless(
            $request->user()->hasPermission('jobs.approve') || $group->roleFor($request->user()) === GroupRole::Owner->value,
            403
        );
        abort_if(! $job->virtualMachine->cloudAccount->enabled, 409, 'The cloud account is disabled.');
        abort_if(
            $job->virtualMachine->provider === 'azure' && blank($job->virtualMachine->network['subnet_id'] ?? null),
            422,
            'Azure retries require a subnet resource ID.'
        );
        $vm = $job->virtualMachine;
        $preflight->ensurePasses($group, [
            'size' => $vm->size,
            'image' => $vm->image,
            'subnet_id' => $vm->network['subnet_id'] ?? null,
            'public_ip' => (bool) ($vm->network['public_ip'] ?? false),
            'workflow_definition' => $job->requestSnapshot?->workflow_definition,
        ]);

        // Idempotency: prevent concurrent retries for the same failed job.
        $inFlight = $idempotency->findInFlight($vm->id, $job->action);
        if ($inFlight && $inFlight->id !== $job->id) {
            return redirect()->route('jobs.show', $inFlight)->with('info', 'A retry for this VM is already in progress.');
        }

        $job->update([
            'status' => JobStatus::Queued,
            'error' => null,
            'provider_error_code' => null,
            'provider_request_id' => null,
            'provider_correlation_id' => null,
            'provider_error' => null,
            'started_at' => null,
            'finished_at' => null,
            'idempotency_key' => null,  // Reset so the worker creates a fresh VM, doesn't return cached result
        ]);
        $job->virtualMachine->update(['status' => 'requested']);
        $job->events()->create([
            'phase' => 'retry',
            'message' => "Retry queued by {$request->user()->name}.",
            'progress' => 5,
            'created_at' => now(),
        ]);
        Audit::record('job.retried', $job);
        ProvisionVirtualMachine::dispatch($job->id);

        $providerLabel = match ($job->virtualMachine->provider) {
            'aws' => 'AWS',
            'azure' => 'Azure',
            default => 'Cloud',
        };

        return back()->with('success', "{$providerLabel} build retry queued.");
    }

    public function resume(Request $request, ProvisioningJob $job)
    {
        abort_if(app(BlueprintExecutionReleaseService::class)->governed($job), 409, 'A new execution release is required to resume a governed job.');
        $job->load(['virtualMachine.group.members', 'workflowRun']);
        abort_unless($job->status === JobStatus::Failed, 409, 'Only failed jobs can be resumed.');
        abort_if($job->virtualMachine->status === 'deleted', 409, 'A workflow cannot resume after its Azure VM has been deleted. Submit a new build request instead.');
        abort_unless($job->workflowRun, 409, 'No workflow run found for this job.');

        $group = $job->virtualMachine->group;
        abort_unless(
            $request->user()->hasPermission('jobs.approve') || $group->roleFor($request->user()) === GroupRole::Owner->value,
            403
        );

        $failedStep = $job->workflowRun->steps()->where('status', 'failed')->first();
        if (! $failedStep) {
            return back()->with('error', 'No failed workflow step to resume from.');
        }

        // Reset job for re-dispatch
        $job->update([
            'status' => JobStatus::Queued,
            'error' => null,
            'provider_error_code' => null,
            'provider_request_id' => null,
            'provider_correlation_id' => null,
            'provider_error' => null,
            'started_at' => null,
            'finished_at' => null,
        ]);
        $job->virtualMachine->update(['status' => 'requested']);

        // Resume will happen inside CloudWorker::execute when it sees a failed workflow run
        $job->events()->create([
            'phase' => 'resume',
            'message' => "Workflow resume requested by {$request->user()->name} — resuming '{$failedStep->name}'.",
            'progress' => 5,
            'created_at' => now(),
        ]);
        Audit::record('job.resumed', $job, null, ['resuming_step' => $failedStep->name]);
        ProvisionVirtualMachine::dispatch($job->id);

        return back()->with('success', "Workflow resumed from '{$failedStep->name}'.");
    }

    public function updateParameters(Request $request, ProvisioningJob $job, VmSizeCatalog $sizeCatalog)
    {
        abort_if(app(BlueprintExecutionReleaseService::class)->governed($job), 409, 'Governed request parameters are frozen. Submit a new request.');
        $job->load('virtualMachine.group.members');
        abort_unless($job->status === JobStatus::Failed && $job->action === 'create', 409, 'Only failed build jobs can be amended.');

        $group = $job->virtualMachine->group;
        abort_unless(
            $request->user()->hasPermission('jobs.approve') || $group->roleFor($request->user()) === GroupRole::Owner->value,
            403
        );

        $data = $request->validate([
            'size' => ['required', 'string', 'max:100'],
            'image' => ['required', 'string', 'max:255', 'regex:/^[^:]+:[^:]+:[^:]+:[^:]+$/'],
            'os_disk_gb' => ['required', 'integer', 'min:30', 'max:2048'],
            'subnet_id' => [
                Rule::requiredIf($job->virtualMachine->provider === 'azure'),
                'nullable',
                'string',
                'max:1000',
                'regex:#^/subscriptions/[^/]+/resourceGroups/[^/]+/providers/Microsoft\\.Network/virtualNetworks/[^/]+/subnets/[^/]+$#i',
            ],
            'public_ip' => ['nullable', 'boolean'],
            'run_ansible' => ['nullable', 'boolean'],
        ]);

        $vm = $job->virtualMachine;
        try {
            $availableSizes = $sizeCatalog->availableNames($vm->cloudAccount, $vm->region);
        } catch (RuntimeException $exception) {
            report($exception);
            throw ValidationException::withMessages([
                'size' => 'Azure VM size availability could not be verified. Please try again shortly.',
            ]);
        }
        if (! in_array($data['size'], $availableSizes, true)) {
            throw ValidationException::withMessages([
                'size' => "{$data['size']} is not available for this cloud account in {$vm->region}.",
            ]);
        }
        $before = [
            'virtual_machine' => $vm->only(['size', 'image', 'os_disk_gb', 'network', 'metadata']),
            'request' => $job->request,
        ];

        DB::transaction(function () use ($job, $request, $data, $vm) {
            $vm->update([
                'size' => $data['size'],
                'image' => $data['image'],
                'os_disk_gb' => $data['os_disk_gb'],
                'network' => [
                    'subnet_id' => $data['subnet_id'] ?? null,
                    'public_ip' => $request->boolean('public_ip'),
                ],
                'metadata' => ['run_ansible' => $request->boolean('run_ansible')],
            ]);

            $job->update([
                'request' => $vm->fresh()->only([
                    'name', 'region', 'resource_group_name', 'size', 'image', 'os_disk_gb', 'network', 'metadata',
                ]),
            ]);
            $job->events()->create([
                'phase' => 'parameters',
                'message' => "Build parameters amended by {$request->user()->name}.",
                'progress' => 100,
                'created_at' => now(),
            ]);
        });

        $vm->refresh();
        $job->refresh();
        Audit::record('job.parameters_updated', $job, $before, [
            'virtual_machine' => $vm->only(['size', 'image', 'os_disk_gb', 'network', 'metadata']),
            'request' => $job->request,
        ]);

        return back()->with('success', 'Build parameters saved. Review them, then retry when ready.');
    }

    public function compensate(Request $request, ProvisioningJob $job, IdempotencyService $idempotency)
    {
        $job->load('virtualMachine.cloudAccount', 'virtualMachine.group.members', 'resources');
        abort_unless($job->status === JobStatus::Failed && $job->action === 'create', 409, 'Only failed build jobs can be cleaned up.');

        $group = $job->virtualMachine->group;
        abort_unless(
            $request->user()->hasPermission('jobs.approve') || $group->roleFor($request->user()) === GroupRole::Owner->value,
            403
        );
        abort_if(! $job->virtualMachine->cloudAccount->enabled, 409, 'The cloud account is disabled.');

        $compensateResources = $job->resources
            ->filter(fn ($r) => $r->created_by_job)
            ->map(fn ($r) => [
                'provider' => $r->provider,
                'resource_type' => $r->resource_type,
                'name' => $r->name,
                'resource_id' => $r->resource_id,
                'phase' => $r->phase,
                'status' => $r->status,
                'created_by_job' => true,
                'metadata' => $r->metadata ?? [],
            ])
            ->values()
            ->toArray();

        if (empty($compensateResources)) {
            return back()->with('warning', 'No resources were created by this job. Nothing to clean up.');
        }

        $vm = $job->virtualMachine;

        // Idempotency: prevent duplicate compensation jobs for the same failed build.
        $inFlight = ProvisioningJob::query()
            ->where('virtual_machine_id', $vm->id)
            ->where('action', 'compensate')
            ->whereNotIn('status', IdempotencyService::TERMINAL_STATUSES)
            ->first();

        if ($inFlight) {
            return redirect()->route('jobs.show', $inFlight)->with('info', 'A cleanup job for this build is already in progress.');
        }

        $requestFingerprint = [
            'original_job_id' => $job->id,
            'compensate_resources' => $compensateResources,
        ];

        [$compensateJob, $wasCreated] = $idempotency->firstOrCreate([
            'virtual_machine_id' => $vm->id,
            'requested_by' => $request->user()->id,
            'action' => 'compensate',
            'status' => JobStatus::Queued,
            'request' => ['compensate_resources' => $compensateResources],
        ], $requestFingerprint);

        if (! $wasCreated) {
            return redirect()->route('jobs.show', $compensateJob)->with('info', 'An equivalent cleanup job already exists.');
        }

        $compensateJob->events()->create([
            'phase' => 'compensate',
            'message' => "Cleanup queued by {$request->user()->name} to delete ".count($compensateResources).' resources.',
            'progress' => 5,
            'created_at' => now(),
        ]);
        Audit::record('job.compensate_queued', $compensateJob, null, [
            'original_job_id' => $job->id,
            'resource_count' => count($compensateResources),
        ]);
        ProvisionVirtualMachine::dispatch($compensateJob->id);

        return back()->with('success', 'Cleanup job queued. It will delete '.count($compensateResources).' partially created resources.');
    }

    private function authorizeJobOperation(Request $request, ProvisioningJob $job): void
    {
        $group = $job->virtualMachine->group;
        abort_unless(
            $request->user()->hasPermission('jobs.approve') || $group->roleFor($request->user()) === GroupRole::Owner->value,
            403
        );
    }
}
