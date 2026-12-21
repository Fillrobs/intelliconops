@extends('layouts.app')
@section('title', $target->name)
@section('content')

<div class="d-flex flex-wrap justify-content-between align-items-end gap-3 mb-4">
    <div>
        <div class="eyebrow">ADMINISTRATION · INFRASTRUCTURE · TARGET</div>
        <h1 class="page-title">{{ $target->name }}</h1>
        @if($target->description)
            <p class="text-secondary mb-0">{{ $target->description }}</p>
        @endif
    </div>
    <div class="d-flex gap-2">
        <form method="POST" action="{{ route('cloud-targets.test', $target) }}">
            @csrf
            <button class="btn btn-outline-secondary"><i class="bi bi-wifi me-1"></i>Test connection</button>
        </form>
        @if($target->providerType->driver === 'hyperv')
        <form method="POST" action="{{ route('cloud-targets.sync', $target) }}">
            @csrf
            <button class="btn btn-primary"><i class="bi bi-arrow-repeat me-1"></i>Sync inventory</button>
        </form>
        @endif
        <a href="{{ route('cloud-targets.edit', $target) }}" class="btn btn-outline-secondary"><i class="bi bi-pencil me-1"></i>Edit</a>
        <a href="{{ route('cloud-targets.index') }}" class="btn btn-outline-secondary"><i class="bi bi-arrow-left me-1"></i>All targets</a>
    </div>
</div>

@if(session('success'))
    <div class="alert alert-success d-flex align-items-center gap-2">
        <i class="bi bi-check-circle-fill"></i>{{ session('success') }}
    </div>
@endif
@if(session('error'))
    <div class="alert alert-danger d-flex align-items-center gap-2">
        <i class="bi bi-exclamation-circle-fill"></i>{{ session('error') }}
    </div>
@endif

<div class="row g-4">
    <div class="col-lg-8">

        {{-- Overview ────────────────────────────────────────────────────────────── --}}
        <div class="card panel-card mb-4">
            <div class="card-body p-4">
                <h2 class="h6 text-uppercase text-secondary mb-3">Overview</h2>
                <dl class="row mb-0">
                    <dt class="col-sm-4 text-secondary">Provider</dt>
                    <dd class="col-sm-8">
                        <i class="{{ $target->providerType->icon ?? 'bi-cloud' }} me-1"></i>
                        {{ $target->providerType->name }}
                        <span class="badge bg-{{ $target->providerType->statusBadge() }}-subtle text-{{ $target->providerType->statusBadge() }} ms-1">{{ ucfirst($target->providerType->status) }}</span>
                    </dd>
                    <dt class="col-sm-4 text-secondary">Type</dt>
                    <dd class="col-sm-8">{{ $target->providerType->categoryLabel() }}</dd>
                    <dt class="col-sm-4 text-secondary">Status</dt>
                    <dd class="col-sm-8">
                        <i class="{{ $target->statusIcon() }} me-1"></i>
                        <span class="text-capitalize">{{ str_replace('_', ' ', $target->status) }}</span>
                        @if(!$target->enabled)<span class="badge bg-secondary-subtle text-secondary ms-1">Disabled</span>@endif
                    </dd>
                    @if($target->endpoint)
                    <dt class="col-sm-4 text-secondary">Endpoint</dt>
                    <dd class="col-sm-8"><code class="small">{{ $target->endpoint }}</code></dd>
                    @endif
                    @if($target->region)
                    <dt class="col-sm-4 text-secondary">Region / Location</dt>
                    <dd class="col-sm-8">{{ $target->region }}</dd>
                    @endif
                    @if($target->environment)
                    <dt class="col-sm-4 text-secondary">Environment</dt>
                    <dd class="col-sm-8 text-capitalize">{{ $target->environment }}</dd>
                    @endif
                    <dt class="col-sm-4 text-secondary">Virtual machines</dt>
                    <dd class="col-sm-8">{{ $target->resource_count > 0 ? $target->resource_count : '—' }}</dd>
                    <dt class="col-sm-4 text-secondary">Last checked</dt>
                    <dd class="col-sm-8">{{ $target->last_checked_at ? $target->last_checked_at->diffForHumans() : '—' }}</dd>
                    <dt class="col-sm-4 text-secondary">Last sync</dt>
                    <dd class="col-sm-8">{{ $target->last_sync_at ? $target->last_sync_at->diffForHumans() : '—' }}</dd>
                    <dt class="col-sm-4 text-secondary">Created by</dt>
                    <dd class="col-sm-8">{{ $target->creator?->name ?? '—' }}</dd>
                </dl>
            </div>
        </div>

        {{-- Resources ───────────────────────────────────────────────────────────── --}}
        @if($target->providerType->driver === 'hyperv')
        <div class="card panel-card mb-4">
            <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
                <div>
                    <h2 class="h6 mb-0">Virtual machines</h2>
                    <p class="small text-secondary mb-0">Discovered from Hyper-V via the agent.</p>
                </div>
                <div class="d-flex gap-2">
                    <a href="{{ route('cloud-targets.vms.create', $target) }}" class="btn btn-sm btn-primary"><i class="bi bi-plus-circle me-1"></i>Create VM</a>
                    <form method="POST" action="{{ route('cloud-targets.sync', $target) }}">
                        @csrf
                        <button class="btn btn-sm btn-outline-primary"><i class="bi bi-arrow-repeat me-1"></i>Sync</button>
                    </form>
                </div>
            </div>
            @if($resources->isEmpty())
            <div class="card-body p-5 text-center">
                <i class="bi bi-server text-secondary display-6 mb-2 d-block"></i>
                <p class="text-secondary mb-2">No virtual machines discovered yet.</p>
                <div class="d-flex gap-2 justify-content-center">
                    <a href="{{ route('cloud-targets.vms.create', $target) }}" class="btn btn-primary btn-sm"><i class="bi bi-plus-circle me-1"></i>Create VM</a>
                    <form method="POST" action="{{ route('cloud-targets.sync', $target) }}">
                        @csrf
                        <button class="btn btn-outline-secondary btn-sm"><i class="bi bi-arrow-repeat me-1"></i>Sync inventory</button>
                    </form>
                </div>
            </div>
            @else
            <div class="table-responsive">
                <table class="table table-hover mb-0">
                    <thead class="table-light">
                        <tr>
                            <th>Name</th>
                            <th>State</th>
                            <th>CPU</th>
                            <th>Memory</th>
                            <th>Generation</th>
                            <th>Status</th>
                            <th class="text-end">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($resources as $resource)
                        @php $obs = $resource->observed_state ?? []; $hyperState = $obs['state'] ?? $resource->status ?? 'Off'; @endphp
                        <tr>
                            <td class="fw-semibold">
                                <a href="{{ route('virtual-machines.show', $resource) }}" class="text-decoration-none">{{ $resource->name }}</a>
                            </td>
                            <td>
                                <i class="{{ match(strtolower((string)$hyperState)) { 'running' => 'bi-play-circle-fill text-success', 'off' => 'bi-stop-circle text-secondary', 'paused' => 'bi-pause-circle text-warning', default => 'bi-circle text-secondary' } }} me-1"></i>{{ $hyperState }}
                            </td>
                            <td>{{ $obs['cpu_count'] ?? '—' }}</td>
                            <td>{{ isset($obs['memory_assigned_bytes']) ? round($obs['memory_assigned_bytes'] / 1073741824, 1).' GB' : '—' }}</td>
                            <td>{{ $obs['generation'] ?? '—' }}</td>
                            <td>{{ $obs['status'] ?? '—' }}</td>
                            <td class="text-end">
                                <div class="d-flex gap-1 justify-content-end">
                                    @if(strtolower((string)$hyperState) !== 'running')
                                    <form method="POST" action="{{ route('cloud-targets.vms.action', [$target, $resource->external_id, 'start']) }}">
                                        @csrf
                                        <button class="btn btn-sm btn-outline-success" title="Start"><i class="bi bi-play-fill"></i></button>
                                    </form>
                                    @else
                                    <form method="POST" action="{{ route('cloud-targets.vms.action', [$target, $resource->external_id, 'stop']) }}">
                                        @csrf
                                        <button class="btn btn-sm btn-outline-secondary" title="Stop"><i class="bi bi-stop-fill"></i></button>
                                    </form>
                                    <form method="POST" action="{{ route('cloud-targets.vms.action', [$target, $resource->external_id, 'restart']) }}">
                                        @csrf
                                        <button class="btn btn-sm btn-outline-secondary" title="Restart"><i class="bi bi-arrow-clockwise"></i></button>
                                    </form>
                                    @endif
                                    <form method="POST" action="{{ route('cloud-targets.vms.destroy', [$target, $resource->external_id]) }}"
                                        onsubmit="return confirm('Delete VM \'{{ $resource->name }}\'? This cannot be undone.');">
                                        @csrf @method('DELETE')
                                        <button class="btn btn-sm btn-outline-danger" title="Delete"><i class="bi bi-trash"></i></button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            @endif
        </div>
        @endif

        {{-- Capabilities ─────────────────────────────────────────────────────────── --}}
        @if($target->providerType->capabilities)
        <div class="card panel-card mb-4">
            <div class="card-body p-4">
                <h2 class="h6 text-uppercase text-secondary mb-3">Provider capabilities</h2>
                <div class="row g-2">
                    @foreach($target->providerType->capabilities as $cap => $supported)
                    <div class="col-6 col-md-4">
                        <div class="d-flex align-items-center gap-2">
                            <i class="{{ $supported ? 'bi-check-circle-fill text-success' : 'bi-dash-circle text-secondary' }}"></i>
                            <span class="small text-capitalize">{{ str_replace(['_', 'native rest api', 'agent required'], [' ', 'Native REST API', 'Agent required'], $cap) }}</span>
                        </div>
                    </div>
                    @endforeach
                </div>
            </div>
        </div>
        @endif

        {{-- Connection test history ──────────────────────────────────────────────── --}}
        @if($healthHistory->isNotEmpty())
        <div class="card panel-card mb-4">
            <div class="card-body p-4">
                <h2 class="h6 text-uppercase text-secondary mb-3">Connection test history</h2>
                <div class="d-flex flex-column gap-2">
                    @foreach($healthHistory as $check)
                    <div class="border rounded p-2 d-flex justify-content-between align-items-start gap-2">
                        <div class="d-flex align-items-center gap-2">
                            <i class="{{ $check->status === 'ok' ? 'bi-check-circle-fill text-success' : 'bi-x-circle-fill text-danger' }}"></i>
                            <span class="small">{{ $check->message }}</span>
                        </div>
                        <div class="text-secondary text-nowrap small">
                            @if($check->latency_ms !== null)<span class="me-2">{{ $check->latency_ms }}ms</span>@endif
                            {{ $check->checked_at->diffForHumans() }}
                        </div>
                    </div>
                    @endforeach
                </div>
            </div>
        </div>
        @endif

    </div>

    <div class="col-lg-4">
        {{-- Quick actions ─────────────────────────────────────────────────────────── --}}
        <div class="card panel-card mb-4">
            <div class="card-body p-4">
                <h2 class="h6 text-uppercase text-secondary mb-3">Actions</h2>
                <div class="d-grid gap-2">
                    <form method="POST" action="{{ route('cloud-targets.test', $target) }}">
                        @csrf
                        <button class="btn btn-outline-secondary w-100"><i class="bi bi-wifi me-1"></i>Test connection</button>
                    </form>
                    <a href="{{ route('cloud-targets.edit', $target) }}" class="btn btn-outline-secondary">
                        <i class="bi bi-pencil me-1"></i>Edit configuration
                    </a>
                </div>
                <hr>
                <div class="d-grid">
                    <form method="POST" action="{{ route('cloud-targets.destroy', $target) }}"
                        onsubmit="return confirm('Delete cloud target \'{{ $target->name }}\'? This cannot be undone.')">
                        @csrf @method('DELETE')
                        <button class="btn btn-outline-danger w-100"><i class="bi bi-trash me-1"></i>Delete target</button>
                    </form>
                </div>
            </div>
        </div>

        {{-- Provider help ─────────────────────────────────────────────────────────── --}}
        @if($target->providerType->driver === 'hyperv')
        <div class="card panel-card">
            <div class="card-body p-4">
                <h2 class="h6 text-uppercase text-secondary mb-2">Hyper-V Agent</h2>
                <p class="text-secondary small mb-2">To connect to Hyper-V, run the IntelliconOps Hyper-V Agent on your Windows host and point this target at its HTTPS endpoint.</p>
                <p class="text-secondary small mb-0">Default: <code>https://host.docker.internal:9443</code></p>
            </div>
        </div>
        @endif
    </div>
</div>
@endsection
