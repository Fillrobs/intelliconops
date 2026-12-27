@extends('layouts.app')

@section('title', 'API tokens')
@section('content')
<div class="row justify-content-center">
<div class="col-lg-8">

<div class="d-flex justify-content-between align-items-end mb-4">
    <div>
        <div class="eyebrow">DEVELOPER</div>
        <h1 class="page-title">API tokens</h1>
        <p class="text-secondary mb-0">Personal access tokens for the IntelliconOps REST API. Tokens are scoped — only grant the permissions the client needs.</p>
    </div>
</div>

{{-- New token flash --}}
@if(session('new_token'))
<div class="alert alert-success mb-4">
    <div class="fw-semibold mb-1"><i class="bi bi-key-fill me-2"></i>Token "{{ session('new_token')['name'] }}" created</div>
    <p class="mb-2 small">Copy this token now — it <strong>will not be shown again</strong>.</p>
    <div class="input-group">
        <input type="text" class="form-control font-monospace" value="{{ session('new_token')['token'] }}" id="new-token-value" readonly>
        <button class="btn btn-outline-secondary" onclick="navigator.clipboard.writeText(document.getElementById('new-token-value').value); this.innerHTML='Copied!'; setTimeout(()=>this.innerHTML='Copy',1500)">Copy</button>
    </div>
</div>
@endif

{{-- Existing tokens --}}
<div class="card panel-card mb-4">
    <div class="card-header"><h2 class="h6 mb-0">Your tokens</h2></div>
    @if($tokens->isNotEmpty())
    <table class="table table-sm mb-0">
        <thead><tr><th>Name</th><th>Permissions</th><th>Expires</th><th>Last used</th><th></th></tr></thead>
        <tbody>
            @foreach($tokens as $token)
            <tr>
                <td class="fw-semibold">{{ $token->name }}</td>
                <td>
                    @foreach($token->permissions as $p)
                    <span class="badge bg-secondary me-1">{{ $p }}</span>
                    @endforeach
                </td>
                <td class="small">{{ $token->expires_at?->format('d M Y') ?? 'Never' }}</td>
                <td class="small">{{ $token->last_used_at?->diffForHumans() ?? 'Never' }}</td>
                <td>
                    <form method="post" action="{{ route('api-tokens.destroy', $token) }}" onsubmit="return confirm('Revoke this token? Clients using it will lose access immediately.')">
                        @csrf @method('DELETE')
                        <button class="btn btn-sm btn-outline-danger">Revoke</button>
                    </form>
                </td>
            </tr>
            @endforeach
        </tbody>
    </table>
    @else
    <div class="card-body text-center text-secondary py-4">No API tokens yet. Create one below.</div>
    @endif
</div>

{{-- Create token --}}
<div class="card panel-card">
    <div class="card-header"><h2 class="h6 mb-0">Create token</h2></div>
    <div class="card-body p-4">
        <form method="post" action="{{ route('api-tokens.store') }}">
            @csrf
            <div class="mb-3">
                <label class="form-label">Name</label>
                <input name="name" class="form-control" required placeholder="e.g. CI/CD pipeline, monitoring tool">
                <div class="form-text">A label to remind you what this token is for.</div>
            </div>
            <div class="mb-3">
                <label class="form-label">Permissions</label>
                <div class="row g-2">
                    @php
                    $available = [
                        'virtual_machines.view_any' => 'List VMs',
                        'virtual_machines.view'     => 'View VM detail',
                        'virtual_machines.create'   => 'Create VMs',
                        'virtual_machines.manage'   => 'Start/stop/restart VMs',
                        'virtual_machines.delete'   => 'Delete VMs',
                        'vm_groups.view_any'        => 'List groups',
                        'vm_groups.view'            => 'View group detail',
                        'jobs.view_any'             => 'List jobs',
                        'jobs.view'                 => 'View job detail',
                        'blueprints.view_any'       => 'List blueprints',
                        'blueprints.view'           => 'View blueprint',
                        'blueprints.author'         => 'Author Blueprint drafts',
                        'blueprints.submit'         => 'Submit or withdraw Blueprint change reviews',
                        'blueprints.review'         => 'Inspect Blueprint change reviews',
                        'blueprints.revoke'         => 'Revoke independent Blueprint version approvals',
                        'blueprints.approve'        => 'Approve Blueprint change reviews',
                        'blueprints.reject'         => 'Decline Blueprint change reviews',
                        'blueprints.execute'        => 'Release or decline governed Blueprint executions',
                        'governance.evidence.view'  => 'View scoped Blueprint execution evidence',
                        'governance.evidence.export' => 'Export scoped Blueprint execution evidence',
                        'discovery.view'            => 'View discovery',
                        'discovery.run'             => 'Run discovery',
                        'orphans.view'              => 'View orphans',
                        'costs.view'                => 'View cost dashboard',
                        'costs.import'              => 'Import cost data',
                        'health.view'               => 'View health',
                    ];
                    @endphp
                    @foreach($available as $perm => $label)
                    <div class="col-md-6">
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" name="permissions[]" value="{{ $perm }}" id="perm_{{ str_replace('.', '_', $perm) }}">
                            <label class="form-check-label small" for="perm_{{ str_replace('.', '_', $perm) }}">{{ $label }} <code class="text-secondary">{{ $perm }}</code></label>
                        </div>
                    </div>
                    @endforeach
                </div>
            </div>
            <div class="mb-3">
                <label class="form-label">Expires (optional)</label>
                <input type="date" name="expires_at" class="form-control" style="max-width:200px;" min="{{ now()->addDay()->format('Y-m-d') }}">
                <div class="form-text">Leave blank for no expiry. Recommended: rotate tokens every 90 days.</div>
            </div>
            <button type="submit" class="btn btn-primary" data-processing-label="Creating…">
                <i class="bi bi-key me-1"></i> Create token
            </button>
        </form>
    </div>
</div>

</div>
</div>
@endsection
