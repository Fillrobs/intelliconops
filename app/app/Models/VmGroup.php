<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class VmGroup extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'name', 'slug', 'description', 'owner_user_id', 'cloud_account_id',
        'region', 'resource_group_name', 'monthly_budget',
    ];

    public function members()
    {
        return $this->belongsToMany(User::class)
            ->withPivot('role')
            ->withTimestamps();
    }

    public function owner()
    {
        return $this->belongsTo(User::class, 'owner_user_id');
    }

    public function cloudAccount()
    {
        return $this->belongsTo(CloudAccount::class);
    }

    public function virtualMachines()
    {
        return $this->hasMany(VirtualMachine::class);
    }

    public function blueprintAccesses()
    {
        return $this->hasMany(BlueprintGroupAccess::class);
    }

    public function roleFor(User $user): ?string
    {
        return $this->members->firstWhere('id', $user->id)?->pivot->role;
    }
}
