@extends('layouts.app')

@section('title', 'Access requests')
@section('content')
<div class="d-flex flex-wrap justify-content-between align-items-end gap-3 mb-4">
    <div>
        <div class="eyebrow">JUST-IN-TIME ACCESS</div>
        <h1 class="page-title">Permission elevations</h1>
        <p class="text-secondary mb-0">Request bounded temporary access. Approved permissions expire automatically and never modify your permanent role.</p>
    </div>
    @if(auth()->user()->is_elevation_approver)<span class="badge bg-warning text-dark"><i class="bi bi-person-check me-1"></i>Designated approver</span>@endif
</div>

<div class="row g-3 mb-3">
    <div class="col-lg-5">
        <div class="card panel-card h-100">
            <div class="card-header"><h2 class="h6 mb-0">Request temporary access</h2></div>
            <div class="card-body">
                @if($availableRoles->isEmpty())
                <div class="alert alert-info mb-0">No role currently adds permissions beyond your effective access.</div>
                @else
                <form method="post" action="{{ route('elevations.store') }}">
                    @csrf
                    <div class="mb-3">
                        <label class="form-label small">Requested role</label>
                        <select name="requested_role_id" class="form-select" required>
                            <option value="">Select a temporary role…</option>
                            @foreach($availableRoles as $role)
                            <option value="{{ $role->id }}" @selected((string) old('requested_role_id') === (string) $role->id)>{{ $role->label }}</option>
                            @endforeach
                        </select>
                        <div class="form-text">The role's current permissions are snapshotted when you submit.</div>
                    </div>
                    <div class="mb-3">
                        <label class="form-label small">Access window</label>
                        <select name="duration_minutes" class="form-select" required>
                            @foreach([15 => '15 minutes', 30 => '30 minutes', 60 => '1 hour', 120 => '2 hours', 240 => '4 hours', 480 => '8 hours'] as $minutes => $label)
                            <option value="{{ $minutes }}" @selected((int) old('duration_minutes', 60) === $minutes)>{{ $label }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="mb-3">
                        <label class="form-label small">Business justification</label>
                        <textarea name="justification" class="form-control" rows="4" maxlength="2000" required placeholder="Explain the task, incident, or change requiring temporary access.">{{ old('justification') }}</textarea>
                        <div class="form-text">Minimum 10 characters. This is retained in the audit trail.</div>
                    </div>
                    <button class="btn btn-primary w-100">Submit for approval</button>
                </form>
                @endif
            </div>
        </div>
    </div>

    <div class="col-lg-7">
        <div class="card panel-card h-100">
            <div class="card-header"><h2 class="h6 mb-0">My requests</h2></div>
            <div class="table-responsive">
                <table class="table table-sm align-middle mb-0 card-responsive">
                    <thead><tr><th>Role</th><th>Window</th><th>Status</th><th>Decision</th><th></th></tr></thead>
                    <tbody>
                        @forelse($myRequests as $elevation)
                        @php
                            $displayStatus = $elevation->status === 'approved' && $elevation->expires_at?->isPast() ? 'expired' : $elevation->status;
                            $statusColour = match($displayStatus) { 'approved' => 'success', 'pending' => 'warning', 'rejected' => 'danger', default => 'secondary' };
                        @endphp
                        <tr>
                            <td data-label="Role"><span class="fw-semibold">{{ $elevation->requestedRole->label }}</span><div class="small text-secondary">#{{ $elevation->id }} · {{ $elevation->created_at->format('d M H:i') }}</div></td>
                            <td data-label="Window">{{ $elevation->duration_minutes }} min @if($displayStatus === 'approved')<div class="small text-secondary">until {{ $elevation->expires_at->format('H:i') }}</div>@endif</td>
                            <td data-label="Status"><span class="badge bg-{{ $statusColour }}">{{ str($displayStatus)->replace('_', ' ')->title() }}</span></td>
                            <td data-label="Decision"><span class="small">{{ $elevation->decision_note ?: '—' }}</span></td>
                            <td data-label="Actions">
                                @if($displayStatus === 'pending' || $displayStatus === 'approved')
                                <form method="post" action="{{ route('elevations.revoke', $elevation) }}" onsubmit="return confirm('Withdraw or revoke this elevation?')">@csrf<button class="btn btn-sm btn-outline-danger">Revoke</button></form>
                                @endif
                            </td>
                        </tr>
                        <tr><td colspan="5" class="small bg-light"><strong>Justification:</strong> {{ $elevation->justification }}</td></tr>
                        @empty
                        <tr><td colspan="5" class="empty-state">No elevation requests yet.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

@if(auth()->user()->is_elevation_approver)
<div class="card panel-card mb-3">
    <div class="card-header d-flex justify-content-between align-items-center"><h2 class="h6 mb-0">Pending approvals</h2><span class="badge bg-warning text-dark">{{ $pendingApprovals->count() }}</span></div>
    <div class="card-body">
        <div class="row g-3">
            @forelse($pendingApprovals as $elevation)
            <div class="col-lg-6">
                <div class="border rounded p-3 h-100">
                    <div class="d-flex justify-content-between gap-3 mb-2"><div><strong>{{ $elevation->requester->name }}</strong><div class="small text-secondary">{{ $elevation->requester->email }}</div></div><span class="badge bg-primary align-self-start">{{ $elevation->requestedRole->label }}</span></div>
                    <p class="mb-2">{{ $elevation->justification }}</p>
                    <div class="small text-secondary mb-3">Requested {{ $elevation->duration_minutes }} minutes · {{ count($elevation->permissions_snapshot ?? []) }} permission snapshot</div>
                    <div class="row g-2">
                        <div class="col-sm-6">
                            <form method="post" action="{{ route('elevations.approve', $elevation) }}">@csrf<input name="decision_note" class="form-control form-control-sm mb-2" placeholder="Approval note (optional)"><button class="btn btn-success btn-sm w-100">Approve</button></form>
                        </div>
                        <div class="col-sm-6">
                            <form method="post" action="{{ route('elevations.reject', $elevation) }}">@csrf<input name="decision_note" class="form-control form-control-sm mb-2" required minlength="3" placeholder="Rejection reason"><button class="btn btn-outline-danger btn-sm w-100">Reject</button></form>
                        </div>
                    </div>
                </div>
            </div>
            @empty
            <div class="col-12 text-secondary">No elevation requests are awaiting your decision.</div>
            @endforelse
        </div>
    </div>
</div>
@endif

@if(auth()->user()->hasPermission('*'))
<div class="card panel-card">
    <div class="card-header"><h2 class="h6 mb-0">Recent elevation audit</h2></div>
    <div class="table-responsive">
        <table class="table table-sm align-middle mb-0 card-responsive">
            <thead><tr><th>Requester</th><th>Role</th><th>Status</th><th>Approver</th><th>Created</th><th>Expires</th></tr></thead>
            <tbody>
                @forelse($allRequests as $elevation)
                @php $displayStatus = $elevation->status === 'approved' && $elevation->expires_at?->isPast() ? 'expired' : $elevation->status; @endphp
                <tr>
                    <td data-label="Requester">{{ $elevation->requester->name }}</td>
                    <td data-label="Role">{{ $elevation->requestedRole->label }}</td>
                    <td data-label="Status"><span class="badge bg-light text-dark">{{ str($displayStatus)->title() }}</span></td>
                    <td data-label="Approver">{{ $elevation->approver?->name ?? '—' }}</td>
                    <td data-label="Created">{{ $elevation->created_at->format('d M Y H:i') }}</td>
                    <td data-label="Expires">{{ $elevation->expires_at?->format('d M Y H:i') ?? '—' }}</td>
                </tr>
                @empty
                <tr><td colspan="6" class="empty-state">No elevation activity.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>
@endif
@endsection
