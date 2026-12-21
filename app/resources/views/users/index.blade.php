@extends('layouts.app')

@section('title', 'Users')
@section('content')
<div class="d-flex justify-content-between align-items-end gap-3 mb-4">
    <div>
        <div class="eyebrow">ADMINISTRATION</div>
        <h1 class="page-title">Users</h1>
        <p class="text-secondary mb-0">Manage identities, direct roles, RBAC-group memberships, and account access.</p>
    </div>
</div>

<div class="card panel-card mb-3">
    <div class="card-body">
        <form method="get" action="{{ route('users.index') }}" class="row g-2 align-items-end">
            <div class="col-md-5">
                <label class="form-label small">Search</label>
                <input name="q" class="form-control form-control-sm" value="{{ request('q') }}" placeholder="Name or email">
            </div>
            <div class="col-6 col-md-2">
                <label class="form-label small">Status</label>
                <select name="status" class="form-select form-select-sm">
                    <option value="">All</option>
                    <option value="active" @selected(request('status') === 'active')>Active</option>
                    <option value="inactive" @selected(request('status') === 'inactive')>Inactive</option>
                </select>
            </div>
            <div class="col-6 col-md-2">
                <label class="form-label small">Identity source</label>
                <select name="source" class="form-select form-select-sm">
                    <option value="">All</option>
                    <option value="local" @selected(request('source') === 'local')>Local</option>
                    <option value="oidc" @selected(request('source') === 'oidc')>OIDC</option>
                </select>
            </div>
            <div class="col-md-3 d-flex gap-2">
                <button class="btn btn-primary btn-sm flex-grow-1">Filter</button>
                <a href="{{ route('users.index') }}" class="btn btn-outline-secondary btn-sm">Clear</a>
            </div>
        </form>
    </div>
</div>

<div class="row g-3">
    <div class="col-xl-8">
        <div class="card panel-card">
            <div class="card-header d-flex justify-content-between align-items-center">
                <h2 class="h6 mb-0">User accounts</h2>
                <span class="small text-secondary">{{ $users->total() }} total</span>
            </div>
            <div class="table-responsive">
                <table class="table table-sm align-middle mb-0 card-responsive">
                    <thead><tr><th>User</th><th>Source</th><th>Direct role</th><th>RBAC groups</th><th>Status</th><th></th></tr></thead>
                    <tbody>
                        @forelse($users as $managedUser)
                        <tr>
                            <td data-label="User">
                                <div>
                                    <div><a href="{{ route('users.show', $managedUser) }}" class="fw-semibold text-decoration-none">{{ $managedUser->name }}</a></div>
                                    <div class="small text-secondary text-break">{{ $managedUser->email }}</div>
                                    @if($managedUser->is_elevation_approver)<span class="badge bg-warning text-dark mt-1">Elevation approver</span>@endif
                                </div>
                            </td>
                            <td data-label="Source"><span class="badge {{ $managedUser->oidc_provider ? 'bg-info' : 'bg-light text-dark' }}">{{ $managedUser->oidc_provider ? strtoupper($managedUser->oidc_provider) : 'Local' }}</span></td>
                            <td data-label="Direct role"><span class="badge bg-primary">{{ $managedUser->role?->label ?? 'None' }}</span></td>
                            <td data-label="RBAC groups">
                                @if($managedUser->rbacGroups->isEmpty())
                                <span class="text-secondary">None</span>
                                @else
                                <div class="permission-badges">
                                    @foreach($managedUser->rbacGroups->take(3) as $group)
                                    <span class="badge bg-light text-dark">{{ $group->name }}</span>
                                    @endforeach
                                    @if($managedUser->rbacGroups->count() > 3)<span class="badge bg-secondary">+{{ $managedUser->rbacGroups->count() - 3 }}</span>@endif
                                </div>
                                @endif
                            </td>
                            <td data-label="Status"><span class="badge bg-{{ $managedUser->active ? 'success' : 'secondary' }}">{{ $managedUser->active ? 'Active' : 'Inactive' }}</span></td>
                            <td data-label="Actions"><a href="{{ route('users.show', $managedUser) }}" class="btn btn-sm btn-outline-secondary">Manage</a></td>
                        </tr>
                        @empty
                        <tr><td colspan="6" class="empty-state">No users match these filters.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if($users->hasPages())<div class="card-footer bg-white">{{ $users->links() }}</div>@endif
        </div>
    </div>

    <div class="col-xl-4">
        <div class="card panel-card">
            <div class="card-header"><h2 class="h6 mb-0">Create local user</h2></div>
            <div class="card-body">
                <p class="small text-secondary">
                    @if(config('mail.default') === 'log')
                    Create the account, then generate a one-time setup link from its security page and share it securely. IntelliconOps never displays or emails a generated password.
                    @else
                    The user receives a one-time password setup link. IntelliconOps never displays or emails a generated password.
                    @endif
                </p>
                <form method="post" action="{{ route('users.store') }}">
                    @csrf
                    <div class="mb-2">
                        <label class="form-label small">Name</label>
                        <input name="name" class="form-control form-control-sm" value="{{ old('name') }}" required>
                    </div>
                    <div class="mb-2">
                        <label class="form-label small">Email</label>
                        <input name="email" type="email" class="form-control form-control-sm" value="{{ old('email') }}" required>
                    </div>
                    <div class="mb-2">
                        <label class="form-label small">Direct role</label>
                        <select name="role_id" class="form-select form-select-sm" required>
                            <option value="">Select a role…</option>
                            @foreach($roles as $role)
                            <option value="{{ $role->id }}" @selected((string) old('role_id') === (string) $role->id)>{{ $role->label }}</option>
                            @endforeach
                        </select>
                    </div>
                    <fieldset class="mb-3">
                        <legend class="form-label small mb-1">RBAC groups (optional)</legend>
                        @forelse($rbacGroups as $group)
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" name="rbac_group_ids[]" value="{{ $group->id }}" id="new_user_group_{{ $group->id }}" @checked(in_array($group->id, old('rbac_group_ids', [])))>
                            <label class="form-check-label small" for="new_user_group_{{ $group->id }}">{{ $group->name }} <span class="text-secondary">({{ $group->role->label }})</span></label>
                        </div>
                        @empty
                        <div class="small text-secondary">No active RBAC groups.</div>
                        @endforelse
                    </fieldset>
                    <div class="form-check mb-3">
                        <input class="form-check-input" type="checkbox" name="can_use_break_glass" value="1" id="new_user_break_glass" @checked(old('can_use_break_glass'))>
                        <label class="form-check-label small" for="new_user_break_glass">Allow break-glass console commands</label>
                    </div>
                    <div class="form-check mb-3">
                        <input class="form-check-input" type="checkbox" name="is_elevation_approver" value="1" id="new_user_elevation_approver" @checked(old('is_elevation_approver'))>
                        <label class="form-check-label small" for="new_user_elevation_approver">Designated JIT elevation approver</label>
                    </div>
                    <button class="btn btn-primary btn-sm w-100">{{ config('mail.default') === 'log' ? 'Create user' : 'Create and invite user' }}</button>
                </form>
            </div>
        </div>
    </div>
</div>
@endsection
