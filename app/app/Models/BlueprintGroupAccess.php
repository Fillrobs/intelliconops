<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BlueprintGroupAccess extends Model
{
    protected $table = 'blueprint_group_access';

    protected $fillable = ['blueprint_id', 'vm_group_id', 'allowed_roles'];

    protected function casts(): array
    {
        return ['allowed_roles' => 'array'];
    }

    public function blueprint()
    {
        return $this->belongsTo(Blueprint::class);
    }

    public function group()
    {
        return $this->belongsTo(VmGroup::class, 'vm_group_id');
    }
}
