@extends('layouts.app')
@section('title', $virtualMachine->name.' Ansible Studio')
@section('content')
<div class="d-flex flex-wrap justify-content-between align-items-start gap-3 mb-4">
    <div>
        <a href="{{ route('virtual-machines.show', $virtualMachine) }}" class="small text-decoration-none"><i class="bi bi-arrow-left"></i> {{ $virtualMachine->name }}</a>
        <h1 class="page-title mt-2"><i class="bi bi-code-square text-primary me-2"></i>Ansible Studio</h1>
        <div class="d-flex flex-wrap gap-2 align-items-center">
            <span class="status status-{{ $virtualMachine->status }}">{{ str($virtualMachine->status)->replace('_', ' ') }}</span>
            <span class="badge bg-{{ $accessibility['accessible'] ? 'success' : 'warning text-dark' }}">{{ $accessibility['accessible'] ? 'Execution ready' : 'Execution unavailable' }}</span>
            <span class="small text-secondary">{{ strtoupper($virtualMachine->provider) }} · {{ $virtualMachine->private_ip ?: 'No private IP' }}</span>
        </div>
    </div>
    <span class="badge bg-{{ $authoring['connected'] ? 'success' : 'secondary' }}">{{ $authoring['connected'] ? $authoring['label'].' · '.$authoring['model'] : 'AI unavailable' }}</span>
</div>

@if($virtualMachine->status === 'running' && $virtualMachine->private_ip)
<div class="d-flex justify-content-end mb-3">
    <a href="{{ route('virtual-machines.web-preview', $virtualMachine) }}" target="_blank" rel="noopener" class="btn btn-outline-primary"><i class="bi bi-box-arrow-up-right me-1"></i>Open web preview</a>
</div>
@endif

<div class="alert alert-{{ $accessibility['accessible'] ? 'info' : 'warning' }} d-flex gap-2 align-items-start">
    <i class="bi bi-{{ $accessibility['accessible'] ? 'shield-check' : 'exclamation-triangle' }} mt-1"></i>
    <div><strong>{{ $accessibility['accessible'] ? 'Ready for governed execution.' : 'Authoring remains available.' }}</strong> {{ $accessibility['message'] }} Drafting, editing, versioning, and syntax validation remain available for every VM state.</div>
</div>

@if($canManage)
<div class="card panel-card mb-3">
    <div class="card-header d-flex justify-content-between align-items-center">
        <div><h2 class="h5 mb-0"><i class="bi bi-stars me-2"></i>AI proposal</h2><p class="small text-secondary mb-0">Generate a reviewable plan and Ansible playbook. Nothing executes automatically.</p></div>
    </div>
    <div class="card-body">
        <label for="studio-ai-prompt" class="form-label">Describe the desired operation</label>
        <textarea id="studio-ai-prompt" name="prompt" form="studio-source-form" class="form-control" rows="3" maxlength="4000" placeholder="Install Apache, publish a maintenance page, and verify HTTP on port 80" required>{{ old('prompt', $selected?->original_prompt) }}</textarea>
        <div class="row g-2 align-items-end mt-1">
            <div class="col-md">
                <label class="form-label" for="studio-change-note">Revision note</label>
                <input id="studio-change-note" name="change_note" form="studio-source-form" class="form-control" maxlength="500" value="{{ old('change_note') }}" placeholder="Describe this draft or the manual changes you make">
            </div>
            <div class="col-md-auto">
                <button type="button" id="studio-ai-generate" class="btn btn-outline-primary" @disabled(!$authoring['connected'])><i class="bi bi-stars me-1"></i>Generate Plan &amp; Ansible</button>
            </div>
        </div>
        <div id="studio-ai-feedback" class="form-text">AI fills the editable Plan JSON and Ansible tabs. It is not versioned until you save it below.</div>
    </div>
</div>
@endif

<div class="row g-3">
    <div class="col-xl-9">
        <div class="card panel-card">
            <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
                <div>
                    <h2 class="h5 mb-0">{{ $selected ? 'Revision '.$selected->revision : 'New manual draft' }}</h2>
                    @if($selected)<span class="small text-secondary">Series <code>{{ substr($selected->series_id ?: $selected->id, 0, 12) }}</code> · checksum <code>{{ substr($selected->content_checksum ?: '', 0, 12) }}</code></span>@endif
                </div>
                @if($selected)
                <div class="d-flex flex-wrap gap-2">
                    <span class="badge bg-{{ $selected->validation_status === 'passed' ? 'success' : ($selected->validation_status === 'failed' ? 'danger' : 'secondary') }}">Validation: {{ $selected->validation_status }}</span>
                    <span class="badge bg-info text-dark">{{ str($selected->status)->replace('_', ' ') }}</span>
                </div>
                @endif
            </div>
            <div class="card-body">
                @if($selected?->validation_message)<div class="alert alert-{{ $selected->validation_status === 'passed' ? 'success' : 'danger' }} py-2">{{ $selected->validation_message }}</div>@endif
                @if($selected?->error_message)<div class="alert alert-danger py-2">{{ $selected->error_message }}</div>@endif

                <form method="post" action="{{ route('virtual-machines.ansible-studio.revisions.store', $virtualMachine) }}" id="studio-source-form">
                    @csrf
                    <input type="hidden" name="source_operation_id" value="{{ $selected?->id }}">
                    <div class="row g-3 mb-3">
                        <div class="col-md-9"><label class="form-label" for="studio-summary">Plan summary</label><input id="studio-summary" name="summary" class="form-control" maxlength="1000" value="{{ old('summary', $selected?->ai_summary) }}" @readonly(!$canManage)></div>
                        <div class="col-md-3"><label class="form-label" for="studio-risk">Risk</label><select id="studio-risk" name="risk_level" class="form-select" @disabled(!$canManage)>@foreach(['low','medium','high'] as $risk)<option value="{{ $risk }}" @selected(old('risk_level', $selected?->risk_level ?: 'low') === $risk)>{{ ucfirst($risk) }}</option>@endforeach</select></div>
                    </div>

                    <ul class="nav nav-tabs" role="tablist">
                        <li class="nav-item"><button class="nav-link active" data-bs-toggle="tab" data-bs-target="#studio-plan" type="button">Plan JSON</button></li>
                        <li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#studio-ansible" type="button">Ansible playbook</button></li>
                        <li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#studio-output" type="button">Execution & verification</button></li>
                    </ul>
                    <div class="tab-content border border-top-0 rounded-bottom p-3 mb-3">
                        <section class="tab-pane fade show active" id="studio-plan"><textarea name="plan_json" class="form-control font-monospace" rows="22" spellcheck="false" @readonly(!$canManage) required>{{ old('plan_json', $selected ? json_encode($selected->plan_json, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) : json_encode(['summary' => '', 'risk_level' => 'low', 'operations' => [], 'verification' => []], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)) }}</textarea></section>
                        <section class="tab-pane fade" id="studio-ansible"><textarea name="generated_ansible" class="form-control font-monospace" rows="28" spellcheck="false" @readonly(!$canManage) required>{{ old('generated_ansible', $selected?->generated_ansible ?: "---\n- name: IntelliconOps Ansible Studio operation\n  hosts: all\n  gather_facts: false\n  become: true\n  tasks: []\n") }}</textarea></section>
                        <section class="tab-pane fade" id="studio-output">
                            <label class="form-label">Execution log</label><pre class="bg-dark text-light rounded p-3" style="max-height:28rem;overflow:auto">{{ $selected?->execution_log ?: 'No execution output for this revision.' }}</pre>
                            <label class="form-label">Verification result</label><pre class="bg-light border rounded p-3 mb-0">{{ $selected?->verification_result ? json_encode($selected->verification_result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) : 'No verification result for this revision.' }}</pre>
                        </section>
                    </div>

                    @if($canManage)
                    <div class="d-flex flex-wrap justify-content-end gap-2">
                            <button class="btn btn-outline-primary" name="regenerate_ansible" value="1" title="Replace the Ansible editor with code generated from the current Plan JSON"><i class="bi bi-arrow-repeat me-1"></i>Regenerate Ansible &amp; save</button>
                            <button class="btn btn-primary"><i class="bi bi-save me-1"></i>Save Plan &amp; Ansible as new revision</button>
                    </div>
                    @endif
                </form>

                @if($selected && $canManage)
                <hr>
                <div class="d-flex flex-wrap gap-2 align-items-center">
                    <form method="post" action="{{ route('ai-day2.validate', $selected) }}">@csrf<button class="btn btn-outline-success" @disabled(in_array($selected->status, ['approved','running','verifying','completed','cancelled']))><i class="bi bi-check2-circle me-1"></i>Validate syntax</button></form>
                    <button type="button" class="btn btn-success studio-action" data-action="approve" data-url="{{ route('ai-day2.approve', $selected) }}" data-label="Approving…" @disabled($selected->status !== 'generated' || $selected->validation_status !== 'passed')><i class="bi bi-check-lg me-1"></i>Approve revision</button>
                    <button type="button" class="btn btn-primary studio-action" data-action="execute" data-url="{{ route('ai-day2.execute', $selected) }}" data-label="Queueing…" @disabled(!$accessibility['accessible'] || !($selected->status === 'approved' || ($selected->status === 'generated' && !$selected->requires_approval)) || $selected->validation_status !== 'passed') title="{{ !$accessibility['accessible'] ? $accessibility['message'] : '' }}"><i class="bi bi-play-fill me-1"></i>Execute</button>
                    @if(!$accessibility['accessible'])<span class="small text-warning"><i class="bi bi-lock me-1"></i>{{ $accessibility['message'] }}</span>@endif
                </div>
                <div id="studio-action-feedback" class="small mt-2" aria-live="polite"></div>

                <div class="card border-primary mt-3 {{ in_array($selected->status, ['queued','running','verifying','completed','failed']) ? '' : 'd-none' }}" id="studio-execution-progress" aria-live="polite">
                    <div class="card-header d-flex justify-content-between align-items-center">
                        <strong><i class="bi bi-list-check me-2"></i>Execution progress</strong>
                        <span class="badge bg-secondary" id="studio-progress-phase">{{ str($selected->status)->replace('_', ' ') }}</span>
                    </div>
                    <div class="card-body">
                        <div class="progress mb-2" role="progressbar" aria-label="Ansible execution progress" aria-valuemin="0" aria-valuemax="100">
                            <div class="progress-bar progress-bar-striped {{ in_array($selected->status, ['queued','running','verifying']) ? 'progress-bar-animated' : '' }}" id="studio-progress-bar" style="width:0%">0%</div>
                        </div>
                        <p class="small text-secondary" id="studio-progress-message">Loading the latest execution state…</p>
                        <div class="list-group mb-3" id="studio-progress-steps"></div>
                        <div class="alert alert-danger d-none" id="studio-progress-error"></div>
                        <details id="studio-progress-log-wrap" class="d-none">
                            <summary class="small fw-semibold mb-2">Worker output</summary>
                            <pre class="bg-dark text-light rounded p-3 small mb-0" id="studio-progress-log" style="max-height:24rem;overflow:auto"></pre>
                        </details>
                    </div>
                </div>
                @endif
            </div>
        </div>
    </div>

    <div class="col-xl-3">
        <div class="card panel-card">
            <div class="card-header"><h2 class="h6 mb-0"><i class="bi bi-clock-history me-2"></i>Version history</h2></div>
            <div class="list-group list-group-flush" style="max-height:70vh;overflow:auto">
                @forelse($operations as $operation)
                <a href="{{ route('virtual-machines.ansible-studio', ['virtualMachine' => $virtualMachine, 'operation' => $operation->id]) }}" class="list-group-item list-group-item-action {{ $selected?->id === $operation->id ? 'active' : '' }}">
                    <div class="d-flex justify-content-between gap-2"><strong>Revision {{ $operation->revision }}</strong><span class="badge bg-{{ $operation->validation_status === 'passed' ? 'success' : ($operation->validation_status === 'failed' ? 'danger' : 'secondary') }}">{{ $operation->validation_status }}</span></div>
                    <div class="small text-truncate">{{ $operation->ai_summary ?: $operation->original_prompt }}</div>
                    <div class="small {{ $selected?->id === $operation->id ? 'text-white-50' : 'text-secondary' }}">{{ $operation->user?->name }} · {{ $operation->created_at?->diffForHumans() }}</div>
                    @if($operation->change_note)<div class="small mt-1">{{ $operation->change_note }}</div>@endif
                </a>
                @empty<div class="p-3 text-secondary small">No revisions yet. Generate with AI or save the manual starter source.</div>@endforelse
            </div>
        </div>
    </div>
</div>
@endsection

@if($canManage)
@push('scripts')
<script>
(() => {
    const csrf = document.querySelector('meta[name="csrf-token"]').content;
    const feedback = document.getElementById('studio-ai-feedback');
    const generate = document.getElementById('studio-ai-generate');
    generate?.addEventListener('click', async () => {
        const prompt = document.getElementById('studio-ai-prompt').value.trim();
        if (prompt.length < 5) { feedback.className = 'form-text text-danger'; feedback.textContent = 'Describe the operation in at least 5 characters.'; return; }
        generate.disabled = true; feedback.className = 'form-text'; feedback.textContent = 'Generating Plan JSON and Ansible…';
        try {
            const response = await fetch('{{ route('virtual-machines.ansible-studio.preview', $virtualMachine) }}', {method:'POST', headers:{'Accept':'application/json','Content-Type':'application/json','X-CSRF-TOKEN':csrf}, body:JSON.stringify({prompt})});
            const result = await response.json();
            if (!response.ok || !result.ok) throw new Error(result.error || 'Generation failed.');
            const draft = result.draft;
            document.getElementById('studio-summary').value = draft.summary || '';
            document.getElementById('studio-risk').value = draft.risk_level || 'low';
            document.querySelector('[name="plan_json"]').value = JSON.stringify(draft.plan_json, null, 4);
            document.querySelector('[name="generated_ansible"]').value = draft.generated_ansible || '';
            feedback.className = 'form-text text-success';
            feedback.textContent = 'Draft populated. Review or amend the Plan and Ansible, then save them as a new revision.';
            document.querySelector('[data-bs-target="#studio-plan"]')?.click();
            document.getElementById('studio-source-form').scrollIntoView({behavior:'smooth', block:'start'});
        } catch (error) { feedback.className = 'form-text text-danger'; feedback.textContent = error.message; } finally { generate.disabled = false; }
    });

    const operationUrl = @json($selected ? route('ai-day2.show', $selected) : null);
    const progressBox = document.getElementById('studio-execution-progress');
    let progressTimer = null;

    const renderProgress = operation => {
        if (!progressBox || !operation?.progress) return;
        progressBox.classList.remove('d-none');
        const progress = operation.progress;
        const terminal = ['completed', 'failed', 'cancelled'].includes(operation.status);
        const phase = document.getElementById('studio-progress-phase');
        phase.textContent = String(progress.phase || operation.status).replaceAll('_', ' ');
        phase.className = 'badge bg-' + (operation.status === 'completed' ? 'success' : (operation.status === 'failed' ? 'danger' : 'primary'));
        const bar = document.getElementById('studio-progress-bar');
        bar.style.width = `${progress.percent || 0}%`;
        bar.textContent = `${progress.percent || 0}%`;
        bar.classList.toggle('progress-bar-animated', !terminal);
        bar.classList.toggle('bg-danger', operation.status === 'failed');
        bar.classList.toggle('bg-success', operation.status === 'completed');
        document.getElementById('studio-progress-message').textContent = progress.message || '';
        document.getElementById('studio-progress-steps').innerHTML = (progress.steps || []).map(step => {
            const icon = step.state === 'completed' ? 'check-circle-fill text-success' : (step.state === 'failed' ? 'x-circle-fill text-danger' : (step.state === 'running' ? 'arrow-repeat text-primary' : 'circle text-secondary'));
            return `<div class="list-group-item d-flex justify-content-between align-items-center"><span><i class="bi bi-${icon} me-2"></i>${escapeHtml(step.label)}</span><span class="badge bg-light text-dark">${escapeHtml(step.state)}</span></div>`;
        }).join('');
        const error = document.getElementById('studio-progress-error');
        error.classList.toggle('d-none', !operation.error_message);
        error.textContent = operation.error_message || '';
        const logWrap = document.getElementById('studio-progress-log-wrap');
        logWrap.classList.toggle('d-none', !operation.execution_log);
        document.getElementById('studio-progress-log').textContent = operation.execution_log || '';
        if (terminal && progressTimer) { clearInterval(progressTimer); progressTimer = null; }
    };

    const escapeHtml = value => String(value ?? '').replace(/[&<>'"]/g, character => ({'&':'&amp;','<':'&lt;','>':'&gt;',"'":'&#039;','"':'&quot;'}[character]));
    const pollProgress = async () => {
        if (!operationUrl) return;
        try {
            const response = await fetch(operationUrl, {headers:{'Accept':'application/json'}, cache:'no-store'});
            const operation = await response.json();
            if (!response.ok) throw new Error(operation.message || operation.error || `Progress request failed (${response.status}).`);
            if (!operation.progress) throw new Error('The operation response did not include progress details.');
            renderProgress(operation);
        } catch (error) {
            const message = document.getElementById('studio-progress-message');
            if (message) {
                message.className = 'small text-danger';
                message.textContent = `Could not refresh execution progress: ${error.message}`;
            }
        }
    };
    const startPolling = () => {
        pollProgress();
        if (!progressTimer) progressTimer = setInterval(pollProgress, 2000);
    };

    document.querySelectorAll('.studio-action').forEach(button => button.addEventListener('click', async () => {
        const actionFeedback = document.getElementById('studio-action-feedback');
        button.disabled = true; actionFeedback.className = 'small mt-2 text-secondary'; actionFeedback.textContent = button.dataset.label;
        try {
            const response = await fetch(button.dataset.url, {method:'POST', headers:{'Accept':'application/json','X-CSRF-TOKEN':csrf}});
            const result = await response.json();
            if (!response.ok || !result.ok) throw new Error(result.error || result.operation?.error_message || 'Operation failed.');
            if (button.dataset.action === 'execute') {
                actionFeedback.className = 'small mt-2 text-success';
                actionFeedback.textContent = 'Queued. Live progress will update below.';
                renderProgress(result.operation);
                startPolling();
            } else {
                location.reload();
            }
        } catch (error) { actionFeedback.className = 'small mt-2 text-danger'; actionFeedback.textContent = error.message; button.disabled = false; }
    }));

    if (progressBox && !progressBox.classList.contains('d-none')) startPolling();
})();
</script>
@endpush
@endif
