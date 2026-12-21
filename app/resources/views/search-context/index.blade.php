@extends('layouts.app')
@section('title', 'Search Context')
@section('content')
<div class="d-flex flex-wrap justify-content-between align-items-end gap-3 mb-4">
    <div>
        <div class="eyebrow">LOCAL ADMINISTRATION</div>
        <h1 class="page-title">Search Context</h1>
        <p class="text-secondary mb-0">Choose the retrieval mode for your current local browser session.</p>
    </div>
</div>

@if(session('success'))
<div class="alert alert-success">{{ session('success') }}</div>
@endif

<div class="alert alert-warning">
    <strong>Local-only control.</strong> This selection is stored in your browser session. It does not edit environment files, affect other users, or change production.
</div>

@if(! $queryServiceEnabled)
<div class="alert alert-danger">
    The Phase 3 query service is disabled in local configuration. The mode selector cannot affect retrieval until it is enabled.
</div>
@endif

<div class="card panel-card mb-4">
    <div class="card-header"><h2 class="h5 mb-0">Current configuration</h2></div>
    <div class="card-body">
        <dl class="row mb-0">
            <dt class="col-sm-4">Effective mode</dt>
            <dd class="col-sm-8">{{ ucfirst($currentMode) }}{{ $hasOverride ? ' (session override)' : ' (local configuration default)' }}</dd>
            <dt class="col-sm-4">Configured default</dt>
            <dd class="col-sm-8">{{ ucfirst($configuredMode) }}</dd>
            <dt class="col-sm-4">Embedding generation</dt>
            <dd class="col-sm-8">
                @if($hybridReadiness['generation'])
                    <code>{{ $hybridReadiness['generation']['id'] }}</code>
                    · {{ $hybridReadiness['generation']['driver'] }} / {{ $hybridReadiness['generation']['model'] }}
                @else
                    Unavailable or invalid
                @endif
            </dd>
        </dl>
    </div>
</div>

<div class="card panel-card">
    <div class="card-header"><h2 class="h5 mb-0">Local retrieval switch</h2></div>
    <div class="card-body">
        @error('mode')
        <div class="alert alert-danger">{{ $message }}</div>
        @enderror

        <form method="post" action="{{ route('search-context.update') }}">
            @csrf
            <fieldset>
                <legend class="visually-hidden">Select a retrieval mode</legend>
                <div class="form-check border rounded p-3 ps-5 mb-3">
                    <input class="form-check-input" type="radio" name="mode" id="search_context_configured" value="configured"
                        @checked(old('mode', $hasOverride ? $currentMode : 'configured') === 'configured')>
                    <label class="form-check-label" for="search_context_configured">
                        <strong>Use local configuration</strong>
                        <span class="d-block small text-secondary">Clear this session override and return to the configured {{ strtolower($configuredMode) }} default.</span>
                    </label>
                </div>
                <div class="form-check border rounded p-3 ps-5 mb-3">
                    <input class="form-check-input" type="radio" name="mode" id="search_context_lexical" value="lexical"
                        @checked(old('mode', $hasOverride ? $currentMode : 'configured') === 'lexical')
                        @disabled(! $queryServiceEnabled)>
                    <label class="form-check-label" for="search_context_lexical">
                        <strong>Lexical only</strong>
                        <span class="d-block small text-secondary">Use approved text matches only; semantic vector retrieval is not called.</span>
                    </label>
                </div>
                <div class="form-check border rounded p-3 ps-5 mb-3">
                    <input class="form-check-input" type="radio" name="mode" id="search_context_hybrid" value="hybrid"
                        @checked(old('mode', $hasOverride ? $currentMode : 'configured') === 'hybrid')
                        @disabled(! $queryServiceEnabled || ! $hybridReadiness['ready'])>
                    <label class="form-check-label" for="search_context_hybrid">
                        <strong>Hybrid retrieval</strong>
                        <span class="d-block small text-secondary">Fuse lexical results with semantic results from the active embedding generation and vector store.</span>
                    </label>
                </div>
                @unless($hybridReadiness['ready'])
                <div class="alert alert-warning">
                    <strong>Hybrid is unavailable in this configuration:</strong>
                    <ul class="mb-0 mt-2">
                        @foreach($hybridReadiness['blockers'] as $blocker)
                        <li>{{ $blocker }}</li>
                        @endforeach
                    </ul>
                </div>
                @endunless
                <button class="btn btn-primary" type="submit">Apply for this session</button>
            </fieldset>
        </form>

        <p class="small text-secondary mt-3 mb-0">
            Verify the actual outcome in the retrieval receipt: it records the effective mode and any semantic fallback reason.
            Reset to the configured default when the comparison is complete.
        </p>
    </div>
</div>
@endsection
