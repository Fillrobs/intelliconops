@extends('layouts.app')
@section('title', 'Workflow Run #'.$run->id)
@section('content')
@php
    $statusColour = fn (?string $status) => match ($status) {
        'succeeded', 'passed' => 'success',
        'failed', 'cancelled' => 'danger',
        'running' => 'primary',
        'waiting_approval', 'waiting_release', 'retry_wait' => 'warning',
        'queued', 'ready' => 'info',
        'skipped', 'not_applicable' => 'secondary',
        default => 'secondary',
    };
    $completedSteps = $run->stepRuns->whereIn('status', ['succeeded', 'skipped'])->count();
    $skippedSteps = $run->stepRuns->where('status', 'skipped')->count();
    $finalStep = $run->stepRuns->last();
@endphp

<div class="d-flex flex-wrap justify-content-between align-items-start gap-3 mb-4">
    <div>
        <a href="{{ route('workflows.show', $run->workflow) }}" class="small text-decoration-none"><i class="bi bi-arrow-left"></i> {{ $run->workflow->label }}</a>
        <div class="eyebrow mt-2">WORKFLOW RUN</div>
        <h1 class="page-title mb-1">Run #{{ $run->id }}</h1>
        <div class="d-flex flex-wrap align-items-center gap-2">
            <span class="badge text-bg-{{ $statusColour($run->status) }} fs-6">{{ str($run->status)->replace('_', ' ')->title() }}</span>
            <span class="text-secondary">
                {{ $completedSteps }} of {{ $run->stepRuns->count() }} steps completed
                @if($skippedSteps) · {{ $skippedSteps }} skipped @endif
            </span>
            @if($isActive)<span class="small text-secondary" id="poll-indicator"><span class="spinner-grow spinner-grow-sm text-primary me-1"></span>Live updates</span>@endif
        </div>
    </div>
    <div class="d-flex gap-2">
        @if($canCancel)
            <form method="post" action="{{ route('workflows.runs.cancel', $run) }}">
                @csrf
                <input type="hidden" name="reason" value="Cancelled from the Workflow run timeline.">
                <button class="btn btn-outline-danger" type="submit" onclick="return confirm('Cancel this Workflow run and its active Blueprint job?')"><i class="bi bi-stop-circle me-1"></i>Cancel run</button>
            </form>
        @endif
        <a href="{{ route('virtual-machines.show', $run->virtualMachine) }}" class="btn btn-outline-secondary"><i class="bi bi-server me-1"></i>{{ $run->virtualMachine->name }}</a>
        <a href="{{ route('workflows.show', $run->workflow) }}#start-workflow" class="btn btn-outline-primary"><i class="bi bi-arrow-repeat me-1"></i>New run</a>
    </div>
</div>

@if($run->error)
    <div class="alert alert-danger"><div class="fw-semibold">Workflow failed</div><div>{{ $run->error }}</div></div>
@endif

@if($targetProvisioningJobs->isNotEmpty())
    <div class="card panel-card mb-4">
        <div class="card-header d-flex justify-content-between align-items-center">
            <strong>Governed target provisioning</strong>
            <span class="small text-secondary">{{ $targetProvisioningJobs->count() }} immutable request{{ $targetProvisioningJobs->count() === 1 ? '' : 's' }}</span>
        </div>
        <div class="list-group list-group-flush">
            @foreach($targetProvisioningJobs as $targetJob)
                <div class="list-group-item d-flex flex-wrap justify-content-between align-items-center gap-2">
                    <div>
                        <div class="fw-semibold">{{ $targetJob->virtualMachine?->name ?? 'Target node' }}</div>
                        <div class="small text-secondary">
                            Blueprint {{ $targetJob->requestSnapshot?->blueprintVersion?->blueprint?->label ?? 'Unavailable' }}
                            v{{ $targetJob->requestSnapshot?->blueprint_version ?? '—' }}
                            · {{ $targetJob->request['automation_target_role'] ?? 'target' }}
                        </div>
                    </div>
                    <div class="d-flex align-items-center gap-2">
                        <span class="badge text-bg-{{ $statusColour($targetJob->status?->value) }}">{{ str($targetJob->status?->value)->replace('_', ' ')->title() }}</span>
                        <a href="{{ route('jobs.show', ['job' => $targetJob, 'workflow_run' => $run->id]) }}" class="btn btn-sm btn-outline-primary">
                            Job #{{ $targetJob->id }} <i class="bi bi-box-arrow-up-right ms-1"></i>
                        </a>
                    </div>
                </div>
            @endforeach
        </div>
    </div>
@endif

@if($retryableStep)
    <div class="alert alert-warning border-warning">
        <div class="fw-semibold"><i class="bi bi-arrow-clockwise me-1"></i>Operator retry available for step {{ $retryableStep->sequence + 1 }}</div>
        <div class="small mb-2">The next attempt will reuse the published Workflow version, resolved inputs, target, Blueprint checksum, and previous approval decision. Attempt {{ $retryableStep->attempt_count + 1 }} of {{ $retryableStep->versionStep->retry_policy['max_attempts'] }} will receive a new immutable job snapshot.</div>
        <form method="post" action="{{ route('workflows.runs.steps.retry', [$run, $retryableStep]) }}" class="d-flex flex-wrap gap-2">
            @csrf
            <label for="retry_reason" class="visually-hidden">Retry reason</label>
            <input class="form-control flex-grow-1" style="min-width:240px" id="retry_reason" name="reason" maxlength="1000" required placeholder="Reason for retry">
            <button type="submit" class="btn btn-warning" data-processing-label="Queueing…"><i class="bi bi-arrow-clockwise me-1"></i>Retry step</button>
        </form>
    </div>
@endif

@if($pendingApproval)
    @php
        $governedApproval = $pendingApproval->provisioningJob?->requestSnapshot?->blueprint_version_id !== null;
    @endphp
    <div class="alert alert-warning border-warning">
        <div class="d-flex flex-wrap justify-content-between align-items-start gap-3">
            <div>
                <div class="fw-semibold"><i class="bi bi-person-check-fill me-1"></i>Approval required for step {{ $pendingApproval->sequence + 1 }}</div>
                <div>{{ $pendingApproval->versionStep->name }} is paused before execution. Review its resolved inputs, pinned Blueprint, and immutable request evidence below.</div>
                <div class="small mt-1">Requested by {{ $run->starter?->name ?? 'Unknown user' }} for {{ $run->virtualMachine->name }}.</div>
            </div>
        @unless($canDecideApproval || $canRejectApproval)
                <span class="badge text-bg-warning">An authorized approver has been notified</span>
            @endunless
        </div>
        @if($canDecideApproval || $canRejectApproval)
            <div class="row g-3 mt-1">
                @if($canDecideApproval)
                <div class="col-lg-auto">
                    <form method="post" action="{{ route('workflows.runs.steps.approve', [$run, $pendingApproval]) }}">
                        @csrf
                        @if($governedApproval)<label class="visually-hidden" for="workflow_approval_comment">Approval comment (optional)</label><input class="form-control mb-2" id="workflow_approval_comment" name="comment" maxlength="2000" placeholder="Comment (optional)">@endif
                        <button type="submit" class="btn btn-success" data-processing-label="Approving…"><i class="bi bi-check-lg me-1"></i>{{ $governedApproval ? 'Approve request' : 'Approve and resume' }}</button>
                    </form>
                </div>
                @endif
                @if($canRejectApproval)
                <div class="col-lg">
                    <form method="post" action="{{ route('workflows.runs.steps.reject', [$run, $pendingApproval]) }}" class="d-flex flex-wrap gap-2">
                        @csrf
                        <label for="approval_rejection_reason" class="visually-hidden">Rejection reason</label>
                        <input class="form-control flex-grow-1" style="min-width:240px" id="approval_rejection_reason" name="reason" maxlength="1000" @required(!$governedApproval) placeholder="{{ $governedApproval ? 'Comment (optional)' : 'Reason for rejection' }}">
                        <button type="submit" class="btn btn-outline-danger" data-processing-label="Rejecting…" onclick="return confirm('Reject this Workflow step and stop the run?')"><i class="bi bi-x-lg me-1"></i>Reject and stop</button>
                    </form>
                </div>
                @endif
            </div>
        @endif
    </div>
@endif

@if($run->status === 'succeeded' && $finalStep?->outputs)
    <div class="alert alert-success d-flex flex-wrap justify-content-between align-items-center gap-3">
        <div><div class="fw-semibold"><i class="bi bi-patch-check-fill me-1"></i>Workflow completed and output contracts passed</div><div class="small">Every executed Blueprint job succeeded and each declared output was verified.</div></div>
        <div class="d-flex flex-wrap gap-2">
            @if(array_key_exists('http_status', $finalStep->outputs))<span class="badge text-bg-light border fs-6">HTTP {{ $finalStep->outputs['http_status'] }}</span>@endif
            @if(($finalStep->outputs['content_confirmed'] ?? false) === true)<span class="badge text-bg-light border fs-6">Hello World confirmed</span>@endif
            @if(Str::startsWith($finalStep->outputs['url'] ?? '', ['http://', 'https://']))<a href="{{ $finalStep->outputs['url'] }}" target="_blank" rel="noopener noreferrer" class="btn btn-sm btn-success">Open verified URL <i class="bi bi-box-arrow-up-right ms-1"></i></a>@endif
        </div>
    </div>
@endif

<div class="row g-3 mb-4">
    <div class="col-md-6 col-xl-3"><div class="card panel-card h-100"><div class="card-body"><div class="small text-secondary">Workflow</div><div class="fw-semibold">{{ $run->workflow->label }}</div><div class="small">Version {{ $run->version->version }}</div></div></div></div>
    <div class="col-md-6 col-xl-3"><div class="card panel-card h-100"><div class="card-body"><div class="small text-secondary">Target</div><div class="fw-semibold">{{ $run->virtualMachine->name }}</div><div class="small">{{ strtoupper($run->virtualMachine->provider) }} · {{ $run->virtualMachine->private_ip ?: $run->virtualMachine->public_ip }}</div></div></div></div>
    <div class="col-md-6 col-xl-3"><div class="card panel-card h-100"><div class="card-body"><div class="small text-secondary">Started by</div><div class="fw-semibold">{{ $run->starter?->name ?? 'Unknown user' }}</div><div class="small">{{ ($run->started_at ?? $run->created_at)->format('j M Y, H:i:s') }}</div></div></div></div>
    <div class="col-md-6 col-xl-3"><div class="card panel-card h-100"><div class="card-body"><div class="small text-secondary">Completed</div><div class="fw-semibold">{{ $run->completed_at?->format('j M Y, H:i:s') ?? 'In progress' }}</div><div class="small">Run ID {{ $run->id }}</div></div></div></div>
</div>

<div class="card panel-card mb-4">
    <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
        <div><h2 class="h5 mb-0">Execution timeline</h2><p class="small text-secondary mb-0">Resolved inputs, immutable request evidence, job output, and verification for every Blueprint.</p></div>
        <span class="small text-secondary">{{ $completedSteps }}/{{ $run->stepRuns->count() }} complete</span>
    </div>
    <div class="card-body">
        <div class="progress mb-4" role="progressbar" aria-label="Workflow progress" aria-valuenow="{{ $completedSteps }}" aria-valuemin="0" aria-valuemax="{{ $run->stepRuns->count() }}" style="height:8px">
            <div class="progress-bar bg-{{ $run->status === 'failed' ? 'danger' : 'success' }}" style="width: {{ $run->stepRuns->count() ? ($completedSteps / $run->stepRuns->count()) * 100 : 0 }}%"></div>
        </div>

        <div class="d-flex flex-column gap-3">
        @foreach($run->stepRuns as $stepRun)
            @php
                $definition = $stepRun->versionStep;
                $blueprintVersion = $definition->blueprintVersion;
                $blueprint = $blueprintVersion->blueprint;
                $duration = $stepRun->started_at && $stepRun->completed_at ? $stepRun->started_at->diffInSeconds($stepRun->completed_at) : null;
                $isChild = $stepRun->parent_step_run_id !== null;
            @endphp
            <article class="border rounded p-3 border-{{ $statusColour($stepRun->status) }}">
                <div class="d-flex flex-wrap justify-content-between align-items-start gap-3">
                    <div class="d-flex gap-3">
                        <span class="badge rounded-pill text-bg-{{ $statusColour($stepRun->status) }} d-inline-flex align-items-center justify-content-center" style="width:32px;height:32px">{{ $stepRun->sequence + 1 }}</span>
                        <div>
                            <div class="d-flex flex-wrap align-items-center gap-2">
                                <h3 class="h6 mb-0">{{ $isChild ? 'Node '.($stepRun->sequence_in_fanout + 1).' · ' : '' }}{{ $definition->name }}</h3>
                                @if($stepRun->nodeVm)<span class="badge text-bg-dark"><i class="bi bi-hdd-network me-1"></i>{{ $stepRun->nodeVm->name }}</span>@endif
                                <span class="badge text-bg-{{ $statusColour($stepRun->status) }}">{{ str($stepRun->status)->replace('_', ' ')->title() }}</span>
                                @if($stepRun->verification_status)<span class="badge text-bg-{{ $statusColour($stepRun->verification_status) }}">Verification {{ $stepRun->verification_status }}</span>@endif
                                @if($stepRun->attempt_count)<span class="badge text-bg-light border">Attempt {{ $stepRun->attempt_count }}/{{ $definition->retry_policy['max_attempts'] ?? 1 }}</span>@endif
                            </div>
                            <div class="small mt-1">
                                <a href="{{ route('blueprints.show', $blueprint) }}">{{ $blueprint->label }} v{{ $blueprintVersion->version }}</a>
                                <span class="text-secondary">· <code>{{ $definition->step_key }}</code></span>
                            </div>
                        </div>
                    </div>
                    <div class="d-flex flex-wrap gap-2 align-items-center">
                        @if($duration !== null)<span class="small text-secondary">{{ number_format($duration, 1) }}s</span>@endif
                        @if($stepRun->provisioningJob)
                            <a href="{{ route('jobs.show', ['job' => $stepRun->provisioningJob, 'workflow_run' => $run->id]) }}" class="btn btn-sm {{ in_array($stepRun->status, ['waiting_approval', 'waiting_release'], true) ? 'btn-warning' : 'btn-outline-primary' }}">
                                {{ match($stepRun->status) { 'waiting_approval' => 'Review approval', 'waiting_release' => 'Operator release', default => 'View job' } }} #{{ $stepRun->provisioning_job_id }} <i class="bi bi-box-arrow-up-right ms-1"></i>
                            </a>
                        @endif
                    </div>
                </div>

                @if($definition->fan_out)
                    <div class="mt-3 p-3 rounded border bg-light">
                        <div class="small fw-semibold mb-2"><i class="bi bi-diagram-3 me-1"></i>Fan-out across {{ $stepRun->childStepRuns->count() }} node{{ $stepRun->childStepRuns->count() === 1 ? '' : 's' }}</div>
                        <div class="d-flex flex-column gap-2">
                        @foreach($stepRun->childStepRuns as $child)
                            <div class="d-flex flex-wrap justify-content-between align-items-center gap-2">
                                <div class="d-flex flex-wrap align-items-center gap-2">
                                    <span class="badge rounded-pill text-bg-secondary">{{ $child->sequence_in_fanout + 1 }}</span>
                                    <span class="fw-semibold">{{ $child->nodeVm?->name ?? 'Node '.($child->sequence_in_fanout + 1) }}</span>
                                    @if($child->nodeVm?->private_ip || $child->nodeVm?->public_ip)<span class="small text-secondary">{{ $child->nodeVm->private_ip ?: $child->nodeVm->public_ip }}</span>@endif
                                </div>
                                <div class="d-flex flex-wrap align-items-center gap-2">
                                    <span class="badge text-bg-{{ $statusColour($child->status) }}">{{ str($child->status)->replace('_', ' ')->title() }}</span>
                                    @if($child->provisioningJob)
                                        <a class="small" href="{{ route('jobs.show', ['job' => $child->provisioningJob, 'workflow_run' => $run->id]) }}">Job #{{ $child->provisioning_job_id }} <i class="bi bi-box-arrow-up-right ms-1"></i></a>
                                    @endif
                                </div>
                            </div>
                        @endforeach
                        </div>
                    </div>
                @endif

                @if($stepRun->error)<div class="alert alert-danger small mt-3 mb-0"><strong>Error:</strong> {{ $stepRun->error }}</div>@endif
                @if($stepRun->status === 'retry_wait')
                    <div class="alert alert-warning small mt-3 mb-0"><strong>Retry scheduled:</strong> the next immutable attempt is due {{ $stepRun->next_attempt_at?->diffForHumans() }}.</div>
                @endif

                @if($definition->condition)
                    <div class="mt-3 p-3 rounded border {{ ($stepRun->condition_result['result'] ?? null) === false ? 'bg-secondary-subtle' : 'bg-light' }}">
                        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
                            <div class="small fw-semibold"><i class="bi bi-signpost-split me-1"></i>Step condition</div>
                            @if($stepRun->condition_result !== null)
                                <span class="badge text-bg-{{ $stepRun->condition_result['result'] ? 'success' : 'secondary' }}">Condition evaluated {{ $stepRun->condition_result['result'] ? 'true' : 'false' }}</span>
                            @else
                                <span class="badge text-bg-light border">Not evaluated</span>
                            @endif
                        </div>
                        <div class="row g-2 small">
                            <div class="col-lg-5"><span class="text-secondary">Source</span><br><code class="text-wrap">{{ $definition->condition['source'] }}</code></div>
                            <div class="col-lg-2"><span class="text-secondary">Operator</span><br>{{ str($definition->condition['operator'])->replace('_', ' ') }}</div>
                            <div class="col-lg-2"><span class="text-secondary">Expected</span><br><code>{{ json_encode($definition->condition['value'], JSON_UNESCAPED_SLASHES) }}</code></div>
                            <div class="col-lg-3"><span class="text-secondary">Actual</span><br><code>{{ $stepRun->condition_result !== null ? json_encode($stepRun->condition_result['actual'], JSON_UNESCAPED_SLASHES) : 'Pending' }}</code></div>
                        </div>
                        @if($stepRun->status === 'skipped')<div class="small mt-2"><i class="bi bi-skip-forward me-1"></i>No Blueprint Job was created because the condition was false.</div>@endif
                    </div>
                @endif

                <div class="row g-3 mt-1">
                    <div class="col-lg-4">
                        <div class="small fw-semibold mb-1">Resolved inputs</div>
                        @if($stepRun->status === 'skipped')
                            <div class="small text-secondary">Not resolved because this step was skipped.</div>
                        @elseif($stepRun->resolved_inputs !== null)
                            <pre class="bg-light border rounded p-2 small mb-0 text-wrap">{{ json_encode($stepRun->resolved_inputs, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) }}</pre>
                        @else
                            <div class="small text-secondary">Waiting for predecessor outputs.</div>
                        @endif
                    </div>
                    <div class="col-lg-4">
                        <div class="small fw-semibold mb-1">Structured outputs</div>
                        @if($stepRun->status === 'skipped')
                            <div class="small text-secondary">No outputs. The condition prevented execution.</div>
                        @elseif($stepRun->outputs !== null)
                            <pre class="bg-light border rounded p-2 small mb-0 text-wrap">{{ json_encode($stepRun->outputs, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) }}</pre>
                        @else
                            <div class="small text-secondary">No outputs recorded yet.</div>
                        @endif
                    </div>
                    <div class="col-lg-4">
                        <div class="small fw-semibold mb-1">Execution evidence</div>
                        <dl class="small mb-0">
                            <dt>Blueprint version</dt><dd>{{ $blueprintVersion->version }} (ID {{ $blueprintVersion->id }})</dd>
                            <dt>Request snapshot</dt><dd>{{ $stepRun->request_snapshot_id ? '#'.$stepRun->request_snapshot_id : 'Not created yet' }}</dd>
                            @if($stepRun->requestSnapshot)<dt>Approval policy</dt><dd>{{ str($stepRun->requestSnapshot->approval_required)->replace('-', ' ')->title() }}</dd>@endif
                            @if($stepRun->provisioningJob?->approver)<dt>Decision by</dt><dd>{{ $stepRun->provisioningJob->approver->name }} at {{ $stepRun->provisioningJob->approved_at?->format('j M Y, H:i:s') ?? $stepRun->provisioningJob->finished_at?->format('j M Y, H:i:s') }}</dd>@endif
                        @if($stepRun->provisioningJob?->executionDecision)<dt>Operator decision</dt><dd>{{ ucfirst($stepRun->provisioningJob->executionDecision->decision) }} by {{ $stepRun->provisioningJob->executionDecision->actor_snapshot['name'] ?? 'Unknown' }}</dd>@endif
                            <dt>Verification</dt><dd>{{ $stepRun->verification_status ? ucfirst($stepRun->verification_status) : 'Pending' }}</dd>
                        </dl>
                        @if($stepRun->verification_results)
                            <pre class="bg-light border rounded p-2 small mb-0 text-wrap">{{ json_encode($stepRun->verification_results, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) }}</pre>
                        @endif
                    </div>
                </div>

                @if($stepRun->attempts->isNotEmpty())
                    <div class="mt-3 border-top pt-3">
                        <div class="small fw-semibold mb-2">Attempt history</div>
                        <div class="table-responsive">
                            <table class="table table-sm align-middle mb-0">
                                <thead><tr><th>Attempt</th><th>Status</th><th>Classification</th><th>Snapshot</th><th>Decision</th></tr></thead>
                                <tbody>
                                @foreach($stepRun->attempts as $attempt)
                                    <tr>
                                        <td>{{ $attempt->attempt }}</td>
                                        <td><span class="badge text-bg-{{ $statusColour($attempt->status) }}">{{ str($attempt->status)->replace('_', ' ')->title() }}</span></td>
                                        <td>{{ $attempt->failure_class ? str($attempt->failure_class)->replace('_', ' ')->title() : '—' }}</td>
                                        <td>
                                            @if($attempt->provisioningJob)<a href="{{ route('jobs.show', ['job' => $attempt->provisioningJob, 'workflow_run' => $run->id]) }}">Job #{{ $attempt->provisioning_job_id }}</a>@else Job removed @endif
                                            · {{ $attempt->request_snapshot_id ? 'Snapshot #'.$attempt->request_snapshot_id : 'No snapshot' }}
                                        </td>
                                        <td class="small">{{ $attempt->decision_reason ?: 'In progress' }}</td>
                                    </tr>
                                @endforeach
                                </tbody>
                            </table>
                        </div>
                    </div>
                @endif
            </article>
        @endforeach
        </div>
    </div>
</div>

<div class="row g-3">
    <div class="col-lg-6"><div class="card panel-card h-100"><div class="card-header"><h2 class="h5 mb-0">Workflow inputs</h2></div><div class="card-body"><pre class="bg-light border rounded p-3 mb-0 text-wrap">{{ json_encode($run->workflow_inputs ?? [], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) }}</pre></div></div></div>
    <div class="col-lg-6"><div class="card panel-card h-100"><div class="card-header"><h2 class="h5 mb-0">Definition identity</h2></div><div class="card-body"><dl class="detail-list mb-0"><dt>Workflow version ID</dt><dd>{{ $run->automation_workflow_version_id }}</dd><dt>Definition checksum</dt><dd><code class="text-break">{{ $run->context['definition_checksum'] ?? $run->version->definition_checksum }}</code></dd><dt>Created</dt><dd>{{ $run->created_at->format('j M Y, H:i:s') }}</dd><dt>Last update</dt><dd>{{ $run->updated_at->format('j M Y, H:i:s') }}</dd></dl></div></div></div>
</div>
@endsection

@if($isActive)
@push('scripts')
<script>
document.addEventListener('DOMContentLoaded', () => {
    const initialUpdatedAt = @json($run->updated_at?->toISOString());
    const statusUrl = @json(route('workflows.runs.status', $run));
    const poll = () => fetch(statusUrl, {headers: {'Accept': 'application/json'}, credentials: 'same-origin'})
        .then(response => response.ok ? response.json() : Promise.reject(new Error('Status request failed')))
        .then(payload => {
            if (payload.updated_at !== initialUpdatedAt || ['succeeded', 'failed', 'cancelled'].includes(payload.status)) {
                window.location.reload();
                return;
            }
            window.setTimeout(poll, 4000);
        })
        .catch(() => window.setTimeout(poll, 8000));
    window.setTimeout(poll, 4000);
});
</script>
@endpush
@endif
