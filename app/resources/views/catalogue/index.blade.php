@extends('layouts.app')
@section('title', 'Service catalogue')
@section('content')
<div class="d-flex flex-wrap justify-content-between align-items-end gap-3 mb-4">
    <div><div class="eyebrow">SERVICE CATALOGUE</div><h1 class="page-title">Published Blueprints</h1><p class="text-secondary mb-0">Approved services available to you through your VM group role.</p></div>
    @if(auth()->user()->hasPermission('blueprints.publish'))<a href="{{ route('catalogue.admin') }}" class="btn btn-outline-primary"><i class="bi bi-gear me-1"></i>Catalogue Admin</a>@endif
</div>

@forelse($blueprints as $category => $items)
<h2 class="h5 mb-3">{{ $category }}</h2>
<div class="row g-3 mb-4">
    @foreach($items as $blueprint)
    @php($metadata = $blueprint->catalogueVersion?->source_bundle['metadata'] ?? [])
    <div class="col-md-6 col-xl-4"><div class="card panel-card h-100">
        <div class="card-body p-4">
            <div class="d-flex align-items-start gap-3 mb-3"><div class="blueprint-icon rounded bg-light p-2"><i class="bi {{ $metadata['icon'] ?? $blueprint->icon ?? 'bi-box' }} fs-4 text-primary"></i></div><div><h3 class="h6 mb-1">{{ $metadata['label'] ?? $blueprint->label }}</h3><span class="badge bg-success">{{ $blueprint->catalogueVersion?->approved_review_id ? 'Approved' : 'Published' }} v{{ $blueprint->catalogueVersion?->version }}</span> <span class="badge bg-info">{{ strtoupper($blueprint->provider) }}</span></div></div>
            <p class="small text-secondary">{{ Str::limit($metadata['description'] ?? $blueprint->description, 150) }}</p>
            <div class="small"><strong>Available through</strong>@foreach($blueprint->eligibleGroups as $group)<div class="mt-1"><a href="{{ route('groups.show', $group) }}">{{ $group->name }}</a> · {{ $group->region }}</div>@endforeach</div>
        </div>
        <div class="card-footer bg-transparent d-flex gap-2"><a href="{{ route('blueprints.show', $blueprint) }}" class="btn btn-outline-secondary btn-sm">Details</a><a href="{{ route('virtual-machines.create.by-provider', ['provider' => $blueprint->provider, 'blueprint' => $blueprint->name, 'group' => $blueprint->eligibleGroups->first()->id]) }}" class="btn btn-primary btn-sm flex-grow-1"><i class="bi bi-plus-lg me-1"></i>Request</a></div>
    </div></div>
    @endforeach
</div>
@empty
<div class="card panel-card"><div class="card-body text-center p-5"><i class="bi bi-grid fs-1 text-secondary d-block mb-2"></i><h2 class="h5">No Blueprints are assigned to your groups</h2><p class="text-secondary mb-0">A Catalogue administrator must assign a published Blueprint to a VM group and allow your group role.</p></div></div>
@endforelse
@endsection
