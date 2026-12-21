<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BlueprintAiGeneration extends Model
{
    protected $fillable = [
        'blueprint_id', 'user_id', 'generator', 'model', 'prompt_sha256',
        'knowledge_source_ids', 'iac_module_refs', 'output_checksum', 'llm_request_snapshot',
        'llm_request_checksum', 'status', 'validation_errors',
    ];

    protected $hidden = ['llm_request_snapshot'];

    protected function casts(): array
    {
        return [
            'knowledge_source_ids' => 'array',
            'iac_module_refs' => 'array',
            'llm_request_snapshot' => 'encrypted:array',
            'validation_errors' => 'array',
        ];
    }

    public function blueprint()
    {
        return $this->belongsTo(Blueprint::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
