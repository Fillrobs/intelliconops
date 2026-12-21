@extends('layouts.app')
@section('title', 'Virtual machines')
@section('content')
<div class="d-flex justify-content-between align-items-end mb-4">
    <div><div class="eyebrow">COMPUTE</div><h1 class="page-title">Virtual machines</h1><p class="text-secondary mb-0">Cloud resources visible through your group memberships.</p></div>
    <div class="d-flex gap-2">
        @if(auth()->user()->isAdministrator())
            <form method="POST" action="{{ route('virtual-machines.resync') }}">
                @csrf
                <button class="btn btn-outline-primary" type="submit"><i class="bi bi-arrow-repeat me-1"></i> Resync inventory</button>
            </form>
        @endif
        @if(auth()->user()->hasPermission('virtual_machines.create'))<a href="{{ route('virtual-machines.create') }}" class="btn btn-primary"><i class="bi bi-plus-lg me-1"></i> Request VM</a>@endif
    </div>
</div>

{{-- Tabs --}}
<ul class="nav nav-tabs mb-3">
    <li class="nav-item">
        <a class="nav-link {{ $tab === 'running' ? 'active' : '' }}" href="{{ route('virtual-machines.index', ['tab' => 'running']) }}">
            <i class="bi bi-play-circle me-1"></i>Running
            <span class="badge bg-secondary ms-1">{{ $counts['running'] }}</span>
        </a>
    </li>
    <li class="nav-item">
        <a class="nav-link {{ $tab === 'planned' ? 'active' : '' }}" href="{{ route('virtual-machines.index', ['tab' => 'planned']) }}">
            <i class="bi bi-building me-1"></i>Build plans
            <span class="badge bg-secondary ms-1">{{ $counts['planned'] }}</span>
        </a>
    </li>
    <li class="nav-item">
        <a class="nav-link {{ $tab === 'deleted' ? 'active' : '' }}" href="{{ route('virtual-machines.index', ['tab' => 'deleted']) }}">
            <i class="bi bi-archive me-1"></i>Removed
            <span class="badge bg-secondary ms-1">{{ $counts['deleted'] }}</span>
        </a>
    </li>
</ul>

<div class="card panel-card">
    <div class="table-responsive">
    <table class="table table-hover align-middle mb-0 card-responsive">
        <thead><tr><th>Name</th><th>Group</th><th>Provider</th><th>Region</th><th>Size</th><th>Est. cost/mo</th><th>Owner</th><th>Status</th><th>Drift</th><th></th></tr></thead>
        <tbody>
        @forelse($virtualMachines as $vm)
            <tr>
                <td data-label="Name"><a class="fw-semibold text-decoration-none" href="{{ route('virtual-machines.show', $vm) }}"><i class="bi bi-server me-2 text-primary"></i>{{ $vm->name }}</a></td>
                <td data-label="Group">{{ $vm->group?->name ?? '—' }}</td>
                <td data-label="Provider">@php
    $vmCloud = match($vm->provider) {
        'aws' => ['short' => 'AWS', 'class' => 'aws'],
        'azure' => ['short' => 'Azure', 'class' => 'azure'],
        'gcp' => ['short' => 'GCP', 'class' => 'gcp'],
        default => ['short' => strtoupper($vm->provider), 'class' => 'other'],
    };
@endphp
<div class="cloud-provider cloud-provider-{{ $vmCloud['class'] }}" aria-label="{{ $vm->provider }} cloud">
    <span class="cloud-provider-icon" aria-hidden="true"><i class="bi bi-cloud-fill"></i></span>
    <span class="cloud-provider-copy"><span class="cloud-provider-name">{{ $vmCloud['short'] }}</span></span>
</div></td>
                <td data-label="Region">{{ $vm->region }}</td>
                <td data-label="Size"><code>{{ $vm->size }}</code></td>
                <td data-label="Cost/mo" class="text-nowrap">@if($vm->monthly_cost_estimate)<span class="fw-semibold text-success">${{ number_format($vm->monthly_cost_estimate, 0) }}</span>@else<span class="text-secondary">—</span>@endif</td>
                <td data-label="Owner">{{ $vm->owner?->name ?? '—' }}</td>
                <td data-label="Status"><span class="status status-{{ $vm->status }}">{{ str($vm->status)->replace('_',' ') }}</span>@if($vm->lease_status) <span class="badge bg-{{ $vm->lease_status['is_expired'] ? 'danger' : ($vm->lease_status['is_critical'] ? 'warning' : ($vm->lease_status['is_warning'] ? 'light text-dark' : 'info')) }} ms-1">{{ $vm->lease_status['label'] }}</span>@endif</td>
                <td data-label="Drift">@if($vm->origin === 'managed')<span class="badge bg-{{ $vm->drift_status === 'in_sync' ? 'success' : ($vm->drift_status === 'drifted' ? 'warning' : 'secondary') }}">{{ $vm->drift_status === 'in_sync' ? 'In Sync' : ($vm->drift_status === 'drifted' ? 'Drifted' : 'Unknown') }}</span>@else<span class="badge bg-info">Imported</span>@endif</td>
                <td><div class="d-flex gap-1"><a href="{{ route('virtual-machines.show', $vm) }}" class="btn btn-sm btn-outline-secondary">Details</a><a href="{{ route('virtual-machines.ansible-studio', $vm) }}" class="btn btn-sm btn-outline-primary" title="Open Ansible Studio"><i class="bi bi-code-square"></i></a></div></td>
            </tr>
        @empty
            <tr><td colspan="10" class="empty-state">No virtual machines in this category.</td></tr>
        @endforelse
        </tbody>
    </table>
    </div>
    @if($virtualMachines->hasPages())<div class="card-footer bg-white">{{ $virtualMachines->links() }}</div>@endif
</div>
@endsection
