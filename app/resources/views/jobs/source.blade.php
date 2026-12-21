@extends('layouts.app')
@section('title', 'Job '.$job->id.' Executed Source')
@section('content')
<div class="mb-4"><a href="{{ route('jobs.show', $job) }}" class="small text-decoration-none"><i class="bi bi-arrow-left"></i> Job {{ $job->id }}</a><h1 class="page-title mt-2"><i class="bi bi-file-earmark-code text-primary me-2"></i>Exact executed source</h1><p class="text-secondary">Immutable request snapshot {{ $snapshot->id }} · blueprint v{{ $snapshot->blueprint_version ?? '—' }} · workflow <code>{{ substr($snapshot->workflow_checksum ?? '', 0, 12) }}</code></p></div>
<div class="alert alert-info"><i class="bi bi-shield-lock-fill me-1"></i>This is the redacted source and input snapshot selected when the job was submitted. Later blueprint edits do not change it.</div>
<pre class="bg-dark text-light rounded p-3" style="max-height:75vh;overflow:auto"><code>{{ json_encode($source, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) }}</code></pre>
@endsection
