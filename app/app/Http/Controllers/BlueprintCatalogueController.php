<?php

namespace App\Http\Controllers;

use App\Enums\GroupRole;
use App\Models\Blueprint;
use App\Models\BlueprintGroupAccess;
use App\Models\VmGroup;
use App\Services\BlueprintCatalogueAccess;
use App\Support\Audit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class BlueprintCatalogueController extends Controller
{
    public function index(Request $request, BlueprintCatalogueAccess $access)
    {
        $blueprints = Blueprint::query()
            ->where(fn ($query) => $query->where('status', 'published')->orWhere(fn ($query) => $query->where('status', 'draft')->whereNotNull('base_version')))
            ->with(['currentVersion', 'groupAccesses.group.cloudAccount'])
            ->orderBy('category')
            ->orderBy('sort_order')
            ->get()
            ->map(function (Blueprint $blueprint) use ($request, $access) {
                $blueprint->setRelation('eligibleGroups', $access->eligibleGroups($blueprint, $request->user()));
                $blueprint->setRelation('catalogueVersion', $blueprint->requestableVersion());

                return $blueprint;
            })
            ->filter(fn (Blueprint $blueprint) => $blueprint->eligibleGroups->isNotEmpty())
            ->groupBy('category');

        return view('catalogue.index', compact('blueprints'));
    }

    public function admin(Request $request)
    {
        abort_unless($request->user()->hasPermission('blueprints.publish'), 403);

        return view('catalogue.admin', [
            'blueprints' => Blueprint::query()
                ->where('status', 'published')
                ->with(['groupAccesses', 'currentVersion'])
                ->orderBy('label')
                ->get(),
            'groups' => VmGroup::query()->with('cloudAccount')->orderBy('name')->get(),
            'roles' => [GroupRole::Owner, GroupRole::Member],
        ]);
    }

    public function update(Request $request, Blueprint $blueprint)
    {
        abort_unless($request->user()->hasPermission('blueprints.publish'), 403);
        abort_unless($blueprint->status === 'published', 409, 'Only published Blueprints can be added to the catalogue.');

        $data = $request->validate([
            'groups' => ['nullable', 'array'],
            'groups.*' => ['array'],
            'groups.*.enabled' => ['nullable', 'boolean'],
            'groups.*.roles' => ['nullable', 'array'],
            'groups.*.roles.*' => ['string', Rule::in([GroupRole::Owner->value, GroupRole::Member->value])],
        ]);
        foreach ($data['groups'] ?? [] as $groupId => $definition) {
            if (($definition['enabled'] ?? false) && empty($definition['roles'])) {
                throw ValidationException::withMessages([
                    "groups.{$groupId}.roles" => 'Select at least one permitted role for every allowed VM group.',
                ]);
            }
        }
        $selected = collect($data['groups'] ?? [])
            ->filter(fn (array $definition) => (bool) ($definition['enabled'] ?? false))
            ->map(fn (array $definition) => array_values(array_unique($definition['roles'])));
        $groups = VmGroup::query()
            ->with('cloudAccount')
            ->whereIn('id', $selected->keys()->map(fn ($id) => (int) $id))
            ->get()
            ->keyBy('id');

        foreach ($selected as $groupId => $roles) {
            $group = $groups->get((int) $groupId);
            if (! ctype_digit((string) $groupId) || ! $group || ! $group->cloudAccount?->enabled || $group->cloudAccount->provider !== $blueprint->provider) {
                throw ValidationException::withMessages([
                    'groups' => 'Allowed catalogue groups must use an enabled cloud account matching the Blueprint provider.',
                ]);
            }
        }

        $before = $blueprint->groupAccesses()->get()->mapWithKeys(
            fn (BlueprintGroupAccess $item) => [$item->vm_group_id => $item->allowed_roles]
        )->all();
        DB::transaction(function () use ($blueprint, $selected): void {
            $blueprint->groupAccesses()->delete();
            foreach ($selected as $groupId => $roles) {
                $blueprint->groupAccesses()->create([
                    'vm_group_id' => (int) $groupId,
                    'allowed_roles' => $roles,
                ]);
            }
        });
        Audit::record('blueprint.catalogue_access_updated', $blueprint, $before, $selected->all());

        return back()->with('success', "Catalogue access updated for {$blueprint->label}.");
    }
}
