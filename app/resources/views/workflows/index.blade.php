@extends('layouts.app')
@section('title', 'Workflows')
@section('content')
@php
    $statusColour = fn (string $status) => match ($status) {
        'succeeded' => 'success',
        'failed', 'cancelled' => 'danger',
        'running' => 'primary',
        'waiting_approval', 'waiting_release' => 'warning',
        default => 'secondary',
    };
@endphp

<div class="d-flex flex-wrap justify-content-between align-items-end gap-3 mb-4">
    <div>
        <div class="eyebrow">AUTOMATION</div>
        <h1 class="page-title">Workflows</h1>
        <p class="text-secondary mb-0">Published, versioned chains of Blueprints that execute against an existing virtual machine.</p>
    </div>
    <div class="d-flex gap-2">
        @if(auth()->user()->hasPermission('*'))
            <a href="{{ route('workflows.compose') }}" class="btn btn-primary"><i class="bi bi-magic me-1"></i>Compose with AI</a>
        @endif
        <a href="#recent-runs" class="btn btn-outline-secondary"><i class="bi bi-clock-history me-1"></i>Recent runs</a>
    </div>
</div>

<div class="row g-3 mb-4">
    @forelse($workflows as $workflow)
        @php
            $version = $workflow->versions->first();
            $provider = $version?->steps->first()?->blueprintVersion?->blueprint?->provider;
            $connectivity = $providerConnectivity[$provider] ?? [
                'reachable' => false,
                'label' => 'Connectivity unknown',
                'message' => 'Connectivity has not been tested.',
                'badge' => 'secondary',
            ];
        @endphp
        <div class="col-md-6 col-xl-4">
            <div class="card panel-card h-100">
                <div class="card-body p-4">
                    <div class="d-flex align-items-start gap-3 mb-3">
                        <div class="rounded bg-primary-subtle text-primary p-2"><i class="bi bi-diagram-3 fs-4"></i></div>
                        <div class="flex-grow-1">
                            <div class="d-flex flex-wrap align-items-center gap-2">
                                <h2 class="h5 mb-0">{{ $workflow->label }}</h2>
                                <span class="badge text-bg-success">Published</span>
                                <span class="badge text-bg-{{ $connectivity['badge'] }}" title="{{ $connectivity['message'] }}">
                                    <i class="bi bi-{{ $connectivity['reachable'] ? 'shield-check' : 'shield-exclamation' }} me-1"></i>{{ $connectivity['label'] }}
                                </span>
                            </div>
                            <div class="small text-secondary mt-1">
                                v{{ $version?->version }}
                                @if($provider)&middot; {{ strtoupper($provider) }}@endif
                                &middot; {{ $version?->steps->count() ?? 0 }} steps
                            </div>
                        </div>
                    </div>
                    <p class="small text-secondary">{{ Str::limit($workflow->description, 180) }}</p>
                    <div class="d-flex flex-wrap align-items-center gap-1" aria-label="Workflow steps">
                        @foreach($version?->steps ?? [] as $step)
                            <span class="badge bg-light text-dark border">{{ $step->sequence + 1 }}. {{ $step->name }}</span>
                            @if(! $loop->last)<i class="bi bi-arrow-right text-secondary small"></i>@endif
                        @endforeach
                    </div>
                </div>
                <div class="card-footer bg-transparent px-4 py-3">
                    <a href="{{ route('workflows.show', $workflow) }}" class="btn btn-primary w-100">View and start <i class="bi bi-arrow-right ms-1"></i></a>
                </div>
            </div>
        </div>
    @empty
        <div class="col-12">
            <div class="card panel-card"><div class="card-body text-center p-5 text-secondary">
                <i class="bi bi-diagram-3 fs-1 d-block mb-2"></i>
                <p class="mb-1">No published Workflows are available.</p>
                <span class="small">Install the demonstration Workflow or publish a Workflow definition to get started.</span>
            </div></div>
        </div>
    @endforelse
</div>

<div class="card panel-card" id="recent-runs">
    <div class="card-header">
        <h2 class="h5 mb-0">Recent Workflow runs</h2>
        <p class="small text-secondary mb-0">Runs are scoped to the virtual machine groups you can see.</p>
    </div>
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0 card-responsive">
            <thead><tr><th>Run</th><th>Workflow</th><th>Target</th><th>Current step</th><th>Status</th><th>Started</th></tr></thead>
            <tbody>
            @forelse($recentRuns as $run)
                @php($currentStep = $run->stepRuns->first(fn ($step) => !in_array($step->status, ['succeeded', 'skipped'], true)) ?? $run->stepRuns->last())
                <tr>
                    <td data-label="Run"><a class="fw-semibold" href="{{ route('workflows.runs.show', $run) }}">#{{ $run->id }}</a></td>
                    <td data-label="Workflow">{{ $run->workflow?->label }} <span class="text-secondary small">v{{ $run->version?->version }}</span></td>
                    <td data-label="Target">{{ $run->virtualMachine?->name ?? 'Removed' }}</td>
                    <td data-label="Current step">{{ $currentStep?->sequence !== null ? $currentStep->sequence + 1 : '—' }}. {{ $currentStep?->versionStep?->name ?? '—' }}</td>
                    <td data-label="Status"><span class="badge text-bg-{{ $statusColour($run->status) }}">{{ str($run->status)->replace('_', ' ')->title() }}</span></td>
                    <td data-label="Started">{{ $run->created_at->diffForHumans() }}</td>
                </tr>
            @empty
                <tr><td colspan="6" class="empty-state">No Workflow runs found.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
</div>
@endsection
