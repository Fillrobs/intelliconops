<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BlueprintChangeReview extends Model
{
    public const PENDING = 'pending';

    public const APPROVED = 'approved';

    public const DECLINED = 'declined';

    public const WITHDRAWN = 'withdrawn';

    public const REVOKED = 'revoked';

    protected $fillable = [
        'blueprint_id', 'validation_run_id', 'version', 'revision', 'bundle_checksum',
        'source_bundle', 'base_source', 'contributor_ids', 'submitted_by', 'status', 'adoption_version_id', 'source_provenance',
    ];

    protected function casts(): array
    {
        return [
            'source_bundle' => 'array',
            'base_source' => 'array',
            'contributor_ids' => 'array',
            'revision' => 'integer',
            'source_provenance' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (self $review): void {
            if (array_diff(array_keys($review->getDirty()), ['status', 'updated_at']) !== []) {
                throw new \RuntimeException('The submitted Blueprint review is immutable.');
            }
        });
        static::deleting(fn () => throw new \RuntimeException('Blueprint review history must be retained.'));
    }

    public function blueprint()
    {
        return $this->belongsTo(Blueprint::class);
    }

    public function validationRun()
    {
        return $this->belongsTo(BlueprintValidationRun::class);
    }

    public function decisions()
    {
        return $this->hasMany(BlueprintChangeDecision::class)->orderBy('id');
    }

    public function approvedVersion()
    {
        return $this->hasOne(BlueprintVersion::class, 'approved_review_id');
    }

    public function involvesContributor(User $user): bool
    {
        return (int) $this->submitted_by === (int) $user->id
            || in_array((int) $user->id, array_map('intval', $this->contributor_ids ?? []), true);
    }
}
