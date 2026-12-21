@extends('layouts.app')

@section('title', $managedUser->name)
@section('content')
<div class="d-flex flex-wrap justify-content-between align-items-end gap-3 mb-4">
    <div>
        <div class="eyebrow">USER MANAGEMENT</div>
        <h1 class="page-title">{{ $managedUser->name }}</h1>
        <div class="d-flex flex-wrap gap-2 align-items-center">
            <span class="text-secondary">{{ $managedUser->email }}</span>
            <span class="badge {{ $managedUser->oidc_provider ? 'bg-info' : 'bg-light text-dark' }}">{{ $managedUser->oidc_provider ? strtoupper($managedUser->oidc_provider).' managed' : 'Locally managed' }}</span>
            <span class="badge bg-{{ $managedUser->active ? 'success' : 'secondary' }}">{{ $managedUser->active ? 'Active' : 'Inactive' }}</span>
        </div>
    </div>
    <a href="{{ route('users.index') }}" class="btn btn-outline-secondary btn-sm"><i class="bi bi-arrow-left me-1"></i>All users</a>
</div>

<div class="row g-3 mb-3">
    <div class="col-lg-8">
        <div class="card panel-card h-100">
            <div class="card-header"><h2 class="h6 mb-0">Identity and access</h2></div>
            <div class="card-body">
                @if($managedUser->oidc_provider)
                <div class="alert alert-info py-2 small">Name, email, and credentials are managed by the OIDC provider. Direct roles may be updated again by configured OIDC group mapping at the next sign-in.</div>
                @endif
                <form method="post" action="{{ route('users.update', $managedUser) }}">
                    @csrf @method('PUT')
                    <div class="row g-2 mb-3">
                        <div class="col-md-6">
                            <label class="form-label small">Name</label>
                            <input name="name" class="form-control form-control-sm" value="{{ old('name', $managedUser->name) }}" @disabled($managedUser->oidc_provider) required>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small">Email</label>
                            <input name="email" type="email" class="form-control form-control-sm" value="{{ old('email', $managedUser->email) }}" @disabled($managedUser->oidc_provider) required>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small">Direct role</label>
                            <select name="role_id" class="form-select form-select-sm" required>
                                @foreach($roles as $role)
                                <option value="{{ $role->id }}" @selected((string) old('role_id', $managedUser->role_id) === (string) $role->id)>{{ $role->label }} @if($role->is_system)(system)@endif</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="col-md-6 d-flex align-items-end">
                            <div>
                                <div class="form-check mb-1">
                                    <input class="form-check-input" type="checkbox" name="can_use_break_glass" value="1" id="user_break_glass" @checked(old('can_use_break_glass', $managedUser->can_use_break_glass))>
                                    <label class="form-check-label small" for="user_break_glass">Allow break-glass console commands</label>
                                </div>
                                <div class="form-check mb-1">
                                    <input class="form-check-input" type="checkbox" name="is_elevation_approver" value="1" id="user_elevation_approver" @checked(old('is_elevation_approver', $managedUser->is_elevation_approver))>
                                    <label class="form-check-label small" for="user_elevation_approver">Designated JIT elevation approver</label>
                                </div>
                            </div>
                        </div>
                    </div>

                    <fieldset class="mb-3">
                        <legend class="form-label small mb-2">RBAC-group memberships</legend>
                        <div class="row g-2">
                            @forelse($rbacGroups as $group)
                            <div class="col-md-6">
                                <div class="form-check border rounded p-2 ps-4 h-100">
                                    <input class="form-check-input" type="checkbox" name="rbac_group_ids[]" value="{{ $group->id }}" id="user_group_{{ $group->id }}" @checked(in_array($group->id, old('rbac_group_ids', $managedUser->rbacGroups->pluck('id')->all())))>
                                    <label class="form-check-label small" for="user_group_{{ $group->id }}">
                                        <span class="fw-semibold">{{ $group->name }}</span>
                                        <span class="d-block text-secondary">
                                            {{ $group->role->label }}
                                            @if($group->parent) · child of {{ $group->parent->name }} @endif
                                            @if(!$group->is_active) · inactive @endif
                                        </span>
                                    </label>
                                </div>
                            </div>
                            @empty
                            <div class="col-12 small text-secondary">No RBAC groups are defined.</div>
                            @endforelse
                        </div>
                    </fieldset>
                    <button class="btn btn-primary btn-sm">Save identity and access</button>
                </form>
            </div>
        </div>
    </div>

    <div class="col-lg-4">
        <div class="card panel-card h-100">
            <div class="card-header"><h2 class="h6 mb-0">Account security</h2></div>
            <div class="card-body">
                <dl class="detail-list mb-3">
                    <dt>Last sign-in</dt><dd>{{ $managedUser->last_login_at?->format('d M Y H:i') ?? 'Never' }}</dd>
                    @if($managedUser->oidc_provider)<dt>OIDC subject</dt><dd class="font-monospace small text-break">{{ $managedUser->oidc_id }}</dd>@endif
                    <dt>Active API tokens</dt><dd>{{ $managedUser->apiTokens->count() }}</dd>
                </dl>
                @if(!$managedUser->oidc_provider)
                @if(config('mail.default') === 'log')
                <form method="post" action="{{ route('users.invitation-link', $managedUser) }}" class="mb-2">
                    @csrf
                    <button class="btn btn-outline-primary btn-sm w-100" @disabled(!$managedUser->active)><i class="bi bi-link-45deg me-1"></i>Generate one-time setup link</button>
                </form>
                <div class="small text-secondary mb-3">The link is shown once, expires after {{ config('auth.passwords.users.expire', 60) }} minutes, and must be shared securely.</div>
                @else
                <form method="post" action="{{ route('users.password-reset', $managedUser) }}" class="mb-2">
                    @csrf
                    <button class="btn btn-outline-primary btn-sm w-100" @disabled(!$managedUser->active)><i class="bi bi-envelope me-1"></i>Send password reset</button>
                </form>
                @endif
                @else
                <div class="small text-secondary mb-3">Password resets are handled by {{ strtoupper($managedUser->oidc_provider) }}.</div>
                @endif
                <form method="post" action="{{ route('users.toggle', $managedUser) }}" onsubmit="return confirm('{{ $managedUser->active ? 'Deactivate this user and revoke all sessions and API tokens?' : 'Activate this user?' }}')">
                    @csrf
                    <button class="btn btn-outline-{{ $managedUser->active ? 'danger' : 'success' }} btn-sm w-100" @disabled($managedUser->is(auth()->user()) && $managedUser->active)>
                        <i class="bi bi-{{ $managedUser->active ? 'person-x' : 'person-check' }} me-1"></i>{{ $managedUser->active ? 'Deactivate account' : 'Activate account' }}
                    </button>
                </form>
                @if($managedUser->is(auth()->user()) && $managedUser->active)<div class="form-text">You cannot deactivate your own account.</div>@endif
            </div>
        </div>
    </div>
</div>

<div class="card panel-card">
    <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
        <div>
            <h2 class="h6 mb-0">Effective permissions</h2>
            <span class="small text-secondary">Union of the direct role, active RBAC groups, and parent groups.</span>
        </div>
        <a href="{{ route('users.permissions-audit', $managedUser) }}" class="btn btn-sm btn-outline-secondary" target="_blank">View audit JSON</a>
    </div>
    <div class="card-body">
        <div class="row g-3 mb-3">
            @foreach($resolution['sources'] as $source)
            <div class="col-md-6 col-xl-4">
                <div class="border rounded p-3 h-100">
                    <div class="eyebrow mb-1">{{ str($source['type'])->replace('_', ' ')->upper() }}</div>
                    <div class="fw-semibold">{{ $source['label'] }}</div>
                    @if(isset($source['group_name']))<div class="small text-secondary">{{ $source['group_name'] }}@if($source['depth']) · depth {{ $source['depth'] }}@endif</div>@endif
                    <div class="small mt-2">{{ count($source['permissions']) }} grant{{ count($source['permissions']) === 1 ? '' : 's' }}</div>
                </div>
            </div>
            @endforeach
        </div>

        <div class="table-responsive">
            <table class="table table-sm mb-0 card-responsive">
                <thead><tr><th>Permission</th><th>Description</th><th>Granted by</th></tr></thead>
                <tbody>
                    @foreach($permissionRegistry as $permission => $description)
                    @php
                        $granted = in_array('*', $resolution['effective_permissions'], true) || in_array($permission, $resolution['effective_permissions'], true);
                    @endphp
                    <tr class="{{ $granted ? '' : 'text-secondary' }}">
                        <td data-label="Permission"><code>{{ $permission }}</code></td>
                        <td data-label="Description">{{ $description }}</td>
                        <td data-label="Granted by">
                            @if($granted)
                                @if($permission === '*')
                                {{ implode(', ', $resolution['permission_sources']['*'] ?? []) }}
                                @elseif(isset($resolution['permission_sources'][$permission]))
                                {{ implode(', ', $resolution['permission_sources'][$permission]) }}
                                @else
                                Full-access wildcard
                                @endif
                            @else
                            <span class="text-secondary">Not granted</span>
                            @endif
                        </td>
                    </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>
</div>
@endsection
