@extends('layouts.app')
@section('title', 'Blueprint catalogue adoption')
@section('content')
<a href="{{ route('blueprints.index') }}" class="small text-decoration-none"><i class="bi bi-arrow-left me-1"></i>Blueprint definitions</a>
<h1 class="page-title mt-2">Catalogue adoption</h1>
<p class="text-secondary">Validate existing version snapshots and submit them for independent review. Submitting enables approval requirements for the entire Blueprint. Unreviewed versions and outstanding legacy execution requests will be blocked.</p>
<div class="card panel-card"><div class="table-responsive"><table class="table align-middle mb-0">
    <thead><tr><th>Blueprint / version</th><th>Approval</th><th>Source provenance</th><th>Published workflow references</th><th>Action</th></tr></thead>
    <tbody>
    @forelse($inventory as $row)
        <tr>
            <td><a href="{{ route('blueprints.show', $row['blueprint_id']) }}">{{ $row['label'] }}</a> v{{ $row['version'] }}<div class="small text-secondary text-break"><code>{{ $row['bundle_checksum'] }}</code></div></td>
            <td><span class="badge bg-{{ $row['status'] === 'approved' ? 'success' : ($row['status'] === 'pending' ? 'warning text-dark' : 'secondary') }}">{{ ucfirst($row['status']) }}</span><div class="small {{ $row['execution_eligible'] ? 'text-secondary' : 'text-danger' }}">{{ $row['execution_eligible'] ? ($row['status'] === 'approved' ? 'Eligible for scoped release' : 'Legacy compatibility') : 'Execution blocked' }}</div><div class="small text-secondary">Validation {{ str($row['validation_status'])->replace('_', ' ') }}</div></td>
            <td class="small">{{ $row['source_provenance'] === 'reconstructed_from_version_and_current_metadata' ? 'Version snapshot with current metadata; original metadata unavailable' : 'Stored source' }}</td>
            <td>{{ $row['workflow_references'] }}</td>
            <td>
                @if($row['review_id'] && (auth()->user()->hasPermission('blueprints.review') || ((int) $row['review_submitter_id'] === (int) auth()->id() && auth()->user()->hasPermission('blueprints.submit'))))
                    <a class="btn btn-sm btn-outline-primary mb-2" href="{{ route('blueprints.reviews.show', $row['review_id']) }}">{{ ucfirst($row['review_status']) }} review</a>
                @endif
                @if($row['can_submit'] && auth()->user()->hasPermission('blueprints.author') && auth()->user()->hasPermission('blueprints.submit') && auth()->user()->hasPermission('blueprints.validate'))
                    <a class="btn btn-sm btn-outline-secondary mb-2" href="{{ route('blueprints.versions.source', [$row['blueprint_id'], $row['version']]) }}">Inspect version source</a>
                    <form method="post" action="{{ route('blueprints.adoption.submit', $row['id']) }}" onsubmit="return confirm('Submit this baseline for review and block unreviewed versions of this Blueprint?')">@csrf
                        <input type="hidden" name="bundle_checksum" value="{{ $row['bundle_checksum'] }}">
                        <input class="form-control form-control-sm mb-2" aria-label="Adoption comment (optional)" name="comment" maxlength="2000" placeholder="Optional comment">
                        <button class="btn btn-sm btn-primary">Validate and submit</button>
                    </form>
                @endif
            </td>
        </tr>
    @empty
        <tr><td colspan="5" class="text-center text-secondary p-4">No published Blueprint versions found.</td></tr>
    @endforelse
    </tbody>
</table></div></div>
@endsection
