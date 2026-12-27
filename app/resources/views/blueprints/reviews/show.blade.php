@extends('layouts.app')
@section('title', 'Blueprint change review')
@section('content')
<a href="{{ route('blueprints.studio', $review->blueprint) }}" class="small text-decoration-none"><i class="bi bi-arrow-left me-1"></i>Blueprint Studio</a>
<div class="d-flex flex-wrap align-items-center justify-content-between mt-2 mb-3 gap-2">
    <div><h1 class="page-title mb-1">{{ $source['metadata']['label'] }} v{{ $review->version }}</h1><p class="text-secondary mb-0">{{ $review->adoption_version_id ? 'Catalogue baseline adoption' : 'Frozen change review · Revision '.$review->revision }}</p></div>
    <span class="badge bg-{{ $review->status === 'approved' ? 'success' : ($review->status === 'pending' ? 'warning text-dark' : 'secondary') }} fs-6">{{ ucfirst($review->status) }}</span>
</div>
<div class="card panel-card mb-3"><div class="card-body">
    <p class="small mb-2">Bundle checksum <code class="text-break">{{ $review->bundle_checksum }}</code></p>
    @if($review->adoption_version_id)
    <p class="small mb-2">Original version ID {{ $review->adoption_version_id }} · Historical publication {{ $review->source_provenance['historical_published_at'] ?? 'Unknown' }}. {{ ($review->source_provenance['source'] ?? '') === 'reconstructed_from_version_and_current_metadata' ? 'The baseline uses historical version fields and current Blueprint metadata. Original metadata cannot be verified.' : 'The baseline uses the stored version source.' }} Approval establishes authority from the date of the new decision.</p>
    @endif
    <p class="mb-0">Validation: <strong>{{ ucfirst($review->validationRun->status) }}</strong></p>
    <ul class="small mt-2 mb-0">
        @foreach($review->validationRun->checks ?? [] as $check)
            <li>{{ $check['name'] ?? $check['key'] }} — {{ $check['status'] }}: {{ $check['message'] ?? '' }}</li>
        @endforeach
    </ul>
</div></div>
<div class="card panel-card mb-3"><div class="card-header"><h2 class="h5 mb-0">Provisioning workflow</h2></div><div class="card-body">
    @include('blueprints._iac-projection', ['projection' => $openTofuProjection])
    <hr>
    @forelse($source['spec']['workflow_definition']['steps'] ?? [] as $step)
        <div class="border rounded p-3 mb-2">
            <strong>{{ $loop->iteration }}. {{ $step['name'] ?? $step['key'] }}</strong> <span class="badge bg-secondary">{{ $step['type'] }}</span>
            @if($step['type'] === 'opentofu')
                <div class="mt-2">Module <code>{{ $step['config']['module_key'] ?? 'Unresolved' }}</code> v{{ $step['config']['module_version'] ?? 'Unresolved' }}</div>
                @if(isset($step['config']['module_source_checksum']))
                    <div class="small text-break">Reviewed module source SHA-256 <code>{{ $step['config']['module_source_checksum'] }}</code></div>
                    <details class="border rounded p-2 mt-2" data-reviewed-module-source="{{ route('blueprints.reviews.module-source', ['review' => $review, 'module_key' => $step['config']['module_key'], 'module_version' => $step['config']['module_version']]) }}">
                        <summary class="small fw-semibold text-primary">Inspect reviewed OpenTofu source</summary>
                        <div class="mt-2" data-source-content></div>
                    </details>
                @else
                    <p class="small text-warning mt-2 mb-0">Historical module source was not pinned.</p>
                @endif
                <div class="table-responsive"><table class="table table-sm mt-2 mb-0"><thead><tr><th>Input</th><th>Binding</th><th>Internal notes</th></tr></thead><tbody>
                @foreach(array_unique(array_merge(array_keys($step['config']['inputs'] ?? []), array_keys($step['input_notes'] ?? []))) as $name)
                    @php($binding = $step['config']['inputs'][$name] ?? null)
                    <tr><td>{{ $name }}</td><td><code>{{ array_key_exists($name, $step['config']['inputs'] ?? []) ? (is_string($binding) ? $binding : json_encode($binding)) : 'Not supplied' }}</code></td><td class="text-break" style="white-space: pre-wrap">{{ $step['input_notes'][$name] ?? '—' }}</td></tr>
                @endforeach
                </tbody></table></div>
            @endif
        </div>
    @empty <p class="text-secondary mb-0">No executable workflow steps.</p> @endforelse
</div></div>
<div class="row g-3 mb-3">
    @if($baseJson !== null)
        <div class="col-lg-6"><div class="card panel-card h-100"><div class="card-header"><h2 class="h5 mb-0">Base version source</h2></div><div class="card-body"><pre class="small overflow-auto mb-0" style="max-height: 30rem">{{ $baseJson }}</pre></div></div></div>
    @endif
    <div class="{{ $baseJson !== null ? 'col-lg-6' : 'col-12' }}"><div class="card panel-card h-100"><div class="card-header"><h2 class="h5 mb-0">Submitted source</h2></div><div class="card-body"><pre class="small overflow-auto mb-0" style="max-height: 30rem">{{ $sourceJson }}</pre></div></div></div>
</div>
<div class="card panel-card mb-3"><div class="card-header"><h2 class="h5 mb-0">Decision history</h2></div><div class="list-group list-group-flush">
    @foreach($review->decisions as $entry)
        <div class="list-group-item">
            <div class="d-flex justify-content-between flex-wrap gap-2"><strong>{{ ucfirst($entry->decision) }} · {{ $entry->actor_snapshot['name'] ?? 'Unknown' }}</strong><small class="text-secondary">{{ $entry->created_at->format('d M Y H:i:s') }}</small></div>
            <div class="small text-secondary">{{ $entry->actor_snapshot['permission'] ?? '' }}</div>
            @if($entry->comment)<p class="mb-0 mt-2" style="white-space: pre-wrap">{{ $entry->comment }}</p>@endif
        </div>
    @endforeach
</div></div>
@if($review->status === 'pending')
    @php($actor = auth()->user())
    @if($review->involvesContributor($actor))
        <div class="alert alert-info">A contributor cannot decide this change review. An independent reviewer must approve or decline the submitted version.</div>
        @if((int) $review->submitted_by === (int) $actor->id && $actor->hasPermission('blueprints.submit'))
            <form class="card panel-card p-3" method="post" action="{{ route('blueprints.reviews.decide', [$review, 'withdrawn']) }}">@csrf
                <input type="hidden" name="bundle_checksum" value="{{ $review->bundle_checksum }}">
                <label class="form-label" for="withdraw-comment">Comment (optional)</label><textarea id="withdraw-comment" class="form-control mb-3" name="comment" maxlength="2000" rows="2"></textarea>
                <button class="btn btn-outline-warning align-self-start">Withdraw proposal</button>
            </form>
        @endif
    @elseif($actor->hasPermission('blueprints.review') && $actor->hasAnyPermission(['blueprints.approve', 'blueprints.reject']))
        <div class="card panel-card p-3">
            <h2 class="h5">Review decision</h2>
            <p class="text-secondary small">{{ $review->adoption_version_id ? 'Approval authorises this exact validated baseline while preserving its original version ID and publication history. Declining keeps the baseline blocked.' : 'Approval publishes this exact validated revision. Declining returns the draft for revision.' }}</p>
            <form method="post">@csrf
                <input type="hidden" name="bundle_checksum" value="{{ $review->bundle_checksum }}">
                <label class="form-label" for="decision-comment">Comment (optional)</label><textarea id="decision-comment" class="form-control mb-3" name="comment" maxlength="2000" rows="3"></textarea>
                <div class="d-flex gap-2">
                    @if($actor->hasPermission('blueprints.approve'))<button class="btn btn-success" formaction="{{ route('blueprints.reviews.decide', [$review, 'approved']) }}">{{ $review->adoption_version_id ? 'Approve baseline' : 'Approve and publish' }}</button>@endif
                    @if($actor->hasPermission('blueprints.reject'))<button class="btn btn-outline-danger" formaction="{{ route('blueprints.reviews.decide', [$review, 'declined']) }}">Decline</button>@endif
                </div>
            </form>
        </div>
    @endif
@elseif($review->approvedVersion)
    <a class="btn btn-primary" href="{{ route('blueprints.versions.source', [$review->blueprint, $review->approvedVersion->version]) }}">View version source</a>
    @if($review->status === 'approved' && auth()->user()->hasPermission('blueprints.revoke') && auth()->user()->hasPermission('blueprints.review'))
        <form class="card panel-card p-3 mt-3" method="post" action="{{ route('blueprints.versions.revoke', [$review->blueprint, $review->approvedVersion]) }}" onsubmit="return confirm('Revoke this version approval and block further execution?')">@csrf
            <input type="hidden" name="bundle_checksum" value="{{ $review->bundle_checksum }}">
            <h2 class="h5">Revoke approval</h2>
            <p class="small text-secondary">Outstanding execution requests will be cancelled. A worker operation already in progress may complete; further operations are blocked.</p>
            <label for="revocation-reason" class="form-label">Reason</label>
            <textarea id="revocation-reason" name="reason" rows="3" maxlength="2000" required class="form-control mb-3"></textarea>
            <button class="btn btn-danger align-self-start">Revoke version approval</button>
        </form>
    @endif
@endif
@endsection

@push('scripts')
@include('blueprints._module-source-script')
@endpush
