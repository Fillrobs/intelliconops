@extends('layouts.app')
@section('title', 'Create blueprint')
@section('content')
<div class="d-flex flex-wrap justify-content-between align-items-end gap-3 mb-4">
    <div>
        <a href="{{ route('blueprints.index') }}" class="small text-decoration-none"><i class="bi bi-arrow-left"></i> Blueprints</a>
        <div class="eyebrow mt-2">BLUEPRINT STUDIO</div>
        <h1 class="page-title">Create a blueprint</h1>
        <p class="text-secondary mb-0">Enter a prompt and IntelliconOps will populate a reviewable draft through the configured API integration.</p>
    </div>
    <button type="button" class="btn btn-outline-primary flex-shrink-0" data-bs-toggle="modal" data-bs-target="#blueprintAuthoringHelp"><i class="bi bi-question-circle me-1"></i>How this works</button>
</div>

<div class="card panel-card border-primary mb-4">
    <div class="card-header"><h2 class="h5 mb-0"><i class="bi bi-stars me-2 text-primary"></i>Draft from a prompt</h2></div>
    <div class="card-body p-4">
        @if($authoringConfigured)
        <div class="alert alert-success small"><i class="bi bi-plug-fill me-1"></i><strong>{{ $authoringLabel }} connected{{ $authoringModel ? ': '.$authoringModel : '' }}.</strong> Enter a prompt below; no copying and pasting from ChatGPT is required.</div>
        @else
        <div class="alert alert-info small"><i class="bi bi-info-circle-fill me-1"></i><strong>Safe local mode.</strong> No LLM gateway is configured, so prompt generation currently produces the built-in Linux web-server starter. Open <button type="button" class="btn btn-link btn-sm p-0 align-baseline" data-bs-toggle="modal" data-bs-target="#blueprintAuthoringHelp">How this works</button> for API setup details.</div>
        @endif
        <div class="alert alert-warning small"><strong>Do not include passwords, tokens, or private keys.</strong> Generated output is an untrusted draft and cannot publish until it passes local validation and worker-side Ansible syntax checks.</div>
        <div class="row g-3">
            <div class="col-md-2">
                <label for="ai_provider" class="form-label">Provider</label>
                <select id="ai_provider" class="form-select">@foreach($providers as $key => $p)<option value="{{ $key }}">{{ $p['label'] ?? $key }}</option>@endforeach</select>
            </div>
            <div class="col-md-2">
                <label for="ai_os_family" class="form-label">Operating system</label>
                <select id="ai_os_family" class="form-select"><option value="linux">Linux</option><option value="windows">Windows</option></select>
            </div>
            <div class="col-md-2">
                <label for="ai_environment" class="form-label">Environment</label>
                <select id="ai_environment" class="form-select" required><option value="">Choose…</option>@foreach($environments as $value => $label)<option value="{{ $value }}">{{ $label }}</option>@endforeach</select>
            </div>
            <div class="col-md-6">
                <label for="blueprint_prompt" class="form-label">What should this blueprint build and configure?</label>
                <textarea id="blueprint_prompt" class="form-control" rows="3" placeholder="Build an Ubuntu VM, install Nginx, publish a landing page, and verify HTTP health."></textarea>
            </div>
            <div class="col-12 d-flex flex-wrap align-items-center gap-3">
                <button type="button" id="generate_blueprint" class="btn btn-primary"><i class="bi bi-stars me-1"></i>Generate blueprint draft</button>
                <span id="generation_status" class="small text-secondary" aria-live="polite"></span>
            </div>
        </div>
        <div id="generation_result" class="d-none alert alert-success mt-3 mb-0">
            <div class="fw-semibold"><i class="bi bi-check-circle-fill me-1"></i>Draft populated for review</div>
            <div id="generation_notice" class="small"></div>
            <div id="generation_sources" class="small mt-2"></div>
            <div id="generation_modules" class="small mt-1"></div>
            <div id="generation_standards" class="d-none mt-3">
                <div class="fw-semibold small mb-2"><i class="bi bi-shield-check me-1"></i>Standards applied</div>
                <div class="table-responsive">
                    <table class="table table-sm table-bordered bg-white mb-0 small">
                        <thead><tr><th>Standard</th><th>Result</th><th>Enforcement</th></tr></thead>
                        <tbody id="generation_standards_body"></tbody>
                    </table>
                </div>
            </div>
            <div id="generation_advisories" class="d-none alert alert-warning small mt-3 mb-0"></div>
        </div>
    </div>
</div>

<form method="post" action="{{ route('blueprints.store') }}" id="blueprint_create_form">
    @csrf
    <input type="hidden" name="generation_id" id="generation_id" value="{{ old('generation_id') }}">
    <div class="card panel-card mb-4">
        <div class="card-header"><h2 class="h5 mb-0">1. Catalogue identity</h2></div>
        <div class="card-body p-4">
            <div class="row g-3">
                <div class="col-md-6"><label class="form-label">Display name</label><input name="label" id="blueprint_label" class="form-control" value="{{ old('label') }}" required></div>
                <div class="col-md-6"><label class="form-label">Machine name</label><input name="name" id="blueprint_name" class="form-control font-monospace" value="{{ old('name') }}" placeholder="linux-web-server" pattern="[a-z][a-z0-9-]{2,63}" required></div>
                <div class="col-md-3"><label class="form-label">Category</label><input name="category" id="blueprint_category" class="form-control" value="{{ old('category', 'Applications') }}" required></div>
                <div class="col-md-3"><label class="form-label">Version</label><input name="version" class="form-control font-monospace" value="{{ old('version', '1.0.0') }}" required></div>
                <div class="col-md-3"><label class="form-label">Provider</label><select name="provider" id="blueprint_provider" class="form-select">@foreach($providers as $key => $p)<option value="{{ $key }}">{{ $p['label'] ?? $key }}</option>@endforeach</select></div>
                <div class="col-md-3"><label class="form-label">Icon</label><input name="icon" id="blueprint_icon" class="form-control" value="{{ old('icon', 'bi-box') }}"></div>
                <div class="col-12"><label class="form-label">Description</label><textarea name="description" id="blueprint_description" class="form-control" rows="3">{{ old('description') }}</textarea></div>
                <div class="col-12"><div class="form-check"><input type="checkbox" name="requires_approval" value="1" id="requires_approval" class="form-check-input" @checked(old('requires_approval'))><label for="requires_approval" class="form-check-label">Require approval for catalogue requests</label></div></div>
            </div>
        </div>
    </div>

    <div class="card panel-card mb-4">
        <div class="card-header"><h2 class="h5 mb-0">2. Request form contract</h2></div>
        <div class="card-body p-4">
            <label for="blueprint_schema" class="form-label">JSON Schema</label>
            <textarea name="schema" id="blueprint_schema" class="form-control font-monospace small" rows="20" spellcheck="false" required>{{ old('schema', $schemaJson) }}</textarea>
            <label for="blueprint_defaults" class="form-label mt-3">Defaults</label>
            <textarea name="defaults" id="blueprint_defaults" class="form-control font-monospace small" rows="8" spellcheck="false">{{ old('defaults', $defaultsJson) }}</textarea>
        </div>
    </div>

    <div class="card panel-card mb-4">
        <div class="card-header"><h2 class="h5 mb-0">3. Output contract</h2></div>
        <div class="card-body p-4">
            <label for="blueprint_output_schema" class="form-label">JSON Schema for stable Blueprint outputs</label>
            <textarea name="output_schema" id="blueprint_output_schema" class="form-control font-monospace small" rows="14" spellcheck="false">{{ old('output_schema', $outputSchemaJson) }}</textarea>
            <p class="form-text">Only structured, non-secret values declared here will be available to a future Workflow step. Raw stdout is execution evidence, not an output contract.</p>
        </div>
    </div>

    <div class="card panel-card mb-4">
        <div class="card-header"><h2 class="h5 mb-0">4. Executable workflow</h2></div>
        <div class="card-body p-4">
            <label for="blueprint_workflow" class="form-label">Workflow JSON with embedded Ansible YAML</label>
            <textarea name="workflow_definition" id="blueprint_workflow" class="form-control font-monospace small" rows="28" spellcheck="false">{{ old('workflow_definition', $workflowJson) }}</textarea>
            <p class="form-text">After creating the draft, use its detail page to run the full workflow and Ansible syntax validation before publication.</p>
        </div>
    </div>

    <div class="card panel-card mb-4">
        <div class="card-header"><h2 class="h5 mb-0">5. Supported day-2 actions</h2></div>
        <div class="card-body p-4 d-flex flex-wrap gap-3">
            @foreach(['start', 'stop', 'restart', 'delete', 'sync', 'console'] as $action)
            <div class="form-check"><input class="form-check-input" type="checkbox" name="day2_actions[]" value="{{ $action }}" id="action_{{ $action }}" @checked(in_array($action, old('day2_actions', ['start','stop','restart','delete','sync','console'])))><label class="form-check-label text-capitalize" for="action_{{ $action }}">{{ $action }}</label></div>
            @endforeach
        </div>
    </div>

    <div class="d-flex justify-content-end gap-2"><a href="{{ route('blueprints.index') }}" class="btn btn-outline-secondary">Cancel</a><button class="btn btn-primary btn-lg"><i class="bi bi-save me-1"></i>Create draft blueprint</button></div>
</form>

@include('blueprints._authoring-help-modal')
@endsection

@push('scripts')
<script>
    const generationButton = document.getElementById('generate_blueprint');
    const generationStatus = document.getElementById('generation_status');
    const generationResult = document.getElementById('generation_result');
    const slugify = (value) => value.toLowerCase().trim().replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, '').slice(0, 64);

    generationButton.addEventListener('click', async () => {
        generationButton.disabled = true;
        generationResult.classList.add('d-none');
        generationStatus.className = 'small text-secondary';
        if (!document.getElementById('ai_environment').value) {
            generationStatus.className = 'small text-danger';
            generationStatus.textContent = 'Choose the target environment so mandatory policy applicability can be resolved.';
            generationButton.disabled = false;
            return;
        }
        generationStatus.textContent = 'Retrieving approved context and generating a structured draft… DeepSeek may take up to two minutes.';
        try {
            const response = await fetch('{{ route('blueprints.ai-draft') }}', {
                method: 'POST',
                headers: {'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': '{{ csrf_token() }}', 'X-Requested-With': 'XMLHttpRequest'},
                body: JSON.stringify({prompt: document.getElementById('blueprint_prompt').value, provider: document.getElementById('ai_provider').value, os_family: document.getElementById('ai_os_family').value, environment: document.getElementById('ai_environment').value}),
            });
            const responseBody = await response.text();
            let result;
            try {
                result = JSON.parse(responseBody);
            } catch (parseError) {
                if (response.status === 504) throw new Error('The LLM gateway timed out before generation completed. Please retry the request.');
                // Show the first part of the response to help diagnose auth/session issues
                const preview = responseBody.substring(0, 200).replace(/\s+/g, ' ').trim();
                throw new Error(`Server returned HTTP ${response.status} but body is not valid JSON. ${preview ? 'Response preview: ' + preview : '(empty response)'}`);
            }
            if (!response.ok) {
                const validationDetails = Object.values(result.errors || {}).flat().join(' ');
                throw new Error(validationDetails || result.message || `HTTP ${response.status}`);
            }
            const draft = result.draft;
            document.getElementById('blueprint_label').value = draft.label || '';
            document.getElementById('blueprint_name').value = slugify(draft.label || 'new-blueprint');
            document.getElementById('blueprint_category').value = draft.category || 'Applications';
            document.getElementById('blueprint_provider').value = draft.provider || document.getElementById('ai_provider').value;
            document.getElementById('blueprint_icon').value = draft.icon || 'bi-box';
            document.getElementById('blueprint_description').value = draft.description || '';
            document.getElementById('requires_approval').checked = Boolean(draft.requires_approval);
            document.getElementById('blueprint_schema').value = JSON.stringify(draft.schema, null, 2);
            document.getElementById('blueprint_output_schema').value = JSON.stringify(draft.output_schema || {type: 'object', properties: {}, required: [], additionalProperties: false}, null, 2);
            document.getElementById('blueprint_defaults').value = JSON.stringify(draft.defaults || {}, null, 2);
            document.getElementById('blueprint_workflow').value = JSON.stringify(draft.workflow_definition, null, 2);
            document.getElementById('generation_id').value = result.generation_id;
            document.querySelectorAll('[name="day2_actions[]"]').forEach((input) => input.checked = (draft.day2_actions || []).includes(input.value));
            document.getElementById('generation_notice').textContent = result.notice;
            document.getElementById('generation_sources').textContent = result.knowledge_sources.length
                ? `Approved context: ${result.knowledge_sources.map((source) => `${source.title} [${source.checksum.substring(0, 12)}…]`).join(', ')}`
                : 'No approved knowledge source matched this request; only the fixed safety contract was used.';
            document.getElementById('generation_modules').textContent = (result.iac_modules || []).length
                ? `Approved OpenTofu selection: ${result.iac_modules.map((module) => `${module.module_key}@${module.module_version}`).join(', ')}`
                : 'No OpenTofu module was selected by this draft.';
            const standards = result.standards_applied || [];
            const standardsPanel = document.getElementById('generation_standards');
            const standardsBody = document.getElementById('generation_standards_body');
            standardsBody.replaceChildren();
            standards.forEach((item) => {
                const row = document.createElement('tr');
                [item.standard, item.result, item.enforcement].forEach((value) => {
                    const cell = document.createElement('td');
                    cell.textContent = value;
                    row.appendChild(cell);
                });
                standardsBody.appendChild(row);
            });
            standardsPanel.classList.toggle('d-none', standards.length === 0);
            const advisories = document.getElementById('generation_advisories');
            if ((result.advisories || []).length) {
                advisories.textContent = `Safety adjustments: ${result.advisories.join(' ')}`;
                advisories.classList.remove('d-none');
            } else {
                advisories.textContent = '';
                advisories.classList.add('d-none');
            }
            generationResult.classList.remove('d-none');
            generationStatus.textContent = '';
            document.getElementById('blueprint_label').scrollIntoView({behavior: 'smooth', block: 'center'});
        } catch (error) {
            generationStatus.className = 'small text-danger';
            generationStatus.textContent = error.message;
        } finally {
            generationButton.disabled = false;
        }
    });
</script>
@endpush
