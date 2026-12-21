@extends('layouts.app')
@section('title', $group->name)
@section('content')
<div class="d-flex justify-content-between align-items-start gap-3 mb-4"><div><a href="{{ route('groups.index') }}" class="small text-decoration-none"><i class="bi bi-arrow-left"></i> VM groups</a><h1 class="page-title">{{ $group->name }}</h1><p class="text-secondary mb-0">{{ $group->description }}</p></div>@can('update', $group)<a href="{{ route('groups.edit', $group) }}" class="btn btn-outline-primary flex-shrink-0"><i class="bi bi-pencil me-1"></i>Edit group</a>@endcan</div>
<div class="row g-3">
<div class="col-lg-8"><div class="card panel-card"><div class="card-header"><h2 class="h5 mb-0">Virtual machines</h2></div><div class="table-responsive"><table class="table mb-0"><thead><tr><th>Name</th><th>Owner</th><th>Size</th><th>Status</th></tr></thead><tbody>@forelse($group->virtualMachines as $vm)<tr><td><a href="{{ route('virtual-machines.show',$vm) }}">{{ $vm->name }}</a></td><td>{{ $vm->owner->name }}</td><td><code>{{ $vm->size }}</code></td><td><span class="status status-{{ $vm->status }}">{{ $vm->status }}</span></td></tr>@empty<tr><td colspan="4" class="empty-state">No VMs in this group.</td></tr>@endforelse</tbody></table></div></div></div>
<div class="col-lg-4"><div class="card panel-card mb-3"><div class="card-header"><h2 class="h5 mb-0">Placement</h2></div><div class="card-body"><dl class="detail-list mb-0"><dt>Cloud account</dt><dd>{{ $group->cloudAccount->name }}</dd><dt>Provider</dt><dd class="text-capitalize">{{ $group->cloudAccount->provider }}</dd><dt>Region</dt><dd>{{ $group->region }}</dd><dt>Resource group</dt><dd>{{ $group->resource_group_name }}</dd><dt>Monthly budget</dt><dd>{{ $group->monthly_budget ? '£'.number_format($group->monthly_budget,2) : 'Not set' }}</dd></dl></div></div></div>
</div>
<div class="card panel-card mt-3"><div class="card-header d-flex justify-content-between align-items-center"><div><h2 class="h5 mb-0">Allowed published Blueprints</h2><p class="small text-secondary mb-0">Catalogue services assigned to this group.</p></div>@if(auth()->user()->hasPermission('blueprints.publish'))<a href="{{ route('catalogue.admin') }}" class="btn btn-sm btn-outline-primary">Catalogue Admin</a>@endif</div>
<div class="table-responsive"><table class="table align-middle mb-0"><thead><tr><th>Blueprint</th><th>Provider</th><th>Allowed roles</th><th></th></tr></thead><tbody>
@forelse($allowedBlueprints as $access)<tr><td><a href="{{ route('blueprints.show', $access->blueprint) }}" class="fw-semibold text-decoration-none">{{ $access->blueprint->label }}</a><div class="small text-secondary">v{{ $access->blueprint->version }}</div></td><td><span class="badge bg-info">{{ strtoupper($access->blueprint->provider) }}</span></td><td>@foreach($access->allowed_roles ?? [] as $role)<span class="badge bg-light text-dark me-1">{{ match($role) { 'vm_owner' => 'VM owner', 'vm_group_member' => 'Group member', 'vm_viewer' => 'Viewer', default => $role } }}</span>@endforeach</td><td class="text-end">@if($access->can_consume)<a href="{{ route('virtual-machines.create.by-provider', ['provider' => $access->blueprint->provider, 'blueprint' => $access->blueprint->name, 'group' => $group->id]) }}" class="btn btn-sm btn-primary">Request</a>@else<span class="small text-secondary">Your role cannot request</span>@endif</td></tr>
@empty<tr><td colspan="4" class="empty-state">No published Blueprints have been assigned to this group.</td></tr>@endforelse
</tbody></table></div></div>
<div class="card panel-card mt-3"><div class="card-header d-flex justify-content-between"><h2 class="h5 mb-0">Members</h2><span class="text-secondary small">{{ $group->members->count() }} people</span></div><div class="table-responsive"><table class="table mb-0"><thead><tr><th>Name</th><th>Email</th><th>Group role</th></tr></thead><tbody>@foreach($group->members as $member)<tr><td>{{ $member->name }}</td><td>{{ $member->email }}</td><td><span class="status">{{ str($member->pivot->role)->replace('_',' ') }}</span></td></tr>@endforeach</tbody></table></div>
@can('manageMembers', $group)
    @if($users->isNotEmpty())
        <div class="card-footer bg-white">
            <form method="post" action="{{ route('groups.members.store', $group) }}" class="row g-2 align-items-end">
                @csrf
                <div class="col-md-5">
                    <label class="form-label">User</label>
                    <select name="user_id" class="form-select">
                        @foreach($users as $user)
                            <option value="{{ $user->id }}">{{ $user->name }} · {{ $user->email }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-4">
                    <label class="form-label">Role</label>
                    <select name="role" class="form-select">
                        <option value="vm_owner">VM owner</option>
                        <option value="vm_group_member">VM group member</option>
                        <option value="vm_viewer">VM viewer</option>
                    </select>
                </div>
                <div class="col-md-3"><button class="btn btn-primary w-100">Add or update</button></div>
            </form>
        </div>
    @endif
@endcan
</div>
@endsection
