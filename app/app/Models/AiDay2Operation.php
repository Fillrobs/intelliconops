<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AiDay2Operation extends Model
{
    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'id',
        'series_id', 'parent_operation_id', 'revision', 'change_note', 'content_checksum',
        'validation_status', 'validation_message', 'validated_at',
        'vm_id', 'user_id', 'original_prompt', 'ai_summary', 'risk_level', 'operation_mode', 'status',
        'plan_json', 'rag_context_json', 'generated_ansible', 'generated_python', 'generated_opentofu',
        'rollback_plan_json', 'generated_rollback', 'artifact_path', 'artifact_commit',
        'requires_approval', 'approved_by', 'approved_at',
        'started_at', 'completed_at', 'execution_log', 'verification_result', 'error_message',
        'saved_as_template', 'template_label',
    ];

    protected $casts = [
        'plan_json' => 'array',
        'rag_context_json' => 'array',
        'rollback_plan_json' => 'array',
        'verification_result' => 'array',
        'requires_approval' => 'boolean',
        'saved_as_template' => 'boolean',
        'revision' => 'integer',
        'validated_at' => 'datetime',
        'approved_at' => 'datetime',
        'started_at' => 'datetime',
        'completed_at' => 'datetime',
    ];

    public function virtualMachine(): BelongsTo
    {
        return $this->belongsTo(VirtualMachine::class, 'vm_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function parentOperation(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_operation_id');
    }

    public function artifacts(): HasMany
    {
        return $this->hasMany(AiDay2Artifact::class, 'ai_day2_operation_id');
    }

    public function isRunning(): bool
    {
        return in_array($this->status, ['generated', 'awaiting_approval', 'approved', 'queued', 'running', 'verifying'], true);
    }

    public function canGenerateRemediation(): bool
    {
        if ($this->operation_mode !== 'diagnostic' || ! in_array($this->status, ['completed', 'failed'], true)) {
            return false;
        }

        $actions = collect($this->plan_json['operations'] ?? [])->pluck('action')->filter();
        if ($actions->isEmpty() || $actions->every(fn (string $action) => $action === 'collect_vm_stats')) {
            return false;
        }

        // A failed transport/execution attempt is not diagnostic evidence. A
        // failed diagnostic becomes actionable only when verification ran.
        return $this->status === 'completed' || ! empty($this->verification_result);
    }

    public function scopeInSeries($query, string $seriesId)
    {
        return $query->where('series_id', $seriesId);
    }

    public function scopeTemplate($query)
    {
        return $query->where('saved_as_template', true);
    }
}
