<?php

namespace App\Http\Controllers;

use App\Enums\GroupRole;
use App\Models\CloudAccount;
use App\Models\User;
use App\Models\VmGroup;
use App\Services\BlueprintCatalogueAccess;
use App\Support\Audit;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class VmGroupController extends Controller
{
    public function index(Request $request)
    {
        $groups = $request->user()->isAdministrator()
            ? VmGroup::query()
            : $request->user()->vmGroups();

        return view('groups.index', [
            'groups' => $groups->with(['owner', 'cloudAccount'])->withCount('virtualMachines')->orderBy('name')->get(),
        ]);
    }

    public function create(Request $request)
    {
        $this->authorize('create', VmGroup::class);

        $accounts = CloudAccount::where('enabled', true)->orderBy('name')->get();

        // If a specific account was pre-selected via URL (e.g. from the cloud accounts index),
        // include it even when disabled so the user can still create a group for it.
        $preselectedId = $request->integer('cloud_account_id');
        if ($preselectedId && ! $accounts->contains('id', $preselectedId)) {
            $preselected = CloudAccount::find($preselectedId);
            if ($preselected) {
                $accounts = $accounts->push($preselected)->sortBy('name')->values();
            }
        }

        $providers = $this->providerConfig();

        return view('groups.create', [
            'accounts' => $accounts,
            'owners' => $this->eligibleOwners(),
            'selectedAccountId' => $preselectedId,
            'providers' => $providers,
            'accountProviders' => $accounts->mapWithKeys(fn (CloudAccount $a) => [$a->id => $a->provider])->all(),
            'accountRegions' => $accounts->mapWithKeys(function (CloudAccount $a) use ($providers) {
                $default = $providers[$a->provider]['default_region'] ?? 'uksouth';
                $region = match ($a->provider) {
                    'azure' => $a->settings['connectivity_config']['location'] ?? $default,
                    'aws' => $a->settings['aws_default_region'] ?? $default,
                    'gcp' => $a->settings['gcp_default_region'] ?? $default,
                    default => $default,
                };

                return [$a->id => $region];
            })->all(),
        ]);
    }

    private function providerConfig(): array
    {
        $path = config_path('cloud-providers.json');
        if (! file_exists($path)) {
            return [];
        }
        $all = json_decode(file_get_contents($path), true);

        return $all['providers'] ?? [];
    }

    public function store(Request $request)
    {
        $this->authorize('create', VmGroup::class);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100', 'unique:vm_groups'],
            'description' => ['nullable', 'string', 'max:2000'],
            'owner_user_id' => $this->ownerRules(),
            'cloud_account_id' => ['required', 'exists:cloud_accounts,id'],
            'region' => ['required', 'string', 'max:100'],
            'resource_group_name' => ['required', 'string', 'max:90'],
            'monthly_budget' => ['nullable', 'numeric', 'min:0'],
        ]);
        $group = VmGroup::create([...$data, 'slug' => Str::slug($data['name'])]);
        $group->members()->attach($data['owner_user_id'], ['role' => GroupRole::Owner->value]);
        Audit::record('group.created', $group, null, $group->toArray());

        return redirect()->route('groups.show', $group)->with('success', 'VM group created.');
    }

    public function show(VmGroup $group, BlueprintCatalogueAccess $catalogueAccess)
    {
        $group->load(['owner', 'cloudAccount', 'members', 'virtualMachines.owner', 'blueprintAccesses.blueprint.currentVersion']);
        $this->authorize('view', $group);
        $allowedBlueprints = $group->blueprintAccesses
            ->filter(fn ($entry) => $entry->blueprint?->isRequestable()
                && $entry->blueprint->provider === $group->cloudAccount->provider)
            ->map(function ($entry) use ($catalogueAccess, $group) {
                $entry->can_consume = $catalogueAccess->canConsume($entry->blueprint, $group, auth()->user());

                return $entry;
            });

        return view('groups.show', [
            'group' => $group,
            'allowedBlueprints' => $allowedBlueprints,
            'users' => auth()->user()->can('manageMembers', $group)
                ? User::where('active', true)->orderBy('name')->get()
                : collect(),
        ]);
    }

    public function edit(VmGroup $group)
    {
        $group->load('members');
        $this->authorize('update', $group);

        return view('groups.edit', [
            'group' => $group,
            'accounts' => CloudAccount::where('enabled', true)->orderBy('name')->get(),
            'owners' => $this->eligibleOwners(),
        ]);
    }

    public function update(Request $request, VmGroup $group)
    {
        $group->load('members');
        $this->authorize('update', $group);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100', Rule::unique('vm_groups')->ignore($group)],
            'description' => ['nullable', 'string', 'max:2000'],
            'owner_user_id' => $this->ownerRules(),
            'cloud_account_id' => ['required', Rule::exists('cloud_accounts', 'id')->where('enabled', true)],
            'region' => ['required', 'string', 'max:100'],
            'resource_group_name' => ['required', 'string', 'max:90'],
            'monthly_budget' => ['nullable', 'numeric', 'min:0'],
        ]);

        $before = $group->toArray();
        $previousOwnerId = $group->owner_user_id;
        $group->update([...$data, 'slug' => Str::slug($data['name'])]);
        $group->members()->syncWithoutDetaching([$data['owner_user_id'] => ['role' => GroupRole::Owner->value]]);
        if ((int) $previousOwnerId !== (int) $data['owner_user_id']) {
            $group->members()->updateExistingPivot($previousOwnerId, ['role' => GroupRole::Member->value]);
        }
        Audit::record('group.updated', $group, $before, $group->fresh()->toArray());

        return redirect()->route('groups.show', $group)->with('success', 'VM group updated.');
    }

    public function addMember(Request $request, VmGroup $group)
    {
        $group->load('members');
        $this->authorize('manageMembers', $group);
        $data = $request->validate([
            'user_id' => ['required', 'exists:users,id'],
            'role' => ['required', Rule::enum(GroupRole::class)],
        ]);
        $group->members()->syncWithoutDetaching([$data['user_id'] => ['role' => $data['role']]]);
        Audit::record('group.member_saved', $group, null, $data);

        return back()->with('success', 'Group membership saved.');
    }

    private function eligibleOwners()
    {
        return User::with(['role', 'rbacGroups.role'])
            ->where('active', true)
            ->orderBy('name')
            ->get()
            ->filter(fn (User $user) => $user->hasAnyPermission(['*', 'vm_groups.update']))
            ->values();
    }

    private function ownerRules(): array
    {
        return [
            'required',
            Rule::exists('users', 'id')->where(fn ($query) => $query->where('active', true)),
            function (string $attribute, mixed $value, \Closure $fail): void {
                $owner = User::find($value);
                if (! $owner?->hasAnyPermission(['*', 'vm_groups.update'])) {
                    $fail('The selected owner must have permission to manage VM groups.');
                }
            },
        ];
    }
}
