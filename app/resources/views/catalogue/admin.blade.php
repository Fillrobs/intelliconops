@extends('layouts.app')
@section('title', 'Catalogue Admin')
@section('content')
<div class="d-flex flex-wrap justify-content-between align-items-end gap-3 mb-4"><div><div class="eyebrow">GOVERNANCE</div><h1 class="page-title">Catalogue Admin</h1><p class="text-secondary mb-0">For each published Blueprint, select the allowed VM groups and at least one group role, then save. Uncheck a group to revoke access. Only enabled cloud accounts matching the Blueprint provider can be allowed.</p></div><a href="{{ route('catalogue.index') }}" class="btn btn-outline-secondary">View catalogue</a></div>

@forelse($blueprints as $blueprint)
@php($configured = $blueprint->groupAccesses->keyBy('vm_group_id'))
<div class="card panel-card mb-3">
    <div class="card-header d-flex justify-content-between align-items-center"><div><h2 class="h5 mb-0">{{ $blueprint->label }}</h2><span class="small text-secondary">v{{ $blueprint->version }} · {{ strtoupper($blueprint->provider) }}</span></div><a href="{{ route('blueprints.studio', $blueprint) }}" class="btn btn-sm btn-outline-secondary">Studio</a></div>
    <form method="post" action="{{ route('catalogue.admin.update', $blueprint) }}">@csrf @method('PUT')
        <input type="hidden" name="access_blueprint_id" value="{{ $blueprint->id }}">
        <div class="table-responsive"><table class="table align-middle mb-0"><thead><tr><th>Allowed</th><th>VM group</th><th>Cloud account</th><th>Permitted group roles</th></tr></thead><tbody>
        @forelse($groups->where('cloudAccount.provider', $blueprint->provider) as $group)
        @php($entry = $configured->get($group->id))
        @php($restoreInput = (string) old('access_blueprint_id') === (string) $blueprint->id)
        @php($allowed = $restoreInput ? old("groups.{$group->id}.enabled", false) : (bool) $entry)
        @php($allowedRoles = $restoreInput ? old("groups.{$group->id}.roles", []) : ($entry?->allowed_roles ?? []))
        <tr><td><input class="form-check-input" type="checkbox" name="groups[{{ $group->id }}][enabled]" value="1" aria-label="Allow {{ $group->name }}" @checked($allowed)></td><td><a href="{{ route('groups.show', $group) }}">{{ $group->name }}</a></td><td>{{ $group->cloudAccount->name }} @if(!$group->cloudAccount->enabled)<span class="badge bg-warning text-dark">Disabled</span>@endif</td><td>@foreach($roles as $role)<label class="form-check form-check-inline mb-0"><input class="form-check-input" type="checkbox" name="groups[{{ $group->id }}][roles][]" value="{{ $role->value }}" @checked(is_array($allowedRoles) && in_array($role->value, $allowedRoles, true))><span class="form-check-label">{{ match($role) { \App\Enums\GroupRole::Owner => 'VM owner', \App\Enums\GroupRole::Member => 'Group member', \App\Enums\GroupRole::Viewer => 'Viewer' } }}</span></label>@endforeach</td></tr>
        @empty<tr><td colspan="4" class="empty-state">No {{ strtoupper($blueprint->provider) }} VM groups are available.</td></tr>@endforelse
        </tbody></table></div>
        <div class="card-footer bg-white text-end"><button class="btn btn-primary">Save catalogue access</button></div>
    </form>
</div>
@empty
<div class="alert alert-info">Publish a Blueprint before assigning catalogue access.</div>
@endforelse
@endsection
