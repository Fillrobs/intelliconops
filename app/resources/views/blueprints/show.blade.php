@extends('layouts.app')
@section('title', $blueprint->label)
@section('content')
<div class="mb-4">
    <a href="{{ route('blueprints.index') }}" class="small text-decoration-none"><i class="bi bi-arrow-left"></i> Blueprints</a>
    <div class="d-flex justify-content-between align-items-start gap-3 mt-2">
        <div>
            <h1 class="page-title"><i class="bi {{ $blueprint->icon ?? 'bi-box' }} text-primary me-2"></i>{{ $blueprint->label }}</h1>
            <div class="d-flex gap-2 align-items-center">
                <span class="badge bg-{{ $blueprint->status_badge }}">{{ ucfirst($blueprint->status) }}</span>
                <span class="badge bg-info">{{ strtoupper($blueprint->provider) }}</span>
                <span class="text-secondary small">v{{ $blueprint->version }}</span>
            </div>
        </div>
        <div class="d-flex gap-2">
            <a href="{{ route('blueprints.studio', $blueprint) }}" class="btn btn-outline-primary">
                <i class="bi bi-pencil-square me-1"></i> {{ $blueprint->status === 'draft' ? 'Continue in Blueprint Studio' : 'Blueprint Studio' }}
            </a>
            @if($blueprint->status === 'published' && $eligibleCatalogueGroups->isNotEmpty())
            <a href="{{ route('virtual-machines.create.by-provider', ['provider' => strtolower($blueprint->provider), 'blueprint' => $blueprint->name, 'group' => $eligibleCatalogueGroups->first()->id]) }}" class="btn btn-primary">
                <i class="bi bi-plus-lg me-1"></i> Request from blueprint
            </a>
            @elseif($blueprint->status === 'published' && ! $blueprint->isRequestable())
            <a href="{{ route('blueprints.adoption.index') }}" class="btn btn-outline-warning"><i class="bi bi-clipboard-check me-1"></i>Independent approval required</a>
            @elseif($blueprint->status === 'published')
            <a href="{{ auth()->user()->hasPermission('blueprints.publish') ? route('catalogue.admin') : route('catalogue.index') }}" class="btn btn-outline-secondary"><i class="bi bi-lock me-1"></i>Not assigned to your groups</a>
            @else
            <button type="button" class="btn btn-outline-secondary" disabled title="Validate and publish this blueprint first">
                <i class="bi bi-lock me-1"></i> Publish before requesting
            </button>
            @endif
        </div>
    </div>
</div>

<div class="row g-3">
    {{-- Description --}}
    <div class="col-lg-6">
        <div class="card panel-card h-100">
            <div class="card-header"><h2 class="h5 mb-0">Description</h2></div>
            <div class="card-body">
                <div class="text-secondary">{!! nl2br(e($blueprint->description)) !!}</div>
            </div>
        </div>
    </div>

    {{-- Output contract --}}
    <div class="col-lg-6">
        <div class="card panel-card h-100">
            <div class="card-header d-flex justify-content-between align-items-center">
                <h2 class="h5 mb-0">Output contract</h2>
                <span class="small text-secondary">Stable, non-secret values</span>
            </div>
            <div class="card-body p-0">
                <pre class="bg-light p-3 mb-0" style="max-height:400px;overflow:auto;font-size:0.8rem;"><code>{{ $outputSchemaJson }}</code></pre>
            </div>
        </div>
    </div>

    {{-- Executable workflow --}}
    <div class="col-12">
        <div class="card panel-card">
            <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
                <div>
                    <h2 class="h5 mb-0">Executable workflow</h2>
                    <p class="small text-secondary mb-0">Versioned provisioning and automation steps. OpenTofu workflows pause for saved-plan approval before creating infrastructure.</p>
                </div>
                @if($blueprint->workflow_definition)
                <span class="badge bg-primary">{{ count($blueprint->workflow_definition['steps'] ?? []) }} steps</span>
                @else
                <span class="badge bg-secondary">No workflow</span>
                @endif
            </div>
            <div class="card-body">
                @include('blueprints._iac-projection', ['projection' => $openTofuProjection])
                <hr>
                @if($blueprint->workflow_definition)
                <div class="row g-2 mb-3">
                    @foreach($blueprint->workflow_definition['steps'] ?? [] as $index => $step)
                    <div class="col-lg-6">
                        <div class="border rounded p-3 h-100 d-flex gap-3">
                            <span class="badge bg-light text-dark align-self-start">{{ $index + 1 }}</span>
                            <div class="min-w-0">
                                <div class="fw-semibold">{{ $step['name'] }}</div>
                                <div class="small text-secondary">
                                    <code>{{ $step['type'] }}</code> · {{ $step['timeout_seconds'] ?? 600 }}s · {{ ($step['retries'] ?? 0) + 1 }} attempt(s)
                                </div>
                                <div class="small text-secondary">Failure: {{ $step['on_failure'] ?? 'fail' }}</div>
                            </div>
                        </div>
                    </div>
                    @endforeach
                </div>
                @else
                <p class="text-secondary">This blueprint stops after infrastructure provisioning.</p>
                @endif

                @if($canManage && $blueprint->status !== 'draft')
                <div class="border-top pt-3">
                    <p class="small text-secondary">Published workflow content is immutable. Start a new semantic version to edit it.</p>
                    <form method="post" action="{{ route('blueprints.draft', $blueprint) }}" class="d-flex flex-wrap gap-2 align-items-end">
                        @csrf
                        <input type="hidden" name="expected_version" value="{{ $blueprint->version }}">
                        <div class="form-check align-self-center">
                            <input class="form-check-input" id="confirm-version-{{ $blueprint->id }}" type="checkbox" name="confirm_version_migration" value="1" required>
                            <label class="form-check-label small" for="confirm-version-{{ $blueprint->id }}">Confirm migration to v{{ $blueprint->nextMigrationVersion() }}</label>
                        </div>
                        <button class="btn btn-outline-primary btn-sm">Create editable draft v{{ $blueprint->nextMigrationVersion() }}</button>
                    </form>
                </div>
                @endif

                @if($canManage && $blueprint->status === 'draft')
                <div class="border-top pt-3 mt-3">
                    <div class="alert alert-warning small"><strong>Generated automation is untrusted draft content.</strong> Continue in Blueprint Studio to review the complete source, request an unsaved AI revision, save it and run publication validation.</div>
                    <a href="{{ route('blueprints.studio', $blueprint) }}" class="btn btn-primary"><i class="bi bi-code-square me-1"></i>Continue in Blueprint Studio</a>
                </div>
                @endif
            </div>
        </div>
    </div>

    @if($canInspectAiRequests)
    {{-- AI request provenance --}}
    <div class="col-12">
        @include('blueprints._ai-generation-provenance')
    </div>
    @endif

    {{-- Metadata --}}
    <div class="col-lg-6">
        <div class="card panel-card h-100">
            <div class="card-header d-flex justify-content-between align-items-center">
                <h2 class="h5 mb-0">Details</h2>
                @if($canManage)
                <div class="d-flex gap-1">
                    @if($blueprint->status === 'draft' && !$blueprint->hasPendingReview())
                    <button type="button" class="btn btn-outline-primary btn-sm" data-bs-toggle="collapse" data-bs-target="#editBlueprint">
                        <i class="bi bi-pencil me-1"></i> Edit
                    </button>
                    @endif
                    @if($blueprint->status === 'draft')
                    <a href="{{ route('blueprints.studio', $blueprint) }}" class="btn btn-primary btn-sm">Review in Studio</a>
                    @endif
                    @if($blueprint->status === 'published')
                    <form method="post" action="{{ route('blueprints.deprecate', $blueprint) }}" class="d-inline" onsubmit="return confirm('Deprecate this blueprint? It will remain requestable but show a warning.')">
                        @csrf
                        <button type="submit" class="btn btn-outline-warning btn-sm">Deprecate</button>
                    </form>
                    @endif
                    @if($blueprint->status === 'deprecated')
                    <form method="post" action="{{ route('blueprints.publish', $blueprint) }}" class="d-inline">
                        @csrf
                        <button type="submit" class="btn btn-success btn-sm" data-processing-label="Re-publishing…">Re-publish</button>
                    </form>
                    <form method="post" action="{{ route('blueprints.retire', $blueprint) }}" class="d-inline" onsubmit="return confirm('Retire this blueprint? It will no longer be requestable.')">
                        @csrf
                        <button type="submit" class="btn btn-outline-danger btn-sm">Retire</button>
                    </form>
                    @endif
                    @if($blueprint->status === 'retired')
                    <form method="post" action="{{ route('blueprints.deprecate', $blueprint) }}" class="d-inline">
                        @csrf
                        <button type="submit" class="btn btn-outline-warning btn-sm">Restore to deprecated</button>
                    </form>
                    @endif
                </div>
                @endif
            </div>
            <div class="card-body p-0">
                <table class="table table-sm mb-0">
                    <tr><td class="ps-3">Name</td><td class="text-end pe-3"><code>{{ $blueprint->name }}</code></td></tr>
                    <tr><td class="ps-3">Category</td><td class="text-end pe-3">{{ $blueprint->category }}</td></tr>
                    <tr><td class="ps-3">Provider</td><td class="text-end pe-3 text-capitalize">{{ $blueprint->provider }}</td></tr>
                    <tr><td class="ps-3">Version</td><td class="text-end pe-3"><code>v{{ $blueprint->version }}</code></td></tr>
                    <tr><td class="ps-3">Requires approval</td><td class="text-end pe-3">{{ $blueprint->requires_approval ? 'Yes' : 'No' }}</td></tr>
                    <tr><td class="ps-3">Day-2 actions</td><td class="text-end pe-3">
                        @forelse($blueprint->day2_actions ?? [] as $action)
                            <span class="badge bg-light text-dark">{{ $action }}</span>
                        @empty
                            <span class="text-secondary">None</span>
                        @endforelse
                    </td></tr>
                </table>
            </div>
        </div>
    </div>

    {{-- Edit form (admin only, collapsible) --}}
    @if($canManage && in_array($blueprint->status, ['draft', 'published']))
    <div class="collapse {{ $errors->any() ? 'show' : '' }} mb-3" id="editBlueprint">
        <div class="card panel-card border-primary">
            <div class="card-header bg-primary text-white"><h2 class="h5 mb-0"><i class="bi bi-pencil-square me-2"></i>Edit blueprint</h2></div>
            <div class="card-body p-4">
                <form method="post" action="{{ route('blueprints.update', $blueprint) }}">
                    @csrf @method('PUT')
                    <div class="row g-3">
                        <div class="col-md-6">
                            <label class="form-label">Label</label>
                            <input name="label" class="form-control" value="{{ old('label', $blueprint->label) }}" required>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label">Icon <span class="text-secondary small">(Bootstrap)</span></label>
                            <input name="icon" class="form-control" value="{{ old('icon', $blueprint->icon) }}" placeholder="bi-server">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label">Approval</label>
                            <select name="requires_approval" class="form-select">
                                <option value="0" @selected(!$blueprint->requires_approval)>Not required</option>
                                <option value="1" @selected($blueprint->requires_approval)>Required</option>
                            </select>
                        </div>
                        <div class="col-12">
                            <label class="form-label">Description <span class="text-secondary small">(Markdown)</span></label>
                            <textarea name="description" class="form-control" rows="3">{{ old('description', $blueprint->description) }}</textarea>
                        </div>
                        <div class="col-12">
                            <label class="form-label">Default values <span class="text-secondary small">(JSON — keys must match schema property names)</span></label>
                            <textarea name="defaults" class="form-control font-monospace small" rows="8" placeholder='{"size": "Standard_D2s_v5", "os_disk_gb": 64}'>{{ old('defaults', json_encode($blueprint->defaults, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)) }}</textarea>
                            <div class="form-text">These values pre-fill the request form. Changing them here also updates the corresponding <code>default</code> in the JSON Schema.</div>
                        </div>
                        <div class="col-12">
                            <button type="submit" class="btn btn-primary" data-processing-label="Saving…">
                                <i class="bi bi-check-lg me-1"></i> Save changes
                            </button>
                        </div>
                    </div>
                </form>
            </div>
        </div>
    </div>
    @endif

    {{-- Input parameters --}}
    <div class="col-lg-6">
        <div class="card panel-card h-100">
            <div class="card-header"><h2 class="h5 mb-0">Input parameters</h2></div>
            <div class="card-body p-0">
                <table class="table table-sm mb-0">
                    <thead><tr><th class="ps-3">Field</th><th class="pe-3 text-end">Type</th><th class="pe-3 text-end">Required</th><th class="pe-3 text-end">Default</th></tr></thead>
                    <tbody>
                    @foreach($blueprint->inputSchema()['properties'] ?? [] as $key => $prop)
                    <tr>
                        <td class="ps-3">
                            <span class="fw-semibold">{{ $prop['title'] ?? $key }}</span>
                            @if($prop['description'] ?? false)
                            <div class="small text-secondary">{{ $prop['description'] }}</div>
                            @endif
                        </td>
                        <td class="text-end pe-3"><code>{{ $prop['type'] ?? 'string' }}</code></td>
                        <td class="text-end pe-3">{{ in_array($key, $blueprint->requiredFields()) ? '✓' : '' }}</td>
                        <td class="text-end pe-3"><code>{{ is_scalar($blueprint->defaultInputs()[$key] ?? null) ? var_export($blueprint->defaultInputs()[$key], true) : '—' }}</code></td>
                    </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    {{-- JSON Schema --}}
    <div class="col-lg-6">
        <div class="card panel-card h-100">
            <div class="card-header d-flex justify-content-between align-items-center">
                <h2 class="h5 mb-0">JSON Schema</h2>
                <span class="small text-secondary">Blueprint v1</span>
            </div>
            <div class="card-body p-0">
                <pre class="bg-light p-3 mb-0" style="max-height:400px;overflow:auto;font-size:0.8rem;"><code>{{ $schemaJson }}</code></pre>
            </div>
        </div>
    </div>

    {{-- Version history --}}
    @if($blueprint->versions->isNotEmpty())
    <div class="col-12">
        <div class="card panel-card">
            <div class="card-header"><h2 class="h5 mb-0">Version history</h2></div>
            <div class="card-body p-0">
                <table class="table table-sm mb-0">
                    <thead><tr><th class="ps-3">Version</th><th class="text-end">Status</th><th class="text-end">Published</th><th class="text-end">By</th><th class="text-end pe-3">Changelog</th></tr></thead>
                    <tbody>
                    @foreach($blueprint->versions as $v)
                    <tr>
                        <td class="ps-3">
                            <code>v{{ $v->version }}</code>
                            @if($v->is_current)<span class="badge bg-primary ms-1">current</span>@endif
                        </td>
                        <td class="text-end"><span class="badge bg-{{ $v->status_badge }}">{{ ucfirst($v->status) }}</span>
                            @if($v->approvedReview?->status === 'revoked')<span class="badge bg-danger">Approval revoked</span>@elseif($v->approvedReview?->status === 'approved')<span class="badge bg-success">Independently approved</span>@elseif($v->status === 'published')<span class="badge bg-secondary">Unreviewed</span>@endif
                        </td>
                        <td class="text-end small text-secondary">{{ $v->published_at?->format('Y-m-d H:i') ?? '—' }}</td>
                        <td class="text-end">{{ $v->creator?->name ?? '—' }}</td>
                        <td class="text-end pe-3 small text-secondary">{{ $v->change_log ?: '—' }}</td>
                    </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    </div>
    @endif
</div>
@endsection
@push('scripts')
@include('blueprints._module-source-script')
@endpush
