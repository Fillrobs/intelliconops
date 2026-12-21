@extends('layouts.app')

@section('title', 'RBAC Groups')
@section('content')
<div class="d-flex justify-content-between align-items-end mb-4">
    <div>
        <div class="eyebrow">ADMINISTRATION</div>
        <h1 class="page-title">RBAC groups</h1>
        <p class="text-secondary mb-0">Groups grant roles to direct members and inherit active parent-group roles. Groups can also be scoped to specific VM groups for resource visibility.</p>
    </div>
</div>

<div class="row g-3">
    <div class="col-lg-7">
        <div class="card panel-card">
            <div class="card-header"><h2 class="h6 mb-0">Existing groups</h2></div>
            <div class="table-responsive">
                <table class="table table-sm mb-0">
                    <thead><tr><th>Group</th><th>Role</th><th>Parent</th><th>Members</th><th>VM group scope</th><th>Status</th><th></th></tr></thead>
                    <tbody>
                        @forelse($groups as $group)
                        <tr>
                            <td>
                                <div class="fw-semibold">{{ $group->name }}</div>
                                @if($group->description)<div class="small text-secondary">{{ Str::limit($group->description, 60) }}</div>@endif
                            </td>
                            <td><span class="badge bg-info">{{ $group->role->label }}</span></td>
                            <td>
                                @if($group->parent)
                                <span class="badge bg-light text-dark">{{ $group->parent->name }}</span>
                                @else
                                <span class="text-secondary">Root</span>
                                @endif
                            </td>
                            <td>{{ $group->users_count }}</td>
                            <td>
                                @if($group->vmGroups->isEmpty())
                                    <span class="badge bg-light text-dark">All VM groups</span>
                                @else
                                    @foreach($group->vmGroups as $vg)
                                    <span class="badge bg-secondary me-1">{{ $vg->name }}</span>
                                    @endforeach
                                @endif
                            </td>
                            <td>
                                <span class="badge bg-{{ $group->is_active ? 'success' : 'secondary' }}">{{ $group->is_active ? 'Active' : 'Inactive' }}</span>
                            </td>
                            <td>
                                <div class="d-flex gap-1">
                                    <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-toggle="collapse" data-bs-target="#editGroup{{ $group->id }}">Edit</button>
                                    <form method="post" action="{{ route('rbac-groups.toggle', $group) }}">
                                        @csrf
                                        <button class="btn btn-sm btn-outline-{{ $group->is_active ? 'warning' : 'success' }}" title="{{ $group->is_active ? 'Deactivate' : 'Activate' }}">
                                            <i class="bi bi-{{ $group->is_active ? 'pause' : 'play' }}"></i>
                                        </button>
                                    </form>
                                    <form method="post" action="{{ route('rbac-groups.destroy', $group) }}" onsubmit="return confirm('Delete this RBAC group?')">
                                        @csrf @method('DELETE')
                                        <button class="btn btn-sm btn-outline-danger"><i class="bi bi-trash"></i></button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                        <tr class="collapse" id="editGroup{{ $group->id }}">
                            <td colspan="7" class="bg-light p-3">
                                <form method="post" action="{{ route('rbac-groups.update', $group) }}">
                                    @csrf @method('PUT')
                                    <div class="row g-2 mb-2">
                                        <div class="col-md-6">
                                            <label class="form-label small">Name</label>
                                            <input name="name" class="form-control form-control-sm" value="{{ $group->name }}" required>
                                        </div>
                                        <div class="col-md-6">
                                            <label class="form-label small">Role</label>
                                            <select name="role_id" class="form-select form-select-sm">
                                                @foreach($roles as $role)
                                                <option value="{{ $role->id }}" @selected($group->role_id === $role->id)>{{ $role->label }}</option>
                                                @endforeach
                                            </select>
                                        </div>
                                        <div class="col-md-6">
                                            <label class="form-label small">Parent group</label>
                                            <select name="parent_id" class="form-select form-select-sm">
                                                <option value="">None (root group)</option>
                                                @foreach($groups as $candidate)
                                                <option value="{{ $candidate->id }}"
                                                    @selected($group->parent_id === $candidate->id)
                                                    @disabled(in_array($candidate->id, $invalidParentIds[$group->id], true))>
                                                    {{ $candidate->name }} — {{ $candidate->role->label }}
                                                </option>
                                                @endforeach
                                            </select>
                                            <div class="form-text">Members inherit roles from every active parent in the chain.</div>
                                        </div>
                                    </div>
                                    <div class="mb-2">
                                        <label class="form-label small">Description</label>
                                        <textarea name="description" class="form-control form-control-sm" rows="1">{{ $group->description }}</textarea>
                                    </div>
                                    <div class="row g-2">
                                        <div class="col-md-6">
                                            <label class="form-label small">Members</label>
                                            <select name="user_ids[]" class="form-select form-select-sm" multiple size="5">
                                                @foreach($allUsers as $u)
                                                <option value="{{ $u->id }}" @selected($group->users->contains($u))>{{ $u->name }} ({{ $u->email }})</option>
                                                @endforeach
                                            </select>
                                        </div>
                                        <div class="col-md-6">
                                            <label class="form-label small">VM group scope (leave empty = all)</label>
                                            <select name="vm_group_ids[]" class="form-select form-select-sm" multiple size="5">
                                                @foreach($allVmGroups as $vg)
                                                <option value="{{ $vg->id }}" @selected($group->vmGroups->contains($vg))>{{ $vg->name }}</option>
                                                @endforeach
                                            </select>
                                            <div class="form-text">Restrict this RBAC group to only see VMs in selected VM groups.</div>
                                        </div>
                                    </div>
                                    <button type="submit" class="btn btn-primary btn-sm mt-2">Save changes</button>
                                </form>
                            </td>
                        </tr>
                        @empty
                        <tr><td colspan="7" class="text-center text-secondary py-3">No RBAC groups defined.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <div class="col-lg-5">
        <div class="card panel-card mb-3">
            <div class="card-header"><h2 class="h6 mb-0">Effective permissions audit</h2></div>
            <div class="card-body">
                <p class="small text-secondary">Inspect a user's direct, group, and inherited permission sources with a registry diff.</p>
                <div class="list-group list-group-flush">
                    @foreach($allUsers as $u)
                    <a href="{{ route('users.show', $u) }}" class="list-group-item list-group-item-action px-0 d-flex justify-content-between align-items-center">
                        <span><span class="fw-semibold">{{ $u->name }}</span><span class="d-block small text-secondary">{{ $u->email }}</span></span>
                        <span class="btn btn-sm btn-outline-secondary">Manage</span>
                    </a>
                    @endforeach
                </div>
            </div>
        </div>

        <div class="card panel-card">
            <div class="card-header"><h2 class="h6 mb-0">Create RBAC group</h2></div>
            <div class="card-body">
                <form method="post" action="{{ route('rbac-groups.store') }}">
                    @csrf
                    <div class="mb-2">
                        <label class="form-label small">Name</label>
                        <input name="name" class="form-control form-control-sm" required placeholder="e.g. Production Operations">
                    </div>
                    <div class="mb-2">
                        <label class="form-label small">Slug</label>
                        <input name="slug" class="form-control form-control-sm font-monospace" required pattern="[a-z][a-z0-9-]*" placeholder="e.g. prod-ops">
                    </div>
                    <div class="mb-2">
                        <label class="form-label small">Description</label>
                        <textarea name="description" class="form-control form-control-sm" rows="1"></textarea>
                    </div>
                    <div class="mb-2">
                        <label class="form-label small">Assigned role</label>
                        <select name="role_id" class="form-select form-select-sm" required>
                            <option value="">Select a role…</option>
                            @foreach($roles as $role)
                            <option value="{{ $role->id }}">{{ $role->label }} @if($role->is_system)(system)@endif</option>
                            @endforeach
                        </select>
                        <div class="form-text">All members of this group inherit this role's permissions.</div>
                    </div>
                    <div class="mb-2">
                        <label class="form-label small">Parent group (optional)</label>
                        <select name="parent_id" class="form-select form-select-sm">
                            <option value="">None (root group)</option>
                            @foreach($groups as $group)
                            <option value="{{ $group->id }}">{{ $group->name }} — {{ $group->role->label }}</option>
                            @endforeach
                        </select>
                        <div class="form-text">Members also inherit the roles of active parent groups.</div>
                    </div>
                    <div class="mb-2">
                        <label class="form-label small">Members</label>
                        <select name="user_ids[]" class="form-select form-select-sm" multiple size="4">
                            @foreach($allUsers as $u)
                            <option value="{{ $u->id }}">{{ $u->name }} ({{ $u->email }})</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="mb-2">
                        <label class="form-label small">VM group scope (optional)</label>
                        <select name="vm_group_ids[]" class="form-select form-select-sm" multiple size="4">
                            @foreach($allVmGroups as $vg)
                            <option value="{{ $vg->id }}">{{ $vg->name }}</option>
                            @endforeach
                        </select>
                        <div class="form-text">Leave empty to grant visibility to ALL VM groups.</div>
                    </div>
                    <button type="submit" class="btn btn-primary btn-sm w-100">Create RBAC group</button>
                </form>
            </div>
        </div>
    </div>
</div>
@endsection
