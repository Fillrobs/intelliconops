@extends('layouts.app')
@section('title', 'Infrastructure Targets')
@section('content')

<div class="d-flex flex-wrap justify-content-between align-items-end gap-3 mb-4">
    <div>
        <div class="eyebrow">ADMINISTRATION · INFRASTRUCTURE</div>
        <h1 class="page-title">Infrastructure Targets</h1>
        <p class="text-secondary mb-0">Configure the private cloud and virtualisation environments managed by IntelliconOps.</p>
    </div>
    <a href="{{ route('cloud-targets.create') }}" class="btn btn-primary">
        <i class="bi bi-plus-circle me-1"></i>Add Infrastructure Target
    </a>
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

@if($targets->isEmpty())
<div class="card panel-card">
    <div class="card-body p-5 text-center">
        <i class="bi bi-cloud-plus display-4 text-secondary mb-3 d-block"></i>
        <h2 class="h5 mb-2">No infrastructure targets configured</h2>
        <p class="text-secondary mb-4">Add an infrastructure target to start managing private cloud and virtualisation platforms.</p>
        <a href="{{ route('cloud-targets.create') }}" class="btn btn-primary"><i class="bi bi-plus-circle me-1"></i>Add Infrastructure Target</a>
    </div>
</div>
@else
<div class="card panel-card">
    <div class="table-responsive">
        <table class="table table-hover mb-0">
            <thead class="table-light">
                <tr>
                    <th>Target</th>
                    <th>Provider</th>
                    <th>Type</th>
                    <th>Status</th>
                    <th>Last checked</th>
                    <th>Resources</th>
                    <th></th>
                </tr>
            </thead>
            <tbody>
                @foreach($targets as $target)
                <tr>
                    <td>
                        <a href="{{ route('cloud-targets.show', $target) }}" class="fw-semibold text-decoration-none">{{ $target->name }}</a>
                        @if($target->description)
                            <div class="text-secondary small">{{ Str::limit($target->description, 60) }}</div>
                        @endif
                        @if($target->endpoint)
                            <div class="text-secondary small font-monospace">{{ $target->endpoint }}</div>
                        @endif
                    </td>
                    <td>
                        <span class="fw-semibold">{{ $target->providerType->name }}</span>
                        @if($target->region)
                            <div class="text-secondary small">{{ $target->region }}</div>
                        @endif
                    </td>
                    <td>
                        <span class="badge bg-light text-dark">{{ $target->providerType->categoryLabel() }}</span>
                    </td>
                    <td>
                        <i class="{{ $target->statusIcon() }} me-1"></i>
                        <span class="text-capitalize">{{ str_replace('_', ' ', $target->status) }}</span>
                        @if(!$target->enabled)
                            <span class="badge bg-secondary-subtle text-secondary ms-1">Disabled</span>
                        @endif
                    </td>
                    <td class="text-secondary small">
                        {{ $target->last_checked_at ? $target->last_checked_at->diffForHumans() : '—' }}
                    </td>
                    <td class="text-secondary">
                        {{ $target->resource_count > 0 ? $target->resource_count.' VMs' : '—' }}
                    </td>
                    <td class="text-end">
                        <div class="d-flex gap-2 justify-content-end">
                            <form method="POST" action="{{ route('cloud-targets.test', $target) }}">
                                @csrf
                                <button class="btn btn-sm btn-outline-secondary" title="Test connection"><i class="bi bi-wifi"></i></button>
                            </form>
                            <a href="{{ route('cloud-targets.edit', $target) }}" class="btn btn-sm btn-outline-secondary" title="Edit"><i class="bi bi-pencil"></i></a>
                            <a href="{{ route('cloud-targets.show', $target) }}" class="btn btn-sm btn-outline-secondary" title="View"><i class="bi bi-eye"></i></a>
                        </div>
                    </td>
                </tr>
                @endforeach
            </tbody>
        </table>
    </div>
</div>
@endif

@if($providerTypes->isNotEmpty())
<div class="card panel-card mt-4">
    <div class="card-header">
        <h2 class="h5 mb-0">Provider catalogue</h2>
        <p class="small text-secondary mb-0">Supported infrastructure platforms.</p>
    </div>
    <div class="card-body p-4">
        @foreach($providerTypes as $category => $types)
        <h3 class="h6 text-uppercase text-secondary mb-3 mt-2">
            {{ match($category) { 'public_cloud' => 'Public Cloud', 'virtualisation' => 'Virtualisation', 'private_cloud' => 'Private Cloud', default => ucfirst($category) } }}
        </h3>
        <div class="row g-2 mb-4">
            @foreach($types as $type)
            <div class="col-md-4 col-lg-3">
                <div class="border rounded p-3 d-flex align-items-center gap-3 h-100 {{ $type->isAvailable() ? '' : 'opacity-50' }}">
                    <i class="{{ $type->icon ?? 'bi-cloud' }} fs-4 text-secondary flex-shrink-0"></i>
                    <div class="min-w-0">
                        <div class="fw-semibold">{{ $type->name }}</div>
                        <span class="badge bg-{{ $type->statusBadge() }}-subtle text-{{ $type->statusBadge() }} small">{{ ucfirst($type->status) }}</span>
                    </div>
                    @if($type->isAvailable())
                    <a href="{{ route('cloud-targets.create', ['provider_type' => $type->key]) }}" class="btn btn-sm btn-outline-primary ms-auto flex-shrink-0">Add</a>
                    @endif
                </div>
            </div>
            @endforeach
        </div>
        @endforeach
    </div>
</div>
@endif

@endsection
