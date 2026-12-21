@extends('layouts.app')
@section('title', 'Retrieval explanation')
@section('content')
<div class="d-flex flex-wrap justify-content-between align-items-end gap-3 mb-4">
    <div>
        <div class="eyebrow">GOVERNED AI GUIDANCE</div>
        <h1 class="page-title">Retrieval #{{ $event->id }}</h1>
        <p class="text-secondary mb-0">Evidence selection, ranking, and current availability for this query.</p>
    </div>
    <div class="d-flex flex-wrap gap-2">
        <a href="{{ route('automation-knowledge.retrievals.index') }}" class="btn btn-outline-secondary"><i class="bi bi-arrow-left me-1"></i>My retrievals</a>
        <button type="button" class="btn btn-outline-primary" data-bs-toggle="modal" data-bs-target="#knowledgeRetrievalHelp"><i class="bi bi-question-circle me-1"></i>What is a retrieval record?</button>
    </div>
</div>

<div class="alert {{ $event->effective_mode === 'blocked' ? 'alert-danger' : ($event->fallback_reason ? 'alert-warning' : 'alert-info') }} mb-4">
    <strong>Requested mode:</strong> {{ str($event->requested_mode ?? 'lexical')->headline() }}
    · <strong>Effective mode:</strong> {{ str($event->effective_mode ?? 'lexical')->headline() }}
    @if($event->fallback_reason)
    · <strong>Fallback/diagnostic:</strong> <code>{{ $event->fallback_reason }}</code>
    @endif
    @if($event->embedding_generation_id)
    · <strong>Embedding generation:</strong> <code>{{ $event->embedding_generation_id }}</code>
    @endif
</div>

<div class="row g-3 mb-4">
    <div class="col-md-3"><div class="card panel-card h-100"><div class="card-body"><div class="eyebrow">STATUS</div><div class="h5 mt-2 mb-0">{{ str($event->status)->headline() }}</div></div></div></div>
    <div class="col-md-3"><div class="card panel-card h-100"><div class="card-body"><div class="eyebrow">RETRIEVER</div><div class="h6 font-monospace mt-2 mb-0">{{ $event->retriever_version }}</div></div></div></div>
    <div class="col-md-3"><div class="card panel-card h-100"><div class="card-body"><div class="eyebrow">ONTOLOGY</div><div class="h6 font-monospace mt-2 mb-0">{{ $event->ontology_version }}</div></div></div></div>
    <div class="col-md-3"><div class="card panel-card h-100"><div class="card-body"><div class="eyebrow">RETRIEVAL LATENCY</div><div class="h5 mt-2 mb-0">{{ number_format((float) $event->latency_ms, 2) }} ms</div><div class="small text-secondary mt-1">Excludes event write</div></div></div></div>
</div>

<div class="card panel-card mb-4">
    <div class="card-header"><h2 class="h5 mb-0">Recorded query scope</h2></div>
    <div class="card-body">
        <div class="mb-3">
            <div class="eyebrow">TRIGGERED BY</div>
            <div class="mt-1"><strong>{{ $event->trigger_label ?: ($event->trigger_type ? str($event->trigger_type)->replace('_', ' ')->title() : 'Origin not recorded') }}</strong>@if($event->trigger_id) <span class="text-secondary">· reference #{{ $event->trigger_id }}</span>@endif</div>
            @unless($event->trigger_type)<div class="small text-secondary">This record was created before retrieval origins were recorded.</div>@endunless
        </div>
        <div class="d-flex flex-wrap gap-2 mb-2">
            <span class="badge bg-light text-dark border">Provider: {{ strtoupper($event->provider ?? 'Any') }}</span>
            <span class="badge bg-light text-dark border">OS: {{ ucfirst($event->os_family ?? 'Any') }}</span>
            <span class="badge bg-light text-dark border">Current authorised overlays: {{ $currentOverlayCount }}</span>
        </div>
        <div class="small text-secondary">Query HMAC: <code class="text-break">{{ $event->query_hash }}</code></div>
        <div class="small text-secondary mt-1">Context checksum: <code class="text-break">{{ $event->context_checksum ?? 'Not available' }}</code></div>
    </div>
</div>

<section class="card panel-card" aria-labelledby="candidate-heading">
    <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
        <div><h2 class="h5 mb-0" id="candidate-heading">Candidates and selection reasons</h2><div class="small text-secondary">Selected chunks were included in the bounded context; other candidates ranked but did not make the final set. Evidence and concept details are subject to current access and approval.</div></div>
        <span class="badge bg-light text-dark border">{{ $candidates->where('selected', true)->count() }} selected · {{ $candidates->count() }} ranked</span>
    </div>
    <div class="card-body p-0">
        @forelse($candidates as $candidate)
        <article class="border-bottom p-3 p-lg-4">
            <div class="d-flex flex-wrap justify-content-between gap-2">
                <div>
                    <div class="d-flex flex-wrap align-items-center gap-2">
                        <h3 class="h6 mb-0">{{ $candidate['title'] ?? 'Evidence unavailable' }}</h3>
                        @if($candidate['selected'])<span class="badge text-bg-success">Selected</span>@else<span class="badge text-bg-secondary">Not selected</span>@endif
                        @if($candidate['available'] && $candidate['revision'])<span class="badge bg-light text-dark border">Revision {{ $candidate['revision'] }}</span>@endif
                    </div>
                    @if($candidate['available'] && $candidate['heading_path'])
                    <div class="small text-secondary mt-1">{{ implode(' / ', $candidate['heading_path']) }}</div>
                    @endif
                </div>
                <div class="small text-secondary text-end">
                    @if($candidate['selection_reason'] === 'mandatory')
                    Mandatory policy context
                    @else
                    Lexical {{ $candidate['lexical_rank'] ?? '—' }} / {{ is_numeric($candidate['lexical_score']) ? number_format((float) $candidate['lexical_score'], 6) : '—' }}
                    · Semantic {{ $candidate['semantic_rank'] ?? '—' }} / {{ is_numeric($candidate['semantic_score']) ? number_format((float) $candidate['semantic_score'], 6) : '—' }}
                    · Fused {{ $candidate['fusion_rank'] ?? '—' }} / {{ is_numeric($candidate['fusion_score']) ? number_format((float) $candidate['fusion_score'], 6) : '—' }}
                    @endif
                </div>
            </div>
            @if($candidate['available'])
            <div class="small mt-3"><strong>Why:</strong> {{ implode('; ', $candidate['reasons']) ?: 'Eligible lexical match' }}</div>
            @if($candidate['policy_authority'])
            <div class="small mt-1"><strong>Policy:</strong> {{ str($candidate['policy_authority'])->headline() }} · <code>{{ $candidate['validator_key'] }}</code></div>
            @endif
            @unless($candidate['selected'])
            <div class="small mt-1"><strong>Selection:</strong> Not included after ranking due to the result, context, or per-source limit.</div>
            @endunless
            @if($candidate['matched_concepts'])
            <div class="small mt-1"><strong>Governed concepts:</strong> <code>{{ implode(', ', $candidate['matched_concepts']) }}</code></div>
            @endif
            <details class="mt-3">
                <summary class="small text-primary">View bounded evidence excerpt</summary>
                <pre class="bg-light rounded p-3 mt-2 text-wrap"><code>{{ $candidate['content'] }}</code></pre>
                <div class="small text-secondary">Chunk #{{ $candidate['chunk_id'] }} · SHA-256 <code>{{ $candidate['chunk_checksum'] }}</code></div>
            </details>
            @else
            <p class="small text-secondary mt-3 mb-0">The evidence is no longer available under its current approval, validity, or access scope. Its excerpt and matching details are hidden.</p>
            @endif
        </article>
        @empty
        <div class="p-5 text-center text-secondary">This retrieval produced no ranked evidence candidates.</div>
        @endforelse
    </div>
</section>
@include('automation-knowledge.retrievals._help-modal')
@endsection
