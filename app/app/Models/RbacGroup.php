<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class RbacGroup extends Model
{
    protected $fillable = ['name', 'slug', 'description', 'role_id', 'parent_id', 'is_active'];

    protected $casts = [
        'is_active' => 'boolean',
    ];

    public function role()
    {
        return $this->belongsTo(Role::class);
    }

    public function users()
    {
        return $this->belongsToMany(User::class)->withTimestamps();
    }

    public function parent()
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    public function children()
    {
        return $this->hasMany(self::class, 'parent_id');
    }

    /** @return BelongsToMany<VmGroup, $this> */
    public function vmGroups(): BelongsToMany
    {
        return $this->belongsToMany(VmGroup::class, 'rbac_group_vm_group');
    }

    /**
     * IDs of VM groups this RBAC group can see.
     * Returns null if unscoped (can see all).
     */
    public function visibleVmGroupIds(): ?array
    {
        $ids = $this->vmGroups()->pluck('vm_groups.id')->toArray();

        return empty($ids) ? null : $ids;
    }

    /**
     * Determine whether assigning the proposed parent would introduce a cycle.
     */
    public function wouldCreateCycle(?int $proposedParentId): bool
    {
        if ($proposedParentId === null) {
            return false;
        }

        $visited = [];
        $currentId = $proposedParentId;

        while ($currentId !== null) {
            if ($currentId === $this->getKey() || isset($visited[$currentId])) {
                return true;
            }

            $visited[$currentId] = true;
            $currentId = self::query()->whereKey($currentId)->value('parent_id');
        }

        return false;
    }

    /** @return array<int> */
    public function descendantIds(): array
    {
        $descendants = [];
        $pending = [$this->getKey()];

        while ($pending !== []) {
            $childIds = self::query()->whereIn('parent_id', $pending)->pluck('id')->all();
            $childIds = array_values(array_diff($childIds, $descendants));

            if ($childIds === []) {
                break;
            }

            $descendants = array_values(array_unique([...$descendants, ...$childIds]));
            $pending = $childIds;
        }

        return $descendants;
    }
}
