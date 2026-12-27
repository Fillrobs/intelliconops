@extends('layouts.app')
@section('title', $virtualMachine->name)

@push('styles')
<link href="https://cdn.jsdelivr.net/npm/datatables.net-bs5@2.3.8/css/dataTables.bootstrap5.min.css" rel="stylesheet">
@endpush

@push('vendor-scripts')
<script src="https://cdn.jsdelivr.net/npm/datatables.net@2.3.8/js/dataTables.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/datatables.net-bs5@2.3.8/js/dataTables.bootstrap5.min.js"></script>
@endpush

@section('content')
<div class="d-flex justify-content-between align-items-start gap-3 mb-4">
    <div><a href="{{ route('virtual-machines.index') }}" class="small text-decoration-none"><i class="bi bi-arrow-left"></i> Virtual machines</a><h1 class="page-title"><i class="bi bi-server text-primary me-2"></i>{{ $virtualMachine->name }}</h1><span class="status status-{{ $virtualMachine->status }}">{{ str($virtualMachine->status)->replace('_',' ') }}</span></div>
    @can('manage',$virtualMachine)
    <div class="d-flex flex-wrap gap-2 justify-content-end">
        @if($virtualMachine->azureBastionUrl())
        <a class="btn btn-outline-primary" href="{{ $virtualMachine->azureBastionUrl() }}" target="_blank" rel="noopener noreferrer"><i class="bi bi-box-arrow-up-right me-1"></i>Open Bastion SSH</a>
        @elseif($virtualMachine->private_ip && $virtualMachine->status === 'running')
        <button class="btn btn-outline-primary" onclick="navigator.clipboard.writeText('ssh -i .local/aws/intelliconops-key.pem {{ $virtualMachine->provider === 'aws' ? 'ubuntu' : 'intelliconops' }}{!! '@'.$virtualMachine->private_ip !!}');this.textContent='Copied!';setTimeout(()=>this.textContent='SSH Connect',1500)"><i class="bi bi-terminal me-1"></i>SSH Connect</button>
        @if(auth()->user()->hasPermission('console.use'))
        <button class="btn btn-outline-success" onclick="openTerminal('{{ $virtualMachine->private_ip }}', '{{ $virtualMachine->provider }}', '{{ route('virtual-machines.console.grant', $virtualMachine) }}')"><i class="bi bi-display me-1"></i>Open Terminal</button>
        @endif
        @endif
        <form class="d-flex gap-2" method="post" action="{{ route('virtual-machines.actions',$virtualMachine) }}">@csrf
            <select class="form-select" name="action">@foreach(['start','stop','restart','sync','delete'] as $action)<option>{{ $action }}</option>@endforeach</select>
            <button class="btn btn-primary" onclick="return confirm('Queue this cloud action?')">Run</button>
        </form>
    </div>
    @endcan
</div>
<div class="row g-3">
    <div class="col-lg-4"><div class="card panel-card h-100"><div class="card-header"><h2 class="h5 mb-0">Resource</h2></div><div class="card-body"><dl class="detail-list mb-0">
        <dt>Group</dt><dd>@if($virtualMachine->group)<a href="{{ route('groups.show',$virtualMachine->group) }}">{{ $virtualMachine->group->name }}</a>@else<span class="text-secondary">—</span>@endif</dd><dt>Owner</dt><dd>{{ $virtualMachine->owner?->name ?? '—' }}</dd><dt>Provider</dt><dd class="text-capitalize">{{ $virtualMachine->provider }}</dd><dt>Cloud account</dt><dd>{{ $virtualMachine->cloudAccount?->name ?? '—' }}</dd>@if($virtualMachine->cloudTarget)<dt>Infrastructure target</dt><dd><a href="{{ route('cloud-targets.show', $virtualMachine->cloudTarget) }}">{{ $virtualMachine->cloudTarget->name }}</a></dd>@endif<dt>External ID</dt><dd><code>{{ $virtualMachine->external_id ?: 'Not provisioned' }}</code></dd>@if($virtualMachine->blueprint)<dt>Blueprint</dt><dd><a href="{{ route('blueprints.show', $virtualMachine->blueprint) }}">{{ $virtualMachine->blueprint->label }} v{{ $virtualMachine->blueprint->version }}</a></dd>@endif
    </dl></div></div></div>
    <div class="col-lg-4"><div class="card panel-card h-100"><div class="card-header"><h2 class="h5 mb-0">Configuration</h2></div><div class="card-body"><dl class="detail-list mb-0">
        <dt>Region</dt><dd>{{ $virtualMachine->region }}</dd><dt>Resource group</dt><dd>{{ $virtualMachine->resource_group_name }}</dd><dt>Size</dt><dd><code>{{ $virtualMachine->size }}</code></dd><dt>Image</dt><dd><code>{{ $virtualMachine->image }}</code></dd><dt>OS disk</dt><dd>{{ $virtualMachine->os_disk_gb }} GB</dd>
    </dl></div></div></div>
    <div class="col-lg-4"><div class="card panel-card h-100"><div class="card-header"><h2 class="h5 mb-0">Connectivity</h2></div><div class="card-body"><dl class="detail-list mb-0">
        <dt>Private IP</dt><dd>{{ $virtualMachine->private_ip ?: 'Pending' }}</dd><dt>Public IP</dt><dd>{{ $virtualMachine->public_ip ?: 'None' }}</dd><dt>Last synchronised</dt><dd>{{ $virtualMachine->last_synced_at?->diffForHumans() ?? 'Never' }}</dd><dt>Subnet</dt><dd><code>{{ $virtualMachine->network['subnet_id'] ?? 'Provider default' }}</code></dd>
    </dl>
    @if($virtualMachine->private_ip && $virtualMachine->status === 'running')
    <div class="border-top pt-3 mt-3">
        <div class="small text-secondary mb-1">SSH via WireGuard tunnel</div>
        <code class="d-block bg-light p-2 rounded small" id="ssh-command">ssh -i .local/aws/intelliconops-key.pem {{ $virtualMachine->provider === 'aws' ? 'ubuntu' : 'intelliconops' }}@{{ $virtualMachine->private_ip }}</code>
        <button class="btn btn-sm btn-outline-secondary mt-2" onclick="navigator.clipboard.writeText(document.getElementById('ssh-command').textContent); this.textContent='Copied!'; setTimeout(()=>this.textContent='Copy',1500)">Copy</button>
    </div>
    @endif
    </div></div></div>
</div>

@if(!empty($maintenanceActions))
<div class="card panel-card mt-3">
    <div class="card-header"><h2 class="h5 mb-0"><i class="bi bi-wrench-adjustable me-2"></i>Blueprint maintenance</h2></div>
    <div class="list-group list-group-flush">
        @foreach($maintenanceActions as $action)
        <div class="list-group-item d-flex align-items-center justify-content-between gap-3">
            <div>
                <div class="fw-semibold">{{ $action['label'] }}</div>
                @if(!empty($action['description']))<div class="small text-secondary">{{ $action['description'] }}</div>@endif
            </div>
            @can('manage',$virtualMachine)
            <form method="post" action="{{ route('virtual-machines.maintenance', [$virtualMachine, $action['key']]) }}">@csrf
                <button class="btn btn-sm btn-outline-primary">Run</button>
            </form>
            @endcan
        </div>
        @endforeach
    </div>
</div>
@endif

@if($virtualMachine->iacDeployment)
{{-- OpenTofu-managed infrastructure related to this VM. The list automatically
     includes future resources synchronized from the deployment state. --}}
<div class="card panel-card mt-3">
    <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
        <div><h2 class="h5 mb-0"><i class="bi bi-diagram-3 me-2"></i>Related infrastructure</h2><p class="small text-secondary mb-0">Resources managed with this virtual machine by OpenTofu.</p></div>
        @if(auth()->user()->hasPermission('iac.view') || auth()->user()->hasPermission('iac.plan'))
        <a href="{{ route('opentofu.show', $virtualMachine->iacDeployment) }}" class="btn btn-sm btn-outline-primary"><i class="bi bi-box-arrow-up-right me-1"></i>View OpenTofu deployment</a>
        @endif
    </div>
    <div class="list-group list-group-flush">
        @forelse($virtualMachine->iacDeployment->resources as $resource)
        @php
            $isVirtualMachine = in_array($resource->resource_type, ['azurerm_linux_virtual_machine', 'aws_instance', 'google_compute_instance'], true);
            $isNetworkInterface = in_array($resource->resource_type, ['azurerm_network_interface', 'aws_network_interface', 'google_compute_network'], true);
            $isPublicIp = str_contains($resource->resource_type, 'public_ip');
            $isDisk = str_contains($resource->resource_type, 'disk') || str_contains($resource->resource_type, 'volume');
            $resourceIcon = match(true) {
                $isVirtualMachine => 'bi-server',
                $isNetworkInterface => 'bi-ethernet',
                $isPublicIp => 'bi-globe2',
                $isDisk => 'bi-device-hdd',
                default => 'bi-box',
            };
            $resourceColour = match(true) {
                $isVirtualMachine => 'text-primary',
                $isNetworkInterface => 'text-info',
                $isPublicIp => 'text-success',
                $isDisk => 'text-warning',
                default => 'text-secondary',
            };
            $resourceLabel = match(true) {
                $isVirtualMachine => 'Virtual machine',
                $isNetworkInterface => 'Network interface',
                $isPublicIp => 'Public IP address',
                $isDisk => 'Managed disk',
                default => str($resource->resource_type)->replace('_', ' ')->title(),
            };
        @endphp
        <div class="list-group-item d-flex align-items-start gap-3 py-3">
            <div class="rounded bg-light border d-flex align-items-center justify-content-center flex-shrink-0" style="width:2.75rem;height:2.75rem" aria-hidden="true"><i class="bi {{ $resourceIcon }} {{ $resourceColour }} fs-5"></i></div>
            <div class="flex-grow-1 overflow-hidden">
                <div class="d-flex flex-wrap justify-content-between align-items-start gap-2">
                    <div><div class="fw-semibold">{{ $resource->display_name ?: $resource->address }}</div><div class="small text-secondary">{{ $resourceLabel }} · {{ strtoupper($resource->provider_name ?: $resource->cloud_provider) }}</div></div>
                    @if($isVirtualMachine)<span class="badge bg-primary-subtle text-primary-emphasis">This VM</span>@endif
                </div>
                <code class="small text-break d-block mt-2">{{ $resource->address }}</code>
                @if($resource->external_id)<div class="small text-secondary text-break mt-1" title="Provider resource ID">{{ $resource->external_id }}</div>@endif
            </div>
        </div>
        @empty
        <div class="empty-state p-4"><i class="bi bi-box-seam me-1"></i>No related resources have been synchronized yet.</div>
        @endforelse
    </div>
</div>
@endif

{{-- Cost estimate --}}
<div class="card panel-card mt-3">
    <div class="card-header d-flex justify-content-between align-items-center">
        <h2 class="h5 mb-0"><i class="bi bi-currency-dollar me-2"></i>Estimated monthly cost</h2>
        @can('manage', $virtualMachine)
        <form method="post" action="{{ route('virtual-machines.refresh-cost', $virtualMachine) }}" class="d-inline">
            @csrf
            <button type="submit" class="btn btn-sm btn-outline-secondary"><i class="bi bi-arrow-repeat me-1"></i>Refresh cost</button>
        </form>
        @endcan
    </div>
    <div class="card-body">
        @if($virtualMachine->monthly_cost_estimate)
        <div class="fs-4 fw-bold text-success mb-2">
            ${{ number_format($virtualMachine->monthly_cost_estimate, 2) }}
            <small class="text-secondary fs-6 fw-normal">/ month ({{ $virtualMachine->cost_currency ?? 'USD' }})</small>
        </div>
        @if($virtualMachine->cost_breakdown)
        <table class="table table-sm mb-1">
            <thead><tr><th>Item</th><th class="text-end">Unit price</th><th class="text-end">Qty</th><th class="text-end">Subtotal</th></tr></thead>
            <tbody>
                @foreach($virtualMachine->cost_breakdown as $b)
                <tr>
                    <td>{{ $b['item'] }}</td>
                    <td class="text-end small">${{ number_format($b['unit_price'] ?? 0, 4) }}/{{ $b['unit'] }}</td>
                    <td class="text-end small">{{ $b['quantity'] }}</td>
                    <td class="text-end fw-semibold">${{ number_format($b['subtotal'], 2) }}</td>
                </tr>
                @endforeach
            </tbody>
        </table>
        @endif
        <p class="small text-secondary mb-0"><i class="bi bi-info-circle me-1"></i>Pay-as-you-go retail estimate. Actual costs depend on usage, networking, and any discounts.</p>
        @else
        <p class="text-secondary mb-0"><i class="bi bi-info-circle me-1"></i>No cost estimate yet. Click <strong>Refresh cost</strong> to calculate one.</p>
        @endif
    </div>
</div>

{{-- Schedules --}}
@php $schedules = $virtualMachine->schedules; @endphp
<div class="card panel-card mt-3">
    <div class="card-header d-flex justify-content-between align-items-center">
        <h2 class="h5 mb-0"><i class="bi bi-calendar-week me-2"></i>Schedules</h2>
    </div>
    <div class="card-body p-0">
        @if($schedules->isNotEmpty())
        <table class="table table-sm mb-0">
            <thead><tr><th class="ps-3">Action</th><th>Time</th><th>Days</th><th>Status</th><th class="text-end pe-3"></th></tr></thead>
            <tbody>
            @foreach($schedules as $sched)
            <tr>
                <td class="ps-3"><span class="badge bg-{{ $sched->action === 'start' ? 'success' : 'warning' }}">{{ ucfirst($sched->action) }}</span></td>
                <td>{{ $sched->time }}</td>
                <td><span class="small">{{ $sched->days_label }}</span></td>
                <td>
                    @if($sched->enabled) <span class="badge bg-success">Active</span>
                    @else <span class="badge bg-secondary">Paused</span> @endif
                </td>
                <td class="text-end pe-3">
                    <form method="post" action="{{ route('virtual-machines.schedules.toggle', [$virtualMachine, $sched]) }}" class="d-inline">
                        @csrf
                        <button type="submit" class="btn btn-sm btn-outline-secondary">{{ $sched->enabled ? 'Pause' : 'Resume' }}</button>
                    </form>
                    <form method="post" action="{{ route('virtual-machines.schedules.destroy', [$virtualMachine, $sched]) }}" class="d-inline" onsubmit="return confirm('Delete this schedule?')">
                        @csrf @method('DELETE')
                        <button type="submit" class="btn btn-sm btn-outline-danger"><i class="bi bi-trash"></i></button>
                    </form>
                </td>
            </tr>
            @endforeach
            </tbody>
        </table>
        @else
        <p class="text-secondary p-3 mb-0">No schedules configured. Add a schedule to automatically start or stop this VM on specific days.</p>
        @endif
    </div>
    @can('manage', $virtualMachine)
    <div class="card-footer bg-light">
        <form method="post" action="{{ route('virtual-machines.schedules.store', $virtualMachine) }}" class="row g-2 align-items-end">
            @csrf
            <div class="col-auto"><label class="form-label small">Action</label>
                <select name="action" class="form-select form-select-sm"><option value="start">Start</option><option value="stop">Stop</option></select></div>
            <div class="col-auto"><label class="form-label small">Time (24h)</label>
                <input type="time" name="time" class="form-control form-control-sm" value="07:00" required></div>
            <div class="col-auto"><label class="form-label small">Days</label>
                <div class="d-flex gap-1 flex-wrap" style="max-width:280px;">
                    @foreach(['Mon','Tue','Wed','Thu','Fri','Sat','Sun'] as $i => $day)
                    <label class="small" style="cursor:pointer;"><input type="checkbox" name="days[]" value="{{ $i+1 }}" @checked($i < 5)> {{ $day }}</label>
                    @endforeach
                </div></div>
            <div class="col-auto"><button type="submit" class="btn btn-primary btn-sm" data-processing-label="Adding…"><i class="bi bi-plus-lg me-1"></i> Add</button></div>
        </form>
    </div>
    @endcan
</div>

{{-- Lease --}}
<div class="card panel-card mt-3">
    <div class="card-header d-flex justify-content-between align-items-center">
        <h2 class="h5 mb-0"><i class="bi bi-clock-history me-2"></i>Lease
            <button type="button" class="btn btn-sm btn-link p-0 ms-1 align-baseline" data-bs-toggle="modal" data-bs-target="#helpLeaseModal" title="What is a lease?"><i class="bi bi-question-circle-fill text-info small"></i></button>
        </h2>
        @if($virtualMachine->lease_status)
            <span class="badge bg-{{ $virtualMachine->lease_status['is_expired'] ? 'danger' : ($virtualMachine->lease_status['is_critical'] ? 'warning' : 'info') }}">
                {{ $virtualMachine->lease_status['label'] }}
            </span>
        @else
            <span class="badge bg-secondary">No lease set</span>
        @endif
    </div>
    <div class="card-body">
        @if($virtualMachine->lease_status)
            <p class="mb-2">
                @if($virtualMachine->lease_status['is_expired'])
                    <span class="text-danger fw-semibold">This VM lease expired on {{ $virtualMachine->lease_status['expires_at'] }}.</span>
                @else
                    Lease expires <strong>{{ $virtualMachine->lease_expires_at->format('d M Y') }}</strong>
                    ({{ $virtualMachine->lease_expires_at->diffForHumans() }}).
                @endif
            </p>
        @else
            <p class="text-secondary mb-2">No lease has been set for this VM. Set an expiry date to enable automatic lease tracking and notifications.</p>
        @endif

        @can('manage', $virtualMachine)
        <form method="post" action="{{ route('virtual-machines.extend-lease', $virtualMachine) }}" class="row g-2 align-items-end">
            @csrf
            <div class="col-auto">
                <label class="form-label small">Set / extend lease</label>
                <input type="date" name="lease_expires_at" class="form-control form-control-sm"
                       min="{{ now()->addDay()->format('Y-m-d') }}"
                       value="{{ old('lease_expires_at', $virtualMachine->lease_expires_at?->format('Y-m-d') ?? now()->addDays(30)->format('Y-m-d')) }}">
            </div>
            <div class="col-auto">
                <button type="submit" class="btn btn-outline-primary btn-sm" data-processing-label="Saving…">
                    <i class="bi bi-calendar-check me-1"></i> Save lease
                </button>
            </div>
            @if($virtualMachine->lease_expires_at)
            <div class="col-auto">
                <button type="submit" name="clear_lease" value="1" class="btn btn-outline-secondary btn-sm"
                        form="clear-lease-form">Clear lease</button>
            </div>
            @endif
        </form>
        @if($virtualMachine->lease_expires_at)
        <form method="post" action="{{ route('virtual-machines.extend-lease', $virtualMachine) }}" id="clear-lease-form" class="d-none">
            @csrf
            <input type="hidden" name="clear_lease" value="1">
        </form>
        @endif
        @endcan
    </div>
</div>

@if($virtualMachine->origin === 'managed')
<div class="card panel-card mt-3">
    <div class="card-header d-flex justify-content-between align-items-center">
        <h2 class="h5 mb-0">Configuration drift
            <button type="button" class="btn btn-sm btn-link p-0 ms-1 align-baseline" data-bs-toggle="modal" data-bs-target="#helpDriftModal" title="What is configuration drift?"><i class="bi bi-question-circle-fill text-info small"></i></button>
        </h2>
        <span class="badge bg-{{ $virtualMachine->drift_status === 'in_sync' ? 'success' : ($virtualMachine->drift_status === 'drifted' ? 'warning' : 'secondary') }}">
            {{ $virtualMachine->drift_status === 'in_sync' ? 'In Sync' : ($virtualMachine->drift_status === 'drifted' ? 'Drifted' : 'Unknown') }}
        </span>
    </div>
    <div class="card-body">
        <p class="text-secondary small">Drift detection compares the desired configuration against the live state observed from {{ strtoupper($virtualMachine->provider) }}. Imported VMs do not have a desired state and are not checked for drift.</p>
        @if($virtualMachine->desired_state && $virtualMachine->observed_state)
            <div class="row g-3">
                @php
                    $driftFields = [
                        ['field' => 'size', 'label' => 'VM Size'],
                        ['field' => 'image', 'label' => 'Image'],
                        ['field' => 'os_disk_gb', 'label' => 'OS Disk (GB)'],
                        ['field' => 'private_ip', 'label' => 'Private IP'],
                        ['field' => 'public_ip', 'label' => 'Public IP'],
                        ['field' => 'status', 'label' => 'Power State'],
                    ];
                @endphp
                @foreach($driftFields as $df)
                    @php
                        $desired = $virtualMachine->desired_state[$df['field']] ?? null;
                        $observed = $virtualMachine->observed_state[$df['field']] ?? null;
                        $isDrifted = $desired !== null && $desired != $observed;
                    @endphp
                    <div class="col-md-4">
                        <div class="small text-secondary">{{ $df['label'] }}</div>
                        <div class="d-flex align-items-center gap-2">
                            <span class="fw-semibold text-{{ $isDrifted ? 'warning' : 'success' }}">{{ $observed ?? '—' }}</span>
                            @if($isDrifted)
                                <span class="small text-secondary text-decoration-line-through">{{ $desired }}</span>
                                <i class="bi bi-exclamation-triangle text-warning" title="Drifted from desired state"></i>
                            @endif
                        </div>
                    </div>
                @endforeach
            </div>
        @else
            <p class="text-secondary mb-0">Run a drift detection scan to populate observed state.</p>
        @endif
        <form method="post" action="{{ route('virtual-machines.detect-drift', $virtualMachine) }}" class="mt-2">
            @csrf
            <button type="submit" class="btn btn-outline-primary btn-sm">
                <i class="bi bi-arrow-repeat me-1"></i> Detect drift now
            </button>
        </form>
    </div>
</div>
@endif

@can('manage', $virtualMachine)
<div class="card panel-card mt-3" id="ai-day2-card">
    <div class="card-header d-flex justify-content-between align-items-center gap-3">
        <div>
            <h2 class="h5 mb-1"><i class="bi bi-stars me-2"></i>AI Day-2 Assistant</h2>
            <p class="text-secondary small mb-0">Generate a controlled plan, validate it, approve it, then execute it through Ansible.</p>
        </div>
        <span class="badge bg-secondary" id="ai-day2-driver">Checking…</span>
    </div>
    <div class="card-body">
        <label for="ai-day2-prompt" class="form-label">What would you like IntelliconOps to do?</label>
        <textarea id="ai-day2-prompt" class="form-control" rows="3" maxlength="2000" placeholder="Install Apache, publish a Hello World page, and verify it on port 80"></textarea>
        <div class="d-flex flex-wrap gap-2 align-items-center mt-2">
            <button type="button" class="btn btn-primary" id="ai-day2-generate" disabled><i class="bi bi-stars me-1"></i>Generate</button>
            <select id="ai-day2-template-picker" class="form-select form-select-sm" style="max-width:22rem"><option value="">Reusable Day-2 action…</option></select>
            <button type="button" class="btn btn-outline-primary btn-sm" id="ai-day2-apply-template" disabled>Apply action</button>
            <a class="btn btn-outline-secondary btn-sm ms-auto" href="{{ route('virtual-machines.ansible-studio', $virtualMachine) }}"><i class="bi bi-code-square me-1"></i>Ansible Studio</a>
        </div>

        <div id="ai-day2-error" class="alert alert-danger d-none mt-3 mb-0" role="alert"></div>
        <div id="ai-day2-result" class="border rounded p-3 mt-3 d-none" aria-live="polite">
            <div class="d-flex flex-wrap justify-content-between gap-2">
                <strong id="ai-summary-text"></strong>
                <div><span id="ai-risk-badge" class="badge bg-secondary"></span> <span id="ai-status-badge" class="badge bg-secondary"></span> <span id="ai-template-badge" class="badge bg-success d-none"></span></div>
            </div>
            <div id="ai-operations-list" class="small mt-2"></div>
            <div class="d-flex flex-wrap gap-2 mt-3">
                <button type="button" class="btn btn-success btn-sm d-none" id="ai-day2-approve">Approve</button>
                <button type="button" class="btn btn-primary btn-sm d-none" id="ai-day2-execute"><i class="bi bi-play-fill me-1"></i>Execute</button>
                <button type="button" class="btn btn-outline-danger btn-sm d-none" id="ai-day2-cancel">Cancel</button>
                <button type="button" class="btn btn-outline-primary btn-sm d-none" id="ai-day2-re-execute"><i class="bi bi-arrow-repeat me-1"></i>Re-execute</button>
                <button type="button" class="btn btn-outline-warning btn-sm d-none" id="ai-day2-rollback">Generate rollback</button>
                <button type="button" class="btn btn-outline-primary btn-sm d-none" id="ai-day2-remediate" title="Create a separate, reviewable fix proposal from failed diagnostic evidence. It will not execute automatically.">Propose fix from evidence</button>
                <button type="button" class="btn btn-outline-success btn-sm d-none" id="ai-day2-save-template">Save as Day-2 action</button>
                @if(auth()->user()->isAdministrator())<button type="button" class="btn btn-outline-success btn-sm d-none" id="ai-day2-save-blueprint">Save as Blueprint</button>@endif
                <button type="button" class="btn btn-outline-secondary btn-sm d-none" id="ai-day2-toggle-details" data-bs-toggle="collapse" data-bs-target="#ai-day2-code" aria-controls="ai-day2-code" aria-expanded="false"><i class="bi bi-chevron-down me-1"></i><span>Show details</span></button>
            </div>
            <div class="collapse mt-3" id="ai-day2-code">
                <ul class="nav nav-tabs" role="tablist"><li class="nav-item"><button class="nav-link active" data-bs-toggle="tab" data-bs-target="#ai-plan-pane">Plan</button></li><li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#ai-ansible-pane">Ansible</button></li><li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#ai-verify-pane">Verification</button></li><li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#ai-log-pane">Execution log</button></li><li class="nav-item d-none" id="ai-artifacts-tab-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#ai-artifacts-pane">Artifacts</button></li></ul>
                <div class="tab-content bg-dark text-light p-3"><div class="tab-pane fade show active" id="ai-plan-pane"><pre id="ai-plan-json" class="mb-0 text-wrap"></pre></div><div class="tab-pane fade" id="ai-ansible-pane"><pre id="ai-ansible-text" class="mb-0"></pre></div><div class="tab-pane fade" id="ai-verify-pane"><pre id="ai-verify-text" class="mb-0 text-wrap"></pre></div><div class="tab-pane fade" id="ai-log-pane"><pre id="ai-log-text" class="mb-0 text-wrap"></pre></div><div class="tab-pane fade" id="ai-artifacts-pane"><div id="ai-artifacts-list"></div><pre id="ai-artifact-preview" class="mb-0 mt-3 text-wrap d-none"></pre></div></div>
            </div>
        </div>
    </div>
    <div class="card-footer">
        <div class="d-flex justify-content-between mb-2"><strong class="small">Operation history</strong><button type="button" class="btn btn-link btn-sm p-0" id="ai-day2-refresh-history">Refresh</button></div>
        <div class="table-responsive">
            <table class="table table-sm align-middle mb-0 w-100" id="ai-day2-history-table">
                <thead><tr><th>Created</th><th>Requester</th><th>Request</th><th>Risk</th><th>Status</th></tr></thead>
                <tbody></tbody>
            </table>
        </div>
    </div>
</div>
@endcan

@if(auth()->user()->hasPermission('console.use') && $virtualMachine->provider === 'azure')
<div class="card panel-card mt-3">
    <div class="card-header d-flex justify-content-between align-items-center gap-3">
        <div><h2 class="h5 mb-1"><i class="bi bi-terminal me-2"></i>Remote OS console</h2><p class="text-secondary small mb-0">Azure Run Command · administrator only · approved templates by default</p></div>
        <span class="status">Stateless</span>
    </div>
    <div class="card-body p-0">
        <div id="remoteConsoleOutput" class="remote-console" role="log" aria-live="polite"><pre class="mb-0">IntelliconOps remote console ready.
Select an approved command template below, or enable break-glass mode for free-form access.</pre></div>
        <form id="remoteConsoleForm" class="p-3 border-top" data-endpoint="{{ route('virtual-machines.console', $virtualMachine) }}" data-templates-url="{{ route('console.templates') }}" data-no-processing="true">
            {{-- Template mode (default) --}}
            <div id="templateMode">
                <div class="row g-2 mb-2">
                    <div class="col-md-6">
                        <label for="templateCategory" class="form-label small">Category</label>
                        <select id="templateCategory" class="form-select form-select-sm">
                            <option value="">All categories</option>
                        </select>
                    </div>
                    <div class="col-md-6">
                        <label for="templateSelect" class="form-label small">Approved template</label>
                        <select id="templateSelect" class="form-select form-select-sm" required>
                            <option value="">— Select a template —</option>
                        </select>
                    </div>
                </div>
                <div id="templateParams" class="mb-2"></div>
                <div class="d-flex justify-content-between align-items-center gap-3">
                    <div class="form-text">Templates are read-only approved commands. Parameters are validated on input.</div>
                    <div class="d-flex gap-2">
                        @if(auth()->user()->can_use_break_glass)
                        <button type="button" id="toggleBreakGlass" class="btn btn-outline-danger btn-sm flex-shrink-0">
                            <i class="bi bi-shield-exclamation me-1"></i> Break-glass
                        </button>
                        @endif
                        <button id="remoteConsoleSubmit" class="btn btn-dark flex-shrink-0"><i class="bi bi-play-fill me-1"></i>Run command</button>
                    </div>
                </div>
            </div>

            {{-- Break-glass mode (hidden by default) --}}
            <div id="breakGlassMode" style="display:none;">
                <div class="alert alert-danger d-flex align-items-center gap-2 mb-2">
                    <i class="bi bi-exclamation-triangle-fill flex-shrink-0"></i>
                    <div class="small">Break-glass mode allows any shell command. Every command is audited with your identity. Use only when no approved template covers your need.</div>
                </div>
                <label for="breakGlassCommand" class="form-label small">Free-form shell command</label>
                <textarea id="breakGlassCommand" class="form-control font-monospace" rows="3" maxlength="4000" placeholder="Enter any shell command..."></textarea>
                <div class="d-flex justify-content-between align-items-center gap-3 mt-2">
                    <button type="button" id="toggleTemplate" class="btn btn-outline-secondary btn-sm flex-shrink-0">
                        <i class="bi bi-arrow-left me-1"></i> Back to templates
                    </button>
                    <button id="breakGlassSubmit" class="btn btn-danger flex-shrink-0"><i class="bi bi-play-fill me-1"></i>Run break-glass</button>
                </div>
            </div>
        </form>
    </div>
</div>
@push('scripts')
<script>
(() => {
    const form = document.getElementById('remoteConsoleForm');
    const output = document.querySelector('#remoteConsoleOutput pre');

    // Template mode elements
    const templateMode = document.getElementById('templateMode');
    if (!templateMode) return;  // console section not rendered (non-Azure or no permission)

    const templateCategory = document.getElementById('templateCategory');
    const templateSelect = document.getElementById('templateSelect');
    const templateParams = document.getElementById('templateParams');
    const templateSubmit = document.getElementById('remoteConsoleSubmit');

    // Break-glass mode elements
    const breakGlassMode = document.getElementById('breakGlassMode');
    const breakGlassCommand = document.getElementById('breakGlassCommand');
    const breakGlassSubmit = document.getElementById('breakGlassSubmit');

    let allTemplates = [];
    let templatesLoaded = false;

    async function loadTemplates() {
        if (templatesLoaded) return;
        try {
            const resp = await fetch(form.dataset.templatesUrl, {
                headers: { 'Accept': 'application/json' }
            });
            const data = await resp.json();
            allTemplates = data.templates || {};
            populateCategories();
            templatesLoaded = true;
        } catch (e) {
            console.error('Failed to load templates:', e);
        }
    }

    function populateCategories() {
        templateCategory.innerHTML = '<option value="">All categories</option>';
        Object.keys(allTemplates).sort().forEach(cat => {
            const opt = document.createElement('option');
            opt.value = cat;
            opt.textContent = cat;
            templateCategory.appendChild(opt);
        });
    }

    function populateTemplates(categoryFilter) {
        templateSelect.innerHTML = '<option value="">— Select a template —</option>';
        Object.entries(allTemplates).forEach(([cat, tmpls]) => {
            if (categoryFilter && cat !== categoryFilter) return;
            const group = document.createElement('optgroup');
            group.label = cat;
            tmpls.forEach(t => {
                const opt = document.createElement('option');
                opt.value = t.name;
                opt.textContent = t.label;
                opt.dataset.description = t.description || '';
                opt.dataset.params = JSON.stringify(t.parameters || {});
                opt.dataset.requiresConfirmation = t.requires_confirmation ? '1' : '0';
                group.appendChild(opt);
            });
            templateSelect.appendChild(group);
        });
    }

    function showParams(option) {
        templateParams.innerHTML = '';
        if (!option) return;
        const params = JSON.parse(option.dataset.params || '{}');
        Object.entries(params).forEach(([key, def]) => {
            const div = document.createElement('div');
            div.className = 'mb-2';
            div.innerHTML = `
                <label class="form-label small">${def.label}${def.required ? ' <span class="text-danger">*</span>' : ''}</label>
                <input type="text" class="form-control form-control-sm font-monospace"
                       name="template_params[${key}]"
                       placeholder="${def.placeholder || ''}"
                       ${def.required ? 'required' : ''}
                       ${def.pattern ? 'pattern="'+def.pattern+'"' : ''}
                       maxlength="200">
            `;
            templateParams.appendChild(div);
        });
    }

    templateCategory.addEventListener('change', () => {
        populateTemplates(templateCategory.value || null);
    });

    templateSelect.addEventListener('change', () => {
        const opt = templateSelect.selectedOptions[0];
        showParams(opt && opt.value ? opt : null);
    });

    // Toggle between template and break-glass
    const toggleBreakGlass = document.getElementById('toggleBreakGlass');
    const toggleTemplate = document.getElementById('toggleTemplate');

    if (toggleBreakGlass) {
        toggleBreakGlass.addEventListener('click', () => {
            templateMode.style.display = 'none';
            breakGlassMode.style.display = 'block';
        });
    }

    if (toggleTemplate) {
        toggleTemplate.addEventListener('click', () => {
            breakGlassMode.style.display = 'none';
            templateMode.style.display = 'block';
        });
    }

    // --- Template mode submit ---
    templateSubmit.addEventListener('click', async (e) => {
        e.preventDefault();
        const opt = templateSelect.selectedOptions[0];
        if (!opt || !opt.value) {
            alert('Please select an approved command template.');
            return;
        }
        if (opt.dataset.requiresConfirmation === '1') {
            if (!confirm(`This template ("${opt.textContent}") will ${opt.dataset.description.toLowerCase()}. Proceed?`)) {
                return;
            }
        }

        const params = {};
        templateParams.querySelectorAll('input').forEach(inp => {
            const match = inp.name.match(/template_params\[(.+)\]/);
            if (match && inp.value.trim()) {
                params[match[1]] = inp.value.trim();
            }
        });

        const body = {
            template_name: opt.value,
            template_params: params,
        };

        await executeCommand(body);
    });

    // --- Break-glass mode submit ---
    breakGlassSubmit.addEventListener('click', async (e) => {
        e.preventDefault();
        const command = breakGlassCommand.value.trim();
        if (!command) {
            alert('Please enter a command.');
            return;
        }
        if (!confirm('This will run the entered command as root. It will be audited to your identity. Continue?')) {
            return;
        }

        const body = {
            command: command,
            break_glass: true,
        };

        await executeCommand(body);
    });

    async function executeCommand(body) {
        const cmdPreview = body.template_name
            ? templateSelect.selectedOptions[0].textContent
            : body.command;

        output.textContent = `$ ${cmdPreview}\n\nExecuting through Azure VM Agent…`;
        templateSubmit.disabled = true;
        if (breakGlassSubmit) breakGlassSubmit.disabled = true;

        try {
            const response = await fetch(form.dataset.endpoint, {
                method: 'POST',
                headers: {
                    'Accept': 'application/json',
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                },
                body: JSON.stringify(body),
            });
            const result = await response.json();
            output.textContent = `$ ${cmdPreview}\n\n${result.output ?? result.message ?? 'Command failed.'}`;
        } catch (error) {
            output.textContent = `$ ${cmdPreview}\n\nUnable to reach the IntelliconOps console service.`;
        } finally {
            templateSubmit.disabled = false;
            if (breakGlassSubmit) breakGlassSubmit.disabled = false;
        }
    }

    // Load templates on first interaction
    templateCategory.addEventListener('focus', loadTemplates, { once: true });
    templateSelect.addEventListener('focus', loadTemplates, { once: true });
    loadTemplates();
})();

</script>
@endpush
@endif

@push('scripts')
<script>
// ── AI Day-2 Operations ──────────────────────────────────────────────────
(function() {
    const vmId = {{ $virtualMachine->id }};
    const baseUrl = `/virtual-machines/${vmId}/ai-day2`;
    let currentOp = null;
    const csrf = document.querySelector('meta[name=csrf-token]')?.content || '';

    const card = document.getElementById('ai-day2-card');
    if (!card) return;

    const promptField = document.getElementById('ai-day2-prompt');
    const generateBtn = document.getElementById('ai-day2-generate');
    const driverBadge = document.getElementById('ai-day2-driver');
    const resultDiv = document.getElementById('ai-day2-result');
    const summaryText = document.getElementById('ai-summary-text');
    const riskBadge = document.getElementById('ai-risk-badge');
    const statusBadge = document.getElementById('ai-status-badge');
    const templateBadge = document.getElementById('ai-template-badge');
    const opsList = document.getElementById('ai-operations-list');
    const approveBtn = document.getElementById('ai-day2-approve');
    const executeBtn = document.getElementById('ai-day2-execute');
    const cancelBtn = document.getElementById('ai-day2-cancel');
    const reExecuteBtn = document.getElementById('ai-day2-re-execute');
    const rollbackBtn = document.getElementById('ai-day2-rollback');
    const remediateBtn = document.getElementById('ai-day2-remediate');
    const saveTemplateBtn = document.getElementById('ai-day2-save-template');
    const saveBlueprintBtn = document.getElementById('ai-day2-save-blueprint');
    const detailsBtn = document.getElementById('ai-day2-toggle-details');
    const detailsPanel = document.getElementById('ai-day2-code');
    const errorDiv = document.getElementById('ai-day2-error');
    const historyTableElement = document.getElementById('ai-day2-history-table');
    const refreshHistoryBtn = document.getElementById('ai-day2-refresh-history');
    const templatePicker = document.getElementById('ai-day2-template-picker');
    const applyTemplateBtn = document.getElementById('ai-day2-apply-template');
    const artifactsTabItem = document.getElementById('ai-artifacts-tab-item');
    const artifactsList = document.getElementById('ai-artifacts-list');
    const artifactPreview = document.getElementById('ai-artifact-preview');

    const hideAllActionBtns = () => {
        [approveBtn, executeBtn, cancelBtn, reExecuteBtn, rollbackBtn, remediateBtn, saveTemplateBtn, saveBlueprintBtn, detailsBtn]
            .forEach(b => { if (b) b.classList.add('d-none'); });
    };

    const setDetailsButtonState = expanded => {
        detailsBtn.querySelector('span').textContent = expanded ? 'Hide details' : 'Show details';
        detailsBtn.querySelector('i').className = `bi bi-chevron-${expanded ? 'up' : 'down'} me-1`;
    };
    detailsPanel.addEventListener('shown.bs.collapse', () => setDetailsButtonState(true));
    detailsPanel.addEventListener('hidden.bs.collapse', () => setDetailsButtonState(false));

    const showError = (msg) => { errorDiv.classList.remove('d-none'); errorDiv.textContent = msg; };

    const statusColor = (s) => ({completed:'success',failed:'danger',generated:'info',running:'warning',approved:'primary',verifying:'warning',cancelled:'secondary'}[s]||'secondary');

    const renderArtifacts = artifacts => {
        artifactsTabItem.classList.toggle('d-none', !artifacts.length);
        artifactPreview.classList.add('d-none');
        artifactPreview.textContent = '';
        if (!artifacts.length) {
            artifactsList.innerHTML = '<span class="text-secondary">No private artifacts.</span>';
            return;
        }
        artifactsList.innerHTML = artifacts.map(artifact => `
            <div class="border border-secondary rounded p-2 mb-2">
                <div class="d-flex flex-wrap justify-content-between gap-2 align-items-start">
                    <div><strong>${escapeHtml(artifact.display_name)}</strong><div class="small text-secondary">${escapeHtml(artifact.kind)} v${escapeHtml(artifact.schema_version)} · ${escapeHtml(artifact.size_bytes)} bytes · collected ${escapeHtml(artifact.collected_at ? new Date(artifact.collected_at).toLocaleString() : '')}</div><div class="small text-secondary">VM: ${escapeHtml(artifact.source_vm || '')} · requested by ${escapeHtml(artifact.requested_by || '')} · expires ${escapeHtml(artifact.expires_at ? new Date(artifact.expires_at).toLocaleString() : 'never')}</div><div class="small text-secondary">SHA-256: <code>${escapeHtml(artifact.sha256)}</code></div></div>
                    <div class="d-flex gap-2"><button type="button" class="btn btn-outline-light btn-sm" data-artifact-view="${escapeHtml(artifact.view_url)}">View JSON</button><a class="btn btn-outline-light btn-sm" href="${escapeHtml(artifact.download_url)}">Download</a></div>
                </div>
            </div>`).join('');
    };

    const historyTable = typeof DataTable === 'undefined' ? null : new DataTable(historyTableElement, {
        pageLength: 5,
        lengthMenu: [5, 10, 25, 50],
        order: [[0, 'desc']],
        language: { emptyTable: 'No operations yet.' },
        columns: [
            { data: 'created_at', render: (value, type) => type === 'sort' || type === 'type' ? (value || '') : (value ? new Date(value).toLocaleString() : '') },
            { data: 'user', render: value => escapeHtml(value) },
            { data: 'original_prompt', render: (value, type, row) => {
                if (type !== 'display') return value || '';
                const template = row.saved_as_template ? ' <i class="bi bi-bookmark-fill text-success" title="Saved Day-2 action"></i>' : '';
                return `<button type="button" class="btn btn-link btn-sm p-0 text-start ai-history-item" data-operation-id="${escapeHtml(row.id)}">${escapeHtml(value)}</button>${template}`;
            }},
            { data: 'risk_level', render: value => `<span class="badge bg-${({low:'success',medium:'warning',high:'danger'}[value] || 'secondary')}">${escapeHtml(value)}</span>` },
            { data: 'status', render: value => `<span class="badge bg-${statusColor(value)}">${escapeHtml(value?.replace(/_/g, ' '))}</span>` },
        ],
    });

    const renderOp = (op) => {
        currentOp = op;
        resultDiv.classList.remove('d-none');
        errorDiv.classList.add('d-none');
        hideAllActionBtns();

        summaryText.textContent = op.ai_summary || op.original_prompt;
        riskBadge.textContent = op.risk_level || 'low';
        riskBadge.className = 'badge bg-' + ({low:'success',medium:'warning',high:'danger'}[op.risk_level]||'secondary');
        statusBadge.textContent = op.status?.replace(/_/g,' ');
        statusBadge.className = 'badge bg-' + statusColor(op.status);

        templateBadge.classList.toggle('d-none', !op.saved_as_template);
        if (op.saved_as_template) templateBadge.textContent = 'Template: ' + (op.template_label || 'unnamed');

        if (op.plan_json?.operations) {
            opsList.innerHTML = '<ul class="mb-0 ps-3">' + op.plan_json.operations.map(o =>
                `<li>${escapeHtml(o.engine)}: ${escapeHtml(o.description)}</li>`
            ).join('') + '</ul>';
        } else { opsList.innerHTML = ''; }

        if (op.status === 'generated') {
            approveBtn.classList.remove('d-none'); cancelBtn.classList.remove('d-none');
            detailsBtn.classList.remove('d-none');
        } else if (op.status === 'approved') {
            executeBtn.classList.remove('d-none'); cancelBtn.classList.remove('d-none');
            detailsBtn.classList.remove('d-none');
        } else if (op.status === 'completed') {
            detailsBtn.classList.remove('d-none');
            reExecuteBtn.classList.remove('d-none'); saveTemplateBtn.classList.remove('d-none');
            if (saveBlueprintBtn) saveBlueprintBtn.classList.remove('d-none');
            if (op.generated_rollback) rollbackBtn.classList.remove('d-none');
            if (op.can_generate_remediation) remediateBtn.classList.remove('d-none');
        } else if (op.status === 'failed') {
            detailsBtn.classList.remove('d-none');
            reExecuteBtn.classList.remove('d-none');
            if (op.generated_rollback) rollbackBtn.classList.remove('d-none');
            if (op.can_generate_remediation) remediateBtn.classList.remove('d-none');
        }

        document.getElementById('ai-plan-json').textContent = JSON.stringify(op.plan_json, null, 2);
        document.getElementById('ai-ansible-text').textContent = op.generated_ansible || '(none)';
        document.getElementById('ai-verify-text').textContent = JSON.stringify(op.verification_result, null, 2);
        document.getElementById('ai-log-text').textContent = op.execution_log || '(none)';
        renderArtifacts(op.artifacts || []);

        if (op.error_message) { showError(op.error_message); }
        if (['queued','running','verifying'].includes(op.status)) window.setTimeout(() => loadOperation(op.id), 2000);
    };

    const escapeHtml = value => String(value ?? '').replace(/[&<>'"]/g, character => ({'&':'&amp;','<':'&lt;','>':'&gt;',"'":'&#039;','"':'&quot;'}[character]));

    artifactsList.addEventListener('click', async event => {
        const button = event.target.closest('[data-artifact-view]');
        if (!button) return;
        button.disabled = true;
        try {
            const response = await fetch(button.dataset.artifactView, {headers:{Accept:'application/json'}, cache:'no-store'});
            const payload = await response.json();
            if (!response.ok) throw new Error(payload.message || 'Could not load artifact.');
            artifactPreview.textContent = JSON.stringify(payload.content, null, 2);
            artifactPreview.classList.remove('d-none');
        } catch (error) {
            showError(error.message);
        } finally {
            button.disabled = false;
        }
    });
    const loadOperation = id => fetch(`/ai-day2/operations/${id}`, {headers:{Accept:'application/json'}, cache:'no-store'})
        .then(r => r.json().then(data => ({r, data})))
        .then(({r, data}) => { if (!r.ok) throw new Error(data.error || 'Could not refresh operation.'); renderOp(data); })
        .catch(e => showError(e.message));

    // Config check
    driverBadge.textContent = 'Connecting…';
    fetch(`${baseUrl}/configuration`, {headers:{Accept:'application/json'}})
        .then(r => r.json())
        .then(cfg => {
            driverBadge.textContent = cfg.connected ? (cfg.driver === 'deepseek' ? 'DeepSeek · ' + cfg.model : cfg.label) : 'Unavailable';
            driverBadge.className = 'badge ' + (cfg.connected ? 'bg-success' : 'bg-secondary');
            if (cfg.connected) generateBtn.disabled = false;
        }).catch(() => { driverBadge.textContent = 'Unavailable'; });

    // Load templates into picker
    fetch('/ai-day2/templates', {headers:{Accept:'application/json'}})
        .then(r => r.json())
        .then(data => {
            (data.data || []).forEach(t => {
                const opt = document.createElement('option');
                opt.value = t.id;
                opt.textContent = `${t.template_label} (${t.vm_provider || '?'})`;
                templatePicker.appendChild(opt);
            });
            if ((data.data || []).length > 0) applyTemplateBtn.disabled = false;
        }).catch(() => {});

    // Apply template
    applyTemplateBtn.addEventListener('click', async () => {
        const tid = templatePicker.value;
        if (!tid) return;
        applyTemplateBtn.disabled = true;
        try {
            const r = await fetch(`${baseUrl}/apply-template`, {
                method:'POST', headers:{'Content-Type':'application/json','Accept':'application/json','X-CSRF-TOKEN':csrf},
                body: JSON.stringify({template_id: tid})
            });
            const data = await r.json();
            if (data.ok && data.operation) renderOp(data.operation);
            else showError(data.error || 'Template application failed.');
        } catch(e) { showError(e.message); }
        finally { applyTemplateBtn.disabled = false; }
    });

    // Generate
    generateBtn.addEventListener('click', async () => {
        const text = promptField.value.trim();
        if (text.length < 5) return;
        generateBtn.disabled = true;
        generateBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Generating…';
        try {
            const r = await fetch(`${baseUrl}/generate`, {
                method:'POST', headers:{'Content-Type':'application/json','Accept':'application/json','X-CSRF-TOKEN':csrf},
                body: JSON.stringify({prompt: text})
            });
            const data = await r.json();
            if (data.ok && data.operation) { renderOp(data.operation); loadHistory(); }
            else showError(data.error || 'Generation failed.');
        } catch(e) { showError(e.message); }
        finally { generateBtn.disabled = false; generateBtn.innerHTML = '<i class="bi bi-stars me-1"></i>Generate'; }
    });

    // Approve
    approveBtn.addEventListener('click', async () => {
        if (!currentOp) return;
        if (currentOp.risk_level === 'high' && !confirm('This is a high-risk change. Approval must be performed by a different administrator and will be audited. Continue?')) return;
        try {
            const r = await fetch(`/ai-day2/operations/${currentOp.id}/approve`, {
                method:'POST', headers:{'Accept':'application/json','X-CSRF-TOKEN':csrf}
            });
            const data = await r.json();
            if (data.ok) renderOp(data.operation);
            else showError(data.error);
        } catch(e) { showError(e.message); }
    });

    const generateChildOperation = async (button, endpoint, busyLabel) => {
        if (!currentOp) return;
        button.disabled = true;
        const previous = button.innerHTML;
        button.textContent = busyLabel;
        try {
            const r = await fetch(`/ai-day2/operations/${currentOp.id}/${endpoint}`, {method:'POST', headers:{'Accept':'application/json','X-CSRF-TOKEN':csrf}});
            const data = await r.json();
            if (!r.ok || !data.ok) throw new Error(data.error || 'Could not generate the operation.');
            renderOp(data.operation); loadHistory();
        } catch (e) { showError(e.message); }
        finally { button.disabled = false; button.innerHTML = previous; }
    };
    rollbackBtn.addEventListener('click', () => generateChildOperation(rollbackBtn, 'rollback', 'Generating rollback…'));
    remediateBtn.addEventListener('click', () => generateChildOperation(remediateBtn, 'generate-remediation', 'Generating remediation…'));

    // Execute
    executeBtn.addEventListener('click', async () => {
        if (!currentOp) return;
        executeBtn.disabled = true;
        executeBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Executing…';
        try {
            const r = await fetch(`/ai-day2/operations/${currentOp.id}/execute`, {
                method:'POST', headers:{'Accept':'application/json','X-CSRF-TOKEN':csrf}
            });
            const data = await r.json();
            if (data.ok) { renderOp(data.operation); loadHistory(); }
            else { showError(data.error || data.operation?.error_message); renderOp(data.operation); }
        } catch(e) { showError(e.message); }
        finally { executeBtn.disabled = false; executeBtn.innerHTML = '<i class="bi bi-play-fill me-1"></i>Execute'; }
    });

    // Re-execute
    reExecuteBtn.addEventListener('click', async () => {
        if (!currentOp) return;
        reExecuteBtn.disabled = true;
        reExecuteBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Re-executing…';
        try {
            const r = await fetch(`/ai-day2/operations/${currentOp.id}/re-execute`, {
                method:'POST', headers:{'Accept':'application/json','X-CSRF-TOKEN':csrf}
            });
            const data = await r.json();
            if (data.ok) { renderOp(data.operation); loadHistory(); }
            else showError(data.error);
        } catch(e) { showError(e.message); }
        finally { reExecuteBtn.disabled = false; reExecuteBtn.innerHTML = '<i class="bi bi-arrow-repeat me-1"></i>Re-execute'; }
    });

    // Save as template
    saveTemplateBtn.addEventListener('click', async () => {
        if (!currentOp) return;
        const label = prompt('Template name:', currentOp.ai_summary || '');
        if (!label) return;
        try {
            const r = await fetch(`/ai-day2/operations/${currentOp.id}/save-template`, {
                method:'POST', headers:{'Content-Type':'application/json','Accept':'application/json','X-CSRF-TOKEN':csrf},
                body: JSON.stringify({label})
            });
            const data = await r.json();
            if (data.ok) {
                renderOp(data.operation);
                // Reload template picker
                const opt = document.createElement('option');
                opt.value = data.operation.id;
                opt.textContent = label + ' ({{ $virtualMachine->provider }})';
                templatePicker.appendChild(opt);
                applyTemplateBtn.disabled = false;
            } else showError(data.error);
        } catch(e) { showError(e.message); }
    });

    saveBlueprintBtn?.addEventListener('click', async () => {
        if (!currentOp) return;
        const label = prompt('Blueprint draft name:', currentOp.ai_summary || 'Day-2 automation');
        if (!label) return;
        try {
            const r = await fetch(`/ai-day2/operations/${currentOp.id}/save-blueprint`, {
                method:'POST', headers:{'Content-Type':'application/json','Accept':'application/json','X-CSRF-TOKEN':csrf},
                body: JSON.stringify({label})
            });
            const data = await r.json();
            if (!r.ok || !data.ok) throw new Error(data.error || 'Blueprint conversion failed.');
            window.location.assign(data.url);
        } catch(e) { showError(e.message); }
    });

    // Cancel
    cancelBtn.addEventListener('click', async () => {
        if (!currentOp) return;
        try {
            const r = await fetch(`/ai-day2/operations/${currentOp.id}/cancel`, {
                method:'POST', headers:{'Accept':'application/json','X-CSRF-TOKEN':csrf}
            });
            const data = await r.json();
            if (data.ok) renderOp(data.operation);
        } catch(e) { showError(e.message); }
    });

    // History — clickable
    const loadHistory = () => {
        fetch(`${baseUrl}/operations`, {headers:{Accept:'application/json'}})
            .then(r => r.json())
            .then(data => {
                const ops = data.data || [];
                if (historyTable) {
                    historyTable.clear().rows.add(ops).draw();
                    return;
                }

                historyTableElement.querySelector('tbody').innerHTML = ops.map(operation => `
                    <tr>
                        <td>${operation.created_at ? escapeHtml(new Date(operation.created_at).toLocaleString()) : ''}</td>
                        <td>${escapeHtml(operation.user)}</td>
                        <td><button type="button" class="btn btn-link btn-sm p-0 text-start" data-operation-id="${escapeHtml(operation.id)}">${escapeHtml(operation.original_prompt)}</button></td>
                        <td>${escapeHtml(operation.risk_level)}</td>
                        <td>${escapeHtml(operation.status?.replace(/_/g, ' '))}</td>
                    </tr>`).join('') || '<tr><td colspan="5" class="text-secondary">No operations yet.</td></tr>';
            })
            .catch(() => {
                if (historyTable) historyTable.clear().draw();
                showError('Could not load operation history.');
            });
    };

    // Expose for onclick handler
    window._loadHistoryOp = (id) => {
        fetch(`/ai-day2/operations/${id}`, {headers:{Accept:'application/json'}})
            .then(r => r.json())
            .then(op => renderOp(op))
            .catch(e => showError(e.message));
    };

    historyTableElement.addEventListener('click', event => {
        const trigger = event.target.closest('[data-operation-id]');
        if (trigger) window._loadHistoryOp(trigger.dataset.operationId);
    });

    refreshHistoryBtn.addEventListener('click', loadHistory);
    loadHistory();
})();
// ── End AI Day-2 ─────────────────────────────────────────────────────────
</script>
@endpush

<div class="card panel-card mt-3">
    <div class="card-header"><h2 class="h5 mb-0">Job history</h2></div>
    <div class="card-body">
        <div class="table-responsive">
            <table class="table align-middle mb-0 w-100" id="vm-job-history-table">
                <thead><tr><th>Job</th><th>Action</th><th>Requester</th><th>Status</th><th>Created</th></tr></thead>
                <tbody>
                @foreach($virtualMachine->jobs->sortByDesc('id') as $job)
                    <tr><td data-order="{{ $job->id }}"><a href="{{ route('jobs.show',$job) }}">#{{ $job->id }}</a></td><td>{{ $job->action }}</td><td>{{ $job->requester->name }}</td><td><span class="status status-{{ $job->status->value }}">{{ str($job->status->value)->replace('_',' ') }}</span></td><td data-order="{{ $job->created_at->timestamp }}">{{ $job->created_at->diffForHumans() }}</td></tr>
                @endforeach
                </tbody>
            </table>
        </div>
    </div>
</div>

{{-- Help modal: Leases --}}
<div class="modal fade" id="helpLeaseModal" tabindex="-1" aria-labelledby="helpLeaseLabel" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="helpLeaseLabel"><i class="bi bi-clock-history me-2"></i>About leases</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <p>A <strong>lease</strong> is an expiry date set on a virtual machine. It helps prevent forgotten resources from running indefinitely and incurring unnecessary cost.</p>
                <p class="fw-semibold">How it works:</p>
                <ul class="small">
                    <li>Set a lease expiry date on any VM (e.g. 30 days from now).</li>
                    <li>The system checks daily and notifies the VM owner at <strong>7, 3, and 1 day(s)</strong> before expiry.</li>
                    <li>Once a lease expires, the VM is flagged with a red "Expired" badge — but is <strong>not</strong> automatically stopped or deleted.</li>
                    <li>You can extend or clear the lease at any time.</li>
                </ul>
                <p class="small text-secondary mb-0">Lease notifications create audit events visible in the job history.</p>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
            </div>
        </div>
    </div>
</div>

{{-- Help modal: Configuration drift --}}
<div class="modal fade" id="helpDriftModal" tabindex="-1" aria-labelledby="helpDriftLabel" aria-hidden="true">
    <div class="modal-dialog modal-lg">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="helpDriftLabel"><i class="bi bi-arrow-left-right me-2"></i>About configuration drift</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <p><strong>Configuration drift</strong> occurs when the live state of a VM in the cloud differs from the desired state recorded in IntelliconOps.</p>
                <p class="fw-semibold">Three states are tracked:</p>
                <ul class="small">
                    <li><strong>Desired state</strong> — what you asked for when the VM was requested (the blueprint parameters).</li>
                    <li><strong>Observed state</strong> — the actual configuration in the cloud, refreshed by discovery or drift detection.</li>
                    <li><strong>Drift status</strong> —
                        <span class="badge bg-success">In Sync</span> desired matches observed.<br>
                        <span class="badge bg-warning">Drifted</span> one or more fields have diverged.<br>
                        <span class="badge bg-secondary">Unknown</span> no drift scan has run yet.
                    </li>
                </ul>
                <p class="fw-semibold">Common causes of drift:</p>
                <ul class="small">
                    <li>Someone resized the VM directly in the Azure Portal.</li>
                    <li>The VM was stopped or deallocated outside IntelliconOps.</li>
                    <li>A different OS image was applied via Azure CLI.</li>
                    <li>Network configuration was changed manually.</li>
                </ul>
                <p class="small text-secondary mb-0">Drift detection runs automatically every 30 minutes. You can also trigger it manually with the "Detect drift now" button.</p>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
            </div>
        </div>
    </div>
</div>

{{-- SSH Terminal Modal --}}
<div class="modal fade" id="terminalModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-scrollable">
        <div class="modal-content bg-dark text-light">
            <div class="modal-header border-secondary">
                <h5 class="modal-title"><i class="bi bi-terminal me-2"></i>SSH Console</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body p-0" id="terminal-container" style="height:70vh"></div>
        </div>
    </div>
</div>

<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/xterm@5.3.0/css/xterm.min.css">
<script src="https://cdn.jsdelivr.net/npm/xterm@5.3.0/lib/xterm.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/xterm-addon-fit@0.8.0/lib/xterm-addon-fit.min.js"></script>
<script>
let term = null, ws = null, terminalResizeObserver = null;
let terminalResizeSubscription = null, terminalWindowResizeHandler = null;

function closeTerminalTransport() {
    if (terminalResizeSubscription) { terminalResizeSubscription.dispose(); terminalResizeSubscription = null; }
    if (terminalResizeObserver) { terminalResizeObserver.disconnect(); terminalResizeObserver = null; }
    if (terminalWindowResizeHandler) {
        window.removeEventListener('resize', terminalWindowResizeHandler);
        terminalWindowResizeHandler = null;
    }
    if (ws) { ws.close(); ws = null; }
    if (term) { term.dispose(); term = null; }
}

async function openTerminal(host, provider, grantUrl) {
    let grant;
    try {
        const response = await fetch(grantUrl, {
            method: 'POST',
            headers: {
                'Accept': 'application/json',
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
            },
        });
        const data = await response.json();
        if (!response.ok || !data.grant) throw new Error(data.message || 'Console authority could not be issued.');
        grant = data.grant;
    } catch (error) {
        alert(error.message);
        return;
    }
    closeTerminalTransport();
    const modalElement = document.getElementById('terminalModal');
    const modal = new bootstrap.Modal(modalElement);
    const container = document.getElementById('terminal-container');
    modal.show();

    term = new Terminal({
        cursorBlink: true,
        fontSize: 14,
        scrollback: 10000,
        theme: { background: '#1e1e1e' },
    });
    const fitAddon = new FitAddon.FitAddon();
    term.loadAddon(fitAddon);
    term.open(container);
    fitAddon.fit();

    const proto = location.protocol === 'https:' ? 'wss:' : 'ws:';
    const params = new URLSearchParams({
        host,
        provider,
        rows: String(term.rows),
        cols: String(term.cols),
    });
    const wsUrl = `${proto}//${location.host}/v1/console/ws?${params.toString()}`;
    ws = new WebSocket(wsUrl);
    ws.binaryType = 'arraybuffer';
    const terminal = term;
    const socket = ws;
    socket.addEventListener('open', () => {
        socket.send(JSON.stringify({type: 'auth', grant}));
    }, {once: true});

    const sendResize = (cols = terminal.cols, rows = terminal.rows) => {
        if (socket.readyState === WebSocket.OPEN && Number.isInteger(cols) && Number.isInteger(rows)) {
            socket.send(JSON.stringify({ type: 'resize', cols, rows }));
        }
    };

    socket.onopen = () => {
        sendResize();
        if (term === terminal) terminal.writeln('\x1b[32mConnected to ' + host + '\x1b[0m\r');
    };
    socket.onmessage = (event) => {
        if (term !== terminal) return;
        terminal.write(event.data instanceof ArrayBuffer ? new Uint8Array(event.data) : event.data);
    };
    socket.onclose = () => { if (term === terminal) terminal.writeln('\r\n\x1b[33mDisconnected\x1b[0m'); };
    socket.onerror = () => { if (term === terminal) terminal.writeln('\r\n\x1b[31mConnection error\x1b[0m'); };

    terminal.onData((data) => {
        if (ws === socket && socket.readyState === WebSocket.OPEN) {
            socket.send(JSON.stringify({ type: 'input', data }));
        }
    });
    terminalResizeSubscription = terminal.onResize(({ cols, rows }) => sendResize(cols, rows));

    const fitTerminal = () => {
        if (term === terminal) fitAddon.fit();
    };
    modalElement.addEventListener('shown.bs.modal', fitTerminal, { once: true });
    modalElement.addEventListener('hidden.bs.modal', closeTerminalTransport, { once: true });

    if (typeof ResizeObserver !== 'undefined') {
        terminalResizeObserver = new ResizeObserver(fitTerminal);
        terminalResizeObserver.observe(container);
    } else {
        terminalWindowResizeHandler = fitTerminal;
        window.addEventListener('resize', terminalWindowResizeHandler);
    }
}
</script>

@push('scripts')
<script>
document.addEventListener('DOMContentLoaded', () => {
    if (typeof DataTable === 'undefined') return;
    new DataTable('#vm-job-history-table', {
        pageLength: 10,
        lengthMenu: [10, 25, 50, 100],
        order: [[4, 'desc']],
        language: { emptyTable: 'No jobs.' },
    });
});
</script>
@endpush

@endsection
