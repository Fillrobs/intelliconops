<?php

namespace App\Http\Controllers;

use App\Models\RbacGroup;
use App\Models\Role;
use App\Support\AdministratorGuard;
use App\Support\Audit;
use App\Support\PermissionRegistry;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class RoleController extends Controller
{
    public function __construct()
    {
        abort_unless(request()->user()?->hasPermission('*') ?? false, 403);
    }

    public function index()
    {
        $roles = Role::withCount('users')->orderBy('name')->get();
        $allPermissions = PermissionRegistry::categories();

        return view('roles.index', compact('roles', 'allPermissions'));
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:64', 'regex:/^[a-z][a-z0-9_]*$/', 'unique:roles,name'],
            'label' => ['required', 'string', 'max:128'],
            'description' => ['nullable', 'string', 'max:1000'],
            'permissions' => ['required', 'array', 'min:1'],
            'permissions.*' => ['string'],
        ]);

        $role = Role::create([
            'name' => $data['name'],
            'label' => $data['label'],
            'description' => $data['description'] ?? null,
            'permissions' => $data['permissions'],
            'is_system' => false,
        ]);

        Audit::record('role.created', $role, null, $role->toArray());

        return back()->with('success', "Role '{$data['label']}' created.");
    }

    public function update(Request $request, Role $role)
    {
        abort_if($role->is_system, 403, 'System roles cannot be modified.');

        $data = $request->validate([
            'label' => ['required', 'string', 'max:128'],
            'description' => ['nullable', 'string', 'max:1000'],
            'permissions' => ['required', 'array', 'min:1'],
            'permissions.*' => ['string'],
        ]);

        $before = $role->toArray();

        DB::transaction(function () use ($data, $role, $before) {
            $role->update([
                'label' => $data['label'],
                'description' => $data['description'] ?? null,
                'permissions' => $data['permissions'],
            ]);
            AdministratorGuard::ensureActiveAdministratorRemains();
            Audit::record('role.updated', $role, $before, $role->fresh()->toArray());
        });

        return back()->with('success', "Role '{$data['label']}' updated.");
    }

    public function destroy(Role $role)
    {
        abort_if($role->is_system, 403, 'System roles cannot be deleted.');
        abort_if($role->users()->count() > 0, 409, 'Cannot delete a role that is assigned to users. Reassign users first.');
        abort_if(RbacGroup::where('role_id', $role->id)->exists(), 409, 'Cannot delete a role that is assigned to an RBAC group. Reassign the group first.');

        $before = $role->toArray();
        $role->delete();
        Audit::record('role.deleted', $role, $before);

        return back()->with('success', "Role '{$role->label}' deleted.");
    }
}
