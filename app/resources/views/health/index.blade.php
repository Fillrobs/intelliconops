@extends('layouts.app')
@section('title', 'Platform health')
@section('content')
<div class="d-flex justify-content-between align-items-end mb-4">
    <div>
        <div class="eyebrow">OPERATIONS</div>
        <h1 class="page-title">Platform health</h1>
        <p class="text-secondary mb-0">
            Queue, worker, database and resource status.
            <span class="small">Updated {{ $metrics['timestamp'] }}</span>
        </p>
    </div>
    <div class="d-flex gap-2">
        <a href="{{ route('health.json') }}" class="btn btn-sm btn-outline-secondary" target="_blank">
            <i class="bi bi-braces me-1"></i> JSON
        </a>
        <button class="btn btn-sm btn-outline-primary" onclick="location.reload()">
            <i class="bi bi-arrow-repeat me-1"></i> Refresh
        </button>
    </div>
</div>

{{-- Overall status banner --}}
@php
    $allHealthy = ($metrics['platform']['healthy'] ?? false)
        && ($metrics['queue']['healthy'] ?? false)
        && ($metrics['worker']['healthy'] ?? false)
        && ($metrics['database']['healthy'] ?? false);
@endphp
<div class="alert alert-{{ $allHealthy ? 'success' : 'warning' }} d-flex align-items-center gap-2 mb-4">
    <i class="bi bi-{{ $allHealthy ? 'check-circle' : 'exclamation-triangle' }} fs-5"></i>
    <div>
        <strong>{{ $allHealthy ? 'All systems healthy' : 'Some systems require attention' }}</strong>
        <span class="d-block small">Last checked: {{ $metrics['timestamp'] }}</span>
    </div>
</div>

{{-- Metric cards row 1 --}}
<div class="row g-3 mb-4">
    <div class="col-6 col-lg-2">
        <div class="card panel-card h-100">
            <div class="card-body text-center p-3">
                <div class="fw-bold fs-4 text-{{ $metrics['worker']['healthy'] ? 'success' : 'danger' }}">
                    <i class="bi bi-{{ $metrics['worker']['healthy'] ? 'check-circle' : 'x-circle' }}"></i>
                </div>
                <div class="small text-secondary">Worker</div>
            </div>
        </div>
    </div>
    <div class="col-6 col-lg-2">
        <div class="card panel-card h-100">
            <div class="card-body text-center p-3">
                <div class="fw-bold fs-4 text-{{ $metrics['database']['healthy'] ? 'success' : 'danger' }}">
                    <i class="bi bi-{{ $metrics['database']['healthy'] ? 'check-circle' : 'x-circle' }}"></i>
                </div>
                <div class="small text-secondary">Database</div>
            </div>
        </div>
    </div>
    <div class="col-6 col-lg-2">
        <div class="card panel-card h-100">
            <div class="card-body text-center p-3">
                <div class="fw-bold fs-4">{{ $metrics['resources']['total_vms'] }}</div>
                <div class="small text-secondary">VMs</div>
            </div>
        </div>
    </div>
    <div class="col-6 col-lg-2">
        <a href="{{ route('orphans.index') }}" class="text-decoration-none">
        <div class="card panel-card h-100">
            <div class="card-body text-center p-3">
                <div class="fw-bold fs-4 {{ $metrics['resources']['orphaned_resources'] > 0 ? 'text-warning' : 'text-success' }}">{{ $metrics['resources']['orphaned_resources'] }}</div>
                <div class="small text-secondary">Orphans</div>
            </div>
        </div>
        </a>
    </div>
    <div class="col-6 col-lg-2">
        <div class="card panel-card h-100">
            <div class="card-body text-center p-3">
                <div class="fw-bold fs-4">{{ $metrics['jobs']['total_24h'] }}</div>
                <div class="small text-secondary">Jobs (24h)</div>
            </div>
        </div>
    </div>
    <div class="col-6 col-lg-2">
        <div class="card panel-card h-100">
            <div class="card-body text-center p-3">
                <div class="fw-bold fs-4">{{ $metrics['database']['backup_count'] }}</div>
                <div class="small text-secondary">Backups</div>
            </div>
        </div>
    </div>
</div>

<div class="row g-3">
    {{-- Queue status --}}
    <div class="col-lg-6">
        <div class="card panel-card h-100">
            <div class="card-header d-flex justify-content-between align-items-center">
                <h2 class="h5 mb-0"><i class="bi bi-inbox me-2"></i>Queue</h2>
                <span class="badge bg-{{ $metrics['queue']['healthy'] ? 'success' : 'warning' }}">{{ $metrics['queue']['healthy'] ? 'Healthy' : 'Attention' }}</span>
            </div>
            <div class="card-body p-0">
                <table class="table table-sm mb-0">
                    <tr><td class="ps-3">Connection</td><td class="text-end pe-3"><code>{{ $metrics['queue']['connection'] }}</code></td></tr>
                    <tr><td class="ps-3">Pending</td><td class="text-end pe-3 fw-semibold">{{ $metrics['queue']['pending'] }}</td></tr>
                    <tr><td class="ps-3">Running</td><td class="text-end pe-3 fw-semibold">{{ $metrics['queue']['running'] }}</td></tr>
                    <tr><td class="ps-3">Failed</td><td class="text-end pe-3 fw-semibold {{ $metrics['queue']['failed'] > 0 ? 'text-danger' : '' }}">{{ $metrics['queue']['failed'] }}</td></tr>
                    <tr><td class="ps-3">Stuck (>30 min)</td><td class="text-end pe-3 fw-semibold {{ $metrics['queue']['stuck'] > 0 ? 'text-warning' : 'text-success' }}">{{ $metrics['queue']['stuck'] }}</td></tr>
                    <tr><td class="ps-3">Queue depth</td><td class="text-end pe-3">{{ $metrics['queue']['queue_size'] }}</td></tr>
                </table>
            </div>
        </div>
    </div>

    {{-- Worker status --}}
    <div class="col-lg-6">
        <div class="card panel-card h-100">
            <div class="card-header d-flex justify-content-between align-items-center">
                <h2 class="h5 mb-0"><i class="bi bi-cpu me-2"></i>Python worker</h2>
                <span class="badge bg-{{ $metrics['worker']['healthy'] ? 'success' : 'danger' }}">{{ $metrics['worker']['healthy'] ? 'Online' : 'Offline' }}</span>
            </div>
            <div class="card-body p-0">
                <table class="table table-sm mb-0">
                    <tr><td class="ps-3">URL</td><td class="text-end pe-3"><code>{{ $metrics['worker']['url'] }}</code></td></tr>
                    <tr><td class="ps-3">Status</td><td class="text-end pe-3 fw-semibold text-{{ $metrics['worker']['healthy'] ? 'success' : 'danger' }}">{{ $metrics['worker']['healthy'] ? 'Healthy' : 'Unreachable' }}</td></tr>
                    <tr><td class="ps-3">Version</td><td class="text-end pe-3">{{ $metrics['worker']['version'] ?? '—' }}</td></tr>
                    <tr><td class="ps-3">OpenTofu</td><td class="text-end pe-3"><span class="badge bg-{{ ($metrics['worker']['opentofu_available'] ?? false) ? 'success' : 'danger' }}">{{ $metrics['worker']['opentofu_version'] ?? 'Unavailable' }}</span></td></tr>
                    @if($metrics['worker']['error'])
                    <tr><td class="ps-3">Error</td><td class="text-end pe-3 small text-danger">{{ $metrics['worker']['error'] }}</td></tr>
                    @endif
                </table>
            </div>
        </div>
    </div>

    {{-- Database status --}}
    <div class="col-lg-6">
        <div class="card panel-card h-100">
            <div class="card-header">
                <h2 class="h5 mb-0"><i class="bi bi-database me-2"></i>Database</h2>
            </div>
            <div class="card-body p-0">
                <table class="table table-sm mb-0">
                    <tr><td class="ps-3">Connection</td><td class="text-end pe-3 text-{{ $metrics['database']['healthy'] ? 'success' : 'danger' }}">{{ $metrics['database']['healthy'] ? 'Connected' : 'Disconnected' }}</td></tr>
                    <tr><td class="ps-3">Driver</td><td class="text-end pe-3"><code>{{ $metrics['database']['driver'] }}</code></td></tr>
                    <tr><td class="ps-3">Database</td><td class="text-end pe-3">{{ $metrics['database']['database'] }}</td></tr>
                    <tr><td class="ps-3">Pending migrations</td><td class="text-end pe-3 {{ $metrics['database']['pending_migrations'] > 0 ? 'text-warning fw-semibold' : 'text-success' }}">{{ $metrics['database']['pending_migrations'] }}</td></tr>
                    <tr><td class="ps-3">Backups</td><td class="text-end pe-3">{{ $metrics['database']['backup_count'] }}</td></tr>
                    @if($metrics['database']['last_backup'])
                    <tr><td class="ps-3">Last backup</td><td class="text-end pe-3 small"><code>{{ $metrics['database']['last_backup'] }}</code></td></tr>
                    @endif
                </table>
            </div>
        </div>
    </div>

    {{-- Job statistics --}}
    <div class="col-lg-6">
        <div class="card panel-card h-100">
            <div class="card-header">
                <h2 class="h5 mb-0"><i class="bi bi-bar-chart me-2"></i>Job statistics (24h)</h2>
            </div>
            <div class="card-body p-0">
                <table class="table table-sm mb-0">
                    <tr><td class="ps-3">Total</td><td class="text-end pe-3 fw-semibold">{{ $metrics['jobs']['total_24h'] }}</td></tr>
                    <tr><td class="ps-3">Succeeded</td><td class="text-end pe-3 text-success fw-semibold">{{ $metrics['jobs']['succeeded_24h'] }}</td></tr>
                    <tr><td class="ps-3">Failed</td><td class="text-end pe-3 text-danger fw-semibold">{{ $metrics['jobs']['failed_24h'] }}</td></tr>
                    @if($metrics['jobs']['oldest_pending'])
                    <tr><td class="ps-3">Oldest pending</td><td class="text-end pe-3">#{{ $metrics['jobs']['oldest_pending']['id'] }} <span class="small text-secondary">({{ $metrics['jobs']['oldest_pending']['created_at'] }})</span></td></tr>
                    @endif
                </table>
            </div>
        </div>
    </div>

    {{-- Resource counts --}}
    <div class="col-lg-6">
        <div class="card panel-card h-100">
            <div class="card-header">
                <h2 class="h5 mb-0"><i class="bi bi-collection me-2"></i>Resources</h2>
            </div>
            <div class="card-body p-0">
                <table class="table table-sm mb-0">
                    <tr><td class="ps-3">Total VMs</td><td class="text-end pe-3">{{ $metrics['resources']['total_vms'] }}</td></tr>
                    <tr><td class="ps-3">Managed</td><td class="text-end pe-3">{{ $metrics['resources']['managed_vms'] }}</td></tr>
                    <tr><td class="ps-3">Imported</td><td class="text-end pe-3">{{ $metrics['resources']['imported_vms'] }}</td></tr>
                    <tr><td class="ps-3">Running</td><td class="text-end pe-3 text-success fw-semibold">{{ $metrics['resources']['running_vms'] }}</td></tr>
                    <tr><td class="ps-3">Orphans</td><td class="text-end pe-3 {{ $metrics['resources']['orphaned_resources'] > 0 ? 'text-warning fw-semibold' : 'text-success' }}">{{ $metrics['resources']['orphaned_resources'] }}</td></tr>
                    @if($metrics['resources']['orphaned_monthly_waste'] > 0)
                    <tr><td class="ps-3">Monthly waste</td><td class="text-end pe-3 text-warning fw-semibold">${{ number_format($metrics['resources']['orphaned_monthly_waste'], 2) }}</td></tr>
                    @endif
                </table>
            </div>
        </div>
    </div>

    {{-- Platform checks --}}
    <div class="col-lg-6">
        <div class="card panel-card h-100">
            <div class="card-header d-flex justify-content-between align-items-center">
                <h2 class="h5 mb-0"><i class="bi bi-shield-check me-2"></i>Config checks</h2>
                <span class="badge bg-{{ $metrics['platform']['healthy'] ? 'success' : 'warning' }}">{{ $metrics['platform']['summary']['pass'] }}/{{ $metrics['platform']['summary']['total'] }}</span>
            </div>
            <div class="card-body p-0" style="max-height:350px;overflow-y:auto;">
                <table class="table table-sm mb-0">
                    @foreach($metrics['platform']['checks'] as $check)
                    <tr>
                        <td class="ps-3">
                            <span class="text-{{ $check['status'] === 'pass' ? 'success' : ($check['status'] === 'warning' ? 'warning' : 'danger') }}">
                                <i class="bi bi-{{ $check['status'] === 'pass' ? 'check-circle' : ($check['status'] === 'warning' ? 'exclamation-triangle' : 'x-circle') }} me-1"></i>
                            </span>
                            {{ $check['label'] }}
                        </td>
                        <td class="text-end pe-3 small text-secondary">{{ $check['message'] }}</td>
                    </tr>
                    @endforeach
                </table>
            </div>
        </div>
    </div>
</div>

@if($autoRefresh ?? false)
@push('scripts')
<script>
    // Auto-refresh every 60 seconds
    let refreshTimer = setTimeout(() => location.reload(), 60000);
    document.addEventListener('visibilitychange', () => {
        if (document.hidden) clearTimeout(refreshTimer);
        else refreshTimer = setTimeout(() => location.reload(), 60000);
    });
</script>
@endpush
@endif
@endsection
