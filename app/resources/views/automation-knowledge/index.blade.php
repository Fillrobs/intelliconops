@extends('layouts.app')
@section('title', 'Automation knowledge')
@section('content')
<div class="d-flex flex-wrap justify-content-between align-items-end gap-3 mb-4">
    <div><div class="eyebrow">GOVERNED AI GUIDANCE</div><h1 class="page-title">Automation knowledge</h1><p class="text-secondary mb-0">Manage the approved rules and examples IntelliconOps may add to Blueprint Studio and AI Day-2 requests.</p></div>
    <div class="d-flex gap-2">
        @if($showArchived)
        <a href="{{ route('automation-knowledge.index') }}" class="btn btn-primary"><i class="bi bi-arrow-left me-1"></i>Current entries <span class="badge text-bg-light ms-1">{{ $activeCount }}</span></a>
        @else
        <a href="{{ route('automation-knowledge.index', ['view' => 'archived']) }}" class="btn btn-outline-secondary"><i class="bi bi-archive me-1"></i>Archived <span class="badge text-bg-secondary ms-1">{{ $archivedCount }}</span></a>
        @endif
        <a href="{{ route('automation-knowledge.review') }}" class="btn btn-outline-primary"><i class="bi bi-inboxes me-1"></i>Ontology review</a>
        <a href="{{ route('automation-knowledge.graph') }}" class="btn btn-outline-primary"><i class="bi bi-diagram-3 me-1"></i>Ontology graph</a>
        @if(auth()->user()->hasPermission('knowledge.read'))
        <a href="{{ route('automation-knowledge.retrievals.index') }}" class="btn btn-outline-primary"><i class="bi bi-search me-1"></i>Retrieval explanations</a>
        @endif
        @if(auth()->user()->hasPermission('knowledge.evaluate'))
        <a href="{{ route('automation-knowledge.evaluations.index') }}" class="btn btn-outline-primary"><i class="bi bi-graph-up me-1"></i>Retrieval evaluation</a>
        @endif
        <button type="button" class="btn btn-outline-primary" data-bs-toggle="modal" data-bs-target="#automationKnowledgeHelp"><i class="bi bi-question-circle me-1"></i>What does this page do?</button>
    </div>
</div>

<div class="alert alert-primary mb-4">
    <div class="d-flex gap-3 align-items-start"><i class="bi bi-lightbulb-fill fs-4"></i><div>
        <strong>This is the reference library used by AI planning.</strong>
        When a user submits a prompt, IntelliconOps finds up to five approved entries that match its words, cloud provider, and operating system. Those extracts are sent to the LLM as additional reference context so its proposed plan follows your standards. This does not train the model and it does not bypass platform validation or approval.
    </div></div>
</div>

<div class="row g-3 mb-4">
    <div class="col-md-4"><div class="card panel-card h-100"><div class="card-body"><div class="eyebrow">1 · MATCH</div><h2 class="h6 mt-2">Find relevant guidance</h2><p class="small text-secondary mb-0">Approved entries are ranked using the prompt words, tags, provider, and OS scope.</p></div></div></div>
    <div class="col-md-4"><div class="card panel-card h-100"><div class="card-body"><div class="eyebrow">2 · AUGMENT</div><h2 class="h6 mt-2">Add it to the LLM request</h2><p class="small text-secondary mb-0">The selected extracts accompany the user's prompt as bounded, untrusted reference context.</p></div></div></div>
    <div class="col-md-4"><div class="card panel-card h-100"><div class="card-body"><div class="eyebrow">3 · ENFORCE</div><h2 class="h6 mt-2">Validate the proposed plan</h2><p class="small text-secondary mb-0">Deterministic application and worker policies remain authoritative, followed by normal human approval.</p></div></div></div>
</div>

<div class="alert {{ $authoringConfigured ? 'alert-success' : 'alert-info' }} small mb-4">
    <i class="bi {{ $authoringConfigured ? 'bi-plug-fill' : 'bi-info-circle-fill' }} me-1"></i>
    @if($authoringConfigured)
    <strong>{{ $authoringLabel }} connected{{ $authoringModel ? ': '.$authoringModel : '' }}.</strong> Approved matching entries can be included automatically in Blueprint Studio and AI Day-2 LLM requests.
    @else
    <strong>No LLM gateway is configured.</strong> You can prepare and approve knowledge now, but the safe local starter does not send it to a model.
    @endif
</div>

<div class="row g-4">
    <div class="{{ $showArchived ? 'col-12' : 'col-xl-8' }}">
        <div class="card panel-card">
            <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2"><div><h2 class="h5 mb-0">{{ $showArchived ? 'Archived planning guidance' : 'Planning guidance' }}</h2><div class="small text-secondary">@if($showArchived){{ $sources->count() }} archived {{ Str::plural('entry', $sources->count()) }} · excluded from AI retrieval @else{{ $sources->where('is_approved', true)->count() }} approved · {{ $sources->where('is_approved', false)->count() }} awaiting review @endif</div></div><span class="badge bg-light text-dark border">{{ $showArchived ? 'History retained for audit' : 'Used by Blueprint Studio + AI Day-2' }}</span></div>
            <div class="card-body p-0">
                @forelse($sources as $source)
                <div class="border-bottom p-3">
                    <div class="d-flex flex-wrap justify-content-between gap-3">
                        <div class="min-w-0">
                            <div class="d-flex flex-wrap align-items-center gap-2"><strong>{{ $source->title }}</strong>@if($showArchived)<span class="badge bg-secondary">Archived</span>@else<span class="badge {{ $source->is_approved ? 'bg-success' : 'bg-warning text-dark' }}">{{ $source->is_approved ? 'Approved' : 'Review required' }}</span>@endif</div>
                            <div class="small text-secondary mt-1"><strong>Type:</strong> {{ $sourceTypes[$source->source_type] ?? $source->source_type }} · <strong>Category:</strong> {{ $source->category }} · <strong>Classification:</strong> {{ $dataClassifications[$source->data_classification] ?? $source->data_classification }} · <strong>Authority:</strong> {{ $policyAuthorities[$source->policy_authority] ?? $source->policy_authority }}</div>
                            <div class="small text-secondary mt-1"><strong>Applies to:</strong> {{ $source->provider ? strtoupper($source->provider) : 'all providers' }} / {{ $source->os_family ? ucfirst($source->os_family) : 'all operating systems' }} / {{ $source->environment ? ucfirst($source->environment) : 'all environments' }} / {{ $resourceTypes[$source->resource_type] ?? 'all resources' }}@if($source->validator_key) · <strong>Validator:</strong> {{ $policyValidators[$source->validator_key] ?? $source->validator_key }}@endif</div>
                            @if($showArchived)<div class="small text-secondary mt-1"><strong>Archived:</strong> {{ $source->deleted_at?->format('Y-m-d H:i') }}</div>@endif
                            @if($source->currentRevision)<div class="small text-secondary mt-1"><strong>Revision:</strong> {{ $source->currentRevision->revision }} · <strong>Lifecycle:</strong> {{ str_replace('_', ' ', ucfirst($source->currentRevision->state)) }} · <strong>Scope:</strong> {{ $source->rbacGroup?->name ?? 'Global' }} · <strong>Owner:</strong> {{ $source->currentRevision->owner?->name ?? 'Unknown' }}@if($source->valid_from || $source->valid_until) · <strong>Valid:</strong> {{ $source->valid_from?->format('Y-m-d H:i') ?? 'now' }} to {{ $source->valid_until?->format('Y-m-d H:i') ?? 'open-ended' }}@endif</div>@endif
                            <div class="mt-2">@foreach($source->tags ?? [] as $tag)<span class="badge bg-light text-dark border me-1">{{ $tag }}</span>@endforeach</div>
                            <details class="mt-2"><summary class="small text-primary">Read the guidance supplied to the LLM</summary><pre class="bg-light rounded p-3 mt-2 text-wrap"><code>{{ $source->content }}</code></pre><div class="small text-secondary">Integrity checksum: <code>{{ $source->checksum }}</code></div></details>
                        </div>
                        <div class="d-flex align-items-start gap-2">
                            @if($showArchived)
                            @if(auth()->user()->hasPermission('knowledge.manage'))
                            <form method="post" action="{{ route('automation-knowledge.restore', $source->id) }}" onsubmit="return confirm('Restore this knowledge source for review? It will remain unavailable to AI retrieval until explicitly approved.');">@csrf<button class="btn btn-sm btn-outline-success"><i class="bi bi-arrow-counterclockwise me-1"></i>Restore for review</button></form>
                            @endif
                            @else
                            @if(auth()->user()->hasPermission('knowledge.approve'))
                            <form method="post" action="{{ route('automation-knowledge.toggle', $source) }}">@csrf<button class="btn btn-sm {{ $source->is_approved ? 'btn-outline-warning' : 'btn-success' }}">{{ $source->is_approved ? 'Remove approval' : 'Approve' }}</button></form>
                            @endif
                            @if(auth()->user()->hasPermission('knowledge.manage'))
                            <form method="post" action="{{ route('automation-knowledge.destroy', $source) }}" onsubmit="return confirm('Archive this knowledge source? Its revision history will be retained.');">@csrf @method('DELETE')<button class="btn btn-sm btn-outline-danger" aria-label="Archive {{ $source->title }}"><i class="bi bi-archive"></i></button></form>
                            @endif
                            @endif
                        </div>
                    </div>
                </div>
                @empty<div class="p-5 text-center text-secondary">{{ $showArchived ? 'No knowledge sources have been archived.' : 'No knowledge sources have been created.' }}</div>@endforelse
            </div>
        </div>
    </div>
    @unless($showArchived)
    <div class="col-xl-4">
        <div class="card panel-card sticky-xl-top" style="top:1rem">
            <div class="card-header"><h2 class="h5 mb-0">Add planning guidance</h2></div>
            <div class="card-body p-4">
                <div class="alert alert-info small"><strong>New entries are inactive.</strong> Create the entry, review exactly what may be sent to the LLM, then approve it. Never put secrets or customer data here.</div>
                <form method="post" action="{{ route('automation-knowledge.store') }}">@csrf
                    <div class="mb-3"><label class="form-label">Guidance name</label><input name="title" class="form-control" value="{{ old('title') }}" placeholder="Example: VM facts private artifact standard" required></div>
                    <div class="mb-3"><label class="form-label">Guidance type</label><input name="category" class="form-control" value="{{ old('category', 'Ansible standard') }}" required><div class="form-text">A descriptive label such as Security policy, Execution policy, or Ansible standard.</div></div>
                    <div class="mb-3"><label class="form-label" for="knowledge-source-type">Controlled source type</label><select id="knowledge-source-type" name="source_type" class="form-select" required>@foreach($sourceTypes as $value => $label)<option value="{{ $value }}" @selected(old('source_type', 'manual_standard') === $value)>{{ $label }}</option>@endforeach</select></div>
                    <div class="row g-2 mb-3"><div class="col-6"><label class="form-label small" for="knowledge-classification">Data classification</label><select id="knowledge-classification" name="data_classification" class="form-select" required>@foreach($dataClassifications as $value => $label)<option value="{{ $value }}" @selected(old('data_classification', 'unknown') === $value)>{{ $label }}</option>@endforeach</select></div><div class="col-6"><label class="form-label small" for="knowledge-authority">Policy authority</label><select id="knowledge-authority" name="policy_authority" class="form-select" required>@foreach($policyAuthorities as $value => $label)<option value="{{ $value }}" @selected(old('policy_authority', 'advisory') === $value)>{{ $label }}</option>@endforeach</select></div></div>
                    <div class="mb-3"><label class="form-label" for="knowledge-owner">Owner</label><select id="knowledge-owner" name="owner_user_id" class="form-select" required>@foreach($owners as $owner)<option value="{{ $owner->id }}" @selected((string) old('owner_user_id', auth()->id()) === (string) $owner->id)>{{ $owner->name }} · {{ $owner->email }}</option>@endforeach</select><div class="form-text">The named owner is responsible for accuracy and freshness.</div></div>
                    <div class="mb-3"><label class="form-label" for="knowledge-rbac-group">Visibility</label><select id="knowledge-rbac-group" name="rbac_group_id" class="form-select"><option value="">Global platform standard</option>@foreach($rbacGroups as $group)<option value="{{ $group->id }}" @selected((string) old('rbac_group_id') === (string) $group->id)>RBAC overlay · {{ $group->name }}</option>@endforeach</select><div class="form-text">Overlay guidance is eligible only when an authorised caller explicitly requests that active group scope.</div></div>
                    <div class="row g-2 mb-3"><div class="col-6"><label class="form-label small" for="knowledge-valid-from">Valid from</label><input id="knowledge-valid-from" type="datetime-local" name="valid_from" class="form-control" value="{{ old('valid_from') }}"></div><div class="col-6"><label class="form-label small" for="knowledge-valid-until">Valid until</label><input id="knowledge-valid-until" type="datetime-local" name="valid_until" class="form-control" value="{{ old('valid_until') }}"></div><div class="form-text">Leave blank for immediate, open-ended validity.</div></div>
                    <fieldset class="mb-3"><legend class="form-label mb-1">When should it apply?</legend><div class="row g-2"><div class="col-6"><label class="form-label small" for="knowledge-provider">Provider</label><select id="knowledge-provider" name="provider" class="form-select"><option value="">All providers</option><option value="azure">Azure</option><option value="mock">Simulator</option><option value="aws">AWS</option><option value="gcp">GCP</option><option value="hyperv">Hyper-V</option></select></div><div class="col-6"><label class="form-label small" for="knowledge-os">Operating system</label><select id="knowledge-os" name="os_family" class="form-select"><option value="">All operating systems</option><option value="linux">Linux</option><option value="windows">Windows</option></select></div><div class="col-6"><label class="form-label small" for="knowledge-environment">Environment</label><select id="knowledge-environment" name="environment" class="form-select"><option value="">All environments</option>@foreach($environments as $value => $label)<option value="{{ $value }}" @selected(old('environment') === $value)>{{ $label }}</option>@endforeach</select></div><div class="col-6"><label class="form-label small" for="knowledge-resource-type">Resource type</label><select id="knowledge-resource-type" name="resource_type" class="form-select"><option value="">All resources</option>@foreach($resourceTypes as $value => $label)<option value="{{ $value }}" @selected(old('resource_type') === $value)>{{ $label }}</option>@endforeach</select></div></div></fieldset>
                    <div class="mb-3"><label class="form-label" for="knowledge-validator">Independent validator</label><select id="knowledge-validator" name="validator_key" class="form-select"><option value="">No enforceable validator</option>@foreach($policyValidators as $value => $label)<option value="{{ $value }}" @selected(old('validator_key') === $value)>{{ $label }}</option>@endforeach</select><div class="form-text">Mandatory and prohibited policies without a supported validator block affected automation.</div></div>
                    <div class="mb-3"><label class="form-label">Prompt-matching words <span class="small text-secondary">comma-separated</span></label><input name="tags" class="form-control" value="{{ old('tags') }}" placeholder="vm, facts, cpu, ram, json"><div class="form-text">Use words an operator is likely to include in a matching request.</div></div>
                    <div class="mb-3"><label class="form-label">Guidance supplied to the LLM</label><textarea name="content" class="form-control font-monospace small" rows="14" required>{{ old('content') }}</textarea><div class="form-text">State the desired planning behaviour. Security-sensitive rules must also be enforced in application code.</div></div>
                    <button class="btn btn-primary w-100">Create for review</button>
                </form>
            </div>
        </div>
    </div>
    @endunless
</div>
@include('automation-knowledge._help-modal')
@endsection
