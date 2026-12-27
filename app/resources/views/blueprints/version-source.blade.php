@extends('layouts.app')
@section('title', $blueprint->label.' v'.$version->version.' Source')
@section('content')
<div class="mb-4"><a href="{{ route('blueprints.studio', $blueprint) }}" class="small text-decoration-none"><i class="bi bi-arrow-left"></i> Blueprint Studio</a><h1 class="page-title mt-2">{{ $blueprint->label }} v{{ $version->version }}</h1><p class="text-secondary">Immutable published source · workflow <code>{{ substr($version->workflow_checksum ?? '', 0, 12) }}</code> · bundle <code>{{ substr($version->bundle_checksum ?? '', 0, 12) }}</code></p></div>
<div class="alert alert-info"><i class="bi bi-lock-fill me-1"></i>This version is read-only. Create a new draft from the blueprint to make changes.</div>
@include('blueprints._iac-projection', ['projection' => $openTofuProjection])
<pre class="bg-dark text-light rounded p-3" style="max-height:75vh;overflow:auto"><code>{{ $sourceJson }}</code></pre>
@push('scripts')
@include('blueprints._module-source-script')
@endpush
@endsection
