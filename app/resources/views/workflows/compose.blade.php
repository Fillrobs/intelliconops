@extends('layouts.app')
@section('title', 'Compose Workflow with AI')
@section('content')

<div class="d-flex flex-wrap justify-content-between align-items-end gap-3 mb-4">
    <div>
        <div class="eyebrow">AUTOMATION</div>
        <h1 class="page-title">Compose with AI</h1>
        <p class="text-secondary mb-0">Describe an operational goal. IntelliconOps drafts a governed composition plan that reuses existing Blueprints and identifies any that must be authored, before it builds and publishes a Workflow.</p>
    </div>
    <a href="{{ route('workflows.index') }}" class="btn btn-outline-secondary"><i class="bi bi-arrow-left me-1"></i>Back to Workflows</a>
</div>

<div class="row g-4">
    <div class="col-lg-8">
        <div class="card panel-card">
            <div class="card-body p-4">
                <div class="d-flex align-items-center gap-2 mb-3">
                    <span class="badge bg-{{ $authoring['connected'] ? 'success' : 'secondary' }}-subtle text-{{ $authoring['connected'] ? 'success' : 'secondary' }}">
                        <i class="bi bi-robot me-1"></i>{{ $authoring['label'] }}
                    </span>
                    @if($authoring['model'])<span class="text-secondary small">{{ $authoring['model'] }}</span>@endif
                </div>

                <form method="POST" action="{{ route('workflows.compose.plan') }}">
                    @csrf
                    <div class="mb-3">
                        <label for="prompt" class="form-label fw-semibold">What would you like to build?</label>
                        <textarea id="prompt" name="prompt" rows="5" maxlength="4000" required
                            class="form-control @error('prompt') is-invalid @enderror"
                            placeholder="e.g. Configure an Ubuntu VM as an Apache web server and publish a Hello World page, verified over HTTP.">{{ old('prompt', $prefillPrompt ?? '') }}</textarea>
                        @error('prompt')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        <div class="form-text">Do not include passwords or private keys. Reference a vault secret by name instead.</div>
                    </div>
                    <div class="row g-3">
                        <div class="col-sm-4">
                            <label for="provider" class="form-label fw-semibold">Provider</label>
                            <select id="provider" name="provider" class="form-select @error('provider') is-invalid @enderror" required>
                                @foreach($providers as $provider)
                                    <option value="{{ $provider }}" @selected(old('provider') === $provider)>{{ strtoupper($provider) }}</option>
                                @endforeach
                            </select>
                            @error('provider')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        </div>
                        <div class="col-sm-4">
                            <label for="os_family" class="form-label fw-semibold">Operating system</label>
                            <select id="os_family" name="os_family" class="form-select @error('os_family') is-invalid @enderror" required>
                                <option value="linux" @selected(old('os_family', 'linux') === 'linux')>Linux</option>
                                <option value="windows" @selected(old('os_family') === 'windows')>Windows</option>
                            </select>
                            @error('os_family')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        </div>
                        <div class="col-sm-4">
                            <label for="environment" class="form-label fw-semibold">Environment</label>
                            <select id="environment" name="environment" class="form-select @error('environment') is-invalid @enderror" required>
                                <option value="">Choose…</option>
                                @foreach($environments as $value => $label)
                                    <option value="{{ $value }}" @selected(old('environment') === $value)>{{ $label }}</option>
                                @endforeach
                            </select>
                            @error('environment')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        </div>
                    </div>
                    <div class="d-flex justify-content-end mt-4">
                        <button type="submit" class="btn btn-primary"><i class="bi bi-magic me-1"></i>Generate plan</button>
                    </div>
                </form>
            </div>
        </div>

        <div class="alert alert-info small mt-3 mb-0">
            <i class="bi bi-info-circle me-1"></i>Generating a plan makes no changes. You review the plan, and building the Workflow (authoring Blueprints and publishing) is a separate, explicitly approved step.
        </div>
    </div>

    <div class="col-lg-4">
        <div class="card panel-card h-100">
            <div class="card-body p-4">
                <h2 class="h6 text-uppercase text-secondary mb-3">Recent plans</h2>
                @forelse($recentPlans as $recent)
                    @php
                        $badge = match ($recent->status) {
                            'published' => 'success',
                            'failed' => 'danger',
                            'cancelled' => 'secondary',
                            'plan_ready', 'approved' => 'primary',
                            default => 'secondary',
                        };
                    @endphp
                    <div class="d-flex justify-content-between align-items-start gap-2 py-2 border-bottom">
                        <div class="min-w-0">
                            @if(in_array($recent->status, ['generating', 'plan_ready', 'approved', 'awaiting_review', 'executing', 'published']))
                                <a href="{{ route('workflows.compose.plans.show', $recent) }}" class="fw-semibold text-truncate d-block">{{ \Illuminate\Support\Str::limit($recent->goal, 48) }}</a>
                            @else
                                <span class="fw-semibold text-truncate d-block">{{ \Illuminate\Support\Str::limit($recent->goal, 48) }}</span>
                            @endif
                            <span class="text-secondary small">{{ strtoupper($recent->provider) }} · {{ $recent->created_at->diffForHumans() }}</span>
                        </div>
                        <span class="badge bg-{{ $badge }}-subtle text-{{ $badge }}">{{ str_replace('_', ' ', $recent->status) }}</span>
                    </div>
                @empty
                    <p class="text-secondary small mb-0">No composition plans yet.</p>
                @endforelse
            </div>
        </div>
    </div>
</div>
@endsection
