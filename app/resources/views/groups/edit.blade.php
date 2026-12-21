@extends('layouts.app')
@section('title', 'Edit '.$group->name)
@section('content')
<div class="row justify-content-center"><div class="col-xl-8">
<div class="mb-4"><div class="eyebrow">PLACEMENT AND OWNERSHIP</div><h1 class="page-title">Edit VM group</h1><p class="text-secondary mb-0">Choose the cloud account that identifies the Azure subscription used for this group.</p></div>
<form method="post" action="{{ route('groups.update', $group) }}">@csrf @method('PUT')<div class="card panel-card"><div class="card-body p-4 row g-3">
<div class="col-md-6"><label class="form-label">Name</label><input class="form-control" name="name" value="{{ old('name', $group->name) }}" required></div>
<div class="col-md-6"><label class="form-label">Owner</label><select class="form-select" name="owner_user_id">@foreach($owners as $owner)<option value="{{ $owner->id }}" @selected((int) old('owner_user_id', $group->owner_user_id) === $owner->id)>{{ $owner->name }}</option>@endforeach</select></div>
<div class="col-12"><label class="form-label">Description</label><textarea class="form-control" name="description">{{ old('description', $group->description) }}</textarea></div>
<div class="col-md-6"><label class="form-label">Cloud account / subscription</label><select class="form-select" name="cloud_account_id">@foreach($accounts as $account)<option value="{{ $account->id }}" @selected((int) old('cloud_account_id', $group->cloud_account_id) === $account->id)>{{ $account->name }} ({{ $account->provider }}{{ $account->subscription_id ? ' · '.$account->subscription_id : '' }})</option>@endforeach</select><div class="form-text">Azure resources will be created in this account's subscription.</div></div>
<div class="col-md-6"><label class="form-label">Region</label><input class="form-control" name="region" value="{{ old('region', $group->region) }}" required></div>
<div class="col-md-8"><label class="form-label">Azure resource group name</label><input class="form-control" name="resource_group_name" value="{{ old('resource_group_name', $group->resource_group_name) }}" required><div class="form-text">IntelliconOps creates this resource group in the selected subscription when the first VM is built.</div></div>
<div class="col-md-4"><label class="form-label">Monthly budget</label><div class="input-group"><span class="input-group-text">£</span><input type="number" step=".01" min="0" class="form-control" name="monthly_budget" value="{{ old('monthly_budget', $group->monthly_budget) }}"></div></div>
</div><div class="card-footer bg-white text-end"><a href="{{ route('groups.show', $group) }}" class="btn btn-outline-secondary me-2">Cancel</a><button class="btn btn-primary">Update group</button></div></div></form>
</div></div>
@endsection
