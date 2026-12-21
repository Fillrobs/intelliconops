<?php

namespace App\Http\Controllers;

use App\Models\RbacGroup;
use App\Models\Role;
use App\Models\User;
use App\Models\VmGroup;
use App\Support\AdministratorGuard;
use App\Support\Audit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class RbacGroupController extends Controller
{
    public function __construct()
    {
        abort_unless(request()->user()?->hasPermission('*') ?? false, 403);
    }

    public function index()
    {
        $groups = RbacGroup::with(['role', 'parent.role', 'users', 'vmGroups'])
            ->withCount('users')
            ->orderBy('name')
            ->get();
        $roles = Role::orderBy('label')->get();
        $allUsers = User::orderBy('name')->get();
        $allVmGroups = VmGroup::orderBy('name')->get();
        $invalidParentIds = $groups->mapWithKeys(fn (RbacGroup $group) => [
            $group->id => [$group->id, ...$group->descendantIds()],
        ]);

        return view('rbac-groups.index', compact('groups', 'roles', 'allUsers', 'allVmGroups', 'invalidParentIds'));
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:128'],
            'slug' => ['required', 'string', 'max:64', 'regex:/^[a-z][a-z0-9-]*$/', 'unique:rbac_groups,slug'],
            'description' => ['nullable', 'string', 'max:1000'],
            'role_id' => ['required', 'exists:roles,id'],
            'parent_id' => ['nullable', 'exists:rbac_groups,id'],
            'user_ids' => ['nullable', 'array'],
            'user_ids.*' => ['exists:users,id'],
            'vm_group_ids' => ['nullable', 'array'],
            'vm_group_ids.*' => ['exists:vm_groups,id'],
        ]);

        $group = RbacGroup::create([
            'name' => $data['name'],
            'slug' => $data['slug'],
            'description' => $data['description'] ?? null,
            'role_id' => $data['role_id'],
            'parent_id' => $data['parent_id'] ?? null,
            'is_active' => true,
        ]);

        if (! empty($data['user_ids'])) {
            $group->users()->sync($data['user_ids']);
        }

        if (! empty($data['vm_group_ids'])) {
            $group->vmGroups()->sync($data['vm_group_ids']);
        }

        Audit::record('rbac_group.created', $group, null, $this->snapshot($group));

        return back()->with('success', "RBAC group '{$data['name']}' created.");
    }

    public function update(Request $request, RbacGroup $rbacGroup)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:128'],
            'description' => ['nullable', 'string', 'max:1000'],
            'role_id' => ['required', 'exists:roles,id'],
            'parent_id' => ['nullable', 'exists:rbac_groups,id'],
            'user_ids' => ['nullable', 'array'],
            'user_ids.*' => ['exists:users,id'],
            'vm_group_ids' => ['nullable', 'array'],
            'vm_group_ids.*' => ['exists:vm_groups,id'],
        ]);

        $parentId = isset($data['parent_id']) ? (int) $data['parent_id'] : null;

        if ($rbacGroup->wouldCreateCycle($parentId)) {
            throw ValidationException::withMessages([
                'parent_id' => 'The selected parent would create a cycle in the RBAC group hierarchy.',
            ]);
        }

        $before = $this->snapshot($rbacGroup);

        DB::transaction(function () use ($data, $parentId, $rbacGroup, $before) {
            $rbacGroup->update([
                'name' => $data['name'],
                'description' => $data['description'] ?? null,
                'role_id' => $data['role_id'],
                'parent_id' => $parentId,
            ]);

            $rbacGroup->users()->sync($data['user_ids'] ?? []);
            $rbacGroup->vmGroups()->sync($data['vm_group_ids'] ?? []);
            AdministratorGuard::ensureActiveAdministratorRemains();
            Audit::record('rbac_group.updated', $rbacGroup, $before, $this->snapshot($rbacGroup->fresh()));
        });

        return back()->with('success', "RBAC group '{$data['name']}' updated.");
    }

    public function toggle(RbacGroup $rbacGroup)
    {
        $before = $this->snapshot($rbacGroup);

        DB::transaction(function () use ($rbacGroup, $before) {
            $rbacGroup->update(['is_active' => ! $rbacGroup->is_active]);
            AdministratorGuard::ensureActiveAdministratorRemains();
            Audit::record('rbac_group.toggled', $rbacGroup, $before, $this->snapshot($rbacGroup->fresh()));
        });

        return back()->with('success', $rbacGroup->is_active
            ? "RBAC group '{$rbacGroup->name}' activated."
            : "RBAC group '{$rbacGroup->name}' deactivated.");
    }

    public function destroy(RbacGroup $rbacGroup)
    {
        $before = $this->snapshot($rbacGroup);

        DB::transaction(function () use ($rbacGroup, $before) {
            $rbacGroup->delete();
            AdministratorGuard::ensureActiveAdministratorRemains();
            Audit::record('rbac_group.deleted', $rbacGroup, $before);
        });

        return back()->with('success', "RBAC group '{$rbacGroup->name}' deleted.");
    }

    private function snapshot(RbacGroup $group): array
    {
        $group->load(['users:id', 'vmGroups:id']);

        return [
            'name' => $group->name,
            'slug' => $group->slug,
            'role_id' => $group->role_id,
            'parent_id' => $group->parent_id,
            'is_active' => $group->is_active,
            'user_ids' => $group->users->pluck('id')->sort()->values()->all(),
            'vm_group_ids' => $group->vmGroups->pluck('id')->sort()->values()->all(),
        ];
    }
}
