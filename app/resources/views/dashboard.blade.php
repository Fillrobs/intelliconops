@extends('layouts.app')
@section('title', 'Overview')
@section('content')
<div class="d-flex justify-content-between align-items-start gap-3 mb-4">
    <div><div class="eyebrow">CONTROL PLANE</div><h1 class="page-title">Good {{ now()->hour < 12 ? 'morning' : (now()->hour < 18 ? 'afternoon' : 'evening') }}, {{ str(auth()->user()->name)->before(' ') }}.</h1><p class="text-secondary mb-0">Here is the current state of your cloud estate.</p></div>
    @if(auth()->user()->hasPermission('virtual_machines.create'))<a href="{{ route('virtual-machines.create') }}" class="btn btn-primary"><i class="bi bi-plus-lg me-1"></i> Request VM</a>@endif
</div>
<div class="row g-3 mb-4">
    @foreach([
        ['Virtual machines', $vmCount, 'bi-server', 'primary'],
        ['Running', $runningCount, 'bi-play-circle', 'success'],
        ['VM groups', $groupCount, 'bi-people', 'info'],
        ['Awaiting approval', $pendingCount, 'bi-hourglass-split', 'warning'],
    ] as [$label, $value, $icon, $colour])
        <div class="col-6 col-xl-3"><div class="metric-card"><div class="metric-icon text-{{ $colour }}"><i class="bi {{ $icon }}"></i></div><div><div class="metric-value">{{ $value }}</div><div class="text-secondary small">{{ $label }}</div></div></div></div>
    @endforeach
</div>
<div class="card panel-card">
    <div class="card-header d-flex justify-content-between align-items-center"><div><h2 class="h5 mb-0">Recent activity</h2><span class="small text-secondary">Provisioning and management jobs</span></div><a href="{{ route('jobs.index') }}" class="btn btn-sm btn-outline-secondary">View all</a></div>
    <div class="table-responsive"><table class="table table-hover align-middle mb-0">
        <thead><tr><th>Job</th><th>VM</th><th>Action</th><th>Requested by</th><th>Status</th><th>Created</th></tr></thead>
        <tbody>
        @forelse($recentJobs as $job)
            <tr><td><a href="{{ route('jobs.show', $job) }}" class="fw-semibold">#{{ $job->id }}</a></td><td>{{ $job->virtualMachine?->name ?? 'Removed VM' }}</td><td class="text-capitalize">{{ $job->action }}</td><td>{{ $job->requester->name }}</td><td><span class="status status-{{ $job->status->value }}">{{ str($job->status->value)->replace('_', ' ') }}</span></td><td class="text-secondary">{{ $job->created_at->diffForHumans() }}</td></tr>
        @empty<tr><td colspan="6" class="empty-state">No jobs yet. Your first build will appear here.</td></tr>@endforelse
        </tbody>
    </table></div>
</div>
@endsection
