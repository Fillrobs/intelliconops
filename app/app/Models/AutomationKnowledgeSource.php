<?php

namespace App\Models;

use App\Services\Knowledge\KnowledgeRevisionService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class AutomationKnowledgeSource extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'title', 'slug', 'category', 'source_type', 'owner_user_id', 'rbac_group_id',
        'valid_from', 'valid_until', 'provider', 'os_family', 'environment', 'resource_type',
        'data_classification', 'policy_authority', 'validator_key', 'tags', 'content',
        'checksum', 'is_approved', 'created_by', 'approved_by', 'approved_at',
    ];

    protected function casts(): array
    {
        return [
            'tags' => 'array',
            'is_approved' => 'boolean',
            'valid_from' => 'datetime',
            'valid_until' => 'datetime',
            'approved_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::created(function (self $source): void {
            app(KnowledgeRevisionService::class)->record($source);
        });

        static::updated(function (self $source): void {
            $revisions = app(KnowledgeRevisionService::class);
            if ($revisions->sourceContentChanged($source)) {
                $revisions->record($source);

                return;
            }

            if ($source->wasChanged(['is_approved', 'approved_by', 'approved_at'])) {
                $revisions->syncLifecycle($source);
            }
        });

        static::deleted(function (self $source): void {
            app(KnowledgeRevisionService::class)->archive($source);
        });

        static::restored(function (self $source): void {
            app(KnowledgeRevisionService::class)->restore($source);
        });
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return BelongsTo<User, $this> */
    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    /** @return BelongsTo<User, $this> */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_user_id');
    }

    /** @return BelongsTo<RbacGroup, $this> */
    public function rbacGroup(): BelongsTo
    {
        return $this->belongsTo(RbacGroup::class);
    }

    /** @return HasMany<KnowledgeSourceRevision, $this> */
    public function revisions(): HasMany
    {
        return $this->hasMany(KnowledgeSourceRevision::class, 'automation_knowledge_source_id');
    }

    /** @return BelongsTo<KnowledgeSourceRevision, $this> */
    public function currentRevision(): BelongsTo
    {
        return $this->belongsTo(KnowledgeSourceRevision::class, 'current_revision_id');
    }
}
