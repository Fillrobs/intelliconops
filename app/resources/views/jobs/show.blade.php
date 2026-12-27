@extends('layouts.app')
@section('title', 'Job #'.$job->id)
@section('content')
<div class="d-flex justify-content-between align-items-start gap-3 mb-4"><div><a href="{{ route('jobs.index') }}" class="small text-decoration-none"><i class="bi bi-arrow-left"></i> Jobs</a><h1 class="page-title">Job #{{ $job->id }}</h1><p class="text-secondary mb-0"><span class="text-capitalize">{{ $job->action }}</span> · <a href="{{ route('virtual-machines.show',$job->virtualMachine) }}">{{ $job->virtualMachine->name }}</a></p></div><div class="d-flex flex-wrap justify-content-end align-items-center gap-2"><span class="status status-{{ $job->status->value }}">{{ str($job->status->value)->replace('_',' ') }}</span>@if($returnToWorkflow)<a href="{{ route('workflows.runs.show', $returnToWorkflow) }}" class="btn btn-sm btn-outline-secondary"><i class="bi bi-arrow-left me-1"></i>Return to Workflow Run #{{ $returnToWorkflow->id }}</a>@endif<a href="{{ route('jobs.show', $job) }}" class="btn btn-sm btn-outline-primary" title="Reload the latest job status and events"><i class="bi bi-arrow-clockwise me-1"></i>Refresh status</a></div></div>
@php
    $pendingIacStep = $job->workflowRun?->steps->first(fn ($step) => $step->step_type === 'opentofu' && $step->status === 'waiting_approval');
    $pendingIacDeployment = $pendingIacStep?->iacDeployment;
    $pendingIacPlan = $pendingIacDeployment?->runs->first(fn ($run) => $run->operation === 'plan' && $run->approval_status === 'awaiting_approval');
@endphp
@if($governed)
<div class="card panel-card mb-3"><div class="card-body">
    <h2 class="h6">Blueprint governance</h2>
    <p class="small mb-2">Approved Blueprint v{{ $job->requestSnapshot->blueprint_version }} · <code class="text-break">{{ $job->requestSnapshot->bundle_checksum }}</code></p>
    @if($job->executionDecision)
        <p class="mb-1">Operator decision: <strong>{{ ucfirst($job->executionDecision->decision) }}</strong> · {{ $job->executionDecision->actor_snapshot['name'] }}</p>
        @if($job->executionDecision->decision === 'released')<p class="small mb-1">Release expires {{ $job->executionDecision->effectiveExpiry()->format('d M Y H:i T') }}</p>@endif
        @if($job->executionDecision->comment)<p class="small mb-0">{{ $job->executionDecision->comment }}</p>@endif
    @elseif($job->status === App\Enums\JobStatus::PendingRelease)
        <p class="text-secondary small">Waiting for a separate authorised Blueprint operator.</p>
        @if($canRelease)
        <form method="post" class="mt-2">@csrf
            <label for="execution_comment" class="form-label">Comment (optional)</label>
            <textarea id="execution_comment" name="comment" class="form-control mb-3" rows="2" maxlength="2000"></textarea>
            <div class="d-flex gap-2">
                <button class="btn btn-success" formaction="{{ route('jobs.execution.decision', [$job, 'released']) }}">Approve execution</button>
                <button class="btn btn-outline-danger" formaction="{{ route('jobs.execution.decision', [$job, 'declined']) }}">Decline execution</button>
            </div>
        </form>
        @endif
    @endif
</div></div>
@endif
@if($canViewEvidence)
<div class="card panel-card mb-3">
    <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
        <div><h2 class="h6 mb-0">Observed change evidence</h2><small class="text-secondary">Verification is separate from the operational job result.</small></div>
        <div class="d-flex gap-2"><a class="btn btn-outline-secondary btn-sm" href="{{ route('jobs.evidence', $job) }}">View manifest</a>
        @if(auth()->user()->hasPermission('governance.evidence.export'))<a class="btn btn-outline-primary btn-sm" href="{{ route('jobs.evidence.export', $job) }}">Export JSON</a>@endif</div>
    </div>
    <div class="card-body">
        @if($job->workerExecutionGrants->isNotEmpty())
            <h3 class="h6">Worker execution grants</h3>
            <div class="table-responsive mb-3"><table class="table table-sm align-middle"><thead><tr><th>Operation</th><th>Issued</th><th>Expires</th><th>Worker claim</th><th>Response</th></tr></thead><tbody>
                @foreach($job->workerExecutionGrants as $grant)
                    <tr><td><code>{{ $grant->endpoint }}</code><div class="small text-secondary">{{ $grant->id }}</div></td><td>{{ $grant->created_at->format('d M H:i:s') }}</td><td>{{ $grant->expires_at->format('d M H:i:s') }}</td><td>{{ $grant->consumed_at?->format('d M H:i:s') ?? ($grant->expires_at->isPast() ? 'Expired' : 'Awaiting claim') }}</td><td>{{ $grant->response_status ?? 'Unknown' }}</td></tr>
                @endforeach
            </tbody></table></div>
        @endif
        @forelse($job->executionObservations as $observation)
            <div class="border rounded p-3 mb-2">
                <div class="d-flex flex-wrap justify-content-between gap-2 mb-2"><strong>{{ ucfirst($observation->phase) }} execution · {{ $observation->observed_at->format('d M Y H:i:s') }}</strong><span class="badge text-bg-{{ $observation->verification_status === 'verified' ? 'success' : ($observation->verification_status === 'mismatch' ? 'danger' : 'secondary') }}">{{ Str::headline($observation->verification_status) }}</span></div>
                @php
                    $providerObservation = $observation->payload['provider'] ?? [];
                @endphp
                <p class="small text-secondary mb-2">Provider observation: {{ Str::headline($providerObservation['status'] ?? 'unavailable') }}. {{ $providerObservation['reason'] ?? '' }}</p>
                @if(!empty($providerObservation['observed']) || !empty($providerObservation['expected']))
                <div class="table-responsive"><table class="table table-sm small mb-2"><thead><tr><th>Field</th><th>Expected</th><th>Observed</th><th>Check</th></tr></thead><tbody>
                @foreach(array_unique([...array_keys($providerObservation['expected'] ?? []), ...array_keys($providerObservation['observed'] ?? [])]) as $field)
                    <tr><td>{{ Str::headline($field) }}</td><td>{{ $providerObservation['expected'][$field] ?? '—' }}</td><td>{{ $providerObservation['observed'][$field] ?? 'Unavailable' }}</td><td>{{ Str::headline($providerObservation['checks'][$field]['status'] ?? 'observed') }}</td></tr>
                @endforeach
                </tbody></table></div>
                @endif
                @foreach($observation->payload['health_checks'] ?? [] as $check)
                    <p class="small mb-1"><strong>{{ $check['step_key'] }}</strong>: HTTP {{ $check['observed_http_status'] ?? 'unavailable' }} (expected {{ $check['expected_http_status'] }}) · {{ Str::headline($check['status']) }}</p>
                @endforeach
                <small class="text-secondary">Evidence checksum <code class="text-break">{{ $observation->payload_checksum }}</code></small>
            </div>
        @empty
            <p class="text-secondary mb-0">No execution observations have been captured yet.</p>
        @endforelse
    </div>
</div>
@endif
@if($job->status === App\Enums\JobStatus::PendingApproval && ($canApprove || $canReject))
<div class="alert alert-warning">
    @if($pendingIacPlan)
    <h2 class="h6">Infrastructure plan approval required</h2>
    <p>OpenTofu has prepared a saved plan for this Blueprint. Review the proposed changes before approving; IntelliconOps will apply this exact encrypted plan and then resume the remaining workflow steps.</p>
    <div class="d-flex flex-wrap gap-2 mb-3">
        <span class="badge text-bg-success">Add {{ $pendingIacPlan->add_count }}</span>
        <span class="badge text-bg-warning">Change {{ $pendingIacPlan->change_count }}</span>
        <span class="badge text-bg-primary">Replace {{ $pendingIacPlan->replace_count }}</span>
        <span class="badge text-bg-danger">Destroy {{ $pendingIacPlan->destroy_count }}</span>
        <span class="badge text-bg-secondary">Risk {{ ucfirst($pendingIacPlan->risk_level ?? 'unknown') }}</span>
    </div>
    <p class="small"><a href="{{ route('opentofu.show', $pendingIacDeployment) }}">Open the full saved-plan review</a> · expires {{ $pendingIacPlan->plan_expires_at?->diffForHumans() }}</p>
    @else
    <h2 class="h6">Owner approval required</h2><p>A group member requested this build. A VM owner or administrator must approve it.</p>
    @endif
    <div class="d-flex flex-wrap gap-2">
    @if($canApprove && (!$governed || !$pendingIacPlan || auth()->user()->hasPermission('iac.apply')))<form method="post" action="{{ route('jobs.approve',$job) }}" class="d-flex gap-2">@csrf @if($governed)<input name="comment" class="form-control" placeholder="Comment (optional)" maxlength="2000">@endif<button class="btn btn-success"><i class="bi bi-check-lg"></i> {{ $pendingIacPlan ? 'Approve exact plan and apply' : ($governed ? 'Approve request' : 'Approve and queue') }}</button></form>@endif
    @if($canReject)<form method="post" action="{{ route('jobs.reject',$job) }}" class="d-flex gap-2">@csrf<input name="reason" class="form-control" placeholder="{{ $governed ? 'Comment (optional)' : 'Rejection reason' }}" @required(!$governed)><button class="btn btn-outline-danger">Reject</button></form>@endif
    </div>
</div>
@endif
<div class="row g-3"><div class="col-lg-8"><div class="card panel-card"><div class="card-header"><h2 class="h5 mb-0">Timeline</h2></div><div class="card-body p-4">@forelse($job->events->sortBy('id') as $event)<div class="d-flex gap-3 mb-4"><div class="metric-icon {{ $event->level==='error' ? 'text-danger' : 'text-primary' }}"><i class="bi {{ $event->level==='error' ? 'bi-x-circle' : 'bi-check-circle' }}"></i></div><div class="flex-grow-1"><div class="d-flex justify-content-between"><strong class="text-capitalize">{{ $event->phase }}</strong><small class="text-secondary">{{ $event->created_at->format('d M Y H:i:s') }}</small></div><p class="mb-2">{{ $event->message }}</p><div class="progress" style="height:4px"><div class="progress-bar" style="width:{{ $event->progress }}%"></div></div></div></div>@empty<div class="empty-state">No events yet.</div>@endforelse</div></div>

@php $run = $job->workflowRun; @endphp
@if($run && $run->steps->isNotEmpty())
<div class="card panel-card mt-3">
    <div class="card-header d-flex justify-content-between align-items-center">
        <h2 class="h5 mb-0">Workflow steps</h2>
        <span class="badge bg-{{ $run->status === 'succeeded' ? 'success' : ($run->status === 'failed' ? 'danger' : (in_array($run->status, ['awaiting_approval', 'applying']) ? 'warning' : 'secondary')) }}">{{ str($run->status)->replace('_', ' ')->title() }}</span>
    </div>
    <div class="card-body p-0">
        <div class="list-group list-group-flush">
            @foreach($run->steps as $step)
            <div class="list-group-item d-flex align-items-center gap-3">
                <span class="badge bg-{{ $step->status_badge }} rounded-pill" style="width:28px;height:28px;display:flex;align-items:center;justify-content:center;">
                    @if($step->status === 'succeeded')<i class="bi bi-check"></i>
                    @elseif($step->status === 'running')<span class="spinner-border spinner-border-sm"></span>
                    @elseif($step->status === 'waiting_approval')<i class="bi bi-hourglass-split"></i>
                    @elseif($step->status === 'failed')<i class="bi bi-x"></i>
                    @elseif($step->status === 'skipped')<i class="bi bi-dash"></i>
                    @elseif($step->status === 'cancelled')<i class="bi bi-stop-fill"></i>
                    @else<i class="bi bi-circle"></i>
                    @endif
                </span>
                <div class="flex-grow-1">
                    <div class="d-flex justify-content-between">
                        <span class="fw-semibold">{{ $step->name }}</span>
                        <small class="text-secondary">{{ $step->step_type ?: $step->phase }}</small>
                    </div>
                    @if($step->error)
                    <small class="text-danger">{{ Str::limit($step->error, 200) }}</small>
                    @if($step->error === 'IAC_PLAN_FAILED')
                    <p class="small text-secondary mb-0">No detailed diagnostic was recorded for this plan. Check the cloud connection permissions and configured resources before requesting a new plan.</p>
                    @endif
                    @endif
                    @if($step->finished_at)
                    <small class="text-secondary d-block">{{ $step->finished_at->diffForHumans() }}</small>
                    @endif
                    @if($step->outputs)
                    <details class="small mt-1"><summary class="text-secondary">Step output</summary><pre class="bg-light rounded p-2 mt-1 text-wrap"><code>{{ json_encode($step->outputs, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) }}</code></pre></details>
                    @endif
                    @if($step->step_type === 'opentofu' && $step->iacDeployment)
                    <a class="small d-block mt-1" href="{{ route('opentofu.show', $step->iacDeployment) }}">View OpenTofu deployment</a>
                    @endif
                </div>
                @if($step->status === 'running')
                <span class="badge text-bg-primary">Attempt {{ $step->attempts }} of {{ $step->max_attempts }}</span>
                @elseif($step->attempts > 1)
                <span class="badge bg-warning">{{ $step->attempts }} attempts</span>
                @endif
            </div>
            @endforeach
        </div>
    </div>
</div>
@endif

@php $blueprintOutputs = data_get($job->result, 'blueprint_outputs'); @endphp
@if(is_array($blueprintOutputs))
<div class="card panel-card mt-3">
    <div class="card-header d-flex justify-content-between align-items-center">
        <div><h2 class="h5 mb-0">Blueprint outputs</h2><p class="small text-secondary mb-0">Validated structured values available to composed Workflows.</p></div>
        <span class="badge text-bg-success">Contract passed</span>
    </div>
    <div class="card-body">
        @if($blueprintOutputs === [])
        <p class="text-secondary mb-0">This Blueprint version declares no outputs.</p>
        @else
        <pre class="bg-light rounded p-3 mb-0" style="max-height:24rem;overflow:auto"><code>{{ json_encode($blueprintOutputs, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) }}</code></pre>
        @endif
    </div>
</div>
@endif

@if($job->resources->isNotEmpty())<div class="card panel-card mt-3"><div class="card-header"><h2 class="h5 mb-0">Provider resource ledger</h2><p class="small text-secondary mb-0">Resources observed or created during this workflow.</p></div><div class="table-responsive"><table class="table table-sm align-middle mb-0"><thead><tr><th>Resource</th><th>Phase</th><th>Status</th><th>Ownership</th></tr></thead><tbody>@foreach($job->resources->sortBy('id') as $resource)<tr><td><div>{{ str($resource->resource_type)->replace('_',' ')->title() }}</div><div class="small font-monospace text-secondary text-break">{{ $resource->name }}</div>@if($resource->resource_id)<details class="small"><summary>Resource ID</summary><span class="font-monospace text-break">{{ $resource->resource_id }}</span></details>@endif</td><td class="text-capitalize">{{ $resource->phase }}</td><td><span class="badge {{ $resource->status === 'created' ? 'text-bg-success' : ($resource->status === 'creating' ? 'text-bg-warning' : 'text-bg-secondary') }}">{{ $resource->status }}</span></td><td>{{ $resource->created_by_job ? ($resource->status === 'creating' ? 'Intended by this job' : 'Created by this job') : 'Pre-existing / reused' }}</td></tr>@endforeach</tbody></table></div></div>@endif</div>
<div class="col-lg-4"><div class="card panel-card"><div class="card-header"><h2 class="h5 mb-0">Job details</h2></div><div class="card-body"><dl class="detail-list"><dt>Requested by</dt><dd>{{ $job->requester->name }}</dd><dt>Approved by</dt><dd>{{ $job->approver?->name ?? 'Not required / pending' }}</dd><dt>Started</dt><dd>{{ $job->started_at?->format('d M Y H:i:s') ?? 'Not started' }}</dd><dt>Finished</dt><dd>{{ $job->finished_at?->format('d M Y H:i:s') ?? 'Not finished' }}</dd><dt>Attempts</dt><dd>{{ $job->attempts }}</dd>@if($job->provider_error_code)<dt>Provider error</dt><dd><code>{{ $job->provider_error_code }}</code></dd>@endif @if($job->provider_request_id)<dt>Provider request ID</dt><dd class="font-monospace text-break">{{ $job->provider_request_id }}</dd>@endif @if($job->provider_correlation_id)<dt>Correlation ID</dt><dd class="font-monospace text-break">{{ $job->provider_correlation_id }}</dd>@endif
@if($job->virtualMachine && $job->virtualMachine->monthly_cost_estimate)
<dt>Est. cost/mo</dt><dd class="fw-semibold text-success">${{ number_format($job->virtualMachine->monthly_cost_estimate, 2) }} {{ $job->virtualMachine->cost_currency }}</dd>
@endif</dl>

@php $snapshot = $job->requestSnapshot; @endphp
@if($snapshot)
<div class="border-top pt-3 mt-3">
    <h3 class="h6">Request snapshot</h3>
    <p class="small text-secondary mb-2">Immutable record of the request parameters and policy decisions at submission time.</p>
    <dl class="detail-list small">
        @if($snapshot->blueprint)
        <dt>Blueprint</dt><dd>{{ $snapshot->blueprint->label }} v{{ $snapshot->blueprint_version }}</dd>
        @if($snapshot->workflow_checksum)<dt>Workflow</dt><dd><code title="{{ $snapshot->workflow_checksum }}">{{ substr($snapshot->workflow_checksum, 0, 12) }}</code> · {{ count($snapshot->workflow_definition['steps'] ?? []) }} steps</dd>@endif
        @endif
        <dt>Approval</dt><dd><span class="badge bg-{{ $snapshot->approval_required === 'yes' ? 'warning' : 'success' }}">{{ $snapshot->approval_required === 'yes' ? 'Required' : 'Auto-approved' }}</span></dd>
        <dt>User role</dt><dd>{{ str($snapshot->effective_policy['user_role'] ?? '')->replace('_', ' ')->title() }}</dd>
        <dt>Group role</dt><dd>{{ str($snapshot->effective_policy['group_role'] ?? '')->replace('_', ' ')->title() }}</dd>
    </dl>
    <details class="small">
        <summary class="text-secondary">View full request parameters</summary>
        <pre class="bg-light p-2 mt-1 rounded" style="font-size:0.75rem;max-height:200px;overflow:auto;"><code>{{ json_encode($snapshot->request_params, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) }}</code></pre>
    </details>
</div>
@endif

@if($job->error)<div class="alert alert-danger small">{{ $job->error }}</div>@endif

@php
$providerLabel = match($job->virtualMachine->provider) {
    'azure' => 'Azure',
    'aws'   => 'AWS',
    'mock'  => 'Simulator',
    default => ucfirst($job->virtualMachine->provider),
};
@endphp

@if($canCancel)
<div class="border-top pt-3 mt-3"><h3 class="h6">Stop this job</h3><p class="small text-secondary">Stops the active automation wait and prevents later workflow steps from running. Any {{ $providerLabel }} resources already created are retained.</p><form method="post" action="{{ route('jobs.cancel', $job) }}" onsubmit="return confirm('Cancel this job? Any {{ $providerLabel }} resources already created will be retained.');">@csrf<div class="mb-2"><label class="form-label small" for="cancel_reason">Reason (optional)</label><input id="cancel_reason" name="reason" class="form-control form-control-sm" maxlength="500" placeholder="Why is this job being stopped?"></div><button class="btn btn-outline-danger w-100"><i class="bi bi-stop-circle me-1"></i>Cancel job</button></form></div>
@endif
@if($canReconcile)
<div class="border-top pt-3 mt-3"><h3 class="h6">{{ $providerLabel }} reconciliation</h3><p class="small text-secondary">Checks whether the VM still exists in {{ $providerLabel }} and refreshes its local state. If it was deleted externally, active workflow steps are stopped and marked failed.</p><form method="post" action="{{ route('jobs.reconcile', $job) }}">@csrf<button class="btn btn-outline-primary w-100"><i class="bi bi-cloud-check me-1"></i>Reconcile {{ $providerLabel }} state</button></form></div>
@endif
@if($canRetry)
@error('preflight')<div class="alert alert-danger small">{{ $message }}</div>@enderror
@if($canEditParameters)
<div class="border-top pt-3"><h3 class="h6">Amend build parameters</h3><p class="small text-secondary">Changes are saved to both the VM and this job. Saving does not contact {{ $providerLabel }}.</p>
<form method="post" action="{{ route('jobs.parameters.update', $job) }}" class="row g-2" id="job_parameters" data-sizes-url="{{ route('groups.vm-sizes', $job->virtualMachine->group) }}" data-preflight-url="{{ route('groups.preflight', $job->virtualMachine->group) }}">@csrf @method('PUT')
    <div class="col-12"><label class="form-label small">VM size</label><select name="size" id="job_vm_size" class="form-select form-select-sm" data-current-size="{{ old('size',$job->virtualMachine->size) }}" required disabled><option>Checking availability…</option></select><div id="job_vm_size_help" class="form-text">Checking the account and region…</div></div>
    <div class="col-12"><label class="form-label small">Image URN</label><input name="image" class="form-control form-control-sm font-monospace" value="{{ old('image',$job->virtualMachine->image) }}" required></div>
    <div class="col-12"><label class="form-label small">OS disk (GB)</label><input type="number" min="30" max="2048" name="os_disk_gb" class="form-control form-control-sm" value="{{ old('os_disk_gb',$job->virtualMachine->os_disk_gb) }}" required></div>
    <div class="col-12"><label class="form-label small">@if($job->virtualMachine->provider === 'azure') Azure subnet resource ID @elseif($job->virtualMachine->provider === 'aws') Subnet ID @else Subnet @endif</label>
        @if($job->virtualMachine->provider === 'aws')
        <input name="subnet_id" class="form-control form-control-sm font-monospace" value="{{ old('subnet_id',$job->virtualMachine->network['subnet_id'] ?? '') }}" placeholder="Auto-resolved from 'intelliconops-workload-subnet' tag">
        <div class="form-text">Leave blank to auto-resolve the workload subnet. Only override if you need a specific subnet.</div>
        @else
        <textarea name="subnet_id" class="form-control form-control-sm font-monospace" rows="3" @required($job->virtualMachine->provider === 'azure')>{{ old('subnet_id',$job->virtualMachine->network['subnet_id'] ?? '') }}</textarea>
        @endif
    </div>
    <div class="col-6"><div class="form-check form-switch"><input type="checkbox" class="form-check-input" name="public_ip" value="1" id="edit_public_ip" @checked(old('public_ip',$job->virtualMachine->network['public_ip'] ?? false))><label class="form-check-label small" for="edit_public_ip">Public IP</label></div></div>
    <div class="col-6"><div class="form-check form-switch"><input type="checkbox" class="form-check-input" name="run_ansible" value="1" id="edit_run_ansible" @checked(old('run_ansible',$job->virtualMachine->metadata['run_ansible'] ?? false))><label class="form-check-label small" for="edit_run_ansible">Run Ansible</label></div></div>
    <div class="col-12"><button class="btn btn-outline-primary w-100"><i class="bi bi-save me-1"></i>Save parameters</button></div>
    <div class="col-12"><button type="button" id="job_run_preflight" class="btn btn-outline-secondary w-100"><i class="bi bi-shield-check me-1"></i>Run preflight</button><div id="job_preflight_results" class="small mt-2 text-secondary"></div></div>
</form></div>
@endif
<div class="border-top pt-3 mt-3"><h3 class="h6">Retry failed build</h3><p class="small text-secondary">Review and save the parameters first. Retrying contacts the configured cloud provider and may create billable resources.</p><form method="post" action="{{ route('jobs.retry', $job) }}" onsubmit="return confirm('Queue this {{ $providerLabel }} build again? This may create billable resources.');">@csrf<button class="btn btn-warning w-100"><i class="bi bi-arrow-clockwise me-1"></i>Retry {{ $providerLabel }} build</button></form></div>

@if($canResume)
<div class="border-top pt-3 mt-3"><h3 class="h6">Resume from failed step</h3><p class="small text-secondary">The VM was created successfully but a post-provisioning workflow step failed. Resuming picks up from the first failed step without re-creating the VM.</p><form method="post" action="{{ route('jobs.resume', $job) }}" onsubmit="return confirm('Resume this workflow from the failed step?');">@csrf<button class="btn btn-success w-100"><i class="bi bi-play-circle me-1"></i>Resume from failed step</button></form></div>
@endif
@endif

@if($canCompensate)
<div class="border-top pt-3 mt-3"><h3 class="h6">Clean up partial resources</h3><p class="small text-secondary">This job created {{ $compensableResources->count() }} billable resource(s) before failing. Cleaning up will delete them from {{ $providerLabel }}.</p><ul class="small text-secondary mb-3">@foreach($compensableResources as $resource)<li>{{ str($resource->resource_type)->replace('_',' ')->title() }} — {{ $resource->name }} ({{ $resource->status }})</li>@endforeach</ul><form method="post" action="{{ route('jobs.compensate', $job) }}" onsubmit="return confirm('Delete {{ $compensableResources->count() }} resources from {{ $providerLabel }}? This action is irreversible.');">@csrf<button class="btn btn-danger w-100"><i class="bi bi-trash me-1"></i>Clean up and delete {{ $compensableResources->count() }} resource(s)</button></form></div>
@endif
</div></div></div></div>
@endsection
@if($canEditParameters)
@push('scripts')
<script>
    const parametersForm = document.getElementById('job_parameters');
    const jobSizeSelect = document.getElementById('job_vm_size');
    const jobSizeHelp = document.getElementById('job_vm_size_help');
    const jobPreflightButton = document.getElementById('job_run_preflight');
    const jobPreflightResults = document.getElementById('job_preflight_results');
    const jobSizeLabel = (size) => {
        const details = [size.vcpus ? `${size.vcpus} vCPU` : null, size.memory_gb ? `${size.memory_gb} GB` : null].filter(Boolean);
        return details.length ? `${size.name} · ${details.join(' · ')}` : size.name;
    };

    fetch(parametersForm.dataset.sizesUrl, {headers: {'Accept': 'application/json'}})
        .then((response) => {
            if (!response.ok) throw new Error(`Availability check returned HTTP ${response.status}`);
            return response.json();
        })
        .then((catalog) => {
            jobSizeSelect.replaceChildren(...catalog.sizes.map((size) => new Option(jobSizeLabel(size), size.name)));
            if (catalog.sizes.some((size) => size.name === jobSizeSelect.dataset.currentSize)) {
                jobSizeSelect.value = jobSizeSelect.dataset.currentSize;
            }
            jobSizeSelect.disabled = catalog.sizes.length === 0;
            jobSizeHelp.textContent = catalog.sizes.length
                ? `Available in ${catalog.location}; refreshed at most hourly.`
                : `No supported sizes are currently available in ${catalog.location}.`;
        })
        .catch((error) => {
            jobSizeSelect.replaceChildren(new Option('Availability check failed', ''));
            jobSizeHelp.textContent = `${error.message}. Refresh the page to try again.`;
        });

    jobPreflightButton.addEventListener('click', async () => {
        jobPreflightButton.disabled = true;
        jobPreflightResults.textContent = 'Running read-only Azure checks…';
        try {
            const response = await fetch(parametersForm.dataset.preflightUrl, {
                method: 'POST',
                headers: {'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': '{{ csrf_token() }}'},
                body: JSON.stringify({
                    size: parametersForm.elements.size.value,
                    image: parametersForm.elements.image.value,
                    subnet_id: parametersForm.elements.subnet_id.value,
                    public_ip: parametersForm.elements.public_ip.checked,
                    blueprint_id: @json($job->requestSnapshot?->blueprint_id),
                }),
            });
            const result = await response.json();
            if (!response.ok) throw new Error(result.message || `Preflight returned HTTP ${response.status}`);
            jobPreflightResults.className = 'small mt-2';
            jobPreflightResults.replaceChildren(...result.checks.map((check) => {
                const row = document.createElement('div');
                row.className = check.status === 'pass' ? 'text-success' : (check.status === 'fail' ? 'text-danger' : 'text-warning');
                row.textContent = `${check.status === 'pass' ? '✓' : (check.status === 'fail' ? '✕' : '⚠')} ${check.label}: ${check.message}`;
                return row;
            }));
        } catch (error) {
            jobPreflightResults.textContent = error.message;
            jobPreflightResults.className = 'small mt-2 text-danger';
        } finally {
            jobPreflightButton.disabled = false;
        }
    });
</script>
@endpush
@endif
