<?php

namespace App\Services\Knowledge;

use App\Models\KnowledgeAssertion;
use App\Models\KnowledgeConcept;
use App\Models\KnowledgeEdge;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Read-only integrity checks for the governed ontology and its adjacency
 * projection. The linter intentionally uses the same validator as writes so
 * database drift and records created under stale rules cannot bypass review.
 */
class KnowledgeOntologyLinter
{
    /** @var array<int, array{severity: string, code: string, record_type: string, record_id: int|string|null, message: string}> */
    private array $issues = [];

    public function __construct(private readonly OntologyValidator $validator) {}

    /**
     * @return array{
     *     ontology_version: string,
     *     inspected: array{concepts: int, assertions: int, edges: int},
     *     counts: array{errors: int, warnings: int},
     *     issues: array<int, array{severity: string, code: string, record_type: string, record_id: int|string|null, message: string}>
     * }
     */
    public function lint(): array
    {
        $this->issues = [];

        $concepts = KnowledgeConcept::query()
            ->with(['sourceRevision', 'aliases'])
            ->orderBy('id')
            ->get();
        $assertions = KnowledgeAssertion::query()
            ->with(['subject', 'object', 'sourceRevision', 'edge'])
            ->orderBy('id')
            ->get();
        $edges = KnowledgeEdge::query()
            ->with(['assertion', 'subject', 'object'])
            ->orderBy('id')
            ->get();

        foreach ($concepts as $concept) {
            $this->lintConcept($concept);
        }
        foreach ($assertions as $assertion) {
            $this->lintAssertion($assertion);
        }
        foreach ($edges as $edge) {
            $this->lintEdge($edge);
        }

        $this->lintDuplicateConcepts($concepts);
        $this->lintDuplicateAssertions($assertions);
        $this->lintContradictions($assertions);
        $this->lintCycles($edges, $concepts->keyBy('id'));
        $this->lintOrphans($concepts, $assertions);

        usort($this->issues, fn (array $left, array $right): int => [
            $left['severity'] === 'error' ? 0 : 1,
            $left['code'],
            $left['record_type'],
            (string) $left['record_id'],
        ] <=> [
            $right['severity'] === 'error' ? 0 : 1,
            $right['code'],
            $right['record_type'],
            (string) $right['record_id'],
        ]);

        return [
            'ontology_version' => $this->validator->version(),
            'inspected' => [
                'concepts' => $concepts->count(),
                'assertions' => $assertions->count(),
                'edges' => $edges->count(),
            ],
            'counts' => [
                'errors' => count(array_filter($this->issues, fn (array $issue): bool => $issue['severity'] === 'error')),
                'warnings' => count(array_filter($this->issues, fn (array $issue): bool => $issue['severity'] === 'warning')),
            ],
            'issues' => $this->issues,
        ];
    }

    private function lintConcept(KnowledgeConcept $concept): void
    {
        try {
            $this->validator->validateConcept($concept->getAttributes(), $concept->sourceRevision);
            if ($concept->state === KnowledgeConcept::APPROVED) {
                $this->validator->validatePublication($concept->getAttributes(), $concept->sourceRevision, 'concept');
            }
        } catch (ValidationException $exception) {
            $this->validationIssues('concept', $concept->id, $exception);
        }

        if (! in_array($concept->state, [KnowledgeConcept::PROPOSED, KnowledgeConcept::APPROVED, KnowledgeConcept::DEPRECATED], true)) {
            $this->issue('error', 'invalid_lifecycle_state', 'concept', $concept->id, "Concept [{$concept->key}] has unknown state [{$concept->state}].");
        }

        if ($concept->state === KnowledgeConcept::APPROVED && (! $concept->approved_by || ! $concept->approved_at)) {
            $this->issue('error', 'missing_approval_provenance', 'concept', $concept->id, "Approved concept [{$concept->key}] is missing its approver or approval timestamp.");
        }

        if ($concept->state === KnowledgeConcept::DEPRECATED && ! $concept->deprecated_at) {
            $this->issue('error', 'missing_deprecation_timestamp', 'concept', $concept->id, "Deprecated concept [{$concept->key}] is missing its deprecation timestamp.");
        }
    }

    private function lintAssertion(KnowledgeAssertion $assertion): void
    {
        try {
            if (! $assertion->subject || ! $assertion->object) {
                throw ValidationException::withMessages([
                    'object_concept_id' => 'The assertion has a missing subject or object concept.',
                ]);
            }

            $this->validator->validateAssertion(
                $assertion->subject,
                $assertion->object,
                $assertion->getAttributes(),
                $assertion->sourceRevision,
            );
            if ($assertion->state === KnowledgeAssertion::APPROVED) {
                $this->validator->validatePublication($assertion->getAttributes(), $assertion->sourceRevision, 'assertion');
            }
        } catch (ValidationException $exception) {
            $this->validationIssues('assertion', $assertion->id, $exception);
        }

        if (! in_array($assertion->state, [
            KnowledgeAssertion::PROPOSED,
            KnowledgeAssertion::APPROVED,
            KnowledgeAssertion::WITHDRAWN,
            KnowledgeAssertion::SUPERSEDED,
        ], true)) {
            $this->issue('error', 'invalid_lifecycle_state', 'assertion', $assertion->id, "Assertion [{$assertion->id}] has unknown state [{$assertion->state}].");
        }

        if ($assertion->state === KnowledgeAssertion::APPROVED) {
            if (! $assertion->approved_by || ! $assertion->approved_at) {
                $this->issue('error', 'missing_approval_provenance', 'assertion', $assertion->id, "Approved assertion [{$assertion->id}] is missing its approver or approval timestamp.");
            }
            if (! $assertion->edge) {
                $this->issue('error', 'missing_edge_projection', 'assertion', $assertion->id, "Approved assertion [{$assertion->id}] has no graph edge projection.");
            }
        } elseif ($assertion->edge) {
            $this->issue('error', 'unapproved_edge_projection', 'assertion', $assertion->id, "Non-approved assertion [{$assertion->id}] has a graph edge projection.");
        }

        if ($assertion->valid_from && $assertion->valid_until && $assertion->valid_from->gt($assertion->valid_until)) {
            $this->issue('error', 'invalid_validity_window', 'assertion', $assertion->id, "Assertion [{$assertion->id}] ends before it becomes valid.");
        }

        if ($assertion->subject && $assertion->object) {
            $expected = hash('sha256', implode('|', [
                $assertion->subject->key,
                $assertion->predicate,
                $assertion->object->key,
                $assertion->rbac_group_id === null ? 'global' : "group:{$assertion->rbac_group_id}",
            ]));
            if (! hash_equals($expected, $assertion->checksum)) {
                $this->issue('error', 'assertion_checksum_mismatch', 'assertion', $assertion->id, "Assertion [{$assertion->id}] checksum does not match its immutable triple and scope.");
            }
        }
    }

    private function lintEdge(KnowledgeEdge $edge): void
    {
        if (! $edge->assertion) {
            $this->issue('error', 'dangling_edge', 'edge', $edge->id, "Graph edge [{$edge->id}] has no assertion provenance.");

            return;
        }

        $assertion = $edge->assertion;
        $matches = $edge->subject_concept_id === $assertion->subject_concept_id
            && $edge->predicate === $assertion->predicate
            && $edge->object_concept_id === $assertion->object_concept_id
            && $edge->rbac_group_id === $assertion->rbac_group_id;

        if (! $matches) {
            $this->issue('error', 'edge_projection_mismatch', 'edge', $edge->id, "Graph edge [{$edge->id}] does not match assertion [{$assertion->id}].");
        }

        if ($assertion->state !== KnowledgeAssertion::APPROVED) {
            $this->issue('error', 'unapproved_edge_projection', 'edge', $edge->id, "Graph edge [{$edge->id}] projects non-approved assertion [{$assertion->id}].");
        }

        if (! $edge->subject || ! $edge->object) {
            $this->issue('error', 'dangling_edge', 'edge', $edge->id, "Graph edge [{$edge->id}] has a missing endpoint.");
        } elseif ($edge->subject->state !== KnowledgeConcept::APPROVED || $edge->object->state !== KnowledgeConcept::APPROVED) {
            $this->issue('error', 'unapproved_edge_endpoint', 'edge', $edge->id, "Graph edge [{$edge->id}] includes a concept that is not approved.");
        }
    }

    /** @param Collection<int, KnowledgeConcept> $concepts */
    private function lintDuplicateConcepts(Collection $concepts): void
    {
        $active = $concepts->whereIn('state', [KnowledgeConcept::PROPOSED, KnowledgeConcept::APPROVED]);

        $active->groupBy(fn (KnowledgeConcept $concept): string => implode('|', [
            $concept->concept_type,
            $concept->rbac_group_id ?? 'global',
            mb_strtolower(trim($concept->label)),
        ]))->each(function (Collection $matches): void {
            if ($matches->count() < 2) {
                return;
            }
            $keys = $matches->pluck('key')->sort()->implode(', ');
            $this->issue('warning', 'duplicate_concept_label', 'concept', $matches->first()->id, "Active concepts share the same type, scope, and label: {$keys}.");
        });

        $aliases = [];
        foreach ($active as $concept) {
            foreach ($concept->aliases as $alias) {
                $normalized = mb_strtolower(trim($alias->normalized_alias));
                if ($normalized !== '') {
                    $aliases[$normalized][$concept->id] = $concept->key;
                }
            }
        }
        foreach ($aliases as $alias => $matches) {
            if (count($matches) > 1) {
                $this->issue('warning', 'ambiguous_concept_alias', 'alias', $alias, "Alias [{$alias}] resolves to multiple active concepts: ".implode(', ', $matches).'.');
            }
        }
    }

    /** @param Collection<int, KnowledgeAssertion> $assertions */
    private function lintDuplicateAssertions(Collection $assertions): void
    {
        $assertions->whereIn('state', [KnowledgeAssertion::PROPOSED, KnowledgeAssertion::APPROVED])
            ->groupBy(fn (KnowledgeAssertion $assertion): string => implode('|', [
                $assertion->subject_concept_id,
                $assertion->predicate,
                $assertion->object_concept_id,
                $assertion->rbac_group_id ?? 'global',
            ]))->each(function (Collection $matches): void {
                if ($matches->count() > 1) {
                    $ids = $matches->pluck('id')->sort()->implode(', ');
                    $this->issue('error', 'duplicate_active_assertion', 'assertion', $matches->first()->id, "Assertions [{$ids}] publish or propose the same triple and scope.");
                }
            });
    }

    /** @param Collection<int, KnowledgeAssertion> $assertions */
    private function lintContradictions(Collection $assertions): void
    {
        $published = $assertions->where('state', KnowledgeAssertion::APPROVED);
        foreach (config('knowledge-ontology.lint.contradictory_predicate_pairs', []) as $pair) {
            [$left, $right] = $pair;
            $grouped = $published->whereIn('predicate', [$left, $right])
                ->groupBy(fn (KnowledgeAssertion $assertion): string => implode('|', [
                    $assertion->subject_concept_id,
                    $assertion->object_concept_id,
                    $assertion->rbac_group_id ?? 'global',
                ]));
            foreach ($grouped as $matches) {
                if ($matches->pluck('predicate')->unique()->count() === 2) {
                    $first = $matches->first();
                    $this->issue('error', 'contradictory_assertions', 'assertion', $first->id, "The same scoped concept pair is published with contradictory predicates [{$left}] and [{$right}].");
                }
            }
        }
    }

    /**
     * @param  Collection<int, KnowledgeEdge>  $edges
     * @param  Collection<int, KnowledgeConcept>  $concepts
     */
    private function lintCycles(Collection $edges, Collection $concepts): void
    {
        foreach (config('knowledge-ontology.lint.acyclic_predicates', []) as $predicate) {
            $predicateEdges = $edges->where('predicate', $predicate);
            $scopes = collect([null])->merge($predicateEdges->pluck('rbac_group_id')->filter()->unique()->values());

            foreach ($scopes as $scope) {
                $visible = $predicateEdges->filter(fn (KnowledgeEdge $edge): bool => $edge->rbac_group_id === null || $edge->rbac_group_id === $scope);
                $this->findCycles($predicate, $scope, $visible, $concepts);
            }
        }
    }

    /**
     * @param  Collection<int, KnowledgeEdge>  $edges
     * @param  Collection<int, KnowledgeConcept>  $concepts
     */
    private function findCycles(string $predicate, ?int $scope, Collection $edges, Collection $concepts): void
    {
        $adjacency = [];
        foreach ($edges as $edge) {
            $adjacency[$edge->subject_concept_id][] = $edge->object_concept_id;
        }

        $state = [];
        $stack = [];
        $positions = [];
        $reported = [];
        $visit = function (int $node) use (&$visit, &$state, &$stack, &$positions, &$reported, $adjacency, $predicate, $scope, $concepts): void {
            $state[$node] = 1;
            $positions[$node] = count($stack);
            $stack[] = $node;

            foreach ($adjacency[$node] ?? [] as $next) {
                if (($state[$next] ?? 0) === 0) {
                    $visit($next);
                } elseif (($state[$next] ?? 0) === 1) {
                    $cycle = array_slice($stack, $positions[$next]);
                    $identity = implode('-', $cycle);
                    if (! isset($reported[$identity])) {
                        $reported[$identity] = true;
                        $keys = collect($cycle)->map(fn (int $id): string => $concepts->get($id)?->key ?? "concept:{$id}")->implode(' -> ');
                        $scopeLabel = $scope === null ? 'global scope' : "global plus RBAC group {$scope}";
                        $this->issue('error', 'prohibited_cycle', 'predicate', $predicate, "Predicate [{$predicate}] contains a prohibited cycle visible in {$scopeLabel}: {$keys}.");
                    }
                }
            }

            array_pop($stack);
            unset($positions[$node]);
            $state[$node] = 2;
        };

        foreach (array_keys($adjacency) as $node) {
            if (($state[$node] ?? 0) === 0) {
                $visit((int) $node);
            }
        }
    }

    /**
     * @param  Collection<int, KnowledgeConcept>  $concepts
     * @param  Collection<int, KnowledgeAssertion>  $assertions
     */
    private function lintOrphans(Collection $concepts, Collection $assertions): void
    {
        $connected = $assertions->where('state', KnowledgeAssertion::APPROVED)
            ->flatMap(fn (KnowledgeAssertion $assertion): array => [$assertion->subject_concept_id, $assertion->object_concept_id])
            ->unique();

        foreach ($concepts->where('state', KnowledgeConcept::APPROVED) as $concept) {
            if (! $connected->contains($concept->id)) {
                $this->issue('warning', 'orphaned_approved_concept', 'concept', $concept->id, "Approved concept [{$concept->key}] has no approved relationships.");
            }
        }
    }

    private function validationIssues(string $recordType, int $recordId, ValidationException $exception): void
    {
        foreach ($exception->errors() as $field => $messages) {
            foreach ($messages as $message) {
                $this->issue('error', 'ontology_validation_failed', $recordType, $recordId, "{$field}: {$message}");
            }
        }
    }

    private function issue(string $severity, string $code, string $recordType, int|string|null $recordId, string $message): void
    {
        $this->issues[] = [
            'severity' => $severity,
            'code' => $code,
            'record_type' => $recordType,
            'record_id' => $recordId,
            'message' => $message,
        ];
    }
}
