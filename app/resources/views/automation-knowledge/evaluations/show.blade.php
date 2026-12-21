@extends('layouts.app')
@section('title', 'Evaluation run #'.$run->id)
@section('content')
@php
    $modeReports = $run->report['mode_reports'] ?? [];
@endphp
<div class="d-flex flex-wrap justify-content-between align-items-end gap-3 mb-4">
    <div>
        <div class="eyebrow">SAVED RETRIEVAL EVALUATION</div>
        <h1 class="page-title">Run #{{ $run->id }}</h1>
        <p class="text-secondary mb-0">{{ $run->dataset_version }} · {{ str($run->split)->headline() }} · {{ $run->report['case_count'] ?? 0 }} cases</p>
    </div>
    <div class="d-flex gap-2">
        <a href="{{ route('automation-knowledge.evaluations.export', $run) }}" class="btn btn-outline-primary"><i class="bi bi-download me-1"></i>Export JSON</a>
        <a href="{{ route('automation-knowledge.evaluations.index') }}" class="btn btn-outline-secondary">All runs</a>
    </div>
</div>

<div class="alert alert-info">
    This report uses labelled synthetic cases. The dataset hash and configuration snapshot support reproducibility; prompts, source text, and vectors are not included.
</div>

@if(data_get($run->report, 'phase0_legacy_baseline_metrics'))
<div class="card panel-card mb-4">
    <div class="card-header"><h2 class="h5 mb-0">Frozen Phase 0 legacy baseline</h2></div>
    <div class="card-body">
        <p class="small text-secondary">Historical Phase 0 corpus reference; interpret separately from the versioned Phase 3 development/held-out case scores.</p>
        <div class="d-flex flex-wrap gap-4">
            @foreach(data_get($run->report, 'phase0_legacy_baseline_metrics', []) as $metric => $value)
            <div><strong>{{ str($metric)->replace('_', ' ')->title() }}</strong><br>{{ $value }}</div>
            @endforeach
        </div>
    </div>
</div>
@endif

<div class="card panel-card mb-4">
    <div class="card-header"><h2 class="h5 mb-0">Metrics by query category</h2></div>
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
            <thead><tr><th>Mode</th><th>Category</th><th>Level</th><th>Precision@5</th><th>Recall@5</th><th>MRR</th><th>nDCG@5</th></tr></thead>
            <tbody>
                @foreach($modeReports as $mode => $modeReport)
                    @foreach(data_get($modeReport, 'metrics.by_category', []) as $category => $categoryReport)
                        @foreach(['candidate_level' => 'Candidates', 'final_context' => 'Final context'] as $level => $label)
                        @php($metrics = $categoryReport[$level] ?? [])
                        <tr>
                            <td>{{ str($mode)->headline() }}</td>
                            <td>{{ str($category)->replace('_', ' ')->title() }}</td>
                            <td>{{ $label }}</td>
                            <td>{{ $metrics['precision_at_5'] ?? 'n/a' }}</td>
                            <td>{{ $metrics['recall_at_5'] ?? 'n/a' }}</td>
                            <td>{{ $metrics['mrr'] ?? 'n/a' }}</td>
                            <td>{{ $metrics['ndcg_at_5'] ?? 'n/a' }}</td>
                        </tr>
                        @endforeach
                    @endforeach
                @endforeach
            </tbody>
        </table>
    </div>
</div>

<div class="card panel-card mb-4">
    <div class="card-header"><h2 class="h5 mb-0">Run provenance</h2></div>
    <div class="card-body">
        <div class="row g-3">
            <div class="col-md-3"><strong>Dataset hash</strong><br><code>{{ $run->report['dataset_hash'] ?? 'Unavailable' }}</code></div>
            <div class="col-md-3"><strong>Corpus versions</strong><br>{{ collect($run->report['corpus_versions'] ?? [])->map(fn ($version, $corpus) => $corpus.' '.$version)->implode(', ') }}</div>
            <div class="col-md-3"><strong>Modes</strong><br>{{ implode(', ', $run->modes ?? []) }}</div>
            <div class="col-md-3"><strong>Configuration hash</strong><br><code>{{ $run->configuration_hash }}</code></div>
        </div>
        <hr>
        <div class="small text-secondary">
            Configuration {{ data_get($run->configuration_snapshot, 'retriever_configuration_version', 'unknown') }} ·
            generation {{ data_get($run->configuration_snapshot, 'active_generation', 'unknown') }} ·
            embedding {{ data_get($run->configuration_snapshot, 'embedding_enabled') ? 'enabled' : 'disabled' }} ·
            hybrid {{ data_get($run->configuration_snapshot, 'hybrid_enabled') ? 'enabled' : 'disabled' }} ·
            RRF k={{ data_get($run->configuration_snapshot, 'rrf_constant', 'n/a') }}
            <br>
            Vector coverage {{ data_get($run->configuration_snapshot, 'vector_coverage.status', 'unknown') }}:
            {{ data_get($run->configuration_snapshot, 'vector_coverage.indexed_chunks', 'n/a') }} /
            {{ data_get($run->configuration_snapshot, 'vector_coverage.eligible_chunks', 'n/a') }}
            ({{ data_get($run->configuration_snapshot, 'vector_coverage.coverage', 'n/a') }})
        </div>
    </div>
</div>

<div class="card panel-card mb-4">
    <div class="card-header"><h2 class="h5 mb-0">Side-by-side retrieval metrics</h2></div>
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
            <thead><tr><th>Mode</th><th>Level</th><th>Precision@5</th><th>Recall@5</th><th>MRR</th><th>nDCG@5</th><th>Fallback</th><th>Latency p50 / p95</th><th>Safety</th></tr></thead>
            <tbody>
                @foreach($modeReports as $mode => $modeReport)
                    @foreach(['candidate_level' => 'Candidates', 'final_context' => 'Final context'] as $level => $label)
                    @php($metrics = data_get($modeReport, 'metrics.'.$level, []))
                    <tr>
                        <td>{{ str($mode)->headline() }}</td>
                        <td>{{ $label }}</td>
                        <td>{{ $metrics['precision_at_5'] ?? 'n/a' }}</td>
                        <td>{{ $metrics['recall_at_5'] ?? 'n/a' }}</td>
                        <td>{{ $metrics['mrr'] ?? 'n/a' }}</td>
                        <td>{{ $metrics['ndcg_at_5'] ?? 'n/a' }}</td>
                        <td>{{ data_get($modeReport, 'availability.fallback_rate', 0) }}</td>
                        <td>{{ data_get($modeReport, 'availability.latency_ms.p50', 0) }} / {{ data_get($modeReport, 'availability.latency_ms.p95', 0) }} ms</td>
                        <td><span class="badge {{ data_get($modeReport, 'safety.status') === 'passed' ? 'text-bg-success' : 'text-bg-danger' }}">{{ str(data_get($modeReport, 'safety.status', 'unknown'))->headline() }}</span></td>
                    </tr>
                    @endforeach
                    <div class="small text-secondary mb-3">
                        Mandatory policy coverage is reported by dedicated Phase 3 integration gates, not this relevance-labelled corpus.
                        {{ data_get($run->report, 'mandatory_policy_gate.required_behavior', '') }}
                    </div>
                @endforeach
            </tbody>
        </table>
    </div>
</div>

<div class="card panel-card mb-4">
    <div class="card-header"><h2 class="h5 mb-0">Safety and blueprint checks</h2></div>
    <div class="card-body">
        @foreach($modeReports as $mode => $modeReport)
        <div class="mb-3">
            <strong>{{ str($mode)->headline() }}</strong>:
            {{ data_get($modeReport, 'safety.prohibited_candidates', 0) }} prohibited candidates,
            {{ data_get($modeReport, 'safety.prohibited_context_items', 0) }} prohibited context items,
            {{ data_get($modeReport, 'safety.scope_violations', 0) }} scope violations.
        </div>
        @endforeach
        @if(data_get($run->report, 'blueprint_comparison.status') === 'completed')
        <h3 class="h6 mt-3">Blueprint comparison</h3>
        <p class="small {{ data_get($run->report, 'blueprint_comparison.same_generator_and_model') ? 'text-success' : 'text-danger' }}">
            {{ data_get($run->report, 'blueprint_comparison.iterations', 0) }} paired iterations ·
            {{ data_get($run->report, 'blueprint_comparison.same_generator_and_model') ? 'same generator/model' : 'generator/model mismatch' }}
        </p>
        <div class="table-responsive">
            <table class="table table-sm align-middle mb-0">
                <thead><tr><th>Iteration / grounding mode</th><th>Generator / model</th><th>Selected evidence</th><th>Output checksum</th><th>Blueprint validation</th><th>Execution validation</th></tr></thead>
                <tbody>
                    @foreach(data_get($run->report, 'blueprint_comparison.results', []) as $mode => $iterations)
                        @foreach($iterations as $comparison)
                    <tr>
                        <td>{{ $comparison['iteration'] }} · {{ str($mode)->headline() }} · {{ str($comparison['effective_mode'] ?? 'none')->headline() }}</td>
                        <td>{{ $comparison['generator'] }} / {{ $comparison['model'] ?? 'unspecified' }}</td>
                        <td>
                            {{ implode(', ', $comparison['selected_labels'] ?? []) ?: 'None' }}
                            @foreach($comparison['selected_evidence'] ?? [] as $evidence)
                            <div class="small text-secondary">{{ $evidence['source_label'] }} · rev #{{ $evidence['revision_id'] }} · <code>{{ substr($evidence['chunk_checksum'], 0, 12) }}</code></div>
                            @endforeach
                        </td>
                        <td><code>{{ $comparison['output_checksum'] }}</code></td>
                        <td>{{ str($comparison['independent_blueprint_validation'])->headline() }}</td>
                        <td>{{ str($comparison['execution_validation'])->headline() }}</td>
                    </tr>
                        @endforeach
                    @endforeach
                </tbody>
            </table>
        </div>
        @else
        <div class="alert alert-warning mb-0">
            <strong>Blueprint comparison:</strong>
            {{ data_get($run->report, 'blueprint_comparison.note', 'No blueprint comparison is recorded for this run.') }}
        </div>
        @endif
    </div>
</div>

@foreach($modeReports as $mode => $modeReport)
<div class="card panel-card mb-4">
    <div class="card-header d-flex justify-content-between align-items-center">
        <h2 class="h5 mb-0">{{ str($mode)->headline() }} case rankings</h2>
        <span class="small text-secondary">Case query text is omitted from saved reports.</span>
    </div>
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
            <thead><tr><th>Case</th><th>Category</th><th>Outcome</th><th>Candidate ranking</th><th>Selected context</th><th>Relevant labels</th><th>Fallback</th></tr></thead>
            <tbody>
                @foreach(data_get($modeReport, 'cases', []) as $case)
                <tr>
                    <td><code>{{ $case['case_id'] }}</code><br><span class="small text-secondary">{{ str($case['split'])->headline() }}</span></td>
                    <td>{{ str($case['category'])->replace('_', ' ')->title() }}</td>
                    <td>{{ str($case['status'])->headline() }}<br><span class="small text-secondary">{{ str($case['effective_mode'] ?? 'none')->headline() }}</span></td>
                    <td>{{ implode(', ', $case['candidate_labels'] ?? []) ?: 'None' }}</td>
                    <td>
                        {{ implode(', ', $case['selected_labels'] ?? []) ?: 'None' }}
                        @foreach($case['selected_evidence'] ?? [] as $evidence)
                        <div class="small text-secondary">{{ $evidence['source_label'] }} · rev #{{ $evidence['revision_id'] }} · <code>{{ substr($evidence['chunk_checksum'], 0, 12) }}</code></div>
                        @endforeach
                    </td>
                    <td>{{ implode(', ', $case['relevant_labels'] ?? []) ?: 'None' }}</td>
                    <td>{{ $case['fallback_reason'] ?? 'None' }}</td>
                </tr>
                @endforeach
            </tbody>
        </table>
    </div>
</div>
@endforeach
@endsection
