@extends('layouts.app')
@section('title', 'Blueprint definitions')
@section('content')
<div class="d-flex flex-wrap justify-content-between align-items-end gap-3 mb-4">
    <div>
        <div class="eyebrow">AUTHORING</div>
        <h1 class="page-title">Blueprint definitions</h1>
        <p class="text-secondary mb-0">Draft, validate and publish versioned service definitions. Consumption is governed in Catalogue Admin.</p>
    </div>
    <div class="d-flex gap-2">
        <a href="{{ route('blueprints.adoption.index') }}" class="btn btn-outline-primary"><i class="bi bi-list-check me-1"></i>Catalogue adoption</a>
        @if(auth()->user()->hasPermission('blueprints.review'))
        <a href="{{ route('blueprints.reviews.index') }}" class="btn btn-outline-primary"><i class="bi bi-clipboard-check me-1"></i>Change reviews</a>
        @endif
        @if(auth()->user()->hasPermission('*'))
        <a href="{{ route('catalogue.admin') }}" class="btn btn-outline-primary"><i class="bi bi-grid me-1"></i>Catalogue Admin</a>
        <a href="{{ route('automation-knowledge.index') }}" class="btn btn-outline-secondary"><i class="bi bi-database-check me-1"></i>Knowledge sources</a>
        @endif
        @if(auth()->user()->hasPermission('blueprints.author'))
        <a href="{{ route('blueprints.create') }}" class="btn btn-primary"><i class="bi bi-plus-lg me-1"></i>Create blueprint</a>
        @endif
    </div>
</div>

@forelse($blueprints as $category => $items)
    <h2 class="h5 mb-3">{{ $category }}</h2>
    <div class="row g-3 mb-4">
        @foreach($items as $blueprint)
        <div class="col-md-6 col-lg-4">
            <div class="card panel-card h-100">
                <a href="{{ route('blueprints.show', $blueprint) }}" class="text-decoration-none">
                <div class="card-body p-4">
                    <div class="d-flex align-items-start gap-3 mb-3">
                        <div class="blueprint-icon rounded bg-light p-2">
                            <i class="bi {{ $blueprint->icon ?? 'bi-box' }} fs-4 text-primary"></i>
                        </div>
                        <div>
                            <h3 class="h6 mb-0">{{ $blueprint->label }}</h3>
                            <span class="badge bg-{{ $blueprint->status_badge }}">{{ ucfirst($blueprint->status) }}</span>
                            <span class="badge bg-info ms-1">{{ strtoupper($blueprint->provider) }}</span>
                            @if($blueprint->status === 'published' && $blueprint->catalogue_review_required && ! $blueprint->isRequestable())
                                <span class="badge bg-warning text-dark">Approval required</span>
                            @endif
                        </div>
                    </div>
                    <p class="small text-secondary mb-3">{{ Str::limit($blueprint->description, 150) }}</p>
                    <div class="d-flex justify-content-between align-items-center">
                        <span class="small text-secondary">v{{ $blueprint->version }}</span>
                        <div class="d-flex gap-1">
                            @foreach($blueprint->day2_actions ?? [] as $action)
                            <span class="badge bg-light text-dark">{{ $action }}</span>
                            @endforeach
                        </div>
                    </div>
                </div>
                </a>
                <div class="card-footer bg-transparent border-top pt-3 pb-3 px-4">
                    <a href="{{ route('blueprints.studio', $blueprint) }}" class="btn btn-primary btn-sm w-100"><i class="bi bi-pencil-square me-1"></i>Blueprint Studio</a>
                </div>
            </div>
        </div>
        @endforeach
    </div>
@empty
    <div class="card panel-card">
        <div class="card-body text-center p-5 text-secondary">
            <i class="bi bi-journal-x fs-1 mb-2 d-block"></i>
            <p class="mb-0">No published blueprints. Run <code>php artisan db:seed --class=BlueprintSeeder</code> to load examples.</p>
        </div>
    </div>
@endforelse
@endsection
