@extends('layouts.app')
@section('title', 'Retrieval evaluation')
@section('content')
<div class="d-flex flex-wrap justify-content-between align-items-end gap-3 mb-4">
    <div>
        <div class="eyebrow">GOVERNED AI GUIDANCE</div>
        <h1 class="page-title">Retrieval evaluation</h1>
        <p class="text-secondary mb-0">Saved results from the frozen Phase 0/2 and held-out synthetic evaluation corpus.</p>
    </div>
    <div class="d-flex flex-wrap gap-2">
        <a href="{{ route('automation-knowledge.retrievals.index') }}" class="btn btn-outline-secondary">Retrieval explanations</a>
        @if(auth()->user()->hasAnyPermission(['knowledge.manage', 'knowledge.approve']))
        <a href="{{ route('automation-knowledge.index') }}" class="btn btn-outline-secondary">Knowledge sources</a>
        @endif
    </div>
</div>

<div class="alert alert-info mb-4">
    <i class="bi bi-shield-lock me-1"></i>
    Evaluation runs are explicit CLI operations. Opening this view never calls an embedding or generative provider. Reports contain case labels and rankings, not prompts or source excerpts.
</div>

<div class="card panel-card">
    <div class="card-header d-flex justify-content-between align-items-center gap-2">
        <div><h2 class="h5 mb-0">Saved runs</h2><div class="small text-secondary">Metrics are diagnostic; no quantitative improvement threshold is a release gate.</div></div>
        <span class="badge bg-light text-dark border">{{ $runs->total() }} total</span>
    </div>
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
            <thead>
                <tr>
                    <th>Run</th>
                    <th>Dataset / split</th>
                    <th>Modes</th>
                    <th>Cases</th>
                    <th>Safety</th>
                    <th>Created</th>
                </tr>
            </thead>
            <tbody>
                @forelse($runs as $run)
                @php
                    $modeReports = $run->report['mode_reports'] ?? [];
                    $safetyPassed = collect($modeReports)->every(fn (array $modeReport): bool => data_get($modeReport, 'safety.status') === 'passed');
                @endphp
                <tr>
                    <td><a href="{{ route('automation-knowledge.evaluations.show', $run) }}">#{{ $run->id }}</a></td>
                    <td>{{ $run->dataset_version }}<br><span class="small text-secondary">{{ str($run->split)->headline() }}</span></td>
                    <td>{{ implode(', ', $run->modes ?? []) }}</td>
                    <td>{{ $run->report['case_count'] ?? 0 }}</td>
                    <td><span class="badge {{ $safetyPassed ? 'text-bg-success' : 'text-bg-danger' }}">{{ $safetyPassed ? 'Passed' : 'Review required' }}</span></td>
                    <td>{{ $run->created_at->format('Y-m-d H:i:s') }}</td>
                </tr>
                @empty
                <tr><td colspan="6" class="p-5 text-center text-secondary">No saved evaluation runs. Use the explicit <code>automation-knowledge:evaluate</code> command to create one.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    @if($runs->hasPages())
    <div class="card-footer">{{ $runs->links() }}</div>
    @endif
</div>
@endsection
