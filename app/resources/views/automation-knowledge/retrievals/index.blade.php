@extends('layouts.app')
@section('title', 'Knowledge retrieval explanations')
@section('content')
<div class="d-flex flex-wrap justify-content-between align-items-end gap-3 mb-4">
    <div>
        <div class="eyebrow">GOVERNED AI GUIDANCE</div>
        <h1 class="page-title">Retrieval explanations</h1>
        <p class="text-secondary mb-0">Inspect your recent knowledge queries, their scope, and which evidence was selected. Raw prompts are not stored.</p>
    </div>
    <div class="d-flex flex-wrap gap-2">
        @if(auth()->user()->hasPermission('knowledge.evaluate'))
        <a href="{{ route('automation-knowledge.evaluations.index') }}" class="btn btn-outline-primary"><i class="bi bi-graph-up me-1"></i>Retrieval evaluation</a>
        @endif
        @if(auth()->user()->hasAnyPermission(['knowledge.manage', 'knowledge.approve']))
        <a href="{{ route('automation-knowledge.index') }}" class="btn btn-outline-secondary"><i class="bi bi-database-check me-1"></i>Knowledge sources</a>
        @endif
        @if(auth()->user()->hasAnyPermission(['knowledge.manage', 'knowledge.approve', 'knowledge.ontology.manage']))
        <a href="{{ route('automation-knowledge.review') }}" class="btn btn-outline-secondary"><i class="bi bi-inboxes me-1"></i>Ontology review</a>
        @endif
        <button type="button" class="btn btn-outline-primary" data-bs-toggle="modal" data-bs-target="#knowledgeRetrievalHelp"><i class="bi bi-question-circle me-1"></i>What is a retrieval record?</button>
    </div>
</div>

<div class="alert alert-info mb-4">
    <i class="bi bi-shield-lock me-1"></i>
    This view is limited to your own retrieval events. Evidence and concept details are shown only while they remain approved, valid, and within your current access scope, including access to the original target.
</div>

<form method="get" class="card panel-card mb-4" aria-label="Filter retrieval records">
    <div class="card-body py-3">
        <div class="row g-2 align-items-end">
            <div class="col-md-3">
                <label class="form-label small" for="retrieval-trigger-filter">Triggered by</label>
                <select class="form-select" id="retrieval-trigger-filter" name="trigger_type">
                    <option value="">All triggers</option>
                    <option value="blueprint_draft" @selected($filters['triggerType'] === 'blueprint_draft')>New Blueprint draft</option>
                    <option value="blueprint_revision" @selected($filters['triggerType'] === 'blueprint_revision')>Blueprint revision</option>
                    <option value="workflow_composition" @selected($filters['triggerType'] === 'workflow_composition')>Workflow composition</option>
                    <option value="ai_day2" @selected($filters['triggerType'] === 'ai_day2')>AI Day-2</option>
                    <option value="evaluation" @selected($filters['triggerType'] === 'evaluation')>Evaluation</option>
                    <option value="unknown" @selected($filters['triggerType'] === 'unknown')>Origin not recorded</option>
                </select>
            </div>
            <div class="col-md-3">
                <label class="form-label small" for="retrieval-provider-filter">Provider</label>
                <select class="form-select" id="retrieval-provider-filter" name="provider">
                    <option value="">All providers</option>
                    @foreach(['aws' => 'AWS', 'azure' => 'Azure', 'gcp' => 'GCP', 'mock' => 'Simulator', 'any' => 'Any / not supplied'] as $value => $label)
                    <option value="{{ $value }}" @selected($filters['provider'] === $value)>{{ $label }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-md-3">
                <label class="form-label small" for="retrieval-os-filter">Operating system</label>
                <select class="form-select" id="retrieval-os-filter" name="os_family">
                    <option value="">All operating systems</option>
                    <option value="linux" @selected($filters['osFamily'] === 'linux')>Linux</option>
                    <option value="windows" @selected($filters['osFamily'] === 'windows')>Windows</option>
                    <option value="any" @selected($filters['osFamily'] === 'any')>Any / not supplied</option>
                </select>
            </div>
            <div class="col-md-3 d-flex gap-2">
                <button class="btn btn-primary flex-grow-1"><i class="bi bi-funnel me-1"></i>Filter</button>
                <a href="{{ route('automation-knowledge.retrievals.index') }}" class="btn btn-outline-secondary">Clear</a>
            </div>
        </div>
    </div>
</form>

<div class="card panel-card">
    <div class="card-header d-flex justify-content-between align-items-center gap-2">
        <div><h2 class="h5 mb-0">Recent retrievals</h2><div class="small text-secondary">Query hashes and result metadata only; no raw prompts.</div></div>
        <span class="badge bg-light text-dark border">{{ $events->total() }} total</span>
    </div>
    <div class="list-group list-group-flush">
        @forelse($events as $event)
        <a class="list-group-item list-group-item-action p-3" href="{{ route('automation-knowledge.retrievals.show', $event) }}">
            <div class="d-flex flex-wrap justify-content-between gap-2">
                <div>
                    <strong>Retrieval #{{ $event->id }}</strong>
                    <span class="badge {{ $event->status === 'completed' ? 'text-bg-success' : ($event->status === 'denied' ? 'text-bg-danger' : 'text-bg-secondary') }} ms-1">{{ str($event->status)->headline() }}</span>
                    <div class="small mt-1"><strong>Triggered by:</strong> {{ $event->trigger_label ?: ($event->trigger_type ? str($event->trigger_type)->replace('_', ' ')->title() : 'Origin not recorded') }}@if($event->trigger_id) <span class="text-secondary">(#{{ $event->trigger_id }})</span>@endif</div>
                    <div class="small text-secondary mt-1">
                        {{ strtoupper($event->provider ?? 'Any provider') }} · {{ ucfirst($event->os_family ?? 'Any OS') }} ·
                        {{ str($event->effective_mode ?? 'lexical')->headline() }} ·
                        {{ $event->selected_count }} selected / {{ $event->candidate_count }} candidates ·
                        {{ number_format((float) $event->latency_ms, 2) }} ms
                    </div>
                </div>
                <div class="small text-secondary text-end">{{ $event->created_at->format('Y-m-d H:i:s') }}<br><code>{{ substr($event->query_hash, 0, 12) }}…</code></div>
            </div>
        </a>
        @empty
        <div class="p-5 text-center text-secondary">No retrieval events are available for your account.</div>
        @endforelse
    </div>
    @if($events->hasPages())
    <div class="card-footer">{{ $events->links() }}</div>
    @endif
</div>
@include('automation-knowledge.retrievals._help-modal')
@endsection
