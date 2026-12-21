@extends('layouts.app')
@section('title', 'Orphaned resources')
@section('content')
<div class="d-flex justify-content-between align-items-end mb-4">
    <div>
        <div class="eyebrow">INVENTORY</div>
        <h1 class="page-title">Orphaned resources</h1>
        <p class="text-secondary mb-0">Unattached Azure resources that may be costing money without serving any workload.</p>
    </div>
    <form method="post" action="{{ route('orphans.detect') }}">
        @csrf
        <button type="submit" class="btn btn-primary" data-processing-label="Scanning…">
            <i class="bi bi-search me-1"></i> Scan for orphans
        </button>
    </form>
</div>

<div class="row g-3 mb-4">
    <div class="col-md-3">
        <div class="card panel-card h-100">
            <div class="card-body text-center p-3">
                <div class="fw-bold fs-4 {{ $stats['total'] > 0 ? 'text-warning' : 'text-success' }}">{{ $stats['total'] }}</div>
                <div class="small text-secondary">Active orphans</div>
            </div>
        </div>
    </div>
    <div class="col-md-3">
        <div class="card panel-card h-100">
            <div class="card-body text-center p-3">
                <div class="fw-bold fs-4">{{ $stats['disks'] }}</div>
                <div class="small text-secondary">Unattached disks</div>
            </div>
        </div>
    </div>
    <div class="col-md-3">
        <div class="card panel-card h-100">
            <div class="card-body text-center p-3">
                <div class="fw-bold fs-4">{{ $stats['nics'] }}</div>
                <div class="small text-secondary">Orphaned NICs</div>
            </div>
        </div>
    </div>
    <div class="col-md-3">
        <div class="card panel-card h-100">
            <div class="card-body text-center p-3">
                <div class="fw-bold fs-4">{{ $stats['pips'] }}</div>
                <div class="small text-secondary">Unattached public IPs</div>
            </div>
        </div>
    </div>
</div>

@if($monthlyWaste > 0)
<div class="alert alert-warning d-flex align-items-center gap-2 mb-4">
    <i class="bi bi-cash-stack fs-5"></i>
    <div>
        <strong>Estimated monthly waste: ${{ number_format($monthlyWaste, 2) }}</strong>
        <span class="d-block small">Based on Azure list prices for the detected orphaned resources. Actual costs may vary.</span>
    </div>
</div>
@endif

<div class="d-flex justify-content-between align-items-center mb-3">
    <div class="d-flex gap-2">
        <a href="{{ route('orphans.index', ['show' => 'active']) }}" class="btn btn-sm {{ request('show') !== 'cleaned' ? 'btn-primary' : 'btn-outline-primary' }}">Active ({{ $stats['total'] }})</a>
        <a href="{{ route('orphans.index', ['show' => 'cleaned']) }}" class="btn btn-sm {{ request('show') === 'cleaned' ? 'btn-primary' : 'btn-outline-primary' }}">Cleaned ({{ $stats['cleaned'] }})</a>
    </div>
    @if($stats['total'] > 0)
    <div class="d-flex gap-2">
        <form method="post" action="{{ route('orphans.cleanup-all') }}" onsubmit="return confirm('Delete ALL active orphaned resources? This cannot be undone.')">
            @csrf
            <button type="submit" class="btn btn-danger btn-sm" data-processing-label="Cleaning up…">
                <i class="bi bi-trash me-1"></i> Clean up all
            </button>
        </form>
    </div>
    @endif
</div>

<div class="card panel-card">
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0 card-responsive">
            <thead>
                <tr>
                    <th>Name</th>
                    <th>Type</th>
                    <th>Account</th>
                    <th>Resource Group</th>
                    <th>Region</th>
                    <th>Details</th>
                    <th>Est. Cost/mo</th>
                    <th>Discovered</th>
                    <th></th>
                </tr>
            </thead>
            <tbody>
                @forelse($orphans as $orphan)
                <tr>
                    <td>
                        <span class="fw-semibold">{{ $orphan->name }}</span>
                        @if($orphan->is_cleaned)
                            <span class="badge bg-success ms-1">Cleaned</span>
                        @endif
                    </td>
                    <td>
                        <span class="badge bg-{{ match($orphan->resource_type) { 'managed_disk' => 'primary', 'network_interface' => 'info', 'public_ip_address' => 'secondary', default => 'dark' } }}">
                            {{ $orphan->type_label }}
                        </span>
                    </td>
                    <td><span class="small">{{ $orphan->cloudAccount->name }}</span></td>
                    <td><code class="small">{{ $orphan->resource_group }}</code></td>
                    <td>{{ $orphan->region }}</td>
                    <td>
                        <span class="small">
                            @if($orphan->size_gb) {{ $orphan->size_gb }} GB · @endif
                            @if($orphan->sku) {{ $orphan->sku }} · @endif
                            @if($orphan->ip_address) {{ $orphan->ip_address }} · @endif
                            @if($orphan->status) {{ str($orphan->status)->lower() }} @endif
                        </span>
                    </td>
                    <td><span class="fw-semibold {{ $orphan->monthly_cost_estimate > 0 ? 'text-warning' : 'text-secondary' }}">{{ $orphan->monthly_cost_formatted }}</span></td>
                    <td><span class="small text-secondary">{{ $orphan->discovered_at?->diffForHumans() ?? '—' }}</span></td>
                    <td class="text-end">
                        @if(!$orphan->is_cleaned)
                        <form method="post" action="{{ route('orphans.cleanup', $orphan) }}" class="d-inline" onsubmit="return confirm('Delete {{ addslashes($orphan->name) }} ({{ $orphan->type_label }})? This cannot be undone.')">
                            @csrf
                            <button type="submit" class="btn btn-outline-danger btn-sm">
                                <i class="bi bi-trash me-1"></i> Clean up
                            </button>
                        </form>
                        @else
                            <span class="small text-secondary">Cleaned {{ $orphan->cleaned_up_at?->diffForHumans() }}</span>
                        @endif
                    </td>
                </tr>
                @empty
                <tr><td colspan="9" class="empty-state">No orphaned resources found. {{ request('show') === 'cleaned' ? 'No resources have been cleaned up yet.' : 'All resources are properly attached.' }}</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    @if($orphans->hasPages())
    <div class="card-footer bg-white">{{ $orphans->links() }}</div>
    @endif
</div>
@endsection
