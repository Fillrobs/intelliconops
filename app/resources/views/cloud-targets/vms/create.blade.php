@extends('layouts.app')
@section('title', 'Create VM — '.$target->name)
@section('content')

<div class="d-flex align-items-center gap-3 mb-4">
    <a href="{{ route('cloud-targets.show', $target) }}" class="btn btn-outline-secondary btn-sm">
        <i class="bi bi-arrow-left me-1"></i>{{ $target->name }}
    </a>
    <div>
        <div class="eyebrow">ADMINISTRATION · INFRASTRUCTURE · TARGET</div>
        <h1 class="page-title mb-0">Create Virtual Machine</h1>
        <p class="text-secondary mb-0">Provision a VM on {{ $target->providerType->name }}.</p>
    </div>
</div>

@if($errors->any())
    <div class="alert alert-danger">
        <ul class="mb-0">
            @foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach
        </ul>
    </div>
@endif

<form method="POST" action="{{ route('cloud-targets.vms.store', $target) }}">
    @csrf

    <div class="row g-4">
        <div class="col-lg-8">
            <div class="card panel-card mb-4">
                <div class="card-header"><h2 class="h5 mb-0">Virtual machine</h2></div>
                <div class="card-body p-4">
                    <div class="mb-3">
                        <label class="form-label fw-semibold" for="name">Name <span class="text-danger">*</span></label>
                        <input type="text" name="name" id="name" class="form-control @error('name') is-invalid @enderror"
                            value="{{ old('name') }}" placeholder="e.g. web-test-01" required>
                        @error('name')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>

                    <div class="row g-3">
                        <div class="col-md-4">
                            <label class="form-label fw-semibold" for="generation">Generation</label>
                            <select name="generation" id="generation" class="form-select">
                                <option value="2" {{ old('generation', 2) == 2 ? 'selected' : '' }}>Generation 2</option>
                                <option value="1" {{ old('generation') == 1 ? 'selected' : '' }}>Generation 1</option>
                            </select>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label fw-semibold" for="cpu_count">CPU count</label>
                            <input type="number" name="cpu_count" id="cpu_count" class="form-control" min="1" max="64"
                                value="{{ old('cpu_count', 2) }}" required>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label fw-semibold" for="memory_mb">Memory (MB)</label>
                            <input type="number" name="memory_mb" id="memory_mb" class="form-control" min="256" step="128"
                                value="{{ old('memory_mb', 2048) }}" required>
                        </div>
                    </div>

                    <div class="row g-3 mt-1">
                        <div class="col-md-6">
                            <label class="form-label fw-semibold" for="disk_size_gb">Disk size (GB)</label>
                            <input type="number" name="disk_size_gb" id="disk_size_gb" class="form-control" min="5"
                                value="{{ old('disk_size_gb', 30) }}" required>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label fw-semibold" for="switch_name">Network switch <span class="text-danger">*</span></label>
                            <select name="switch_name" id="switch_name" class="form-select" required>
                                @forelse($switches as $switch)
                                <option value="{{ $switch['name'] }}" {{ old('switch_name') === $switch['name'] ? 'selected' : '' }}>
                                    {{ $switch['name'] }} ({{ $switch['type'] }})
                                </option>
                                @empty
                                <option value="Default Switch">Default Switch</option>
                                @endforelse
                            </select>
                        </div>
                    </div>

                    <div class="mt-3">
                        <label class="form-label fw-semibold" for="iso_id">Boot image (ISO)</label>
                        <select name="iso_id" id="iso_id" class="form-select">
                            <option value="">— None (blank disk) —</option>
                            @foreach($images as $image)
                            <option value="{{ $image['id'] }}" {{ old('iso_id') === $image['id'] ? 'selected' : '' }}>
                                {{ $image['name'] }}
                            </option>
                            @endforeach
                        </select>
                        <div class="form-text">Only ISOs from the agent's approved directories are listed.</div>
                    </div>

                    <div class="form-check form-switch mt-4">
                        <input class="form-check-input" type="checkbox" name="start_after_create" id="start_after_create"
                            value="1" {{ old('start_after_create') ? 'checked' : '' }}>
                        <label class="form-check-label fw-semibold" for="start_after_create">Start VM after creation</label>
                    </div>
                </div>
            </div>
        </div>

        <div class="col-lg-4">
            <div class="card panel-card">
                <div class="card-body p-4">
                    <div class="text-secondary small mb-3">
                        <div class="fw-semibold mb-1">Target</div>
                        {{ $target->name }}
                        <div class="mt-1">{{ $target->providerType->name }} · {{ $target->providerType->categoryLabel() }}</div>
                    </div>
                    <div class="d-grid gap-2">
                        <button type="submit" class="btn btn-primary"><i class="bi bi-plus-circle me-1"></i>Create VM</button>
                        <a href="{{ route('cloud-targets.show', $target) }}" class="btn btn-outline-secondary">Cancel</a>
                    </div>
                </div>
            </div>
        </div>
    </div>
</form>
@endsection
