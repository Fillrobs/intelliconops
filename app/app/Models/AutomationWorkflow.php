<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class AutomationWorkflow extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'name', 'label', 'description', 'version', 'status', 'created_by', 'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'version' => 'integer',
        ];
    }

    public function versions()
    {
        return $this->hasMany(AutomationWorkflowVersion::class)->orderByDesc('version');
    }

    public function currentVersion()
    {
        return $this->hasOne(AutomationWorkflowVersion::class)->ofMany('version', 'max');
    }

    public function runs()
    {
        return $this->hasMany(AutomationRun::class);
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater()
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
