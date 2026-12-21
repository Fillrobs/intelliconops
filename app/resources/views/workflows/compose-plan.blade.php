@extends('layouts.app')
@section('title', 'Composition Plan')
@section('content')
@php
    $plan_data = $plan->plan_json ?? [];
    $workflow = $plan_data['workflow'] ?? [];
    $dataContract = $plan_data['data_contract'] ?? [];
    $statusBadge = match ($plan->status) {
        'published' => 'success',
        'failed' => 'danger',
        'cancelled' => 'secondary',
        'awaiting_review' => 'warning',
        'generating', 'plan_ready', 'approved', 'executing' => 'primary',
        default => 'secondary',
    };
    $buildStatusBadge = fn (?string $s) => match ($s) {
        'published' => 'success',
        'resolved', 'authored' => 'info',
        'awaiting_review' => 'warning',
        'failed' => 'danger',
        'skipped' => 'secondary',
        default => 'secondary',
    };
    $buildTotal = $plan->steps->count();
    $buildDone = $plan->steps->whereIn('status', ['resolved', 'published', 'skipped'])->count();
    $buildPaused = $plan->steps->where('status', 'awaiting_review')->count();
    $buildFailed = $plan->steps->where('status', 'failed')->count();
    $fullPrompt = $plan->prompt ?? $plan->goal ?? '';

    // Build a Mermaid flowchart from the plan. Steps bound to a node role are
    // grouped into per-role subgraphs (titled with the friendly role name and
    // node count); solid edges show the order inside each group, dotted edges
    // show typed values (single and aggregated) flowing between steps.
    $flowSteps = collect($plan_data['steps'] ?? [])->sortBy('sequence')->values();
    $targetRoles = $plan_data['target_roles'] ?? [];
    $label = fn ($text) => preg_replace('/[^A-Za-z0-9 _\-.]/', '', (string) $text);
    $hasInputs = ! empty($workflow['input_schema']['properties'] ?? []);
    $roleTitle = fn ($role) => match ((string) $role) {
        'db' => 'Database',
        'web' => 'Web',
        'redis' => 'Redis',
        'lb' => 'Load balancer',
        'app' => 'Application',
        'worker' => 'Worker',
        'bastion', 'runner' => 'Control node',
        default => ucfirst((string) $role),
    };
    $lines = ['flowchart TD'];
    $lines[] = '  start(["Start'.($hasInputs ? ' + inputs' : '').'"]):::start';

    $stepMeta = fn (array $s) => [
        'tag' => ($s['resolution'] ?? 'author') === 'reuse' ? 'reuse' : 'author',
        'role' => $s['target_role'] ?? null,
        'fan_out' => ! empty($s['fan_out']),
        'join_on' => $s['join_on'] ?? [],
        'condition' => ! empty($s['condition']),
    ];

    $byRole = [];
    $noRole = [];
    foreach ($flowSteps as $s) {
        $role = $s['target_role'] ?? null;
        $role ? $byRole[$role][] = $s : $noRole[] = $s;
    }

    // Node label: just the step name, with execution mode as a compact suffix.
    $nodeLine = function (array $s) use ($label, $stepMeta): string {
        $meta = $stepMeta($s);
        $name = $label($s['name'] ?? $s['step_key']);
        $suffix = $meta['fan_out'] ? ' · fan-out' : ($meta['join_on'] !== [] ? ' · join' : '');
        if ($meta['condition']) { $suffix .= ' · conditional'; }

        return '  '.$s['step_key'].'["'.$name.$suffix.'"]:::'.$meta['tag'];
    };

    // Group steps into per-role subgraphs; no-role steps form a Verification
    // group (they run on the control node). Roles are declared in reverse order
    // so Mermaid lays them out left→right (Start top-left, then Database, Web,
    // …) instead of right→left.
    foreach (array_reverse($byRole, true) as $role => $steps) {
        $count = $targetRoles[$role]['count'] ?? '?';
        $lines[] = '  subgraph role_'.$role.' ["'.$roleTitle($role).' ×'.(int) $count.'"]';
        foreach ($steps as $s) {
            $lines[] = $nodeLine($s);
        }
        $lines[] = '  end';
    }
    if ($noRole) {
        $lines[] = '  subgraph verify ["Verification"]';
        foreach ($noRole as $s) {
            $lines[] = $nodeLine($s);
        }
        $lines[] = '  end';
    }
    $lines[] = '  done(["Done"]):::start';

    // Solid edges: entry, step-to-step within each group, exit.
    $first = $flowSteps->first();
    $last = $flowSteps->last();
    $lines[] = '  start --> '.($first['step_key'] ?? 'done');
    foreach (array_merge(array_values($byRole), [$noRole]) as $steps) {
        foreach ($steps as $i => $s) {
            if (isset($steps[$i + 1])) {
                $lines[] = '  '.$s['step_key'].' --> '.$steps[$i + 1]['step_key'];
            }
        }
    }
    if ($last) {
        $lines[] = '  '.$last['step_key'].' --> done';
    } else {
        $lines[] = '  start --> done';
    }

    // Dotted edges show values flowing between steps.
    foreach ($flowSteps as $s) {
        foreach (($s['input_mapping'] ?? []) as $target => $value) {
            if (is_string($value) && preg_match('/^\{\{\s*steps\.([a-z0-9_]+)\.outputs\.([a-z0-9_]+)\s*\}\}$/', $value, $m)) {
                $lines[] = '  '.$m[1].' -. '.$label($m[2]).' .-> '.$s['step_key'];
            } elseif (is_string($value) && preg_match('/^\{\{\s*workflow\.inputs\.([a-z0-9_]+)\s*\}\}$/', $value, $m)) {
                $lines[] = '  start -. '.$label($m[1]).' .-> '.$s['step_key'];
            }
        }
        foreach (($s['aggregate_inputs'] ?? []) as $target => $spec) {
            $source = is_array($spec) ? ($spec['source'] ?? null) : $spec;
            if (is_string($source) && preg_match('/^\{\{\s*steps\.([a-z0-9_]+)\.outputs\[\*\]\.([a-z0-9_]+)\s*\}\}$/', $source, $m)) {
                $lines[] = '  '.$m[1].' -. '.$label($m[2].'[]').' .-> '.$s['step_key'];
            }
        }
    }
    $lines[] = 'classDef reuse fill:#d1e7dd,stroke:#0f5132,color:#0f5132;';
    $lines[] = 'classDef author fill:#cfe2ff,stroke:#084298,color:#084298;';
    $lines[] = 'classDef start fill:#f8f9fa,stroke:#6c757d,color:#343a40;';
    $planFlow = implode("\n", $lines);
@endphp

<div class="d-flex flex-wrap justify-content-between align-items-end gap-3 mb-4">
    <div>
        <div class="eyebrow">AUTOMATION · COMPOSITION PLAN #{{ $plan->id }}</div>
        <h1 class="page-title">{{ $workflow['label'] ?? 'Composition plan' }}</h1>
        <p class="text-secondary mb-0">{{ $plan->goal }}</p>
    </div>
    <div class="d-flex gap-2">
        <a href="{{ route('workflows.compose') }}" class="btn btn-outline-secondary"><i class="bi bi-arrow-left me-1"></i>Compose</a>
        @if($plan->status === 'plan_ready')
            <form method="POST" action="{{ route('workflows.compose.plans.approve', $plan) }}">
                @csrf
                <button class="btn btn-primary"><i class="bi bi-check2-circle me-1"></i>Approve plan</button>
            </form>
        @elseif($plan->status === 'generating')
            <button class="btn btn-primary" disabled><span class="spinner-border spinner-border-sm me-1"></span>Generating…</button>
        @elseif($plan->status === 'approved')
            <form method="POST" action="{{ route('workflows.compose.plans.build', $plan) }}" onsubmit="return confirm('Build this Workflow? Missing Blueprints will be authored and published.');">
                @csrf
                <button class="btn btn-primary"><i class="bi bi-hammer me-1"></i>Build Workflow</button>
            </form>
        @elseif($plan->status === 'executing')
            <button class="btn btn-primary" disabled><span class="spinner-border spinner-border-sm me-1"></span>Building…</button>
        @elseif($plan->status === 'published' && $plan->workflow)
            <a href="{{ route('workflows.show', $plan->workflow) }}" class="btn btn-success"><i class="bi bi-box-arrow-up-right me-1"></i>View Workflow</a>
        @endif
        @if(in_array($plan->status, ['generating', 'plan_ready', 'approved', 'executing', 'awaiting_review']))
            <form method="POST" action="{{ route('workflows.compose.plans.cancel', $plan) }}" onsubmit="return confirm('Cancel this composition plan?');">
                @csrf
                <button class="btn btn-outline-danger"><i class="bi bi-x-circle me-1"></i>Cancel plan</button>
            </form>
        @endif
    </div>
</div>

<div class="row g-3 mb-4">
    <div class="col-md-3 col-6"><div class="card panel-card h-100"><div class="card-body p-3"><div class="text-secondary small">Status</div><span class="badge bg-{{ $statusBadge }}-subtle text-{{ $statusBadge }} fs-6">{{ str_replace('_', ' ', $plan->status) }}</span></div></div></div>
    <div class="col-md-3 col-6"><div class="card panel-card h-100"><div class="card-body p-3"><div class="text-secondary small">Provider</div><div class="fw-semibold">{{ strtoupper($plan->provider) }} · {{ ucfirst($plan->os_family) }}</div>@if($plan->environment)<div class="text-secondary small">{{ str($plan->environment)->headline() }}</div>@endif</div></div></div>
    <div class="col-md-3 col-6"><div class="card panel-card h-100"><div class="card-body p-3"><div class="text-secondary small">Risk</div><div class="fw-semibold text-capitalize">{{ $plan->risk_level }}</div></div></div></div>
    <div class="col-md-3 col-6"><div class="card panel-card h-100"><div class="card-body p-3"><div class="text-secondary small">Generator</div><div class="fw-semibold">{{ str_replace('_', ' ', $plan->generator) }}</div>@if($plan->model)<div class="text-secondary small">{{ $plan->model }}</div>@endif</div></div></div>
</div>

@if($fullPrompt !== '')
<div class="card panel-card mb-4">
    <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
        <div><h2 class="h5 mb-0">Composition prompt</h2><p class="small text-secondary mb-0">The goal as submitted. Reuse it to compose a variant, or copy it for review.</p></div>
        <div class="d-flex gap-2">
            <button type="button" class="btn btn-sm btn-outline-secondary" onclick="copyComposePrompt()"><i class="bi bi-clipboard me-1"></i>Copy</button>
            <a class="btn btn-sm btn-outline-primary" href="{{ route('workflows.compose', ['prompt' => $fullPrompt]) }}"><i class="bi bi-arrow-repeat me-1"></i>Use again</a>
        </div>
    </div>
    <div class="card-body">
        <pre id="compose-prompt" class="bg-light border rounded p-3 mb-0" style="white-space:pre-wrap;word-break:break-word;">{{ $fullPrompt }}</pre>
    </div>
</div>
@endif

@if($plan->status === 'plan_ready')
    <div class="alert alert-warning d-flex align-items-center gap-2">
        <i class="bi bi-hourglass-split"></i>
        <div>This plan is ready for review. Approve it to enable building — reused Blueprints are verified and any missing Blueprints are authored and published before the Workflow is created.</div>
    </div>
@elseif($plan->status === 'generating')
    <div class="card panel-card mb-4">
        <div class="card-body p-4">
            <div class="d-flex align-items-center gap-2 mb-1">
                <span class="spinner-border spinner-border-sm text-primary"></span>
                <strong id="compose-phase">Generating the composition plan…</strong>
            </div>
            <p class="text-secondary small mb-2">The AI is composing your workflow. Larger requests can take a minute or two — its live reasoning appears below.</p>
            <pre id="compose-thinking" class="bg-body-tertiary border rounded p-2 small mb-0" style="max-height:280px;overflow:auto;white-space:pre-wrap;"></pre>
        </div>
    </div>
@elseif($plan->status === 'approved')
    <div class="alert alert-primary d-flex align-items-center gap-2">
        <i class="bi bi-hammer"></i>
        <div>Plan approved. Building will verify reused Blueprints, author any missing ones, and publish the composed Workflow.</div>
    </div>
@elseif($plan->status === 'executing')
    <div class="alert alert-info">
        <div class="d-flex align-items-center gap-2 mb-2">
            <i class="bi bi-gear-wide-connected"></i>
            <div><strong>Building the Workflow…</strong> <span id="build-progress" class="text-secondary">Authoring and publishing Blueprints…</span></div>
        </div>
        <div class="progress" role="progressbar" aria-label="Build progress" style="height:8px">
            <div id="build-progress-bar" class="progress-bar progress-bar-striped progress-bar-animated" style="width: {{ $buildTotal ? (int) round($buildDone / $buildTotal * 100) : 0 }}%"></div>
        </div>
        <div id="build-progress-detail" class="small text-secondary mt-1">
            {{ $buildDone }} of {{ $buildTotal }} Blueprints resolved/published
            @if($buildPaused) · {{ $buildPaused }} awaiting review @endif
            @if($buildFailed) · {{ $buildFailed }} failed @endif
        </div>
    </div>
@elseif($plan->status === 'awaiting_review')
    <div class="alert alert-warning d-flex align-items-center gap-2">
        <i class="bi bi-shield-exclamation"></i>
        <div>The build is paused: one or more high-risk Blueprints were authored and need your review before they are published.</div>
    </div>
@elseif($plan->status === 'published')
    <div class="alert alert-success d-flex align-items-center gap-2">
        <i class="bi bi-check2-circle"></i>
        <div>The Workflow was composed and published.</div>
    </div>
@elseif($plan->status === 'failed')
    <div class="alert alert-danger">
        <div class="fw-semibold">{{ $flowSteps->isEmpty() ? 'The plan could not be generated.' : 'The build could not be completed.' }}</div>
        <div class="mb-2">{{ $plan->error }}</div>
        @if($flowSteps->isNotEmpty())
            <form method="POST" action="{{ route('workflows.compose.plans.build', $plan) }}" onsubmit="return confirm('Retry the build? Already-resolved Blueprints are reused, so it resumes from where it stopped.');">
                @csrf
                <button class="btn btn-sm btn-danger"><i class="bi bi-arrow-clockwise me-1"></i>Retry build</button>
            </form>
        @endif
    </div>
@endif

@php $reviewSteps = $plan->steps->where('status', 'awaiting_review'); @endphp
@if($reviewSteps->isNotEmpty())
<div class="card panel-card mb-4 border-warning">
    <div class="card-body p-4">
        <h2 class="h6 text-uppercase text-warning mb-3"><i class="bi bi-shield-exclamation me-1"></i>Blueprints awaiting review</h2>
        <p class="text-secondary small">These high-risk Blueprints were authored by AI and must be reviewed before they are published and the Workflow is built.</p>
        @foreach($reviewSteps as $rstep)
            <div class="d-flex justify-content-between align-items-center gap-2 py-2 border-bottom">
                <div>
                    <span class="fw-semibold">{{ $rstep->step_json['name'] ?? $rstep->step_key }}</span>
                    @if($rstep->blueprint)<code class="ms-1 small">{{ $rstep->blueprint->name }}</code>@endif
                </div>
                <div class="d-flex gap-2">
                    @if($rstep->blueprint)
                        <a href="{{ route('blueprints.show', $rstep->blueprint) }}" class="btn btn-sm btn-outline-secondary" target="_blank"><i class="bi bi-search me-1"></i>Review</a>
                    @endif
                    <form method="POST" action="{{ route('workflows.compose.plans.steps.review-publish', [$plan, $rstep]) }}" onsubmit="return confirm('Publish this reviewed Blueprint?');">
                        @csrf
                        <button class="btn btn-sm btn-warning"><i class="bi bi-check2 me-1"></i>Approve &amp; publish</button>
                    </form>
                </div>
            </div>
        @endforeach
        <p class="text-secondary small mt-3 mb-0">Once every Blueprint is published, use <strong>Build Workflow</strong> again to finish composing.</p>
    </div>
</div>
@endif

@if($flowSteps->isNotEmpty())
<div class="card panel-card mb-4">
    <div class="card-body p-4">
        <div class="d-flex justify-content-between align-items-center mb-3">
            <h2 class="h6 text-uppercase text-secondary mb-0">Plan flow</h2>
            <div class="small text-secondary">
                <span class="badge bg-success-subtle text-success">reuse</span>
                <span class="badge bg-primary-subtle text-primary">author</span>
                <span class="ms-2">— dotted edges show values passed between steps</span>
            </div>
        </div>
        <div style="overflow-x:auto;">
            <pre class="mermaid" style="text-align:center;">{!! $planFlow !!}</pre>
        </div>
    </div>
</div>
@endif

<div class="row g-4">
    <div class="col-lg-8">
        <div class="card panel-card mb-4">
            <div class="card-body p-4">
                <h2 class="h6 text-uppercase text-secondary mb-3">Execution plan · {{ count($plan->steps) }} steps</h2>
                @foreach($plan->steps as $step)
                    @php $sj = $step->step_json ?? []; @endphp
                    <div class="border rounded p-3 mb-3">
                        <div class="d-flex justify-content-between align-items-start gap-2 mb-2">
                            <div>
                                <span class="badge bg-light text-dark me-1">{{ $step->sequence + 1 }}</span>
                                <span class="fw-semibold">{{ $sj['name'] ?? $step->step_key }}</span>
                                <code class="ms-1 small text-secondary">{{ $step->step_key }}</code>
                            </div>
                            <div class="d-flex gap-1">
                                @if($step->resolution === 'reuse')
                                    <span class="badge bg-success-subtle text-success"><i class="bi bi-recycle me-1"></i>Reuse</span>
                                @else
                                    <span class="badge bg-primary-subtle text-primary"><i class="bi bi-magic me-1"></i>Author</span>
                                @endif
                                @if($sj['approval_required'] ?? false)<span class="badge bg-warning-subtle text-warning">Approval</span>@endif
                                <span class="badge text-bg-{{ $buildStatusBadge($step->status) }} step-build-badge" data-step-key="{{ $step->step_key }}">{{ str($step->status)->replace('_', ' ')->title() }}</span>
                            </div>
                        </div>

                        @if($step->resolution === 'reuse')
                            <div class="small mb-2">
                                <span class="text-secondary">Blueprint:</span>
                                @if($step->blueprintVersion)
                                    {{ $step->blueprintVersion->blueprint->label ?? $step->blueprintVersion->blueprint->name }}
                                    <span class="text-secondary">v{{ $step->blueprintVersion->version }}</span>
                                @else
                                    <span class="text-danger">version #{{ $sj['blueprint']['blueprint_version_id'] ?? '?' }} (not found)</span>
                                @endif
                            </div>
                        @else
                            <div class="small mb-2">
                                <span class="text-secondary">New Blueprint:</span> <code>{{ $sj['blueprint_spec']['name'] ?? '' }}</code>
                                <div class="text-secondary mt-1">{{ \Illuminate\Support\Str::limit($sj['blueprint_spec']['sub_prompt'] ?? '', 200) }}</div>
                                @if(!empty($sj['blueprint_spec']['output_schema_fields']))
                                    <div class="mt-1">Outputs:
                                        @foreach($sj['blueprint_spec']['output_schema_fields'] as $field => $type)
                                            <code class="me-1">{{ $field }}:{{ $type }}</code>
                                        @endforeach
                                    </div>
                                @endif
                            </div>
                        @endif

                        @if(!empty($sj['input_mapping']))
                            <div class="small">
                                <span class="text-secondary">Inputs:</span>
                                <ul class="mb-0">
                                    @foreach($sj['input_mapping'] as $target => $value)
                                        <li><code>{{ $target }}</code> ← {{ is_scalar($value) ? $value : json_encode($value) }}</li>
                                    @endforeach
                                </ul>
                            </div>
                        @endif

                        @if(!empty($sj['condition']))
                            <div class="small mt-2"><span class="text-secondary">Condition:</span>
                                <code>{{ $sj['condition']['source'] }} {{ $sj['condition']['operator'] }} {{ json_encode($sj['condition']['value']) }}</code>
                            </div>
                        @endif

                        @if(!empty($sj['produces']))
                            <div class="small mt-2"><span class="text-secondary">Produces:</span>
                                @foreach($sj['produces'] as $field)<code class="me-1">{{ $field }}</code>@endforeach
                            </div>
                        @endif
                    </div>
                @endforeach
            </div>
        </div>
    </div>

    <div class="col-lg-4">
        <div class="card panel-card mb-4">
            <div class="card-body p-4">
                <h2 class="h6 text-uppercase text-secondary mb-3">Shared data contract</h2>
                <p class="text-secondary small">Typed values that flow between steps.</p>
                @if($dataContract)
                    <div class="d-flex flex-column gap-2">
                        @foreach($dataContract as $field => $type)
                            @php [$srcStep, $srcField] = array_pad(explode('.', $field, 2), 2, ''); @endphp
                            <div class="border rounded p-2">
                                <div class="d-flex justify-content-between align-items-start gap-2">
                                    <code class="small text-break">{{ $srcField }}</code>
                                    <span class="badge bg-light text-dark flex-shrink-0">{{ $type }}</span>
                                </div>
                                <div class="text-secondary text-break" style="font-size:.72rem;">from <code class="text-secondary">{{ $srcStep }}</code></div>
                            </div>
                        @endforeach
                    </div>
                @else
                    <p class="text-secondary small mb-0">No cross-step values.</p>
                @endif
            </div>
        </div>

        <div class="card panel-card">
            <div class="card-body p-4">
                <h2 class="h6 text-uppercase text-secondary mb-3">Workflow inputs</h2>
                @php $props = $workflow['input_schema']['properties'] ?? []; $required = $workflow['input_schema']['required'] ?? []; @endphp
                @if($props)
                    <table class="table table-sm mb-0">
                        <tbody>
                            @foreach($props as $field => $definition)
                                <tr>
                                    <td><code>{{ $field }}</code> @if(in_array($field, $required))<span class="text-danger">*</span>@endif</td>
                                    <td class="text-end"><span class="badge bg-light text-dark">{{ $definition['type'] ?? 'string' }}</span></td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                @else
                    <p class="text-secondary small mb-0">No operator inputs required at run start.</p>
                @endif
                <hr>
                <div class="text-secondary small">Plan checksum</div>
                <code class="small text-break">{{ $plan->plan_checksum }}</code>
            </div>
        </div>
    </div>
</div>
@endsection

@push('styles')
<style>
    /* Bold the per-role column headings (Database ×2, Web ×2, …) in the plan flow diagram. */
    .mermaid svg g.cluster-label p {
        font-weight: 700;
    }
</style>
@endpush

@push('vendor-scripts')
<script type="module">
    import mermaid from 'https://cdn.jsdelivr.net/npm/mermaid@11/dist/mermaid.esm.min.mjs';
    mermaid.initialize({
        startOnLoad: false,
        securityLevel: 'strict',
        theme: 'neutral',
        flowchart: { curve: 'basis', nodeSpacing: 40, rankSpacing: 60, useMaxWidth: false },
    });
    await mermaid.run();
    // Add a hover tooltip carrying each node's full label, so even a long
    // name is always readable in full when you hover over its box.
    document.querySelectorAll('.mermaid svg g.node').forEach((node) => {
        const label = node.querySelector('foreignObject div');
        const full = label ? label.textContent.replace(/\s+/g, ' ').trim() : '';
        if (! full) { return; }
        const title = document.createElementNS('http://www.w3.org/2000/svg', 'title');
        title.textContent = full;
        node.insertBefore(title, node.firstChild);
    });
</script>
@endpush

@push('scripts')
<script>
    function copyComposePrompt() {
        const el = document.getElementById('compose-prompt');
        if (! el) { return; }
        navigator.clipboard.writeText(el.textContent.trim()).catch(() => {
            const range = document.createRange();
            range.selectNodeContents(el);
            const selection = window.getSelection();
            selection.removeAllRanges();
            selection.addRange(range);
            document.execCommand('copy');
            selection.removeAllRanges();
        });
    }
</script>
@endpush

@if(in_array($plan->status, ['generating', 'executing']))
@push('scripts')
<script>
(function () {
    const current = @json($plan->status);
    @if($plan->status === 'generating')
        const url = @json(route('workflows.compose.plans.progress', $plan));
        const phaseEl = document.getElementById('compose-phase');
        const thinkEl = document.getElementById('compose-thinking');
        const poll = () => fetch(url, { headers: { Accept: 'application/json' } })
            .then((r) => r.json())
            .then((d) => {
                if (d.status !== current) { window.location.reload(); return; }
                if (phaseEl && d.phase) { phaseEl.textContent = d.phase; }
                if (thinkEl && d.thinking) {
                    const atBottom = thinkEl.scrollTop + thinkEl.clientHeight >= thinkEl.scrollHeight - 20;
                    thinkEl.textContent = d.thinking;
                    if (atBottom) { thinkEl.scrollTop = thinkEl.scrollHeight; }
                }
            })
            .catch(() => {});
        setInterval(poll, 1200);
    @else
        const url = @json(route('workflows.compose.plans.status', $plan));
        const bar = document.getElementById('build-progress-bar');
        const detail = document.getElementById('build-progress-detail');
        const countEl = document.getElementById('build-progress');
        const colour = (s) => ({ published: 'success', resolved: 'info', authored: 'info', awaiting_review: 'warning', failed: 'danger' }[s] || 'secondary');
        const poll = () => fetch(url, { headers: { Accept: 'application/json' } })
            .then((r) => r.json())
            .then((d) => {
                if (d.status !== current) { window.location.reload(); return; }
                const steps = d.steps || [];
                const total = steps.length;
                const done = steps.filter((s) => ['resolved', 'published', 'skipped'].includes(s.status)).length;
                const paused = steps.filter((s) => s.status === 'awaiting_review').length;
                const failed = steps.filter((s) => s.status === 'failed').length;
                if (bar) { bar.style.width = (total ? Math.round(done / total * 100) : 0) + '%'; }
                if (detail) {
                    let txt = done + ' of ' + total + ' Blueprints resolved/published';
                    if (paused) { txt += ' · ' + paused + ' awaiting review'; }
                    if (failed) { txt += ' · ' + failed + ' failed'; }
                    detail.textContent = txt;
                }
                if (countEl) { countEl.textContent = done + ' of ' + total + ' done'; }
                steps.forEach((s) => {
                    const badge = document.querySelector('.step-build-badge[data-step-key="' + s.step_key + '"]');
                    if (badge) {
                        const label = s.status.replace(/_/g, ' ');
                        badge.textContent = label.charAt(0).toUpperCase() + label.slice(1);
                        badge.className = 'badge text-bg-' + colour(s.status) + ' step-build-badge';
                    }
                });
            })
            .catch(() => {});
        setInterval(poll, 3000);
    @endif
})();
</script>
@endpush
@endif
