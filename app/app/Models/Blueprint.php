<?php

namespace App\Models;

use App\Services\BlueprintWorkflowValidator;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Blueprint extends Model
{
    protected $attributes = [
        'output_schema' => '{"type":"object","properties":{},"required":[],"additionalProperties":false}',
    ];

    protected $fillable = [
        'name', 'label', 'category', 'description', 'origin_context', 'version', 'status',
        'base_version',
        'provider', 'schema', 'output_schema', 'defaults', 'ui_hints', 'day2_actions', 'workflow_definition',
        'maintenance_actions', 'requires_approval', 'icon', 'sort_order',
        'revision', 'bundle_checksum', 'validation_status',
        'validated_at', 'validated_by', 'last_edited_by', 'governance_required', 'draft_contributors', 'catalogue_review_required',
    ];

    protected function casts(): array
    {
        return [
            'schema' => 'array',
            'output_schema' => 'array',
            'origin_context' => 'array',
            'defaults' => 'array',
            'ui_hints' => 'array',
            'day2_actions' => 'array',
            'workflow_definition' => 'array',
            'maintenance_actions' => 'array',
            'requires_approval' => 'boolean',
            'governance_required' => 'boolean',
            'catalogue_review_required' => 'boolean',
            'draft_contributors' => 'array',
        ];
    }

    /** @return HasMany<BlueprintVersion, $this> */
    public function versions(): HasMany
    {
        return $this->hasMany(BlueprintVersion::class)->orderByDesc('created_at');
    }

    /** @return HasMany<BlueprintAiGeneration, $this> */
    public function aiGenerations(): HasMany
    {
        return $this->hasMany(BlueprintAiGeneration::class)->latest();
    }

    public function validationRuns(): HasMany
    {
        return $this->hasMany(BlueprintValidationRun::class)->orderByDesc('created_at');
    }

    public function changeReviews(): HasMany
    {
        return $this->hasMany(BlueprintChangeReview::class)->orderByDesc('id');
    }

    public function hasPendingReview(): bool
    {
        return $this->changeReviews()->where('status', BlueprintChangeReview::PENDING)->exists();
    }

    public function recordDraftContributor(int $userId): void
    {
        $this->draft_contributors = array_values(array_unique([...($this->draft_contributors ?? []), $userId]));
        $this->last_edited_by = $userId;
    }

    public function groupAccesses(): HasMany
    {
        return $this->hasMany(BlueprintGroupAccess::class);
    }

    /** @return HasOne<BlueprintVersion, $this> */
    public function currentVersion(): HasOne
    {
        return $this->hasOne(BlueprintVersion::class)
            ->where('version', $this->version);
    }

    public function requestableVersion(): ?BlueprintVersion
    {
        if ($this->status === 'retired') {
            return null;
        }
        $version = $this->status === 'draft' ? $this->base_version : $this->version;

        $candidate = $version
            ? $this->versions()->where('version', $version)->where('status', 'published')->first()
            : null;

        return $candidate && $candidate->isExecutionEligible() ? $candidate : null;
    }

    public function isRequestable(): bool
    {
        return $this->requestableVersion() !== null;
    }

    public function scopePublished($query)
    {
        return $query->where('status', 'published');
    }

    public function scopeByCategory($query, string $category)
    {
        return $query->where('category', $category);
    }

    public function scopeByProvider($query, string $provider)
    {
        return $query->where('provider', $provider);
    }

    /**
     * Publish this exact version snapshot as an immutable version record.
     */
    public function publishVersion(?string $changeLog = null, ?int $userId = null): BlueprintVersion
    {
        $current = $this->fresh();
        if ($current?->governance_required || $current?->catalogue_review_required) {
            throw new \RuntimeException('This Blueprint requires an independent change review before publication.');
        }

        // Update or create the version snapshot (handles re-publishing)
        $version = $this->versions()->updateOrCreate(
            ['version' => $this->version],
            [
                'status' => 'published',
                'schema' => $this->schema,
                'output_schema' => $this->output_schema,
                'defaults' => $this->defaults,
                'ui_hints' => $this->ui_hints,
                'day2_actions' => $this->day2_actions,
                'workflow_definition' => $this->workflow_definition,
                'maintenance_actions' => $this->maintenance_actions,
                'workflow_checksum' => app(BlueprintWorkflowValidator::class)->checksum($this->workflow_definition),
                'change_log' => $changeLog,
                'created_by' => $userId ?? $this->versions()->where('version', $this->version)->value('created_by'),
                'published_at' => now(),
            ]
        );

        $this->update(['status' => 'published', 'base_version' => null]);

        return $version;
    }

    /**
     * Bump the version and save a new draft.
     */
    public function createNewDraft(string $newVersion, ?int $userId = null): static
    {
        $baseVersion = $this->version;
        // Save current state as a version record if it was published
        if ($this->status === 'published' && ! $this->versions()->where('version', $this->version)->exists()) {
            $this->versions()->create([
                'version' => $this->version,
                'status' => 'published',
                'schema' => $this->schema,
                'output_schema' => $this->output_schema,
                'defaults' => $this->defaults,
                'ui_hints' => $this->ui_hints,
                'day2_actions' => $this->day2_actions,
                'workflow_definition' => $this->workflow_definition,
                'maintenance_actions' => $this->maintenance_actions,
                'workflow_checksum' => app(BlueprintWorkflowValidator::class)->checksum($this->workflow_definition),
                'change_log' => null,
                'created_by' => null,
                'published_at' => null,
            ]);
        }

        $this->update([
            'version' => $newVersion,
            'base_version' => $baseVersion,
            'status' => 'draft',
        ]);

        return $this;
    }

    public function nextMigrationVersion(): string
    {
        if (preg_match('/^(?<major>[0-9]+)\.(?<minor>[0-9]+)\.(?<patch>[0-9]+)$/D', $this->version, $matches) !== 1) {
            throw new \RuntimeException('The Blueprint version is not valid semantic versioning format.');
        }
        $major = (int) $matches['major'];
        $minor = (int) $matches['minor'];
        $patch = (int) $matches['patch'];

        return $patch < 9
            ? "{$major}.{$minor}.".($patch + 1)
            : "{$major}.".($minor + 1).'.0';
    }

    public function migrateDraftVersion(string $expectedVersion, ?int $userId = null): static
    {
        if ($this->status !== 'draft') {
            throw new \RuntimeException('Only an editable draft can be migrated.');
        }
        if ($this->hasPendingReview()) {
            throw new \RuntimeException('Withdraw the pending review before migrating its version.');
        }
        if (! hash_equals($this->version, $expectedVersion)) {
            throw new \RuntimeException('The Blueprint version changed. Reload the Studio page before confirming the migration.');
        }
        $nextVersion = $this->nextMigrationVersion();
        if ($this->versions()->where('version', $nextVersion)->exists()) {
            throw new \RuntimeException("Blueprint version {$nextVersion} already exists.");
        }
        if ($userId !== null) {
            $this->recordDraftContributor($userId);
        }
        $this->update([
            'version' => $nextVersion,
            'revision' => $this->revision + 1,
            'validation_status' => 'not_validated',
            'validated_at' => null,
            'validated_by' => null,
        ]);

        return $this;
    }

    /**
     * Transition to the given lifecycle state.
     */
    public function transitionTo(string $newStatus): void
    {
        $allowed = match ($this->status) {
            'draft' => ['published'],
            'published' => ['deprecated'],
            'deprecated' => ['retired', 'published'],
            'retired' => ['deprecated'],
            default => [],
        };

        if (! in_array($newStatus, $allowed, true)) {
            throw new \RuntimeException("Cannot transition blueprint from '{$this->status}' to '{$newStatus}'.");
        }

        $this->update(['status' => $newStatus]);
    }

    /**
     * Return the JSON Schema for validating blueprint input parameters.
     */
    public function inputSchema(): array
    {
        return $this->schema ?? [];
    }

    /**
     * Return the default values merged with the schema definitions.
     */
    public function defaultInputs(): array
    {
        $defaults = $this->defaults ?? [];
        $merged = [];

        foreach ($this->inputSchema()['properties'] ?? [] as $key => $prop) {
            $merged[$key] = $defaults[$key] ?? $prop['default'] ?? null;
        }

        return $merged;
    }

    /**
     * Return the list of required field names from the schema.
     */
    public function requiredFields(): array
    {
        return $this->inputSchema()['required'] ?? [];
    }

    public function getStatusBadgeAttribute(): string
    {
        return match ($this->status) {
            'published' => 'success',
            'draft' => 'secondary',
            'deprecated' => 'warning',
            'retired' => 'danger',
            default => 'dark',
        };
    }
}
