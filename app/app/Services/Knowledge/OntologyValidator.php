<?php

namespace App\Services\Knowledge;

use App\Models\KnowledgeConcept;
use App\Models\KnowledgeSourceRevision;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Enforces the controlled ontology vocabulary from config/knowledge-ontology.php
 * (ADR 0001) and the scope-inheritance rules from ADR 0006 before any concept
 * or assertion is stored. SQLite and PostgreSQL share this enforcement, so the
 * rules live here rather than in driver-specific database constraints.
 */
class OntologyValidator
{
    public function version(): string
    {
        return (string) config('knowledge-ontology.version');
    }

    /** @param array<string, mixed> $attributes */
    public function validateConcept(array $attributes, ?KnowledgeSourceRevision $sourceRevision): void
    {
        $types = config('knowledge-ontology.concept_types', []);
        $type = (string) ($attributes['concept_type'] ?? '');
        if (! array_key_exists($type, $types)) {
            throw ValidationException::withMessages([
                'concept_type' => "Unknown concept type [{$type}]. New types require an architecture review.",
            ]);
        }

        $key = (string) ($attributes['key'] ?? '');
        $namespace = $types[$type]['namespace'];
        if (! preg_match('/^'.preg_quote($namespace, '/').':[a-z0-9]+(?:[-_.\/][a-z0-9]+)*(?:@[a-z0-9][a-z0-9.\-]*)?$/', $key)) {
            throw ValidationException::withMessages([
                'key' => "Concept key [{$key}] must use the [{$namespace}:] namespace with a lowercase stable identifier.",
            ]);
        }

        $this->validateProvenance($attributes, $sourceRevision, 'concept');
    }

    /** @param array<string, mixed> $attributes */
    public function validateAssertion(
        KnowledgeConcept $subject,
        ?KnowledgeConcept $object,
        array $attributes,
        ?KnowledgeSourceRevision $sourceRevision,
    ): void {
        $predicates = config('knowledge-ontology.predicates', []);
        $predicate = (string) ($attributes['predicate'] ?? '');
        if (! array_key_exists($predicate, $predicates)) {
            throw ValidationException::withMessages([
                'predicate' => "Unknown predicate [{$predicate}]. New predicates require an architecture review.",
            ]);
        }

        if (! $object || filled($attributes['object_literal'] ?? null)) {
            throw ValidationException::withMessages([
                'object_concept_id' => "Predicate [{$predicate}] relates exactly two concepts in this vocabulary version; literal objects are not accepted.",
            ]);
        }

        if (! in_array($subject->concept_type, $predicates[$predicate]['sources'], true)) {
            throw ValidationException::withMessages([
                'subject_concept_id' => "Concept type [{$subject->concept_type}] is not an allowed source for [{$predicate}].",
            ]);
        }

        if (! in_array($object->concept_type, $predicates[$predicate]['targets'], true)) {
            throw ValidationException::withMessages([
                'object_concept_id' => "Concept type [{$object->concept_type}] is not an allowed target for [{$predicate}].",
            ]);
        }

        $assertionScope = $attributes['rbac_group_id'] ?? null;
        $conceptScopes = array_values(array_unique(array_filter([
            $subject->rbac_group_id,
            $object->rbac_group_id,
        ], fn ($scope): bool => $scope !== null)));

        if (count($conceptScopes) > 1) {
            throw ValidationException::withMessages([
                'rbac_group_id' => 'An assertion cannot connect concepts from different RBAC overlays.',
            ]);
        }

        if ($conceptScopes !== [] && $assertionScope !== $conceptScopes[0]) {
            throw ValidationException::withMessages([
                'rbac_group_id' => 'An assertion involving an overlay concept must inherit that concept\'s RBAC scope.',
            ]);
        }

        $confidence = $attributes['confidence'] ?? null;
        if ($confidence !== null && ($confidence < 0 || $confidence > 1)) {
            throw ValidationException::withMessages([
                'confidence' => 'Confidence must be between 0 and 1.',
            ]);
        }

        $this->validateProvenance($attributes, $sourceRevision, 'assertion');
    }

    /**
     * Publication gate: every published record must be traceable to an approved
     * source revision or to a versioned deterministic catalogue entry.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function validatePublication(array $attributes, ?KnowledgeSourceRevision $sourceRevision, string $record): void
    {
        $now = Carbon::now();
        if (($attributes['origin'] ?? 'manual') !== 'catalogue') {
            if (! $sourceRevision) {
                throw ValidationException::withMessages([
                    'source_revision_id' => "A {$record} must cite an approved source revision before publication unless it is a deterministic catalogue projection.",
                ]);
            }

            $isCurrent = $sourceRevision->state === KnowledgeSourceRevision::APPROVED
                && (! $sourceRevision->valid_from || $sourceRevision->valid_from->lte($now))
                && (! $sourceRevision->valid_until || $sourceRevision->valid_until->gt($now));

            if (! $isCurrent) {
                throw ValidationException::withMessages([
                    'source_revision_id' => "A {$record} can be published only from an approved, currently valid source revision.",
                ]);
            }
        }

        if ($record === 'assertion') {
            $validFrom = filled($attributes['valid_from'] ?? null) ? Carbon::parse($attributes['valid_from']) : null;
            $validUntil = filled($attributes['valid_until'] ?? null) ? Carbon::parse($attributes['valid_until']) : null;
            if (($validFrom && $validFrom->gt($now)) || ($validUntil && $validUntil->lte($now))) {
                throw ValidationException::withMessages([
                    'valid_from' => 'An assertion can be published only while its own validity window is active.',
                ]);
            }
        }
    }

    /** @param array<string, mixed> $attributes */
    private function validateProvenance(array $attributes, ?KnowledgeSourceRevision $sourceRevision, string $record): void
    {
        $origins = config('knowledge-ontology.origins', []);
        $origin = (string) ($attributes['origin'] ?? 'manual');
        if (! array_key_exists($origin, $origins)) {
            throw ValidationException::withMessages([
                'origin' => "Unknown {$record} origin [{$origin}].",
            ]);
        }

        if ($origin === 'knowledge' && ! $sourceRevision) {
            throw ValidationException::withMessages([
                'source_revision_id' => "A knowledge-derived {$record} must cite the source revision it was extracted from.",
            ]);
        }

        if ($origin === 'catalogue') {
            if (blank($attributes['origin_version'] ?? null)) {
                throw ValidationException::withMessages([
                    'origin_version' => "A deterministic catalogue {$record} must identify its catalogue version.",
                ]);
            }
            if (($attributes['rbac_group_id'] ?? null) !== null) {
                throw ValidationException::withMessages([
                    'rbac_group_id' => 'Deterministic catalogue projections are global knowledge and cannot carry an RBAC overlay.',
                ]);
            }
        }

        // ADR 0006: derived records inherit the scope of their source revision.
        if ($sourceRevision && ($attributes['rbac_group_id'] ?? null) !== $sourceRevision->rbac_group_id) {
            throw ValidationException::withMessages([
                'rbac_group_id' => "A {$record} must inherit the RBAC scope of the source revision it cites.",
            ]);
        }
    }
}
