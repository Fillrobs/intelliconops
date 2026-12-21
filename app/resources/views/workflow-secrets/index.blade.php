@extends('layouts.app')
@section('title', 'Secrets vault')
@section('content')
<div class="d-flex flex-wrap justify-content-between align-items-end gap-3 mb-4">
    <div><div class="eyebrow">SECURE AUTOMATION</div><h1 class="page-title">Secrets vault</h1><p class="text-secondary mb-0">Write-only credentials resolved for executable workflows at runtime.</p></div>
    <button type="button" class="btn btn-outline-primary" data-bs-toggle="modal" data-bs-target="#vaultHelp"><i class="bi bi-question-circle me-1"></i>How this works</button>
</div>

<div class="alert alert-warning small"><i class="bi bi-shield-lock-fill me-1"></i><strong>Values are never displayed after submission.</strong> Store only credentials, private keys, certificates, or tokens—never ordinary configuration. Rotation replaces the encrypted value without changing the blueprint reference.</div>

<div class="row g-4">
    <div class="col-xl-8">
        <div class="card panel-card">
            <div class="card-header"><h2 class="h5 mb-0">Vault entries</h2></div>
            <div class="card-body p-0">
                @forelse($secrets as $secret)
                <div class="border-bottom p-3">
                    <div class="d-flex flex-wrap justify-content-between gap-3">
                        <div class="min-w-0">
                            <div class="d-flex flex-wrap align-items-center gap-2">
                                <strong>{{ $secret->label }}</strong>
                                <span class="badge {{ $secret->isAvailable() ? 'bg-success' : 'bg-secondary' }}">{{ $secret->isAvailable() ? 'Available' : ($secret->expires_at?->isPast() ? 'Expired' : 'Revoked') }}</span>
                                <span class="badge bg-light text-dark border">v{{ $secret->version }}</span>
                            </div>
                            <div class="mt-2"><code>{{ $secret->reference() }}</code></div>
                            <div class="small text-secondary mt-1">
                                {{ str($secret->type)->replace('_', ' ')->title() }}
                                @if($secret->purpose)
                                    · {{ $secret->purpose }}
                                @endif
                            </div>
                            <div class="small text-secondary mt-1">
                                Rotated {{ $secret->rotated_at?->diffForHumans() ?? 'never' }} · Used {{ number_format($secret->use_count) }} times
                                @if($secret->last_used_at)
                                    · Last used {{ $secret->last_used_at->diffForHumans() }}
                                @endif
                                @if($secret->expires_at)
                                    · Expires {{ $secret->expires_at->format('j M Y H:i') }}
                                @endif
                            </div>
                        </div>
                        <div class="d-flex flex-wrap align-items-start gap-2">
                            <button type="button" class="btn btn-sm btn-outline-primary" data-bs-toggle="collapse" data-bs-target="#rotateSecret{{ $secret->id }}"><i class="bi bi-arrow-repeat me-1"></i>Rotate</button>
                            @if($secret->active)<form method="post" action="{{ route('workflow-secrets.revoke', $secret) }}" onsubmit="return confirm('Revoke this secret? Existing workflows will immediately stop resolving it.');">@csrf<button class="btn btn-sm btn-outline-danger">Revoke</button></form>@endif
                        </div>
                    </div>
                    <div class="collapse mt-3" id="rotateSecret{{ $secret->id }}">
                        <form method="post" action="{{ route('workflow-secrets.rotate', $secret) }}" class="rounded bg-light border p-3">@csrf @method('PUT')
                            <div class="row g-2 align-items-end">
                                <div class="col-md-7"><label class="form-label small">New value</label><textarea name="value" class="form-control font-monospace" rows="3" required autocomplete="new-password"></textarea></div>
                                <div class="col-md-3"><label class="form-label small">New expiry <span class="text-secondary">optional</span></label><input name="expires_at" type="datetime-local" class="form-control"></div>
                                <div class="col-md-2"><button class="btn btn-primary w-100">Rotate</button></div>
                            </div>
                        </form>
                    </div>
                </div>
                @empty<div class="p-5 text-center text-secondary"><i class="bi bi-safe fs-2 d-block mb-2"></i>No vault entries yet.</div>@endforelse
            </div>
        </div>
    </div>
    <div class="col-xl-4">
        <div class="card panel-card sticky-xl-top" style="top:1rem">
            <div class="card-header"><h2 class="h5 mb-0">Add write-only secret</h2></div>
            <div class="card-body p-4">
                <form method="post" action="{{ route('workflow-secrets.store') }}">@csrf
                    <div class="mb-3"><label class="form-label">Reference name</label><div class="input-group"><span class="input-group-text font-monospace">vault://</span><input name="name" class="form-control font-monospace" value="{{ old('name') }}" placeholder="POSTGRES_ADMIN_PASSWORD" required></div><div class="form-text">Letters, digits and underscores; saved uppercase.</div></div>
                    <div class="mb-3"><label class="form-label">Display label</label><input name="label" class="form-control" value="{{ old('label') }}" required></div>
                    <div class="mb-3"><label class="form-label">Type</label><select name="type" class="form-select"><option value="password">Password</option><option value="api_token">API token</option><option value="ssh_private_key">SSH private key</option><option value="certificate">Certificate</option><option value="generic">Other secret</option></select></div>
                    <div class="mb-3"><label class="form-label">Purpose</label><textarea name="purpose" class="form-control" rows="2" placeholder="PostgreSQL administrator for generated database blueprints">{{ old('purpose') }}</textarea></div>
                    <div class="mb-3"><label class="form-label">Secret value</label><textarea name="value" class="form-control font-monospace" rows="5" required autocomplete="new-password"></textarea><div class="form-text">Encrypted on submission and never rendered back.</div></div>
                    <div class="mb-3"><label class="form-label">Expiry <span class="text-secondary small">optional</span></label><input name="expires_at" type="datetime-local" class="form-control" value="{{ old('expires_at') }}"></div>
                    <button class="btn btn-primary w-100"><i class="bi bi-lock-fill me-1"></i>Store encrypted secret</button>
                </form>
            </div>
        </div>
    </div>
</div>

<div class="modal fade" id="vaultHelp" tabindex="-1" aria-labelledby="vaultHelpTitle" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-scrollable"><div class="modal-content border-0 shadow">
        <div class="modal-header"><div><div class="eyebrow">SECRETS LIFECYCLE</div><h2 class="modal-title h4" id="vaultHelpTitle">How the Secrets Vault works</h2></div><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
        <div class="modal-body p-4">
            <ol><li class="mb-2">Create a named entry and submit its value once. IntelliconOps encrypts it before PostgreSQL storage.</li><li class="mb-2">Use only the reference, such as <code>vault://POSTGRES_ADMIN_PASSWORD</code>, in a blueprint. The LLM receives reference names, never values.</li><li class="mb-2">At execution, the queue decrypts the value in memory immediately before the isolated worker request. The stored workflow remains reference-only.</li><li>Rotate without editing blueprints, or revoke to stop every future resolution immediately.</li></ol>
            <div class="alert alert-info small">The bundled backend is suitable for this self-hosted deployment when the application key is protected separately from database backups. The resolver is intentionally backend-neutral so a managed Azure Key Vault implementation can replace storage later.</div>
            <h3 class="h5">Security boundaries</h3><ul class="small mb-0"><li>Only administrators can create, rotate, or revoke entries.</li><li>There is no reveal or download endpoint.</li><li>Audit events contain metadata and version only, never the encrypted or plaintext value.</li><li>Expired and revoked entries cannot resolve.</li><li>Environment references remain supported only for migration.</li></ul>
        </div>
        <div class="modal-footer"><button class="btn btn-primary" data-bs-dismiss="modal">Back to vault</button></div>
    </div></div>
</div>
@endsection
