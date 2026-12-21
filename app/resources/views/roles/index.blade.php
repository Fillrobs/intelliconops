@extends('layouts.app')

@section('title', 'Roles & Permissions')
@section('content')
<div class="d-flex justify-content-between align-items-end mb-4">
    <div>
        <div class="eyebrow">ADMINISTRATION</div>
        <h1 class="page-title">Roles &amp; permissions</h1>
        <p class="text-secondary mb-0">Define custom roles with granular permission sets. System roles (grey) are built-in and cannot be deleted.</p>
    </div>
</div>

<div class="row g-3">
    <div class="col-lg-7">
        <div class="card panel-card">
            <div class="card-header"><h2 class="h6 mb-0">Existing roles</h2></div>
            <div class="table-responsive">
                <table class="table table-sm mb-0 card-responsive">
                    <thead><tr><th>Role</th><th>Machine name</th><th>Users</th><th>Permissions</th><th></th></tr></thead>
                    <tbody>
                        @forelse($roles as $role)
                        <tr class="{{ $role->is_system ? 'table-secondary' : '' }}">
                            <td data-label="Role" class="fw-semibold">{{ $role->label }} @if($role->is_system)<span class="badge bg-secondary">system</span>@endif</td>
                            <td data-label="Name"><code>{{ $role->name }}</code></td>
                            <td data-label="Users">{{ $role->users_count }}</td>
                            <td data-label="Permissions">
                                <div class="permission-badges">
                                    @foreach(array_slice($role->permissions, 0, 4) as $p)
                                    <span class="badge bg-light text-dark">{{ $p }}</span>
                                    @endforeach
                                    @if(count($role->permissions) > 4)
                                    <span class="badge bg-secondary">+{{ count($role->permissions) - 4 }}</span>
                                    @endif
                                </div>
                            </td>
                            <td data-label="Actions">
                                @if(!$role->is_system)
                                <div class="d-flex gap-1">
                                    <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-toggle="collapse" data-bs-target="#editRole{{ $role->id }}">Edit</button>
                                    @if($role->users_count === 0)
                                    <form method="post" action="{{ route('roles.destroy', $role) }}" onsubmit="return confirm('Delete this role?')">
                                        @csrf @method('DELETE')
                                        <button class="btn btn-sm btn-outline-danger">Delete</button>
                                    </form>
                                    @endif
                                </div>
                                @endif
                            </td>
                        </tr>
                        @if(!$role->is_system)
                        <tr class="collapse" id="editRole{{ $role->id }}">
                            <td colspan="5" class="bg-light p-3">
                                <form method="post" action="{{ route('roles.update', $role) }}">
                                    @csrf @method('PUT')
                                    <div class="row g-2 mb-2">
                                        <div class="col-md-6">
                                            <label class="form-label small">Label</label>
                                            <input name="label" class="form-control form-control-sm" value="{{ $role->label }}" required>
                                        </div>
                                    </div>
                                    <label class="form-label small">Permissions</label>
                                    <div class="row g-1">
                                        @foreach($allPermissions as $category => $perms)
                                        <div class="col-12"><strong class="small">{{ $category }}</strong></div>
                                        @foreach($perms as $permKey => $permLabel)
                                        <div class="col-md-6">
                                            <div class="form-check">
                                                <input class="form-check-input" type="checkbox" name="permissions[]" value="{{ $permKey }}" id="edit_{{ $role->id }}_{{ str_replace('.','_',$permKey) }}" @checked(in_array($permKey, $role->permissions))>
                                                <label class="form-check-label small" for="edit_{{ $role->id }}_{{ str_replace('.','_',$permKey) }}">{{ $permLabel }} <code class="text-secondary">{{ $permKey }}</code></label>
                                            </div>
                                        </div>
                                        @endforeach
                                        @endforeach
                                    </div>
                                    <button type="submit" class="btn btn-primary btn-sm mt-2">Save</button>
                                </form>
                            </td>
                        </tr>
                        @endif
                        @empty
                        <tr><td colspan="5" class="text-center text-secondary py-3">No roles defined. Seed the database first.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <div class="col-lg-5">
        <div class="card panel-card">
            <div class="card-header"><h2 class="h6 mb-0">Create custom role</h2></div>
            <div class="card-body">
                <form method="post" action="{{ route('roles.store') }}">
                    @csrf
                    <div class="mb-2">
                        <label class="form-label small">Machine name</label>
                        <input name="name" class="form-control form-control-sm font-monospace" required pattern="[a-z][a-z0-9_]*" placeholder="e.g. finops_viewer">
                        <div class="form-text">Lowercase, no spaces. Cannot be changed later.</div>
                    </div>
                    <div class="mb-2">
                        <label class="form-label small">Display label</label>
                        <input name="label" class="form-control form-control-sm" required placeholder="e.g. FinOps Viewer">
                    </div>
                    <div class="mb-2">
                        <label class="form-label small">Description</label>
                        <textarea name="description" class="form-control form-control-sm" rows="2"></textarea>
                    </div>
                    <label class="form-label small">Permissions</label>
                    <div class="row g-1 mb-2">
                        @foreach($allPermissions as $category => $perms)
                        <div class="col-12"><strong class="small">{{ $category }}</strong></div>
                        @foreach($perms as $permKey => $permLabel)
                        <div class="col-md-6">
                            <div class="form-check">
                                <input class="form-check-input" type="checkbox" name="permissions[]" value="{{ $permKey }}" id="new_{{ str_replace('.','_',$permKey) }}">
                                <label class="form-check-label small" for="new_{{ str_replace('.','_',$permKey) }}">{{ $permLabel }}</label>
                            </div>
                        </div>
                        @endforeach
                        @endforeach
                    </div>
                    <button type="submit" class="btn btn-primary btn-sm w-100">Create role</button>
                </form>
            </div>
        </div>
    </div>
</div>
@endsection
