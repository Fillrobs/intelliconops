@extends('layouts.app')
@section('title', 'Discovery')
@section('content')
<div class="row justify-content-center">
<div class="col-xl-9">
    <div class="mb-4">
        <div class="eyebrow">INVENTORY</div>
        <h1 class="page-title">Cloud resource discovery</h1>
        <p class="text-secondary">Discover existing resources across your cloud accounts and import them into the IntelliconOps inventory. Discovery is read-only — no changes are made in the cloud.</p>
    </div>

    @if($importedCount > 0)
    <div class="alert alert-info d-flex align-items-center gap-2 mb-4">
        <i class="bi bi-cloud-download fs-5"></i>
        <div>
            <strong>{{ $importedCount }}</strong> resource{{ $importedCount !== 1 ? 's' : '' }} previously imported.
            <a href="{{ route('virtual-machines.index') }}" class="alert-link">View all VMs →</a>
        </div>
    </div>
    @endif

    @if($accounts->isEmpty())
        <div class="card panel-card">
            <div class="card-body p-4 text-center text-secondary">
                <i class="bi bi-cloud-slash fs-1 mb-2 d-block"></i>
                <p class="mb-0">No enabled cloud accounts. <a href="{{ route('cloud-accounts.create') }}">Add a cloud account</a> to start discovery.</p>
            </div>
        </div>
    @else
        @foreach($accounts as $account)
        <div class="card panel-card mb-3">
            <div class="card-header d-flex justify-content-between align-items-center">
                <div>
                    <h2 class="h5 mb-0">{{ $account->name }}</h2>
                    @php
                        $identity = match ($account->provider) {
                            'aws' => $account->settings['aws_account_id'] ?? '',
                            'gcp' => $account->settings['gcp_project_id'] ?? '',
                            default => $account->subscription_id ?? '',
                        };
                    @endphp
                    <span class="small text-secondary">{{ $identity ?: '—' }}</span>
                </div>
                <span class="badge bg-{{ $account->enabled ? 'success' : 'secondary' }}">{{ $account->enabled ? 'Enabled' : 'Disabled' }}</span>
            </div>
            <div class="card-body p-4">
                <div class="row g-3 mb-3">
                    <div class="col-md-4">
                        <div class="small text-secondary">VMs in inventory</div>
                        <div class="fw-semibold fs-5">{{ $account->virtual_machines_count }}</div>
                    </div>
                    <div class="col-md-4">
                        <div class="small text-secondary">Last discovery</div>
                        <div class="fw-semibold">{{ $account->last_discovered_at ? $account->last_discovered_at->diffForHumans() : 'Never' }}</div>
                    </div>
                    <div class="col-md-4">
                        <div class="small text-secondary">Last scan found</div>
                        <div class="fw-semibold">{{ $account->discovered_resource_count }} resources</div>
                    </div>
                </div>
                <div class="d-flex gap-2">
                    <form method="post" action="{{ route('discovery.discover') }}" class="d-inline">
                        @csrf
                        <input type="hidden" name="cloud_account_id" value="{{ $account->id }}">
                        <button type="submit" class="btn btn-outline-primary btn-sm" data-processing-label="Discovering…">
                            <i class="bi bi-search me-1"></i> Discover resources
                        </button>
                    </form>
                    <form method="post" action="{{ route('discovery.import') }}" class="d-inline">
                        @csrf
                        <input type="hidden" name="cloud_account_id" value="{{ $account->id }}">
                        <button type="submit" class="btn btn-primary btn-sm" data-processing-label="Importing…">
                            <i class="bi bi-cloud-download me-1"></i> Discover &amp; import
                        </button>
                    </form>
                </div>
                <div class="small text-secondary mt-2">
                    <i class="bi bi-info-circle me-1"></i>
                    Discovery is read-only. "Import" creates local records for VMs that exist in your cloud account but are not yet managed by IntelliconOps.
                    The scheduler runs discovery hourly for all enabled accounts.
                </div>
            </div>
        </div>
        @endforeach
    @endif

    @php
        $driftedCount = \App\Models\VirtualMachine::where('drift_status', 'drifted')->where('origin', 'managed')->count();
        $inSyncCount = \App\Models\VirtualMachine::where('drift_status', 'in_sync')->where('origin', 'managed')->count();
    @endphp
    @if($driftedCount > 0 || $inSyncCount > 0)
    <div class="card panel-card mt-3">
        <div class="card-header d-flex justify-content-between align-items-center">
            <h2 class="h5 mb-0">Configuration drift</h2>
            <span class="small text-secondary">Refreshed every 30 minutes</span>
        </div>
        <div class="card-body p-4">
            <div class="row g-3">
                <div class="col-md-4">
                    <div class="small text-secondary">In sync</div>
                    <div class="fw-semibold fs-5 text-success"><i class="bi bi-check-circle me-1"></i>{{ $inSyncCount }}</div>
                </div>
                <div class="col-md-4">
                    <div class="small text-secondary">Drifted</div>
                    <div class="fw-semibold fs-5 {{ $driftedCount > 0 ? 'text-warning' : 'text-secondary' }}">
                        <i class="bi bi-exclamation-triangle me-1"></i>{{ $driftedCount }}
                    </div>
                </div>
                <div class="col-md-4">
                    <div class="small text-secondary">Imported (no desired state)</div>
                    <div class="fw-semibold fs-5 text-info"><i class="bi bi-cloud-download me-1"></i>{{ $importedCount }}</div>
                </div>
            </div>
            @if($driftedCount > 0)
            <div class="alert alert-warning mt-3 mb-0 d-flex align-items-center gap-2">
                <i class="bi bi-exclamation-triangle-fill"></i>
                <div>{{ $driftedCount }} managed VM(s) have configuration that differs from the desired state. <a href="{{ route('virtual-machines.index') }}" class="alert-link">Review VMs →</a></div>
            </div>
            @endif
        </div>
    </div>
    @endif
</div>
</div>
@endsection
