<?php

namespace App\Services\Knowledge;

use App\Models\KnowledgeAssertion;
use App\Models\KnowledgeConcept;
use App\Models\KnowledgeSourceRevision;
use App\Models\User;
use App\Support\Audit;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Governed lifecycle for ontology concepts and assertions. Everything starts
 * as a proposal; only approved concept-to-concept assertions are projected
 * into the knowledge_edges adjacency table, inside the same transaction, so
 * traversal can never observe unapproved graph structure. Every lifecycle
 * transition is audited here, attributed to the acting user, so web review
 * and console catalogue synchronisation leave the same evidence.
 */
class KnowledgeOntologyService
{
    public function __construct(private readonly OntologyValidator $validator) {}

    /** @param array<string, mixed> $attributes */
    public function proposeConcept(array $attributes, User $user): KnowledgeConcept
    {
        $this->authorize($user);
        $sourceRevision = $this->sourceRevision($attributes);
        $this->validator->validateConcept($attributes, $sourceRevision);

        if (KnowledgeConcept::query()->where('key', $attributes['key'])->exists()) {
            throw ValidationException::withMessages([
                'key' => "A concept with the key [{$attributes['key']}] already exists. Merge or alias it instead.",
            ]);
        }

        // Aliases are unique per concept after normalisation.
        $aliases = collect($attributes['aliases'] ?? [])
            ->map(fn (string $alias) => trim($alias))
            ->filter()
            ->unique(fn (string $alias) => Str::lower($alias))
            ->values();
        unset($attributes['aliases']);

        return DB::transaction(function () use ($attributes, $aliases, $user): KnowledgeConcept {
            $concept = KnowledgeConcept::create([
                ...$attributes,
                'state' => KnowledgeConcept::PROPOSED,
                'origin' => $attributes['origin'] ?? 'manual',
                'ontology_version' => $this->validator->version(),
                'created_by' => $user->id,
            ]);

            foreach ($aliases as $alias) {
                $concept->aliases()->create([
                    'alias' => $alias,
                    'normalized_alias' => Str::lower($alias),
                ]);
            }
            $this->audit('concept_proposed', $concept, null, $user);

            return $concept;
        });
    }

    public function approveConcept(KnowledgeConcept $concept, User $approver): KnowledgeConcept
    {
        $this->authorize($approver);
        if ($concept->state !== KnowledgeConcept::PROPOSED) {
            throw ValidationException::withMessages([
                'state' => 'Only proposed concepts can be approved.',
            ]);
        }

        $concept->loadMissing('sourceRevision');
        $this->validator->validateConcept($concept->getAttributes(), $concept->sourceRevision);
        $this->validator->validatePublication($concept->getAttributes(), $concept->sourceRevision, 'concept');

        $before = $this->snapshot($concept);
        $concept->update([
            'state' => KnowledgeConcept::APPROVED,
            'approved_by' => $approver->id,
            'approved_at' => now(),
        ]);
        $this->audit('concept_approved', $concept, $before, $approver);

        return $concept;
    }

    public function rejectConcept(KnowledgeConcept $concept, User $reviewer): KnowledgeConcept
    {
        $this->authorize($reviewer);
        if ($concept->state !== KnowledgeConcept::PROPOSED) {
            throw ValidationException::withMessages([
                'state' => 'Only proposed concepts can be declined.',
            ]);
        }

        $before = $this->snapshot($concept);
        $concept->update([
            'state' => KnowledgeConcept::DEPRECATED,
            'deprecated_at' => now(),
        ]);
        $this->audit('concept_declined', $concept, $before, $reviewer);

        return $concept;
    }

    public function deprecateConcept(KnowledgeConcept $concept, User $user): KnowledgeConcept
    {
        $this->authorize($user);
        $activeEdges = KnowledgeAssertion::query()
            ->where('state', KnowledgeAssertion::APPROVED)
            ->where(fn ($query) => $query
                ->where('subject_concept_id', $concept->id)
                ->orWhere('object_concept_id', $concept->id))
            ->count();
        if ($activeEdges > 0) {
            throw ValidationException::withMessages([
                'state' => 'Withdraw the concept\'s approved assertions before deprecating it.',
            ]);
        }

        $before = $this->snapshot($concept);
        $concept->update([
            'state' => KnowledgeConcept::DEPRECATED,
            'deprecated_at' => now(),
        ]);
        $this->audit('concept_deprecated', $concept, $before, $user);

        return $concept;
    }

    /** @param array<string, mixed> $attributes */
    public function proposeAssertion(array $attributes, User $user): KnowledgeAssertion
    {
        $this->authorize($user);
        $subject = KnowledgeConcept::query()->findOrFail($attributes['subject_concept_id'] ?? 0);
        $object = isset($attributes['object_concept_id'])
            ? KnowledgeConcept::query()->findOrFail($attributes['object_concept_id'])
            : null;
        $sourceRevision = $this->sourceRevision($attributes);
        $this->validator->validateAssertion($subject, $object, $attributes, $sourceRevision);

        $checksum = $this->checksum($subject, (string) $attributes['predicate'], $object, $attributes['rbac_group_id'] ?? null);
        $duplicate = KnowledgeAssertion::query()
            ->where('checksum', $checksum)
            ->whereIn('state', [KnowledgeAssertion::PROPOSED, KnowledgeAssertion::APPROVED])
            ->exists();
        if ($duplicate) {
            throw ValidationException::withMessages([
                'predicate' => 'An active assertion already exists for this subject, predicate, object, and scope.',
            ]);
        }

        $assertion = KnowledgeAssertion::create([
            ...$attributes,
            'state' => KnowledgeAssertion::PROPOSED,
            'origin' => $attributes['origin'] ?? 'manual',
            'ontology_version' => $this->validator->version(),
            'checksum' => $checksum,
            'created_by' => $user->id,
        ]);
        $this->audit('assertion_proposed', $assertion, null, $user);

        return $assertion;
    }

    public function approveAssertion(KnowledgeAssertion $assertion, User $approver): KnowledgeAssertion
    {
        $this->authorize($approver);
        if ($assertion->state !== KnowledgeAssertion::PROPOSED) {
            throw ValidationException::withMessages([
                'state' => 'Only proposed assertions can be approved.',
            ]);
        }
        $assertion->loadMissing(['subject', 'object']);
        $assertion->loadMissing('sourceRevision');
        $this->validator->validateAssertion(
            $assertion->subject,
            $assertion->object,
            $assertion->getAttributes(),
            $assertion->sourceRevision,
        );
        $this->validator->validatePublication($assertion->getAttributes(), $assertion->sourceRevision, 'assertion');
        foreach (['subject' => $assertion->subject, 'object' => $assertion->object] as $role => $concept) {
            if ($concept->state !== KnowledgeConcept::APPROVED) {
                throw ValidationException::withMessages([
                    "{$role}_concept_id" => "The {$role} concept [{$concept->key}] must be approved before the assertion is published.",
                ]);
            }

            $concept->loadMissing('sourceRevision');
            $this->validator->validatePublication($concept->getAttributes(), $concept->sourceRevision, "{$role} concept");
        }

        return DB::transaction(function () use ($assertion, $approver): KnowledgeAssertion {
            $before = $this->snapshot($assertion);
            $assertion->update([
                'state' => KnowledgeAssertion::APPROVED,
                'approved_by' => $approver->id,
                'approved_at' => now(),
                'valid_from' => $assertion->valid_from ?? now(),
            ]);

            $assertion->edge()->create([
                'subject_concept_id' => $assertion->subject_concept_id,
                'predicate' => $assertion->predicate,
                'object_concept_id' => $assertion->object_concept_id,
                'rbac_group_id' => $assertion->rbac_group_id,
            ]);
            $this->audit('assertion_approved', $assertion, $before, $approver);

            return $assertion;
        });
    }

    public function rejectAssertion(KnowledgeAssertion $assertion, User $reviewer): KnowledgeAssertion
    {
        $this->authorize($reviewer);
        if ($assertion->state !== KnowledgeAssertion::PROPOSED) {
            throw ValidationException::withMessages([
                'state' => 'Only proposed assertions can be declined.',
            ]);
        }

        $before = $this->snapshot($assertion);
        $assertion->update([
            'state' => KnowledgeAssertion::WITHDRAWN,
            'withdrawn_at' => now(),
            'valid_until' => now(),
        ]);
        $this->audit('assertion_declined', $assertion, $before, $reviewer);

        return $assertion;
    }

    public function withdrawAssertion(KnowledgeAssertion $assertion, User $user): KnowledgeAssertion
    {
        $this->authorize($user);
        if ($assertion->state !== KnowledgeAssertion::APPROVED) {
            throw ValidationException::withMessages([
                'state' => 'Only approved assertions can be withdrawn.',
            ]);
        }

        return DB::transaction(function () use ($assertion, $user): KnowledgeAssertion {
            $before = $this->snapshot($assertion);
            $assertion->update([
                'state' => KnowledgeAssertion::WITHDRAWN,
                'withdrawn_at' => now(),
                'valid_until' => now(),
            ]);
            $assertion->edge()->delete();
            $this->audit('assertion_withdrawn', $assertion, $before, $user);

            return $assertion;
        });
    }

    private function authorize(User $user): void
    {
        if (! $user->hasPermission('knowledge.ontology.manage')) {
            throw new AuthorizationException('Managing ontology concepts and assertions requires knowledge.ontology.manage.');
        }
    }

    private function audit(string $event, KnowledgeConcept|KnowledgeAssertion $record, ?array $before, User $actor): void
    {
        Audit::record("knowledge_ontology.{$event}", $record, $before, $this->snapshot($record), $actor->id);
    }

    /** @return array<string, mixed> */
    private function snapshot(KnowledgeConcept|KnowledgeAssertion $record): array
    {
        return $record->only([
            'id', 'key', 'concept_type', 'label', 'state', 'origin', 'origin_version',
            'ontology_version', 'source_revision_id', 'rbac_group_id', 'subject_concept_id',
            'predicate', 'object_concept_id', 'confidence', 'checksum', 'valid_from',
            'valid_until', 'created_by', 'approved_by', 'approved_at', 'withdrawn_at',
            'deprecated_at',
        ]);
    }

    /** @param array<string, mixed> $attributes */
    private function sourceRevision(array $attributes): ?KnowledgeSourceRevision
    {
        return isset($attributes['source_revision_id'])
            ? KnowledgeSourceRevision::query()->findOrFail($attributes['source_revision_id'])
            : null;
    }

    /**
     * Deterministic identity of a triple within one scope. Public so that
     * deterministic importers can detect existing assertions before proposing.
     */
    public function tripleChecksum(string $subjectKey, string $predicate, string $objectKey, ?int $rbacGroupId): string
    {
        return hash('sha256', implode('|', [
            $subjectKey,
            $predicate,
            $objectKey,
            $rbacGroupId === null ? 'global' : "group:{$rbacGroupId}",
        ]));
    }

    private function checksum(KnowledgeConcept $subject, string $predicate, ?KnowledgeConcept $object, ?int $rbacGroupId): string
    {
        return $this->tripleChecksum($subject->key, $predicate, $object?->key ?? '', $rbacGroupId);
    }
}
