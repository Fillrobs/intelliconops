@extends('layouts.app')

@section('title', $deployment->name.' · OpenTofu')

@section('content')
@php
    $statusClass = match($deployment->status) {
        'ready', 'active' => 'success',
        'awaiting_approval', 'drifted', 'destroy_planned' => 'warning',
        'applying' => 'primary',
        'destroying' => 'danger',
        'failed' => 'danger',
        default => 'secondary',
    };
@endphp
<div class="d-flex flex-wrap justify-content-between align-items-start gap-3 mb-4">
    <div>
        <a href="{{ route('opentofu.index') }}" class="small text-decoration-none"><i class="bi bi-arrow-left me-1"></i>OpenTofu deployments</a>
        <h1 class="page-title mt-2 mb-1">{{ $deployment->name }}</h1>
        <p class="text-secondary mb-0">{{ $deployment->description ?: 'Controlled OpenTofu deployment workspace.' }}</p>
    </div>
    <div class="d-flex flex-wrap justify-content-end align-items-center gap-2">
        <span class="badge text-bg-{{ $statusClass }} px-3 py-2">{{ str($deployment->status)->replace('_', ' ')->title() }}</span>
        <button type="button" class="btn btn-outline-secondary" data-bs-toggle="modal" data-bs-target="#iacHelpModal"><i class="bi bi-question-circle me-1"></i>Page help</button>
        @if($canPlan)
        <form method="post" action="{{ route('opentofu.validate', $deployment) }}" data-iac-processing="validate">
            @csrf
            <button type="submit" class="btn btn-primary" data-iac-action data-processing-label="Validating…"><i class="bi bi-check2-circle me-1"></i>Validate configuration</button>
        </form>
        <form method="post" action="{{ route('opentofu.plan', $deployment) }}" data-iac-processing="plan">
            @csrf
            <button type="submit" class="btn btn-success" data-iac-action data-processing-label="Generating plan…"><i class="bi bi-signpost-split me-1"></i>Generate plan</button>
        </form>
        @if(in_array($deployment->status, ['active', 'drifted'], true) && $deployment->resources->isNotEmpty())
        <form method="post" action="{{ route('opentofu.drift', $deployment) }}" data-iac-processing="drift">
            @csrf
            <button type="submit" class="btn btn-outline-primary" data-iac-action data-processing-label="Checking drift…"><i class="bi bi-arrow-left-right me-1"></i>Check drift</button>
        </form>
        @endif
        @endif
    </div>
</div>

<div class="row g-4">
    <div class="col-xl-8">
        @php $latestDestroyPlan = $deployment->runs->first(fn($candidate) => $candidate->operation === 'destroy_plan' && $candidate->status === 'succeeded'); @endphp
        @if($latestDestroyPlan && $deployment->status !== 'destroyed' && in_array($latestDestroyPlan->approval_status, ['awaiting_approval', 'approved'], true))
        @php
            $destroyPlan = $latestDestroyPlan->result['plan'] ?? ['summary' => [], 'resources' => []];
            $destroySummary = $destroyPlan['summary'] ?? [];
        @endphp
        <div class="card panel-card mb-4 border-danger">
            <div class="card-header bg-danger-subtle d-flex flex-wrap justify-content-between align-items-center gap-2">
                <div><h2 class="h5 mb-0 text-danger"><i class="bi bi-exclamation-octagon-fill me-1"></i>Saved destroy plan</h2><p class="small mb-0">Generated {{ $latestDestroyPlan->created_at->diffForHumans() }} · no resources have been deleted yet</p></div>
                <span class="badge text-bg-danger px-3 py-2">{{ $destroySummary['destroy'] ?? 0 }} resources to remove</span>
            </div>
            <div class="card-body">
                <div class="alert alert-danger"><strong>This operation is permanent.</strong> Applying this exact plan removes the state-owned resources listed below. IntelliconOps will not regenerate or broaden the plan after approval.</div>
                <div class="table-responsive border rounded">
                    <table class="table table-sm align-middle mb-0"><thead><tr><th>Action</th><th>Resource</th><th>Provider</th></tr></thead><tbody>
                    @foreach(collect($destroyPlan['resources'] ?? [])->where('action', 'delete') as $resource)
                        <tr><td><span class="badge text-bg-danger">delete</span></td><td><div>{{ $resource['type'] }}</div><code class="small text-break">{{ $resource['address'] }}</code></td><td>{{ strtoupper($resource['provider']) }}</td></tr>
                    @endforeach
                    </tbody></table>
                </div>
                <div class="d-flex justify-content-between gap-2 mt-3 small text-secondary"><span>Destroy plan <code>{{ substr($latestDestroyPlan->plan_hash, 0, 12) }}…</code> · {{ str($latestDestroyPlan->approval_status)->replace('_', ' ')->title() }}</span><span>{{ $latestDestroyPlan->plan_expires_at?->isFuture() ? 'Expires '.$latestDestroyPlan->plan_expires_at->diffForHumans() : 'Expired' }}</span></div>
            </div>
            @if($latestDestroyPlan->approval_status === 'awaiting_approval')
            <div class="card-footer bg-danger-subtle">
                <div class="row g-3 align-items-end">
                    <div class="col-lg"><form method="post" action="{{ route('opentofu.plans.reject', [$deployment, $latestDestroyPlan]) }}">@csrf<button class="btn btn-outline-danger"><i class="bi bi-x-circle me-1"></i>Reject destroy plan</button></form></div>
                    @if($canDestroy && $latestDestroyPlan->plan_expires_at?->isFuture())
                    <div class="col-lg-7">
                        <form method="post" action="{{ route('opentofu.destroy-plans.approve', [$deployment, $latestDestroyPlan]) }}" data-iac-processing="destroy">
                            @csrf
                            <label class="form-label small fw-semibold" for="confirmed_name">Type <code>{{ $deployment->name }}</code> to approve permanent destruction</label>
                            <div class="input-group"><input id="confirmed_name" name="confirmed_name" class="form-control" autocomplete="off" required><button class="btn btn-danger" data-iac-action><i class="bi bi-trash3 me-1"></i>Approve destroy</button></div>
                        </form>
                    </div>
                    @endif
                </div>
            </div>
            @endif
        </div>
        @endif
        @php $latestDrift = $deployment->runs->first(fn($candidate) => $candidate->operation === 'drift'); @endphp
        @if($latestDrift)
        @php
            $driftPlan = $latestDrift->result['plan'] ?? ['summary' => [], 'resources' => []];
            $driftSummary = $driftPlan['summary'] ?? [];
            $driftResources = collect($driftPlan['resources'] ?? [])->where('action', '!=', 'no-op');
            $hasDrift = array_sum([
                $driftSummary['add'] ?? 0,
                $driftSummary['change'] ?? 0,
                $driftSummary['replace'] ?? 0,
                $driftSummary['destroy'] ?? 0,
            ]) > 0;
            $driftClass = $latestDrift->status === 'failed' ? 'danger' : ($hasDrift ? 'warning' : 'success');
            $driftActionClass = ['create' => 'success', 'update' => 'warning', 'delete' => 'danger', 'replace' => 'danger', 'read' => 'info', 'unknown' => 'dark'];
        @endphp
        <div class="card panel-card mb-4 border-{{ $driftClass }}-subtle">
            <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
                <div><h2 class="h5 mb-0"><i class="bi bi-arrow-left-right me-1"></i>Infrastructure drift</h2><p class="small text-secondary mb-0">Last checked {{ $latestDrift->created_at->diffForHumans() }} by {{ $latestDrift->starter?->name ?? 'System' }}</p></div>
                <span class="badge text-bg-{{ $driftClass }} px-3 py-2">{{ $latestDrift->status === 'failed' ? 'Check failed' : ($hasDrift ? 'Drift detected' : 'In sync') }}</span>
            </div>
            <div class="card-body">
                @if($latestDrift->status === 'failed')
                    <p class="mb-0">OpenTofu could not compare the live infrastructure with its controlled configuration. No cloud changes were made.</p>
                @elseif(!$hasDrift)
                    <div class="alert alert-success mb-0"><i class="bi bi-check-circle-fill me-1"></i>The live infrastructure matches the controlled OpenTofu configuration.</div>
                @else
                    <div class="alert alert-warning"><i class="bi bi-exclamation-triangle-fill me-1"></i>OpenTofu found differences between its controlled configuration and the live infrastructure. This check did not remediate or apply anything.</div>
                    <div class="row g-2 text-center mb-3">
                        <div class="col-6 col-md-3"><div class="rounded bg-success-subtle p-2"><strong class="text-success">+{{ $driftSummary['add'] ?? 0 }}</strong><div class="small">Missing</div></div></div>
                        <div class="col-6 col-md-3"><div class="rounded bg-warning-subtle p-2"><strong class="text-warning-emphasis">~{{ $driftSummary['change'] ?? 0 }}</strong><div class="small">Changed</div></div></div>
                        <div class="col-6 col-md-3"><div class="rounded bg-danger-subtle p-2"><strong class="text-danger">-/+{{ $driftSummary['replace'] ?? 0 }}</strong><div class="small">Would replace</div></div></div>
                        <div class="col-6 col-md-3"><div class="rounded bg-danger-subtle p-2"><strong class="text-danger">-{{ $driftSummary['destroy'] ?? 0 }}</strong><div class="small">Unexpected</div></div></div>
                    </div>
                    <div class="table-responsive border rounded">
                        <table class="table table-sm align-middle mb-0"><thead><tr><th>Difference</th><th>Resource</th><th>Provider</th><th>Changed fields</th></tr></thead><tbody>
                        @foreach($driftResources as $resource)
                            <tr><td><span class="badge text-bg-{{ $driftActionClass[$resource['action']] ?? 'dark' }}">{{ $resource['action'] }}</span></td><td><div>{{ $resource['type'] }}</div><code class="small text-break">{{ $resource['address'] }}</code></td><td>{{ strtoupper($resource['provider']) }}</td><td class="small text-secondary">{{ implode(', ', $resource['key_changes'] ?? []) ?: '—' }}</td></tr>
                        @endforeach
                        </tbody></table>
                    </div>
                    <p class="small text-secondary mb-0 mt-3">To reconcile drift, generate a normal saved plan and use the existing review and approval process.</p>
                @endif
            </div>
        </div>
        @endif
        @php $latestPlan = $deployment->runs->first(fn($candidate) => $candidate->operation === 'plan' && $candidate->status === 'succeeded'); @endphp
        @if($latestPlan)
        @php
            $plan = $latestPlan->result['plan'] ?? ['summary' => [], 'resources' => [], 'risk' => ['level' => 'high', 'reasons' => []]];
            $summary = $plan['summary'] ?? [];
            $risk = $plan['risk'] ?? [];
            $riskClass = match($risk['level'] ?? 'high') {'low' => 'success', 'medium' => 'warning', 'high', 'critical' => 'danger', default => 'secondary'};
            $actionClass = ['create' => 'success', 'update' => 'warning', 'delete' => 'danger', 'replace' => 'danger', 'read' => 'info', 'no-op' => 'secondary', 'unknown' => 'dark'];
        @endphp
        <div class="card panel-card mb-4 border-{{ $riskClass }}-subtle">
            <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
                <div><h2 class="h5 mb-0">Latest saved plan</h2><p class="small text-secondary mb-0">Generated {{ $latestPlan->created_at->diffForHumans() }} by {{ $latestPlan->starter?->name ?? 'System' }}</p></div>
                <span class="badge text-bg-{{ $riskClass }} px-3 py-2">{{ ucfirst($risk['level'] ?? 'high') }} risk</span>
            </div>
            <div class="card-body">
                @if(($summary['destroy'] ?? 0) > 0 || ($summary['replace'] ?? 0) > 0)
                    <div class="alert alert-danger"><i class="bi bi-exclamation-octagon-fill me-1"></i><strong>Destructive changes detected.</strong> This plan would destroy or replace infrastructure and requires both apply and destroy permissions.</div>
                @endif
                <div class="row g-2 text-center mb-3">
                    <div class="col-6 col-md-3"><div class="rounded bg-success-subtle p-3"><div class="fs-4 fw-semibold text-success">+{{ $summary['add'] ?? 0 }}</div><div class="small">Add</div></div></div>
                    <div class="col-6 col-md-3"><div class="rounded bg-warning-subtle p-3"><div class="fs-4 fw-semibold text-warning-emphasis">~{{ $summary['change'] ?? 0 }}</div><div class="small">Change</div></div></div>
                    <div class="col-6 col-md-3"><div class="rounded bg-danger-subtle p-3"><div class="fs-4 fw-semibold text-danger">-/+{{ $summary['replace'] ?? 0 }}</div><div class="small">Replace</div></div></div>
                    <div class="col-6 col-md-3"><div class="rounded bg-danger-subtle p-3"><div class="fs-4 fw-semibold text-danger">-{{ $summary['destroy'] ?? 0 }}</div><div class="small">Destroy</div></div></div>
                </div>
                @if($risk['reasons'] ?? [])<ul class="small text-secondary">@foreach($risk['reasons'] as $reason)<li>{{ $reason }}</li>@endforeach</ul>@endif
                <div class="table-responsive border rounded">
                    <table class="table table-sm align-middle mb-0"><thead><tr><th>Action</th><th>Resource</th><th>Provider</th><th>Changed fields</th></tr></thead><tbody>
                    @forelse($plan['resources'] ?? [] as $resource)
                        <tr><td><span class="badge text-bg-{{ $actionClass[$resource['action']] ?? 'dark' }}">{{ $resource['action'] }}</span></td><td><div>{{ $resource['type'] }}</div><code class="small text-break">{{ $resource['address'] }}</code></td><td>{{ strtoupper($resource['provider']) }}</td><td class="small text-secondary">{{ implode(', ', $resource['key_changes'] ?? []) ?: '—' }}</td></tr>
                    @empty
                        <tr><td colspan="4" class="empty-state py-4"><i class="bi bi-check2-all me-1 text-success"></i>No infrastructure changes in this plan.</td></tr>
                    @endforelse
                    </tbody></table>
                </div>
                <div class="d-flex flex-wrap justify-content-between gap-2 mt-3 small text-secondary"><span>Plan <code>{{ substr($latestPlan->plan_hash, 0, 12) }}…</code> · {{ str($latestPlan->approval_status ?? 'legacy')->replace('_', ' ')->title() }}</span><span>@if($latestPlan->plan_expires_at?->isFuture())Expires {{ $latestPlan->plan_expires_at->diffForHumans() }}@else<span class="text-danger">Expired</span>@endif</span></div>
            </div>
            <div class="card-footer bg-light d-flex flex-wrap align-items-center justify-content-between gap-2">
                <span class="small text-secondary"><i class="bi bi-lock-fill me-1"></i>The approved encrypted saved plan—not a regenerated plan—is applied.</span>
                <div class="d-flex gap-2">
                    @if($latestPlan->approval_status === 'awaiting_approval' && $canPlan)
                    <form method="post" action="{{ route('opentofu.plans.reject', [$deployment, $latestPlan]) }}" class="d-flex flex-wrap gap-2">@csrf<input name="comment" aria-label="Rejection comment (optional)" placeholder="Optional comment" maxlength="2000" class="form-control"><button class="btn btn-outline-danger"><i class="bi bi-x-circle me-1"></i>Reject</button></form>
                    @endif
                    @if($latestPlan->approval_status === 'awaiting_approval' && $latestPlan->plan_expires_at?->isFuture() && $canApply)
                    <form method="post" action="{{ route('opentofu.plans.approve', [$deployment, $latestPlan]) }}" class="d-flex flex-wrap gap-2">@csrf<input name="comment" aria-label="Approval comment (optional)" placeholder="Optional comment" maxlength="2000" class="form-control"><button class="btn btn-success"><i class="bi bi-shield-check me-1"></i>Approve &amp; apply</button></form>
                    @elseif($latestPlan->approval_status === 'awaiting_approval')
                    <button class="btn btn-secondary" disabled><i class="bi bi-shield-lock me-1"></i>{{ $latestPlan->plan_expires_at?->isPast() ? 'Plan expired' : 'Apply permission required' }}</button>
                    @endif
                </div>
            </div>
        </div>
        @endif
        <div class="card panel-card">
            <div class="card-header"><h2 class="h5 mb-0">Execution history</h2><p class="small text-secondary mb-0">Newest first. Earlier runs remain visible as an audit history.</p></div>
            <div class="card-body p-0">
                <div class="list-group list-group-flush">
                @forelse($deployment->runs as $run)
                    @php
                        $runClass = match($run->status) {'succeeded' => 'success', 'failed' => 'danger', 'running' => 'primary', default => 'secondary'};
                        $steps = $run->result['steps'] ?? [];
                        $diagnostics = $run->result['diagnostics'] ?? [];
                        $isLatestRun = $loop->first;
                        $runNumber = $deployment->runs->count() - $loop->index;
                        $operationExplanation = match($run->operation) {
                            'validate' => 'Checked that the controlled configuration is safe and correctly formed. No cloud resources were changed.',
                            'plan' => 'Calculated and saved a preview of proposed cloud changes. No cloud resources were changed by this step.',
                            'apply' => 'Used the approved saved plan to make the proposed cloud changes and synchronize inventory.',
                            'drift' => 'Compared the controlled configuration with refreshed live cloud state. No cloud resources were changed.',
                            'destroy_plan' => 'Calculated and encrypted the exact state-owned resources proposed for permanent removal. Nothing was deleted.',
                            'destroy' => 'Applied the explicitly approved saved destroy plan and synchronized removed inventory.',
                            default => 'Recorded an OpenTofu infrastructure operation.',
                        };
                    @endphp
                    <div class="list-group-item p-4 {{ $isLatestRun ? 'border-start border-primary border-4' : 'bg-light' }}">
                        <div class="d-flex flex-wrap justify-content-between gap-2 mb-3">
                            <div><div class="d-flex flex-wrap align-items-center gap-2"><span class="badge {{ $isLatestRun ? 'text-bg-primary' : 'text-bg-secondary' }}">{{ $isLatestRun ? 'Latest run' : 'Earlier run' }} · Run #{{ $runNumber }}</span><span class="badge text-bg-{{ $runClass }}">{{ ucfirst($run->status) }}</span><strong class="text-capitalize">{{ $run->operation }}</strong></div><div class="small text-secondary mt-2">{{ $operationExplanation }}</div><div class="small text-secondary mt-1">Started by {{ $run->starter?->name ?? 'System' }} · {{ $run->started_at?->format('d M Y H:i:s') }}</div></div>
                            <div class="text-end small"><div>OpenTofu {{ $run->opentofu_version ?? '—' }}</div><div class="text-secondary">{{ $run->finished_at && $run->started_at ? $run->started_at->diffInMilliseconds($run->finished_at).' ms total' : 'In progress' }}</div></div>
                        </div>
                        @if($steps)
                        @php $stepLabels = match($run->operation) {'plan' => ['init' => 'Initialise', 'fmt' => 'Format', 'validate' => 'Validate', 'plan' => 'Plan', 'show' => 'Parse JSON'], 'drift' => ['init' => 'Initialise', 'fmt' => 'Format', 'validate' => 'Validate', 'plan' => 'Refresh & compare', 'show' => 'Parse differences'], 'destroy_plan' => ['init' => 'Initialise', 'fmt' => 'Format', 'validate' => 'Validate', 'plan' => 'Destroy plan', 'show' => 'Parse JSON'], 'apply', 'destroy' => ['apply' => 'Apply saved plan', 'output' => 'Capture outputs', 'show' => 'Synchronise state'], default => ['init' => 'Initialise', 'fmt' => 'Format', 'validate' => 'Validate']}; @endphp
                        <div class="row g-2">
                            @foreach($stepLabels as $key => $label)
                                @php $step = $steps[$key] ?? null; @endphp
                                <div class="{{ in_array($run->operation, ['plan', 'drift'], true) ? 'col-md' : 'col-md-4' }}"><div class="rounded border p-2 h-100"><div class="small fw-semibold">@if($step && ($step['exit_code'] ?? 1) === 0)<i class="bi bi-check-circle-fill text-success me-1"></i>@elseif($step)<i class="bi bi-x-circle-fill text-danger me-1"></i>@else<i class="bi bi-dash-circle text-secondary me-1"></i>@endif{{ $label }}</div><div class="small text-secondary mt-1">{{ $step ? (($step['duration_ms'] ?? 0).' ms · exit '.($step['exit_code'] ?? '—')) : ($run->status === 'queued' ? 'Queued' : 'Not run') }}</div></div></div>
                            @endforeach
                        </div>
                        @endif
                        @if($run->error_summary)<div class="alert alert-danger small mt-3 mb-0"><strong>{{ $run->error_code ?? 'OpenTofu operation failed' }}</strong><div>{{ $run->error_summary }}</div>@if($run->operation === 'apply')<div class="mt-2">The encrypted state was retained. Correct the reported issue, then generate and approve a fresh reconciliation plan.</div>@endif</div>@endif
                        @if($diagnostics)<details class="small mt-3" @if($run->status === 'failed') open @endif><summary class="text-secondary">OpenTofu diagnostics ({{ count($diagnostics) }})</summary><div class="mt-2">@foreach($diagnostics as $diagnostic)<div class="border-start border-danger border-3 ps-2 mb-3"><strong>{{ $diagnostic['summary'] ?? 'Diagnostic' }}</strong><pre class="small text-secondary text-wrap mb-0 mt-1" style="white-space:pre-wrap">{{ $diagnostic['detail'] ?? '' }}</pre></div>@endforeach</div></details>@endif
                    </div>
                @empty
                    <div class="empty-state p-5"><i class="bi bi-clipboard2-check fs-2 d-block mb-2"></i>No validation runs yet.@if($canPlan) Use “Validate configuration” to run the controlled checks.@endif</div>
                @endforelse
                </div>
            </div>
        </div>
    </div>

    <div class="col-xl-4">
        @if($canPlan && $deployment->module_key === 'azure/linux_vm')
        <div class="card panel-card mb-4">
            <div class="card-header"><h2 class="h5 mb-0">Change and replan</h2><p class="small text-secondary mb-0">Saved plans are immutable. Change the controlled deployment inputs to generate a replacement.</p></div>
            <div class="card-body">
                <form method="post" action="{{ route('opentofu.replan', $deployment) }}" data-iac-processing="replan">
                    @csrf
                    <div class="mb-3"><label class="form-label" for="replan_region">Region</label><input id="replan_region" class="form-control" value="{{ $deployment->inputs['region'] ?? '' }}" disabled><div class="form-text">The selected subnet is in this region.</div></div>
                    <div class="mb-3"><label class="form-label" for="replan_size">VM size</label><select id="replan_size" name="size" class="form-select" required>@foreach(['Standard_B1s','Standard_B2ats_v2','Standard_B2s','Standard_B2ms','Standard_D2s_v3','Standard_D2s_v4','Standard_D2s_v5'] as $size)<option value="{{ $size }}" @selected(old('size', $deployment->inputs['size'] ?? '') === $size)>{{ $size }}</option>@endforeach</select></div>
                    <div class="alert alert-info small"><i class="bi bi-shield-check me-1"></i>Azure availability, quota, image, subnet, and permissions are checked before the value is saved.</div>
                    <button class="btn btn-primary w-100" type="submit" data-iac-action><i class="bi bi-arrow-repeat me-1"></i>Save &amp; generate replacement plan</button>
                </form>
            </div>
        </div>
        @endif
        <div class="card panel-card mb-4">
            <div class="card-header"><h2 class="h5 mb-0">Deployment details</h2></div>
            <div class="card-body"><dl class="detail-list mb-0"><dt>Cloud account</dt><dd>{{ $deployment->cloudAccount?->name }}</dd><dt>Provider</dt><dd><span class="badge bg-info-subtle text-info-emphasis">{{ strtoupper($deployment->cloud_provider) }}</span></dd><dt>Engine</dt><dd>OpenTofu</dd><dt>Module</dt><dd><code>{{ $deployment->module_key }}</code> v{{ $deployment->module_version }}</dd><dt>State backend</dt><dd>{{ ucfirst($deployment->state_backend_type) }}</dd><dt>Configuration</dt><dd><code title="{{ $deployment->configuration_hash }}">{{ substr($deployment->configuration_hash, 0, 12) }}…</code></dd><dt>Created by</dt><dd>{{ $deployment->creator?->name }}</dd><dt>Created</dt><dd>{{ $deployment->created_at->format('d M Y H:i:s') }}</dd></dl></div>
        </div>
        @if($canDestroy && in_array($deployment->status, ['active', 'drifted'], true) && $deployment->resources->isNotEmpty())
        <div class="card panel-card mb-4 border-danger">
            <div class="card-header bg-danger-subtle"><h2 class="h5 text-danger mb-0"><i class="bi bi-radioactive me-1"></i>Danger zone</h2></div>
            <div class="card-body">
                <p class="small">Generate a review-only destroy plan for resources owned by this OpenTofu state. Generation does not remove anything; approval is a separate typed-confirmation step.</p>
                <form method="post" action="{{ route('opentofu.destroy-plan', $deployment) }}" data-iac-processing="destroyPlan">
                    @csrf
                    <button class="btn btn-outline-danger w-100" data-iac-action><i class="bi bi-file-earmark-x me-1"></i>Generate destroy plan</button>
                </form>
            </div>
        </div>
        @endif
        <div class="card panel-card">
            <div class="card-header"><h2 class="h5 mb-0">Managed resources</h2><p class="small text-secondary mb-0">Sanitized projection from the latest successful OpenTofu state.</p></div>
            <div class="list-group list-group-flush">
                @forelse($deployment->resources as $resource)
                @php
                    $isVirtualMachine = in_array($resource->resource_type, ['azurerm_linux_virtual_machine', 'aws_instance', 'google_compute_instance'], true);
                    $isNetworkInterface = in_array($resource->resource_type, ['azurerm_network_interface', 'aws_network_interface', 'google_compute_network'], true);
                    $linkedVirtualMachine = $isVirtualMachine
                        && $deployment->virtualMachine
                        && $deployment->virtualMachine->external_id === $resource->external_id
                            ? $deployment->virtualMachine
                            : null;
                    $resourceIcon = $isVirtualMachine ? 'bi-server' : ($isNetworkInterface ? 'bi-ethernet' : 'bi-box');
                    $resourceIconClass = $isVirtualMachine ? 'text-primary' : ($isNetworkInterface ? 'text-info' : 'text-secondary');
                    $resourceLabel = $isVirtualMachine ? 'Virtual machine' : ($isNetworkInterface ? 'Network interface' : str($resource->resource_type)->replace('_', ' ')->title());
                @endphp
                <div class="list-group-item d-flex align-items-start gap-3">
                    <div class="rounded bg-light border d-flex align-items-center justify-content-center flex-shrink-0" style="width:2.5rem;height:2.5rem" aria-hidden="true"><i class="bi {{ $resourceIcon }} {{ $resourceIconClass }} fs-5"></i></div>
                    <div class="min-w-0 flex-grow-1">
                        <div class="d-flex justify-content-between align-items-start gap-2">
                            <div class="fw-semibold">
                                @if($linkedVirtualMachine)<a href="{{ route('virtual-machines.show', $linkedVirtualMachine) }}" class="text-decoration-none">{{ $resource->display_name ?: $linkedVirtualMachine->name }}</a>
                                @else{{ $resource->display_name ?: $resource->address }}
                                @endif
                            </div>
                            @if($linkedVirtualMachine)<a href="{{ route('virtual-machines.show', $linkedVirtualMachine) }}" class="btn btn-sm btn-outline-primary flex-shrink-0" aria-label="View virtual machine {{ $linkedVirtualMachine->name }}">View <i class="bi bi-arrow-right ms-1"></i></a>@endif
                        </div>
                        <div class="small text-secondary mt-1">{{ $resourceLabel }} · {{ strtoupper($resource->provider_name ?: $resource->cloud_provider) }}</div>
                        <code class="small text-break d-block mt-1">{{ $resource->address }}</code>
                    </div>
                </div>
                @empty
                <div class="empty-state p-4"><i class="bi bi-box-seam me-1"></i>No applied resources discovered yet.</div>
                @endforelse
            </div>
        </div>
    </div>
</div>

<div class="modal fade" id="iacHelpModal" tabindex="-1" aria-labelledby="iacHelpTitle" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-scrollable modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <div><h2 class="modal-title h4" id="iacHelpTitle">Understanding this OpenTofu page</h2><p class="text-secondary small mb-0">A plain-English guide to plans and execution history.</p></div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <section class="mb-4">
                    <h3 class="h5"><i class="bi bi-signpost-split text-primary me-2"></i>What is a saved plan?</h3>
                    <p>A plan is a saved preview of what OpenTofu intends to do. Generating a plan does not create, change or remove cloud resources. After review and approval, IntelliconOps applies that exact encrypted plan.</p>
                    <div class="row g-2">
                        <div class="col-sm-6"><div class="border rounded p-3 h-100"><strong class="text-success">Add</strong><div class="small text-secondary mt-1">New resources that will be created, such as a VM or network interface.</div></div></div>
                        <div class="col-sm-6"><div class="border rounded p-3 h-100"><strong class="text-warning-emphasis">Change</strong><div class="small text-secondary mt-1">Existing resources that will be updated without being recreated.</div></div></div>
                        <div class="col-sm-6"><div class="border rounded p-3 h-100"><strong class="text-danger">Replace</strong><div class="small text-secondary mt-1">A resource that must be removed and recreated. This can cause interruption.</div></div></div>
                        <div class="col-sm-6"><div class="border rounded p-3 h-100"><strong class="text-danger">Destroy</strong><div class="small text-secondary mt-1">Existing resources that will be permanently removed if the plan is approved.</div></div></div>
                    </div>
                </section>
                <section class="mb-4">
                    <h3 class="h5"><i class="bi bi-table text-primary me-2"></i>Reading the resource table</h3>
                    <dl class="row small mb-0">
                        <dt class="col-sm-3">Action</dt><dd class="col-sm-9">What OpenTofu proposes: create, update, replace, delete, read or no change.</dd>
                        <dt class="col-sm-3">Resource</dt><dd class="col-sm-9">The type of cloud item and its unique address inside this deployment.</dd>
                        <dt class="col-sm-3">Provider</dt><dd class="col-sm-9">The cloud platform responsible for the resource, such as Azure, AWS or GCP.</dd>
                        <dt class="col-sm-3">Changed fields</dt><dd class="col-sm-9">The important settings that differ between the current and proposed configuration.</dd>
                    </dl>
                </section>
                <section class="mb-4">
                    <h3 class="h5"><i class="bi bi-shield-lock text-primary me-2"></i>Plan identity, approval and expiry</h3>
                    <ul class="mb-0">
                        <li><strong>{{ $latestPlan ? 'Plan '.substr($latestPlan->plan_hash, 0, 12).'…' : 'Plan fingerprint' }}</strong> is a shortened identifier for the exact saved plan.</li>
                        <li><strong>Approved</strong> means an authorized user accepted that exact plan. Editing deployment values requires a new replacement plan.</li>
                        <li><strong>Expires</strong> is the safety deadline for using a plan. This prevents an old preview being applied after cloud conditions or configuration may have changed.</li>
                    </ul>
                </section>
                <section>
                    <h3 class="h5"><i class="bi bi-clock-history text-primary me-2"></i>Understanding execution history</h3>
                    <p>Runs are shown newest first. The blue <strong>Latest run</strong> marker identifies the current top entry. Grey <strong>Earlier run</strong> entries are retained for audit and troubleshooting.</p>
                    <dl class="row small mb-0">
                        <dt class="col-sm-3">Validate</dt><dd class="col-sm-9">Checks the controlled files and settings. It does not change the cloud.</dd>
                        <dt class="col-sm-3">Plan</dt><dd class="col-sm-9">Calculates and saves a preview. It does not change the cloud.</dd>
                        <dt class="col-sm-3">Apply</dt><dd class="col-sm-9">Uses the approved saved plan to make cloud changes, capture outputs and synchronize IntelliconOps inventory.</dd>
                        <dt class="col-sm-3">Drift</dt><dd class="col-sm-9">Refreshes live cloud state and reports differences. It never applies or remediates changes automatically.</dd>
                        <dt class="col-sm-3">Destroy plan</dt><dd class="col-sm-9">Creates an encrypted, reviewable list of state-owned resources to remove. It does not delete anything.</dd>
                        <dt class="col-sm-3">Destroy</dt><dd class="col-sm-9">Permanently removes resources only after the exact saved destroy plan is explicitly approved.</dd>
                        <dt class="col-sm-3">Run number</dt><dd class="col-sm-9">A simple sequence number for this deployment. Higher numbers are newer.</dd>
                    </dl>
                </section>
            </div>
            <div class="modal-footer"><button type="button" class="btn btn-primary" data-bs-dismiss="modal">Got it</button></div>
        </div>
    </div>
</div>

@if($canPlan)
<div class="modal fade" id="iacProcessingModal" tabindex="-1" aria-labelledby="iacProcessingTitle" aria-describedby="iacProcessingDescription" aria-hidden="true" data-bs-backdrop="static" data-bs-keyboard="false">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 shadow-lg">
            <div class="modal-body p-4 p-md-5 text-center">
                <div class="spinner-border text-primary mb-4" style="width:3rem;height:3rem" role="status"><span class="visually-hidden">Processing OpenTofu request</span></div>
                <h2 id="iacProcessingTitle" class="h4 mb-2">Processing OpenTofu request</h2>
                <p id="iacProcessingDescription" class="text-secondary mb-3">Preparing the controlled configuration…</p>
                <div class="progress mb-3" role="progressbar" aria-label="OpenTofu request in progress">
                    <div class="progress-bar progress-bar-striped progress-bar-animated" style="width:100%"></div>
                </div>
                <p class="small text-secondary mb-0"><i class="bi bi-hourglass-split me-1"></i>This can take several minutes. Please keep this page open.</p>
            </div>
        </div>
    </div>
</div>
@endif
@endsection

@if($canPlan)
@push('scripts')
<script>
document.addEventListener('DOMContentLoaded', () => {
    const modalElement = document.getElementById('iacProcessingModal');
    const title = document.getElementById('iacProcessingTitle');
    const description = document.getElementById('iacProcessingDescription');
    const actionButtons = [...document.querySelectorAll('[data-iac-action]')];
    let processing = false;

    const content = {
        validate: {
            title: 'Validating configuration',
            description: 'OpenTofu is initialising providers, checking formatting, and validating the controlled module.',
        },
        plan: {
            title: 'Generating infrastructure plan',
            description: 'OpenTofu is validating the configuration, querying the cloud provider, and calculating proposed changes.',
        },
        replan: {
            title: 'Checking changes and generating plan',
            description: 'Azure is checking placement and quota before OpenTofu generates an immutable replacement plan.',
        },
        drift: {
            title: 'Checking infrastructure drift',
            description: 'OpenTofu is refreshing live cloud state and safely comparing it with the controlled configuration. No changes will be applied.',
        },
        destroyPlan: {
            title: 'Generating governed destroy plan',
            description: 'OpenTofu is calculating the exact state-owned resources proposed for removal. Nothing is being deleted.',
        },
        destroy: {
            title: 'Applying approved destroy plan',
            description: 'OpenTofu is applying the exact encrypted destroy plan you approved. Do not close this page.',
        },
    };

    document.querySelectorAll('form[data-iac-processing]').forEach(form => {
        form.addEventListener('submit', event => {
            if (processing) {
                event.preventDefault();
                return;
            }
            processing = true;
            const operation = form.dataset.iacProcessing;
            const copy = content[operation] || content.validate;
            title.textContent = copy.title;
            description.textContent = copy.description;
            actionButtons.forEach(button => {
                button.disabled = true;
                button.setAttribute('aria-disabled', 'true');
            });
            bootstrap.Modal.getOrCreateInstance(modalElement, {
                backdrop: 'static',
                keyboard: false,
            }).show();
        });
    });

    window.addEventListener('pageshow', event => {
        if (!event.persisted) return;
        processing = false;
        actionButtons.forEach(button => {
            button.disabled = false;
            button.removeAttribute('aria-disabled');
        });
        bootstrap.Modal.getInstance(modalElement)?.hide();
    });
});
</script>
@endpush
@endif
