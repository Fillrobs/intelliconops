@extends('layouts.app')
@section('title', 'Ontology review queue')
@section('content')
<div class="d-flex flex-wrap justify-content-between align-items-end gap-3 mb-4">
    <div>
        <div class="eyebrow">GOVERNED AI GUIDANCE</div>
        <h1 class="page-title">Ontology review queue</h1>
        <p class="text-secondary mb-0">Review proposed concepts and typed relationships before they become part of the approved knowledge graph.</p>
    </div>
    <div class="d-flex flex-wrap gap-2">
        <a href="{{ route('automation-knowledge.graph') }}" class="btn btn-outline-primary"><i class="bi bi-diagram-3 me-1"></i>Ontology graph</a>
        @if(auth()->user()->hasAnyPermission(['knowledge.manage', 'knowledge.approve']))
        <a href="{{ route('automation-knowledge.index') }}" class="btn btn-outline-secondary"><i class="bi bi-database-check me-1"></i>Knowledge sources</a>
        @endif
    </div>
</div>

<div class="row g-3 mb-4">
    <div class="col-md-4"><div class="card panel-card h-100"><div class="card-body"><div class="eyebrow">CONCEPT PROPOSALS</div><div class="display-6 fw-semibold mt-2">{{ $proposedConcepts->count() }}</div><p class="small text-secondary mb-0">Stable identities awaiting vocabulary and provenance review.</p></div></div></div>
    <div class="col-md-4"><div class="card panel-card h-100"><div class="card-body"><div class="eyebrow">RELATIONSHIP PROPOSALS</div><div class="display-6 fw-semibold mt-2">{{ $proposedAssertions->count() }}</div><p class="small text-secondary mb-0">Typed assertions not yet visible to graph traversal.</p></div></div></div>
    <div class="col-md-4"><div class="card panel-card h-100"><div class="card-body"><div class="eyebrow">PUBLISHED EDGES</div><div class="display-6 fw-semibold mt-2">{{ $approvedAssertionCount }}</div><p class="small text-secondary mb-0">Approved assertions currently projected into the graph.</p></div></div></div>
</div>

<div class="alert alert-primary d-flex gap-3 align-items-start mb-4">
    <i class="bi bi-shield-check fs-4"></i>
    <div><strong>Review changes publication state; it never edits a proposal in place.</strong> Approval revalidates vocabulary, scope, source validity, and endpoint state. Declined records remain as immutable lifecycle history. A relationship reaches traversal only after both endpoint concepts and the assertion are approved.</div>
</div>

@if(auth()->user()->hasPermission('knowledge.ontology.manage'))
<section class="card panel-card mb-4" aria-labelledby="proposeHeading">
    <div class="card-header"><h2 class="h5 mb-0" id="proposeHeading">Propose ontology records</h2><div class="small text-secondary">Proposals stay out of the graph until approved. Each one must cite the approved knowledge source it rests on and inherits that source's scope.</div></div>
    <div class="card-body">
        @if($citableRevisions->isEmpty())
        <div class="alert alert-warning mb-0"><i class="bi bi-exclamation-triangle me-1"></i>No approved knowledge source is available to cite. Approve a source revision before proposing concepts or relationships.</div>
        @else
        <details class="mb-3" @if(old('_form') === 'concept') open @endif>
            <summary class="fw-semibold" style="cursor:pointer">Propose a concept</summary>
            <form method="post" action="{{ route('automation-knowledge.concepts.store') }}" class="row g-3 mt-1">@csrf
                <input type="hidden" name="_form" value="concept">
                <div class="col-md-4"><label class="form-label" for="concept-type">Concept type</label><select id="concept-type" name="concept_type" class="form-select" required>@foreach($conceptTypes as $value => $type)<option value="{{ $value }}" @selected(old('concept_type') === $value)>{{ $type['label'] }} · {{ $type['namespace'] }}:</option>@endforeach</select></div>
                <div class="col-md-4"><label class="form-label" for="concept-key">Stable key</label><input id="concept-key" name="key" class="form-control font-monospace" value="{{ old('_form') === 'concept' ? old('key') : '' }}" placeholder="policy:no-public-ssh" maxlength="160" required><div class="form-text">Use the type's namespace and a lowercase identifier. Keys never change.</div></div>
                <div class="col-md-4"><label class="form-label" for="concept-label">Label</label><input id="concept-label" name="label" class="form-control" value="{{ old('_form') === 'concept' ? old('label') : '' }}" maxlength="160" required></div>
                <div class="col-md-8"><label class="form-label" for="concept-description">Description</label><input id="concept-description" name="description" class="form-control" value="{{ old('_form') === 'concept' ? old('description') : '' }}" maxlength="2000"></div>
                <div class="col-md-4"><label class="form-label" for="concept-aliases">Aliases <span class="small text-secondary">comma-separated</span></label><input id="concept-aliases" name="aliases" class="form-control" value="{{ old('_form') === 'concept' ? old('aliases') : '' }}" maxlength="500"></div>
                <div class="col-md-8"><label class="form-label" for="concept-citation">Source citation</label><select id="concept-citation" name="source_revision_id" class="form-select" required>@foreach($citableRevisions as $revision)<option value="{{ $revision->id }}" @selected(old('_form') === 'concept' && (string) old('source_revision_id') === (string) $revision->id)>{{ $revision->title }} · revision {{ $revision->revision }} · {{ $revision->rbacGroup?->name ?? 'Global' }}</option>@endforeach</select></div>
                <div class="col-md-4 d-flex align-items-end"><button class="btn btn-primary w-100" data-processing-label="Proposing…"><i class="bi bi-plus-circle me-1"></i>Propose concept</button></div>
            </form>
        </details>
        <details @if(old('_form') === 'assertion') open @endif>
            <summary class="fw-semibold" style="cursor:pointer">Propose a relationship</summary>
            @if($relatableConcepts->count() < 2)
            <p class="small text-secondary mt-2 mb-0">At least two proposed or approved concepts are needed before a relationship can be proposed.</p>
            @else
            <form method="post" action="{{ route('automation-knowledge.assertions.store') }}" class="row g-3 mt-1">@csrf
                <input type="hidden" name="_form" value="assertion">
                <div class="col-md-4"><label class="form-label" for="assertion-subject">Subject concept</label><select id="assertion-subject" name="subject_concept_id" class="form-select font-monospace" required>@foreach($relatableConcepts as $option)<option value="{{ $option->id }}" @selected((string) old('subject_concept_id') === (string) $option->id)>{{ $option->key }}@if($option->state === \App\Models\KnowledgeConcept::PROPOSED) (proposed)@endif</option>@endforeach</select></div>
                <div class="col-md-4"><label class="form-label" for="assertion-predicate">Relationship</label><select id="assertion-predicate" name="predicate" class="form-select font-monospace" required>@foreach($predicates as $predicate => $rule)<option value="{{ $predicate }}" @selected(old('predicate') === $predicate) title="{{ implode(', ', $rule['sources']) }} → {{ implode(', ', $rule['targets']) }}">{{ $predicate }}</option>@endforeach</select><div class="form-text">Allowed source and target concept types are enforced for each relationship.</div></div>
                <div class="col-md-4"><label class="form-label" for="assertion-object">Object concept</label><select id="assertion-object" name="object_concept_id" class="form-select font-monospace" required>@foreach($relatableConcepts as $option)<option value="{{ $option->id }}" @selected((string) old('object_concept_id') === (string) $option->id)>{{ $option->key }}@if($option->state === \App\Models\KnowledgeConcept::PROPOSED) (proposed)@endif</option>@endforeach</select></div>
                <div class="col-md-6"><label class="form-label" for="assertion-citation">Source citation</label><select id="assertion-citation" name="source_revision_id" class="form-select" required>@foreach($citableRevisions as $revision)<option value="{{ $revision->id }}" @selected(old('_form') === 'assertion' && (string) old('source_revision_id') === (string) $revision->id)>{{ $revision->title }} · revision {{ $revision->revision }} · {{ $revision->rbacGroup?->name ?? 'Global' }}</option>@endforeach</select></div>
                <div class="col-md-2"><label class="form-label" for="assertion-confidence">Confidence</label><input id="assertion-confidence" name="confidence" type="number" min="0" max="1" step="0.01" class="form-control" value="{{ old('confidence') }}" placeholder="0–1"><div class="form-text">Orders review only.</div></div>
                <div class="col-md-4 d-flex align-items-end"><button class="btn btn-primary w-100" data-processing-label="Proposing…"><i class="bi bi-plus-circle me-1"></i>Propose relationship</button></div>
            </form>
            @endif
        </details>
        @endif
    </div>
</section>
@endif

<section class="card panel-card mb-4" aria-labelledby="conceptReviewHeading">
    <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
        <div><h2 class="h5 mb-0" id="conceptReviewHeading">Proposed concepts</h2><div class="small text-secondary">Review identities and provenance before reviewing relationships.</div></div>
        <span class="badge {{ $proposedConcepts->isEmpty() ? 'text-bg-success' : 'text-bg-warning' }}">{{ $proposedConcepts->isEmpty() ? 'Queue clear' : $proposedConcepts->count().' pending' }}</span>
    </div>
    <div class="card-body p-0">
        @forelse($proposedConcepts as $concept)
        <article class="border-bottom p-3 p-lg-4">
            <div class="d-flex flex-wrap justify-content-between gap-3">
                <div class="min-w-0 flex-grow-1">
                    <div class="d-flex flex-wrap align-items-center gap-2">
                        <h3 class="h6 mb-0">{{ $concept->label }}</h3>
                        <span class="badge text-bg-warning">Proposed</span>
                        <span class="badge bg-light text-dark border">{{ $conceptTypes[$concept->concept_type]['label'] ?? str($concept->concept_type)->headline() }}</span>
                        <span class="badge bg-light text-dark border">{{ $concept->rbacGroup?->name ?? 'Global' }}</span>
                    </div>
                    <div class="font-monospace small text-secondary mt-2 text-break">{{ $concept->key }}</div>
                    @if($concept->description)<p class="small mt-2 mb-0">{{ $concept->description }}</p>@endif
                    <dl class="row small mt-3 mb-0">
                        <dt class="col-sm-3 text-secondary">Origin</dt><dd class="col-sm-9">{{ str($concept->origin)->headline() }}@if($concept->origin_version) · <code>{{ $concept->origin_version }}</code>@endif</dd>
                        <dt class="col-sm-3 text-secondary">Proposed by</dt><dd class="col-sm-9">{{ $concept->creator?->name ?? 'Unknown' }} · {{ $concept->created_at->format('Y-m-d H:i') }}</dd>
                        @if($concept->aliases->isNotEmpty())<dt class="col-sm-3 text-secondary">Aliases</dt><dd class="col-sm-9">{{ $concept->aliases->pluck('alias')->join(', ') }}</dd>@endif
                        @if($concept->sourceRevision)
                        <dt class="col-sm-3 text-secondary">Source citation</dt><dd class="col-sm-9">{{ $concept->sourceRevision->source?->title ?? 'Archived knowledge source' }} · revision {{ $concept->sourceRevision->revision }} · {{ str($concept->sourceRevision->state)->headline() }} · <code>{{ substr($concept->sourceRevision->checksum, 0, 12) }}…</code></dd>
                        @endif
                    </dl>
                </div>
                @if(auth()->user()->hasPermission('knowledge.ontology.manage'))
                <div class="d-flex align-items-start gap-2">
                    <form method="post" action="{{ route('automation-knowledge.concepts.approve', $concept) }}">@csrf<button class="btn btn-sm btn-success" data-processing-label="Approving…"><i class="bi bi-check-circle me-1"></i>Approve</button></form>
                    <form method="post" action="{{ route('automation-knowledge.concepts.reject', $concept) }}" onsubmit="return confirm('Decline this concept proposal? It will remain as deprecated history.');">@csrf<button class="btn btn-sm btn-outline-danger" data-processing-label="Declining…"><i class="bi bi-x-circle me-1"></i>Decline</button></form>
                </div>
                @endif
            </div>
        </article>
        @empty
        <div class="p-5 text-center text-secondary"><i class="bi bi-check-circle fs-2 text-success d-block mb-2"></i>No concept proposals are waiting for review.</div>
        @endforelse
    </div>
</section>

<section class="card panel-card mb-4" aria-labelledby="assertionReviewHeading">
    <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
        <div><h2 class="h5 mb-0" id="assertionReviewHeading">Proposed relationships</h2><div class="small text-secondary">Only approved endpoint concepts can be connected by a published assertion.</div></div>
        <span class="badge {{ $proposedAssertions->isEmpty() ? 'text-bg-success' : 'text-bg-warning' }}">{{ $proposedAssertions->isEmpty() ? 'Queue clear' : $proposedAssertions->count().' pending' }}</span>
    </div>
    <div class="card-body p-0">
        @forelse($proposedAssertions as $assertion)
        @php($endpointsApproved = $assertion->subject?->state === \App\Models\KnowledgeConcept::APPROVED && $assertion->object?->state === \App\Models\KnowledgeConcept::APPROVED)
        <article class="border-bottom p-3 p-lg-4">
            <div class="d-flex flex-wrap justify-content-between gap-3">
                <div class="min-w-0 flex-grow-1">
                    <div class="d-flex flex-wrap align-items-center gap-2">
                        <span class="fw-semibold">{{ $assertion->subject?->label ?? 'Missing subject' }}</span>
                        <span class="badge text-bg-light border font-monospace">{{ $assertion->predicate }}</span>
                        <i class="bi bi-arrow-right text-secondary"></i>
                        <span class="fw-semibold">{{ $assertion->object?->label ?? 'Missing object' }}</span>
                        <span class="badge text-bg-warning">Proposed</span>
                    </div>
                    <div class="small font-monospace text-secondary mt-2 text-break">{{ $assertion->subject?->key }} → {{ $assertion->object?->key }}</div>
                    @unless($endpointsApproved)<div class="alert alert-warning py-2 small mt-3 mb-0"><i class="bi bi-exclamation-triangle me-1"></i>Approve both endpoint concepts before publishing this relationship.</div>@endunless
                    <dl class="row small mt-3 mb-0">
                        <dt class="col-sm-3 text-secondary">Origin and scope</dt><dd class="col-sm-9">{{ str($assertion->origin)->headline() }}@if($assertion->origin_version) · <code>{{ $assertion->origin_version }}</code>@endif · {{ $assertion->rbacGroup?->name ?? 'Global' }}</dd>
                        <dt class="col-sm-3 text-secondary">Proposed by</dt><dd class="col-sm-9">{{ $assertion->creator?->name ?? 'Unknown' }} · {{ $assertion->created_at->format('Y-m-d H:i') }}</dd>
                        @if($assertion->confidence !== null)<dt class="col-sm-3 text-secondary">Confidence</dt><dd class="col-sm-9">{{ number_format($assertion->confidence * 100, 1) }}%</dd>@endif
                        @if($assertion->sourceRevision)<dt class="col-sm-3 text-secondary">Source citation</dt><dd class="col-sm-9">{{ $assertion->sourceRevision->source?->title ?? 'Archived knowledge source' }} · revision {{ $assertion->sourceRevision->revision }} · {{ str($assertion->sourceRevision->state)->headline() }} · <code>{{ substr($assertion->sourceRevision->checksum, 0, 12) }}…</code></dd>@endif
                        <dt class="col-sm-3 text-secondary">Triple checksum</dt><dd class="col-sm-9"><code>{{ substr($assertion->checksum, 0, 16) }}…</code></dd>
                    </dl>
                </div>
                @if(auth()->user()->hasPermission('knowledge.ontology.manage'))
                <div class="d-flex align-items-start gap-2">
                    <form method="post" action="{{ route('automation-knowledge.assertions.approve', $assertion) }}">@csrf<button class="btn btn-sm btn-success" data-processing-label="Publishing…" @disabled(!$endpointsApproved)><i class="bi bi-check-circle me-1"></i>Approve</button></form>
                    <form method="post" action="{{ route('automation-knowledge.assertions.reject', $assertion) }}" onsubmit="return confirm('Decline this relationship proposal? It will remain as withdrawn history.');">@csrf<button class="btn btn-sm btn-outline-danger" data-processing-label="Declining…"><i class="bi bi-x-circle me-1"></i>Decline</button></form>
                </div>
                @endif
            </div>
        </article>
        @empty
        <div class="p-5 text-center text-secondary"><i class="bi bi-check-circle fs-2 text-success d-block mb-2"></i>No relationship proposals are waiting for review.</div>
        @endforelse
    </div>
</section>

<details class="card panel-card">
    <summary class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2" style="cursor:pointer;list-style:none">
        <span><strong>Published relationships</strong><span class="small text-secondary ms-2">Inspect or withdraw the latest approved graph edges.</span></span>
        <span class="badge text-bg-success">{{ $approvedAssertionCount }} published</span>
    </summary>
    <div class="card-body p-0">
        @forelse($approvedAssertions as $assertion)
        <div class="border-bottom p-3 d-flex flex-wrap justify-content-between align-items-start gap-3">
            <div>
                <div><strong>{{ $assertion->subject?->label }}</strong> <span class="badge text-bg-light border font-monospace mx-1">{{ $assertion->predicate }}</span> <strong>{{ $assertion->object?->label }}</strong></div>
                <div class="small text-secondary mt-1">{{ $assertion->rbacGroup?->name ?? 'Global' }} · {{ str($assertion->origin)->headline() }} · approved {{ $assertion->approved_at?->format('Y-m-d H:i') }} by {{ $assertion->approver?->name ?? 'Unknown' }}</div>
            </div>
            @if(auth()->user()->hasPermission('knowledge.ontology.manage'))
            <form method="post" action="{{ route('automation-knowledge.assertions.withdraw', $assertion) }}" onsubmit="return confirm('Withdraw this relationship from graph traversal?');">@csrf<button class="btn btn-sm btn-outline-warning" data-processing-label="Withdrawing…"><i class="bi bi-slash-circle me-1"></i>Withdraw</button></form>
            @endif
        </div>
        @empty<div class="p-4 text-center text-secondary">No relationships have been published.</div>@endforelse
        @if($approvedAssertionCount > $approvedAssertions->count())<div class="p-3 small text-secondary">Showing the latest {{ $approvedAssertions->count() }} of {{ $approvedAssertionCount }} published relationships.</div>@endif
    </div>
</details>
@endsection
