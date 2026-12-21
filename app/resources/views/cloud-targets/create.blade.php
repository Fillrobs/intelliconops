@extends('layouts.app')
@section('title', $target ? 'Edit Infrastructure Target' : 'Add Infrastructure Target')
@section('content')

<div class="d-flex align-items-center gap-3 mb-4">
    <a href="{{ $target ? route('cloud-targets.show', $target) : route('cloud-targets.index') }}" class="btn btn-outline-secondary btn-sm">
        <i class="bi bi-arrow-left me-1"></i>{{ $target ? $target->name : 'Infrastructure Targets' }}
    </a>
    <div>
        <div class="eyebrow">ADMINISTRATION · INFRASTRUCTURE</div>
        <h1 class="page-title mb-0">{{ $target ? 'Edit Infrastructure Target' : 'Add Infrastructure Target' }}</h1>
    </div>
</div>

@if($errors->any())
    <div class="alert alert-danger">
        <ul class="mb-0">
            @foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach
        </ul>
    </div>
@endif

<form method="POST" action="{{ $target ? route('cloud-targets.update', $target) : route('cloud-targets.store') }}">
    @csrf
    @if($target)@method('PUT')@endif

    <div class="row g-4">
        <div class="col-lg-8">

            {{-- Provider type ──────────────────────────────────────────────────────── --}}
            @unless($target)
            <div class="card panel-card mb-4">
                <div class="card-header"><h2 class="h5 mb-0">Provider type</h2></div>
                <div class="card-body p-4">
                    @foreach($providerTypes->groupBy('category') as $category => $types)
                    <h3 class="h6 text-uppercase text-secondary mb-3">
                        {{ match($category) { 'public_cloud' => 'Public Cloud', 'virtualisation' => 'Virtualisation', 'private_cloud' => 'Private Cloud', default => ucfirst($category) } }}
                    </h3>
                    <div class="row g-2 mb-4">
                        @foreach($types as $type)
                        <div class="col-md-6 col-lg-4">
                            <label class="border rounded p-3 d-flex align-items-center gap-2 h-100 cursor-pointer {{ !$type->isAvailable() ? 'opacity-50' : '' }}" style="cursor:{{ $type->isAvailable() ? 'pointer' : 'default' }}">
                                <input type="radio" name="provider_type_id" value="{{ $type->id }}"
                                    {{ old('provider_type_id', $selectedType?->id) == $type->id ? 'checked' : '' }}
                                    {{ !$type->isAvailable() ? 'disabled' : '' }}
                                    class="form-check-input flex-shrink-0 mt-0">
                                <i class="{{ $type->icon ?? 'bi-cloud' }} text-secondary fs-5 flex-shrink-0"></i>
                                <div>
                                    <div class="fw-semibold small">{{ $type->name }}</div>
                                    <span class="badge bg-{{ $type->statusBadge() }}-subtle text-{{ $type->statusBadge() }}" style="font-size:.65rem">{{ ucfirst($type->status) }}</span>
                                </div>
                            </label>
                        </div>
                        @endforeach
                    </div>
                    @endforeach
                </div>
            </div>
            @else
            <input type="hidden" name="provider_type_id" value="{{ $target->provider_type_id }}">
            @endunless

            {{-- General ────────────────────────────────────────────────────────────── --}}
            <div class="card panel-card mb-4">
                <div class="card-header"><h2 class="h5 mb-0">General</h2></div>
                <div class="card-body p-4">
                    <div class="mb-3">
                        <label class="form-label fw-semibold" for="name">Name <span class="text-danger">*</span></label>
                        <input type="text" name="name" id="name" class="form-control @error('name') is-invalid @enderror"
                            value="{{ old('name', $target?->name) }}" placeholder="e.g. Local Hyper-V" required>
                        @error('name')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                    <div class="mb-3">
                        <label class="form-label fw-semibold" for="description">Description</label>
                        <input type="text" name="description" id="description" class="form-control @error('description') is-invalid @enderror"
                            value="{{ old('description', $target?->description) }}" placeholder="Optional friendly description">
                        @error('description')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                    <div class="row g-3">
                        <div class="col-md-6">
                            <label class="form-label fw-semibold" for="environment">Environment</label>
                            <select name="environment" id="environment" class="form-select">
                                <option value="">— None —</option>
                                @foreach(['production','staging','development','lab','test'] as $env)
                                <option value="{{ $env }}" {{ old('environment', $target?->environment) === $env ? 'selected' : '' }}>
                                    {{ ucfirst($env) }}
                                </option>
                                @endforeach
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label fw-semibold" for="region">Region / Location</label>
                            <input type="text" name="region" id="region" class="form-control"
                                value="{{ old('region', $target?->region) }}" placeholder="e.g. Development Workstation">
                        </div>
                    </div>
                </div>
            </div>

            {{-- Connection ─────────────────────────────────────────────────────────── --}}
            <div class="card panel-card mb-4">
                <div class="card-header"><h2 class="h5 mb-0">Connection</h2></div>
                <div class="card-body p-4">
                    <div class="mb-3">
                        <label class="form-label fw-semibold" for="endpoint">Endpoint URL</label>
                        <input type="url" name="endpoint" id="endpoint" class="form-control @error('endpoint') is-invalid @enderror"
                            value="{{ old('endpoint', $target?->endpoint) }}"
                            placeholder="e.g. https://host.docker.internal:9443">
                        <div class="form-text">For Hyper-V: the agent HTTPS URL. Leave blank for SDK-based providers.</div>
                        @error('endpoint')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                    <div class="mb-3">
                        <label class="form-label fw-semibold" for="configuration[bearer_token]">Bearer token / API key</label>
                        <input type="password" name="configuration[bearer_token]" id="configuration[bearer_token]"
                            class="form-control" autocomplete="off"
                            placeholder="{{ $target ? '(leave blank to keep existing)' : 'Agent API key' }}">
                        <div class="form-text">Stored encrypted in the configuration field. Leave blank when editing to keep the existing token.</div>
                    </div>
                    <div class="form-check form-switch mt-3">
                        <input type="hidden" name="configuration[verify_tls]" value="0">
                        <input class="form-check-input" type="checkbox" name="configuration[verify_tls]" id="verify_tls"
                            value="1" {{ old('configuration.verify_tls', $target?->configuration['verify_tls'] ?? true) ? 'checked' : '' }}>
                        <label class="form-check-label" for="verify_tls">Verify TLS certificate</label>
                        <div class="form-text">Disable for self-signed certificates in local development.</div>
                    </div>
                </div>
            </div>

        </div>

        <div class="col-lg-4">
            <div class="card panel-card mb-4">
                <div class="card-body p-4">
                    <div class="form-check form-switch mb-3">
                        <input class="form-check-input" type="checkbox" name="enabled" id="enabled"
                            value="1" {{ old('enabled', $target ? $target->enabled : true) ? 'checked' : '' }}>
                        <label class="form-check-label fw-semibold" for="enabled">Enabled</label>
                    </div>
                    <div class="d-grid gap-2">
                        <button type="submit" class="btn btn-primary">
                            <i class="bi bi-check2-circle me-1"></i>{{ $target ? 'Save changes' : 'Add target' }}
                        </button>
                        <a href="{{ $target ? route('cloud-targets.show', $target) : route('cloud-targets.index') }}" class="btn btn-outline-secondary">Cancel</a>
                    </div>
                    @if($target && $selectedType)
                    <hr>
                    <div class="text-secondary small">
                        <div class="fw-semibold mb-1">{{ $selectedType->name }}</div>
                        <span class="badge bg-{{ $selectedType->statusBadge() }}-subtle text-{{ $selectedType->statusBadge() }}">{{ ucfirst($selectedType->status) }}</span>
                        <div class="mt-2">{{ $selectedType->categoryLabel() }}</div>
                    </div>
                    @endif
                </div>
            </div>
        </div>
    </div>
</form>
@endsection
