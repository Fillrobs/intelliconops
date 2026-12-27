@extends('layouts.app')
@section('title', $blueprint->label.' Blueprint Studio')
@section('content')
<div class="d-flex flex-wrap justify-content-between align-items-start gap-3 mb-4">
    <div>
        <a href="{{ route('blueprints.show', $blueprint) }}" class="small text-decoration-none"><i class="bi bi-arrow-left"></i> {{ $blueprint->label }}</a>
        <h1 class="page-title mt-2"><i class="bi bi-code-square text-primary me-2"></i>Blueprint Studio</h1>
        <div class="d-flex flex-wrap gap-2 align-items-center">
            <span class="badge bg-{{ $blueprint->status_badge }}">{{ ucfirst($blueprint->status) }}</span>
            <span class="badge bg-info">v{{ $blueprint->version }}</span>
            <span class="badge bg-{{ $blueprint->validation_status === 'passed' ? 'success' : ($blueprint->validation_status === 'failed' ? 'danger' : 'secondary') }}">Validation: {{ str($blueprint->validation_status)->replace('_', ' ') }}</span>
            <span class="small text-secondary">Revision {{ $blueprint->revision }} · bundle <code>{{ substr($blueprint->bundle_checksum ?: hash('sha256', $sourceJson), 0, 12) }}</code></span>
        </div>
    </div>
    <div class="d-flex flex-wrap gap-2">
        <button type="button" class="btn btn-outline-primary" data-bs-toggle="modal" data-bs-target="#blueprintStudioHelp" data-studio-help-tab="studioHelpLifecycleTab"><i class="bi bi-question-circle me-1"></i>Studio help</button>
        @if($blueprint->status === 'published' && $eligibleCatalogueGroups->isNotEmpty())
        <a href="{{ route('virtual-machines.create.by-provider', ['provider' => $blueprint->provider, 'blueprint' => $blueprint->name, 'group' => $eligibleCatalogueGroups->first()->id]) }}" class="btn btn-primary"><i class="bi bi-plus-lg me-1"></i>Request from blueprint</a>
        @elseif($blueprint->status === 'published' && ! $blueprint->isRequestable())
        <a href="{{ route('blueprints.adoption.index') }}" class="btn btn-outline-warning"><i class="bi bi-clipboard-check me-1"></i>Independent approval required</a>
        @elseif($blueprint->status === 'published')
        <a href="{{ $canPublish ? route('catalogue.admin') : route('catalogue.index') }}" class="btn btn-outline-secondary"><i class="bi bi-lock me-1"></i>Assign catalogue access</a>
        @endif
        @if($canManage)
        <button type="button" class="btn btn-outline-primary text-nowrap" data-bs-toggle="modal" data-bs-target="#confirmVersionMigration">
            <i class="bi bi-arrow-up-right-square me-1"></i>Migrate to v{{ $blueprint->nextMigrationVersion() }}
        </button>
        @endif
        @if($blueprint->status === 'draft' && $canValidate)
        <form method="post" action="{{ route('blueprints.studio.validate', $blueprint) }}">@csrf
            <button class="btn btn-outline-success" data-processing-label="Validating…"><i class="bi bi-check2-circle me-1"></i>Validate saved revision</button>
        </form>
        @endif
        @if($blueprint->status === 'draft' && $canSubmit)
            @if($blueprint->validation_status === 'passed')
            <button type="button" class="btn btn-success" data-publish-trigger data-bs-toggle="modal" data-bs-target="#publishBlueprintModal">
                <i class="bi bi-send me-1"></i>Submit for review
            </button>
            @else
            <button type="button" class="btn btn-outline-secondary" disabled title="Save and validate the current revision before review">
                <i class="bi bi-lock me-1"></i>Submit after validation
            </button>
            @endif
        @endif
    </div>
</div>

<div class="alert alert-info d-flex gap-2 align-items-start">
    <i class="bi bi-shield-lock-fill mt-1"></i>
    <div><strong>Blueprint source contains references, never resolved secrets.</strong> Published versions and executed job snapshots are immutable. Changes must be saved to a draft, validated and independently reviewed.</div>
</div>

@if($latestReview && (auth()->user()->hasPermission('blueprints.review') || $latestReview->submitted_by === auth()->id()))
<div class="alert alert-{{ $pendingReview ? 'warning' : 'secondary' }} d-flex flex-wrap justify-content-between align-items-center gap-2">
    <span>Change review v{{ $latestReview->version }} · {{ ucfirst($latestReview->status) }} @if($pendingReview) · Editing is locked while review is pending. @endif</span>
    <a href="{{ route('blueprints.reviews.show', $latestReview) }}" class="btn btn-outline-primary btn-sm">View change review</a>
</div>
@endif

@if($blueprint->status === 'draft' && $canManage)
<div class="card panel-card mb-3">
    <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
        <div><h2 class="h5 mb-0"><i class="bi bi-stars me-2"></i>AI revision proposal</h2><p class="small text-secondary mb-0">{{ $authoring['label'] }}{{ $authoring['model'] ? ' · '.$authoring['model'] : '' }}</p></div>
        <span class="badge bg-{{ $authoring['connected'] ? 'success' : 'secondary' }}">{{ $authoring['connected'] ? 'Configured' : 'Safe local fallback' }}</span>
    </div>
    <div class="card-body">
        <label for="studio_ai_prompt" class="form-label">Describe the change</label>
        <div class="input-group">
            <textarea id="studio_ai_prompt" class="form-control" rows="2" maxlength="4000" placeholder="Add a maintenance action that verifies PostgreSQL connectivity. Refer to vault secrets by name; never paste their values."></textarea>
            <button type="button" id="studio_ai_generate" class="btn btn-outline-primary">Generate proposal</button>
        </div>
        <div id="studio_ai_progress" class="progress mt-3 d-none" role="progressbar" aria-label="AI proposal generation in progress" aria-valuemin="0" aria-valuemax="100" style="height:.45rem">
            <div class="progress-bar progress-bar-striped progress-bar-animated w-100"></div>
        </div>
        <div id="studio_ai_feedback" class="small text-secondary mt-2" aria-live="polite">The proposal is placed into the editors below but is not saved automatically.</div>
    </div>
</div>
@endif

<ul class="nav nav-tabs" id="studioTabs" role="tablist">
    <li class="nav-item"><button class="nav-link active" data-bs-toggle="tab" data-bs-target="#studio-overview" type="button">Overview</button></li>
    @if($blueprint->origin_context)<li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#studio-origin" type="button">Origin</button></li>@endif
    <li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#studio-request" type="button">Contracts</button></li>
    <li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#studio-opentofu" type="button">OpenTofu</button></li>
    <li class="nav-item"><button class="nav-link" id="studio_ansible_tab" data-bs-toggle="tab" data-bs-target="#studio-ansible" type="button">Ansible</button></li>
    <li class="nav-item"><button class="nav-link" id="studio_workflow_tab" data-bs-toggle="tab" data-bs-target="#studio-workflow" type="button">Provisioning workflow <span class="badge bg-warning text-dark d-none" id="studio_workflow_unsaved">Unsaved AI change</span></button></li>
    <li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#studio-maintenance" type="button">Maintenance actions</button></li>
    <li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#studio-changes" type="button">Changes <span class="badge bg-secondary" id="studio_changes_count">{{ count($changes) }}</span></button></li>
    <li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#studio-validation" type="button">Validation</button></li>
    @if($canInspectAiRequests)<li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#studio-ai-provenance" type="button">AI provenance <span class="badge bg-secondary">{{ $aiGenerations->count() }}</span></button></li>@endif
    <li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#studio-source" type="button">Complete source <span class="badge bg-warning text-dark d-none" id="studio_source_unsaved">Unsaved</span></button></li>
</ul>

@if($latestValidation?->status === 'failed' && (int) $latestValidation->blueprint_revision === (int) $blueprint->revision)
    @php($failedChecks = collect($latestValidation->checks ?? [])->filter(fn ($check) => ($check['status'] ?? null) !== 'pass')->values())
    <div class="alert alert-danger mt-3" id="studio-validation-summary" role="alert">
        <div class="fw-semibold"><i class="bi bi-exclamation-octagon-fill me-1"></i>Validation failed for revision {{ $blueprint->revision }}</div>
        @if($latestValidation->error_message)
            <div class="mt-1">{{ $latestValidation->error_message }}</div>
        @endif
        @if($failedChecks->isNotEmpty())
            <ul class="mb-2 mt-2">
                @foreach($failedChecks as $check)
                    <li><strong>{{ $check['name'] ?? $check['key'] }}</strong>@if(!empty($check['message'])): {{ $check['message'] }}@endif</li>
                @endforeach
            </ul>
        @endif
        <a class="btn btn-sm btn-outline-danger" href="#studio-validation" data-show-studio-tab="#studio-validation">Open validation details</a>
        @if($canManage)
            <button type="button" class="btn btn-sm btn-danger ms-2" data-bs-toggle="modal" data-bs-target="#confirmVersionMigration">
                Confirm version migration to v{{ $blueprint->nextMigrationVersion() }}
            </button>
        @endif
    </div>
@endif

@if($canManage)
<div class="modal fade" id="confirmVersionMigration" tabindex="-1" aria-labelledby="confirmVersionMigrationLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <form method="post" action="{{ route('blueprints.draft', $blueprint) }}">
                @csrf
                <input type="hidden" name="expected_version" value="{{ $blueprint->version }}">
                <div class="modal-header">
                    <h2 class="modal-title fs-5" id="confirmVersionMigrationLabel">Confirm Blueprint version migration</h2>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <p>Move the current {{ $blueprint->status === 'draft' ? 'draft content' : 'published source' }} from <strong>v{{ $blueprint->version }}</strong> to <strong>v{{ $blueprint->nextMigrationVersion() }}</strong>.</p>
                    <ul class="small text-secondary">
                        <li>Existing published versions remain immutable.</li>
                        <li>The current draft changes are retained under the new version.</li>
                        <li>Validation is reset and the module source must be pinned again before review.</li>
                    </ul>
                    <label class="form-check">
                        <input class="form-check-input" type="checkbox" name="confirm_version_migration" value="1" required>
                        <span class="form-check-label">I confirm this version migration and understand that the new draft requires fresh validation and independent review.</span>
                    </label>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button class="btn btn-primary">Migrate to v{{ $blueprint->nextMigrationVersion() }}</button>
                </div>
            </form>
        </div>
    </div>
</div>
@endif

@if($blueprint->status === 'draft' && $canManage)
<form method="post" action="{{ route('blueprints.studio.update', $blueprint) }}" id="studio_form" data-no-processing="true">@csrf @method('PUT')
<input type="hidden" name="revision" value="{{ $blueprint->revision }}">
@endif

<div class="tab-content border border-top-0 rounded-bottom bg-white p-3 mb-4">
    <section class="tab-pane fade show active" id="studio-overview">
        <div class="row g-3">
            <div class="col-md-6"><label class="form-label">Label</label><input id="studio_label" name="label" class="form-control" value="{{ old('label', $blueprint->label) }}" @readonly($blueprint->status !== 'draft' || !$canManage) required></div>
            <div class="col-md-3"><label class="form-label">Category</label><input id="studio_category" name="category" class="form-control" value="{{ old('category', $blueprint->category) }}" @readonly($blueprint->status !== 'draft' || !$canManage) required></div>
            <div class="col-md-3"><label class="form-label">Icon</label><input id="studio_icon" name="icon" class="form-control" value="{{ old('icon', $blueprint->icon) }}" @readonly($blueprint->status !== 'draft' || !$canManage)></div>
            <div class="col-12"><label class="form-label">Description</label><textarea id="studio_description" name="description" class="form-control" rows="3" @readonly($blueprint->status !== 'draft' || !$canManage)>{{ old('description', $blueprint->description) }}</textarea></div>
            <div class="col-md-4"><div class="form-check form-switch"><input id="studio_approval" type="checkbox" class="form-check-input" name="requires_approval" value="1" @checked(old('requires_approval', $blueprint->requires_approval)) @disabled($blueprint->status !== 'draft' || !$canManage)><label class="form-check-label" for="studio_approval">Requires approval</label></div></div>
            <div class="col-md-8"><label class="form-label d-block">Provider day-2 actions</label>@foreach(['start','stop','restart','delete','sync','console'] as $action)<div class="form-check form-check-inline"><input class="form-check-input studio-day2" type="checkbox" name="day2_actions[]" value="{{ $action }}" id="studio_day2_{{ $action }}" @checked(in_array($action, old('day2_actions', $blueprint->day2_actions ?? []))) @disabled($blueprint->status !== 'draft' || !$canManage)><label class="form-check-label" for="studio_day2_{{ $action }}">{{ ucfirst($action) }}</label></div>@endforeach</div>
        </div>
    </section>
    @if($blueprint->origin_context)
    <section class="tab-pane fade" id="studio-origin">
        <div class="alert alert-secondary"><i class="bi bi-fingerprint me-2"></i>This is immutable provenance. Use the AI revision prompt above to request a change; saving the draft does not rewrite its originating request.</div>
        <dl class="row mb-0">
            <dt class="col-md-3">Original prompt</dt><dd class="col-md-9"><pre class="bg-light border rounded p-3 text-wrap mb-0">{{ $blueprint->origin_context['prompt'] ?? 'Not recorded' }}</pre></dd>
            <dt class="col-md-3 mt-3">Source operation</dt><dd class="col-md-9 mt-3"><code>{{ $blueprint->origin_context['operation_id'] ?? 'Not recorded' }}</code></dd>
            <dt class="col-md-3">Source VM</dt><dd class="col-md-9">{{ $blueprint->origin_context['vm_name'] ?? 'Unknown' }}@if(isset($blueprint->origin_context['vm_id'])) <span class="text-secondary">(#{{ $blueprint->origin_context['vm_id'] }})</span>@endif</dd>
            <dt class="col-md-3">Requested by</dt><dd class="col-md-9">{{ $blueprint->origin_context['user_name'] ?? 'Unknown' }}</dd>
            <dt class="col-md-3">Generated</dt><dd class="col-md-9">{{ isset($blueprint->origin_context['created_at']) ? \Illuminate\Support\Carbon::parse($blueprint->origin_context['created_at'])->format('d M Y H:i:s T') : 'Unknown' }}</dd>
        </dl>
    </section>
    @endif
    <section class="tab-pane fade" id="studio-request">
        <div class="row g-3">
            <div class="col-lg-7"><label class="form-label">Input JSON Schema</label><textarea id="studio_schema" name="schema" class="form-control font-monospace" rows="25" spellcheck="false" @readonly($blueprint->status !== 'draft' || !$canManage)>{{ old('schema', $schemaJson) }}</textarea></div>
            <div class="col-lg-5"><label class="form-label">Defaults</label><textarea id="studio_defaults" name="defaults" class="form-control font-monospace" rows="11" spellcheck="false" @readonly($blueprint->status !== 'draft' || !$canManage)>{{ old('defaults', $defaultsJson) }}</textarea><label class="form-label mt-3">UI hints</label><textarea id="studio_ui_hints" name="ui_hints" class="form-control font-monospace" rows="11" spellcheck="false" @readonly($blueprint->status !== 'draft' || !$canManage)>{{ old('ui_hints', $uiHintsJson) }}</textarea></div>
            <div class="col-12"><label class="form-label">Output JSON Schema</label><textarea id="studio_output_schema" name="output_schema" class="form-control font-monospace" rows="16" spellcheck="false" @readonly($blueprint->status !== 'draft' || !$canManage)>{{ old('output_schema', $outputSchemaJson) }}</textarea><div class="form-text">This closed contract is versioned with the Blueprint and defines the only values a composed Workflow may map into later steps.</div></div>
        </div>
    </section>
    <section class="tab-pane fade" id="studio-workflow">
        <p class="text-secondary small">The canonical workflow JSON includes extracted embedded Ansible under each Ansible step's <code>config.playbook</code>.</p>
        <textarea id="studio_workflow" name="workflow_definition" class="form-control font-monospace" rows="34" spellcheck="false" @readonly($blueprint->status !== 'draft' || !$canManage)>{{ old('workflow_definition', $workflowJson) }}</textarea>
    </section>
    <section class="tab-pane fade" id="studio-opentofu">
        <div class="d-flex flex-wrap align-items-start justify-content-between gap-2 mb-2">
            <p class="text-secondary small mb-0 flex-grow-1" style="flex-basis: 24rem">Configure how this Blueprint supplies inputs to a versioned OpenTofu module. @if($blueprint->status === 'draft' && $canManage) Changes here update the Provisioning workflow JSON. Save the draft, validate it and submit it for review. @else Create an editable draft or withdraw a pending review before changing these settings. @endif A deployment-specific saved plan is reviewed separately.</p>
            <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-toggle="modal" data-bs-target="#blueprintStudioHelp" data-studio-help-tab="studioHelpOpenTofuTab"><i class="bi bi-question-circle me-1"></i>Explain these fields</button>
        </div>
        <div id="studio_opentofu_projection" aria-live="polite" data-server-projection='@json($openTofuProjection)'></div>
    </section>
    <section class="tab-pane fade" id="studio-ansible">
        <p class="text-secondary small">Each editor is synchronized with the matching Ansible step in the canonical Provisioning Workflow. Controlled artifact outputs remain in the step's <code>config.artifact_requests</code>.</p>
        <div id="studio_ansible_editors" data-editable="{{ $blueprint->status === 'draft' && $canManage ? '1' : '0' }}"></div>
    </section>
    <section class="tab-pane fade" id="studio-maintenance">
        <p class="text-secondary small">Each action is versioned with the blueprint and receives a fresh checksum when the draft is saved. Secret values must be represented only by <code>vault://NAME</code> references.</p>
        <textarea id="studio_maintenance" name="maintenance_actions" class="form-control font-monospace" rows="34" spellcheck="false" @readonly($blueprint->status !== 'draft' || !$canManage)>{{ old('maintenance_actions', $maintenanceJson) }}</textarea>
    </section>
    <section class="tab-pane fade" id="studio-changes">
        <div class="d-none" id="studio_ai_changes">
            <div class="alert alert-warning"><strong>Unsaved AI proposal:</strong> <span id="studio_ai_change_summary"></span></div>
            <div id="studio_ai_change_list"></div>
            <hr>
        </div>
        @if($blueprint->base_version)<p>Comparing draft v{{ $blueprint->version }} with published base v{{ $blueprint->base_version }}.</p>@else<p class="text-secondary">This is a published source view. Create a draft to see changes against its base.</p>@endif
        @forelse($changes as $change)<div class="border rounded p-3 mb-2"><div class="fw-semibold">{{ str($change['section'])->replace('_', ' ')->title() }}</div><div class="small text-secondary">{{ $change['before_checksum'] ? substr($change['before_checksum'],0,12) : 'Not present' }} <i class="bi bi-arrow-right"></i> {{ $change['after_checksum'] ? substr($change['after_checksum'],0,12) : 'Removed' }}</div></div>@empty @if($blueprint->base_version)<div class="alert alert-success mb-0">The saved draft matches its published base.</div>@endif @endforelse
    </section>
    <section class="tab-pane fade" id="studio-validation">
        @forelse($blueprint->validationRuns as $run)
        <div class="card mb-3"><div class="card-header d-flex justify-content-between"><span>Revision {{ $run->blueprint_revision }} · {{ $run->created_at->format('d M Y H:i:s') }}</span><span class="badge bg-{{ $run->status === 'passed' ? 'success' : ($run->status === 'failed' ? 'danger' : 'warning') }}">{{ ucfirst($run->status) }}</span></div><div class="list-group list-group-flush">@foreach($run->checks ?? [] as $check)<div class="list-group-item"><span class="text-{{ ($check['status'] ?? '') === 'pass' ? 'success' : 'danger' }} me-2">{{ ($check['status'] ?? '') === 'pass' ? '✓' : '✕' }}</span><strong>{{ $check['name'] ?? $check['key'] }}</strong><div class="small text-secondary ms-4">{{ $check['message'] ?? '' }}</div></div>@endforeach @if($run->error_message)<div class="list-group-item text-danger">{{ $run->error_message }}</div>@endif</div></div>
        @empty <p class="text-secondary">No Studio validation has been run for this blueprint.</p>@endforelse
    </section>
    @if($canInspectAiRequests)
    <section class="tab-pane fade" id="studio-ai-provenance">
        @include('blueprints._ai-generation-provenance')
    </section>
    @endif
    <section class="tab-pane fade" id="studio-source">
        <div class="alert alert-warning d-none" id="studio_source_notice">This preview includes unsaved changes. Save the draft to make them the current Blueprint source.</div>
        <pre class="bg-dark text-light rounded p-3 mb-0" style="max-height:70vh;overflow:auto"><code id="studio_complete_source">{{ $sourceJson }}</code></pre>
    </section>
</div>

@if($blueprint->status === 'draft' && $canManage)
<div class="sticky-bottom bg-white border rounded shadow-sm p-3 d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4">
    <span class="small text-secondary" id="studio_dirty_state">Saved revision {{ $blueprint->revision }}. Editing does not affect running or published jobs.</span>
    <button type="submit" class="btn btn-primary" id="studio_save"><i class="bi bi-save me-1"></i>Save draft source</button>
</div>
</form>
@endif

@if($blueprint->status === 'draft' && $canSubmit)
<div class="card panel-card border-success" id="studio-publish">
    <div class="card-header"><h2 class="h5 mb-0">Submit Blueprint change for review</h2></div>
    <div class="card-body">
        @if($blueprint->validation_status === 'passed')
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-3">
            <div><p class="mb-1">The saved revision has passed validation and is ready for independent review.</p><p class="small text-secondary mb-0">An authorised independent reviewer can approve or decline the exact saved revision.</p></div>
            <button type="button" class="btn btn-success" data-publish-trigger data-bs-toggle="modal" data-bs-target="#publishBlueprintModal"><i class="bi bi-send me-1"></i>Submit for review</button>
        </div>
        @else
        <p class="text-secondary mb-0"><i class="bi bi-lock me-1"></i>Save and pass validation for the current revision before submission.</p>
        @endif
    </div>
</div>
@endif

@if($blueprint->status === 'draft' && $canSubmit && $blueprint->validation_status === 'passed')
<div class="modal fade" id="publishBlueprintModal" tabindex="-1" aria-labelledby="publishBlueprintModalLabel" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content">
            <form method="post" action="{{ route('blueprints.reviews.store', $blueprint) }}">
                @csrf
                <input type="hidden" name="revision" value="{{ $blueprint->revision }}">
                <input type="hidden" name="bundle_checksum" value="{{ $sourceChecksum }}">
                <div class="modal-header">
                    <h2 class="modal-title fs-5" id="publishBlueprintModalLabel">Submit {{ $blueprint->label }} v{{ $blueprint->version }}</h2>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <p class="small text-secondary">Saved revision {{ $blueprint->revision }} will be frozen for review.</p>
                    <label for="publish_changelog" class="form-label">Comment (optional)</label>
                    <textarea id="publish_changelog" name="comment" class="form-control" rows="3" maxlength="2000" placeholder="Describe the proposed change"></textarea>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-success" data-processing-label="Submitting…"><i class="bi bi-send me-1"></i>Submit for review</button>
                </div>
            </form>
        </div>
    </div>
</div>
@endif
@include('blueprints._studio-help-modal')
@endsection

@push('scripts')
@include('blueprints._module-source-script')
<script>
document.getElementById('blueprintStudioHelp')?.addEventListener('show.bs.modal', event => {
    const tab = document.getElementById(event.relatedTarget?.dataset.studioHelpTab || 'studioHelpLifecycleTab');
    if (tab) bootstrap.Tab.getOrCreateInstance(tab).show();
});
const showStudioTab = selector => {
    const pane = document.querySelector(selector);
    const trigger = document.querySelector(`#studioTabs [data-bs-target="${selector}"]`);
    if (pane && trigger) bootstrap.Tab.getOrCreateInstance(trigger).show();
};
if (window.location.hash) showStudioTab(window.location.hash);
document.querySelectorAll('[data-show-studio-tab]').forEach(link => {
    link.addEventListener('click', () => showStudioTab(link.dataset.showStudioTab));
});
</script>
<script>
(() => {
    const workflowEditor = document.getElementById('studio_workflow');
    const container = document.getElementById('studio_ansible_editors');
    if (!workflowEditor || !container) return;
    const editable = container.dataset.editable === '1';

    const readWorkflow = () => {
        try { return JSON.parse(workflowEditor.value); }
        catch (_) { return null; }
    };
    const opentofuContainer = document.getElementById('studio_opentofu_projection');
    const modules = @json($iacModules);
    const moduleSourceUrl = @json(route('blueprints.studio.module-source', $blueprint));
    const savedWorkflow = @json($source['spec']['workflow_definition'] ?? ['version' => 1, 'steps' => []]);
    const saveButton = document.getElementById('studio_save');
    const invalidInputs = new Set();
    let writingOpenTofu = false;
    const element = (tag, className, text) => {
        const node = document.createElement(tag);
        node.className = className;
        node.textContent = text;
        return node;
    };
    const sensitiveKey = /password|passwd|token|secret|private.?key|credential|access.?key/i;
    const containsSensitive = value => value && typeof value === 'object' && Object.entries(value).some(([key, item]) => sensitiveKey.test(key) || containsSensitive(item));
    const setInputValidity = (field, message) => {
        field.setCustomValidity(message);
        if (message) invalidInputs.add(field);
        else invalidInputs.delete(field);
        if (saveButton) saveButton.disabled = invalidInputs.size > 0;
    };
    const updateOpenTofuStep = (index, mutate) => {
        const workflow = readWorkflow();
        const step = workflow?.steps?.[index];
        if (step?.type !== 'opentofu') return;
        mutate(step);
        writingOpenTofu = true;
        workflowEditor.value = JSON.stringify(workflow, null, 2);
        workflowEditor.dispatchEvent(new Event('input', {bubbles: true}));
        writingOpenTofu = false;
    };
    const bindingLabel = value => {
        if (value === undefined) return 'Module default, if available';
        if (typeof value === 'string') {
            const request = value.match(/^\{\{\s*(?:inputs|blueprint)\.([\w.]+)\s*\}\}$/);
            if (request) return `Blueprint request input: ${request[1]}`;
            if (/^\{\{\s*platform\.cloud_account\./.test(value)) return 'Selected cloud account';
            if (value.includes('{' + '{')) return 'Runtime expression';
        }
        return 'Constant supplied to the module';
    };
    const renderOpenTofu = () => {
        if (!opentofuContainer) return;
        if (writingOpenTofu) {
            opentofuContainer.querySelector('[data-opentofu-unsaved]')?.classList.remove('d-none');
            return;
        }
        invalidInputs.clear();
        if (saveButton) saveButton.disabled = false;
        opentofuContainer.replaceChildren();
        const definition = readWorkflow();
        if (!definition || !Array.isArray(definition.steps) || !definition.steps.every(step => step && typeof step === 'object' && !Array.isArray(step))) {
            opentofuContainer.append(element('div', 'alert alert-warning', 'Correct the Provisioning workflow JSON to inspect its OpenTofu steps.'));
            return;
        }
        const unsaved = element('div', `alert alert-warning${JSON.stringify(definition) === JSON.stringify(savedWorkflow) ? ' d-none' : ''}`, 'Unsaved workflow changes — save and validate before review.');
        unsaved.dataset.opentofuUnsaved = '';
        opentofuContainer.append(unsaved);
        const sequence = element('div', 'd-flex flex-wrap gap-2 mb-3', '');
        definition.steps.forEach((step, index) => {
            sequence.append(element('span', `badge ${step.type === 'opentofu' ? 'bg-primary' : 'bg-secondary'} text-wrap`, `${index + 1}. ${step.name || step.key} (${step.type})`));
        });
        opentofuContainer.append(sequence);
        const tofuSteps = definition.steps.filter(step => step.type === 'opentofu');
        if (!tofuSteps.length) {
            opentofuContainer.append(element('div', 'alert alert-secondary', 'This workflow has no OpenTofu step.'));
            return;
        }
        tofuSteps.forEach(step => {
            const index = definition.steps.indexOf(step);
            const config = step.config || {};
            const module = modules.find(item => item.module_key === config.module_key && item.module_version === config.module_version);
            const card = element('div', 'border rounded p-3 mb-3', '');
            card.append(element('div', 'small text-secondary mb-1', `Workflow step ${index + 1} · key: ${step.key || 'Missing key'}`));
            card.append(element('h3', 'h6', step.name || step.key));
            card.append(element('div', 'small text-secondary', 'Controlled module reference (module catalogue)'));
            card.append(element('div', 'fw-semibold', `${config.module_key || 'Unresolved module'} · v${config.module_version || '?'}`));
            if (module) {
                card.append(element('p', 'text-secondary small mb-2', `${module.description} Provider: ${module.provider.toUpperCase()} · Catalogue risk: ${module.risk}`));
                card.append(element('div', 'small font-monospace text-secondary text-break mb-2', `Module source directory: automation/opentofu/modules/${module.module_key}/${module.module_version}/`));
                const pinned = element('div', 'small text-break mb-2', config.module_source_checksum ? `Pinned source SHA-256: ${config.module_source_checksum}` : 'Module source has not been pinned.');
                const browser = element('details', 'border rounded p-2 mb-3', '');
                const summary = element('summary', 'text-primary fw-semibold small', 'Inspect OpenTofu source files');
                const status = element('div', 'small mt-2', '');
                const sourceContent = element('div', 'mt-2', '');
                browser.append(summary, status, sourceContent);
                browser.addEventListener('toggle', async () => {
                    if (!browser.open || browser.dataset.loaded === 'true') return;
                    browser.dataset.loaded = 'true';
                    try {
                        const url = new URL(moduleSourceUrl, window.location.href);
                        url.searchParams.set('module_key', module.module_key);
                        url.searchParams.set('module_version', module.module_version);
                        const manifest = await window.loadBlueprintModuleSource(url, sourceContent);
                        if (config.module_source_checksum === manifest.checksum) {
                            status.textContent = 'The worker source matches the pinned digest.';
                            status.className = 'small text-success mt-2';
                        } else if (editable) {
                            status.textContent = config.module_source_checksum ? 'The current worker source differs from the pinned digest. Inspect the new bytes before pinning them.' : 'These are the current controlled module bytes. Inspect and pin them before saving and validating the draft.';
                            status.className = 'small text-warning mt-2';
                            const pin = element('button', 'btn btn-sm btn-outline-primary mb-2', 'Pin this module source');
                            pin.type = 'button';
                            pin.addEventListener('click', () => {
                                if (!card.isConnected) return;
                                updateOpenTofuStep(index, target => {
                                    target.config.module_source_checksum = manifest.checksum;
                                });
                                config.module_source_checksum = manifest.checksum;
                                pinned.textContent = `Pinned source SHA-256: ${manifest.checksum}`;
                                status.textContent = 'Pinned in the unsaved draft. Save and validate before submitting for review.';
                                pin.disabled = true;
                            });
                            sourceContent.append(pin);
                        }
                    } catch (error) {
                        sourceContent.textContent = error.message;
                        browser.dataset.loaded = 'false';
                    }
                });
                card.append(pinned, browser);
            } else {
                card.append(element('p', 'text-danger small', 'Module version unavailable in the controlled catalogue.'));
            }
            card.append(element('p', 'small text-secondary mb-2', 'Bindings use Blueprint request inputs, cloud-account references or fixed values. Internal notes are saved with the reviewed source and are not sent as OpenTofu inputs. Do not include secrets.'));
            const table = element('table', 'table table-sm align-middle', '');
            const header = table.createTHead().insertRow();
            ['Module input', 'Binding / value', 'Contract', 'Internal notes'].forEach(label => header.append(element('th', '', label)));
            const body = table.createTBody();
            const inputs = config.inputs && typeof config.inputs === 'object' && !Array.isArray(config.inputs) ? config.inputs : {};
            const notes = step.input_notes && typeof step.input_notes === 'object' && !Array.isArray(step.input_notes) ? step.input_notes : {};
            const names = new Set([...Object.keys(inputs), ...(module?.inputs || []).map(input => input.name)]);
            names.forEach(name => {
                const row = body.insertRow();
                const contract = module?.inputs.find(input => input.name === name);
                const value = inputs[name];
                const sensitive = sensitiveKey.test(name) || containsSensitive(value);
                const locked = contract?.binding !== undefined || Object.hasOwn(module?.standards?.input_bindings || {}, name);
                row.append(element('td', '', name));
                const valueCell = element('td', 'small text-break', '');
                const sourceLabel = element('div', 'text-secondary small mt-1', sensitive ? 'Sensitive value' : locked ? 'Catalogue-controlled binding' : bindingLabel(value));
                if (editable && contract && !locked && !sensitive) {
                    const mode = element('select', 'form-select form-select-sm mb-1', '');
                    mode.setAttribute('aria-label', `${name} value type`);
                    [['text', 'Text / binding'], ['json', 'JSON value'], ['omit', 'Not supplied']].forEach(([key, label]) => {
                        const option = element('option', '', label);
                        option.value = key;
                        mode.append(option);
                    });
                    mode.value = value === undefined ? 'omit' : typeof value === 'string' ? 'text' : 'json';
                    const field = element('textarea', 'form-control form-control-sm font-monospace', '');
                    field.rows = 2;
                    field.spellcheck = false;
                    field.setAttribute('aria-label', `${name} binding or value`);
                    field.value = value === undefined ? '' : typeof value === 'string' ? value : JSON.stringify(value);
                    field.disabled = mode.value === 'omit';
                    const feedback = element('div', 'small text-danger', '');
                    const writeValue = () => {
                        let next;
                        if (mode.value === 'text') next = field.value;
                        if (mode.value === 'json') {
                            try { next = JSON.parse(field.value); }
                            catch (_) {
                                feedback.textContent = 'Enter valid JSON, such as false, 32 or an object.';
                                setInputValidity(field, feedback.textContent);
                                return;
                            }
                        }
                        feedback.textContent = '';
                        setInputValidity(field, '');
                        updateOpenTofuStep(index, target => {
                            if (!target.config.inputs || Array.isArray(target.config.inputs) || typeof target.config.inputs !== 'object') target.config.inputs = {};
                            if (mode.value === 'omit') delete target.config.inputs[name];
                            else target.config.inputs[name] = next;
                        });
                        sourceLabel.textContent = bindingLabel(next);
                    };
                    mode.addEventListener('change', () => {
                        field.disabled = mode.value === 'omit';
                        if (mode.value === 'json' && field.value === '') field.value = 'null';
                        writeValue();
                    });
                    field.addEventListener('input', writeValue);
                    valueCell.append(mode, field, feedback);
                } else {
                    valueCell.append(element('div', 'font-monospace', sensitive ? '[REDACTED]' : value === undefined ? 'Not supplied' : typeof value === 'string' ? value : JSON.stringify(value)));
                }
                valueCell.append(sourceLabel);
                row.append(valueCell);
                row.append(element('td', 'small text-secondary', contract ? `${contract.required ? 'Required' : 'Optional'} · ${contract.description}` : 'Unknown input'));
                const noteCell = element('td', 'small', '');
                if (editable && contract) {
                    const note = element('textarea', 'form-control form-control-sm', '');
                    note.rows = 2;
                    note.maxLength = 1000;
                    note.placeholder = 'Reason or internal guidance';
                    note.setAttribute('aria-label', `${name} internal notes`);
                    note.value = notes[name] || '';
                    note.addEventListener('input', () => updateOpenTofuStep(index, target => {
                        if (!target.input_notes || Array.isArray(target.input_notes) || typeof target.input_notes !== 'object') target.input_notes = {};
                        if (note.value.trim()) target.input_notes[name] = note.value;
                        else delete target.input_notes[name];
                        if (!Object.keys(target.input_notes).length) delete target.input_notes;
                    }));
                    noteCell.append(note);
                } else {
                    noteCell.append(element('div', 'text-break', notes[name] || '—'));
                }
                row.append(noteCell);
            });
            const tableWrapper = element('div', 'table-responsive', '');
            tableWrapper.append(table);
            card.append(tableWrapper);
            card.append(element('div', 'small text-secondary', `Declared module outputs: ${module?.outputs?.join(', ') || 'Unavailable'}`));
            opentofuContainer.append(card);
        });
    };
    workflowEditor.addEventListener('input', renderOpenTofu);
    workflowEditor.addEventListener('change', renderOpenTofu);
    workflowEditor.addEventListener('input', () => {
        const workflow = readWorkflow();
        if (!workflow) return;
        const source = JSON.parse(document.getElementById('studio_complete_source').textContent);
        source.spec.workflow_definition = workflow;
        document.getElementById('studio_complete_source').textContent = JSON.stringify(source, null, 2);
        document.getElementById('studio_source_notice').classList.remove('d-none');
        document.getElementById('studio_source_unsaved').classList.remove('d-none');
    });
    window.refreshBlueprintOpenTofu = renderOpenTofu;
    renderOpenTofu();
    const render = () => {
        const workflow = readWorkflow();
        container.replaceChildren();
        if (!workflow) {
            const warning = document.createElement('div');
            warning.className = 'alert alert-warning mb-0';
            warning.textContent = 'Correct the Provisioning Workflow JSON before editing its Ansible steps.';
            container.append(warning);
            return;
        }
        const steps = (workflow.steps || []).filter(step => step.type === 'ansible');
        if (!steps.length) {
            const empty = document.createElement('div');
            empty.className = 'alert alert-secondary mb-0';
            empty.textContent = 'This workflow does not contain an Ansible step.';
            container.append(empty);
            return;
        }
        steps.forEach(step => {
            const wrapper = document.createElement('div');
            wrapper.className = 'mb-4';
            const label = document.createElement('label');
            label.className = 'form-label fw-semibold';
            label.textContent = `${step.name || step.key} (${step.key})`;
            const textarea = document.createElement('textarea');
            textarea.className = 'form-control font-monospace';
            textarea.rows = 28;
            textarea.spellcheck = false;
            textarea.readOnly = !editable;
            textarea.value = step.config?.playbook || '';
            textarea.dataset.stepKey = step.key;
            textarea.addEventListener('input', () => {
                const current = readWorkflow();
                if (!current) return;
                const target = (current.steps || []).find(item => item.key === textarea.dataset.stepKey && item.type === 'ansible');
                if (!target) return;
                target.config ||= {};
                target.config.playbook = textarea.value;
                workflowEditor.value = JSON.stringify(current, null, 2);
                workflowEditor.dispatchEvent(new Event('input', {bubbles: true}));
            });
            wrapper.append(label, textarea);
            if (Array.isArray(step.config?.artifact_requests) && step.config.artifact_requests.length) {
                const contract = document.createElement('div');
                contract.className = 'form-text';
                contract.textContent = `Controlled outputs: ${step.config.artifact_requests.map(item => item.display_name).join(', ')}`;
                wrapper.append(contract);
            }
            container.append(wrapper);
        });
    };

    workflowEditor.addEventListener('change', render);
    window.refreshBlueprintAnsibleEditors = render;
    render();
})();
</script>
@endpush

@if($blueprint->status === 'draft' && $canManage)
@push('scripts')
<script>
(() => {
    const form = document.getElementById('studio_form');
    const dirty = document.getElementById('studio_dirty_state');
    const publishButtons = document.querySelectorAll('[data-publish-trigger]');
    const savedSource = @json($source);
    const markDirty = (message = 'Unsaved changes — review and save this draft before validation.') => {
        dirty.textContent = message;
        publishButtons.forEach(button => {
            button.disabled = true;
            button.title = 'Save and validate the current revision before review';
        });
    };
    form?.addEventListener('input', () => markDirty());
    form?.addEventListener('submit', () => dirty.textContent = 'Saving draft…');

    const button = document.getElementById('studio_ai_generate');
    button?.addEventListener('click', async () => {
        const feedback = document.getElementById('studio_ai_feedback');
        const progress = document.getElementById('studio_ai_progress');
        const prompt = document.getElementById('studio_ai_prompt').value.trim();
        if (prompt.length < 20) { feedback.className = 'small text-danger mt-2'; feedback.textContent = 'Describe the requested change in at least 20 characters.'; return; }
        const originalButton = button.innerHTML;
        const startedAt = Date.now();
        const updateProgress = () => {
            const elapsed = Math.floor((Date.now() - startedAt) / 1000);
            const minutes = Math.floor(elapsed / 60);
            const seconds = String(elapsed % 60).padStart(2, '0');
            const phase = elapsed < 5
                ? 'Searching approved Automation Knowledge and preparing the request'
                : 'Waiting for the configured model and validating its response';
            feedback.textContent = `${phase}… ${minutes}:${seconds} elapsed. Keep this page open; this usually takes 1–3 minutes.`;
        };
        button.disabled = true;
        button.innerHTML = '<span class="spinner-border spinner-border-sm me-1" role="status" aria-hidden="true"></span>Generating…';
        progress.classList.remove('d-none');
        feedback.className = 'small text-secondary mt-2';
        updateProgress();
        const progressTimer = window.setInterval(updateProgress, 1000);
        try {
            const response = await fetch('{{ route('blueprints.studio.ai-proposal', $blueprint) }}', {method:'POST', headers:{'Accept':'application/json','Content-Type':'application/json','X-CSRF-TOKEN':'{{ csrf_token() }}'}, body:JSON.stringify({prompt})});
            const responseBody = await response.text();
            let result;
            try { result = JSON.parse(responseBody); }
            catch (_) {
                throw new Error(response.redirected
                    ? 'Your session may have expired. Reload Blueprint Studio and try again.'
                    : `Blueprint Studio returned an unexpected response (HTTP ${response.status}).`);
            }
            if (!response.ok) throw new Error(result.message || Object.values(result.errors || {}).flat().join(' ') || `HTTP ${response.status}`);
            const p = result.proposal;
            document.getElementById('studio_label').value = p.label;
            document.getElementById('studio_category').value = p.category;
            document.getElementById('studio_description').value = p.description || '';
            document.getElementById('studio_icon').value = p.icon || '';
            document.getElementById('studio_approval').checked = Boolean(p.requires_approval);
            document.getElementById('studio_schema').value = JSON.stringify(p.schema, null, 2);
            document.getElementById('studio_output_schema').value = JSON.stringify(p.output_schema, null, 2);
            document.getElementById('studio_defaults').value = JSON.stringify(Array.isArray(p.defaults) && p.defaults.length === 0 ? {} : (p.defaults || {}), null, 2);
            document.getElementById('studio_ui_hints').value = JSON.stringify(Array.isArray(p.ui_hints) && p.ui_hints.length === 0 ? {} : (p.ui_hints || {}), null, 2);
            document.getElementById('studio_workflow').value = JSON.stringify(p.workflow_definition, null, 2);
            window.refreshBlueprintAnsibleEditors?.();
            window.refreshBlueprintOpenTofu?.();
            document.getElementById('studio_maintenance').value = JSON.stringify(p.maintenance_actions || [], null, 2);
            document.querySelectorAll('.studio-day2').forEach(input => input.checked = (p.day2_actions || []).includes(input.value));

            const proposalSource = JSON.parse(JSON.stringify(savedSource));
            proposalSource.metadata.label = p.label;
            proposalSource.metadata.category = p.category;
            proposalSource.metadata.description = p.description;
            proposalSource.metadata.icon = p.icon;
            proposalSource.spec.requires_approval = Boolean(p.requires_approval);
            proposalSource.spec.schema = p.schema;
            proposalSource.spec.output_schema = p.output_schema;
            proposalSource.spec.defaults = p.defaults || {};
            proposalSource.spec.ui_hints = p.ui_hints || {};
            proposalSource.spec.day2_actions = p.day2_actions || [];
            proposalSource.spec.workflow_definition = p.workflow_definition;
            proposalSource.spec.maintenance_actions = p.maintenance_actions || [];
            document.getElementById('studio_complete_source').textContent = JSON.stringify(proposalSource, null, 2);
            document.getElementById('studio_source_notice').classList.remove('d-none');
            document.getElementById('studio_source_unsaved').classList.remove('d-none');

            const changedSections = result.changed_sections || [];
            const changeList = document.getElementById('studio_ai_change_list');
            changeList.replaceChildren();
            (result.proposal_changes || []).forEach(change => {
                const card = document.createElement('div');
                card.className = 'border rounded p-3 mb-3';
                const heading = document.createElement('div');
                heading.className = 'fw-semibold text-capitalize mb-2';
                heading.textContent = change.section.replaceAll('_', ' ');
                const row = document.createElement('div');
                row.className = 'row g-3';
                ['before', 'after'].forEach(side => {
                    const column = document.createElement('div');
                    column.className = 'col-lg-6';
                    const label = document.createElement('div');
                    label.className = 'small text-secondary mb-1';
                    label.textContent = side === 'before' ? 'Saved source' : 'Proposed source';
                    const source = document.createElement('pre');
                    source.className = `rounded p-2 small mb-0 ${side === 'before' ? 'bg-light border' : 'bg-dark text-light'}`;
                    source.style.maxHeight = '24rem';
                    source.style.overflow = 'auto';
                    source.textContent = typeof change[side] === 'string' ? change[side] : JSON.stringify(change[side], null, 2);
                    column.append(label, source);
                    row.append(column);
                });
                card.append(heading, row);
                changeList.append(card);
            });
            document.getElementById('studio_ai_change_summary').textContent = result.change_summary;
            document.getElementById('studio_ai_changes').classList.remove('d-none');
            const changeCount = document.getElementById('studio_changes_count');
            changeCount.className = 'badge bg-warning text-dark';
            changeCount.textContent = `${changedSections.length} unsaved`;
            if (changedSections.includes('workflow_definition')) {
                document.getElementById('studio_workflow_unsaved').classList.remove('d-none');
                bootstrap.Tab.getOrCreateInstance(document.getElementById('studio_workflow_tab')).show();
            }
            const changedLabels = changedSections.map(section => section.replaceAll('_', ' ')).join(', ');
            markDirty('Unsaved AI proposal — review every changed section before saving.');
            feedback.className = 'small text-success mt-2';
            feedback.textContent = `${result.notice} Changed: ${changedLabels}. Generator: ${result.generator}${result.model ? ` (${result.model})` : ''}.`;
            if (result.retrieval_event_url) {
                feedback.append(document.createTextNode(' '));
                const retrievalLink = document.createElement('a');
                retrievalLink.href = result.retrieval_event_url;
                retrievalLink.textContent = 'View the Automation Knowledge retrieval record.';
                feedback.append(retrievalLink);
            }
        } catch (error) { feedback.className = 'small text-danger mt-2'; feedback.textContent = error.message; }
        finally {
            window.clearInterval(progressTimer);
            progress.classList.add('d-none');
            button.disabled = false;
            button.innerHTML = originalButton;
        }
    });
})();
</script>
@endpush
@endif
