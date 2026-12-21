<?php

namespace App\Services\Knowledge;

use App\Models\KnowledgeRetrievalEvent;
use App\Models\User;
use App\Services\Knowledge\Embedding\SemanticRetrievalResult;
use App\Services\Knowledge\Embedding\SemanticRetriever;
use App\Services\Knowledge\Policy\MandatoryContextResolver;
use App\Services\Knowledge\Policy\PolicyApplicabilityContext;
use InvalidArgumentException;

class KnowledgeQueryService
{
    public function __construct(
        private readonly KnowledgeScopeResolver $scopeResolver,
        private readonly KnowledgeAliasResolver $aliasResolver,
        private readonly LexicalRetriever $lexicalRetriever,
        private readonly SemanticRetriever $semanticRetriever,
        private readonly RankFusionService $rankFusion,
        private readonly MandatoryContextResolver $mandatoryContext,
        private readonly ContextAssembler $contextAssembler,
        private readonly LocalSearchContextMode $localSearchContextMode,
    ) {}

    public function query(
        string $prompt,
        ?string $provider,
        ?string $osFamily,
        User $user,
        int $limit = 5,
        ?int $rbacGroupId = null,
        ?int $targetVmGroupId = null,
        ?array $trigger = null,
        ?string $environment = null,
        ?string $resourceType = null,
        ?string $evaluationMode = null,
    ): KnowledgeQueryResult {
        $started = hrtime(true);
        $queryHash = $this->queryHash($prompt);
        $phase2Version = (string) config('knowledge-retrieval.retriever_version', '2.0.0-phase2');
        $hybridVersion = (string) config('knowledge-retrieval.hybrid_retriever_version', '3.0.0-phase3-hybrid');
        $semanticVersion = (string) config('knowledge-retrieval.semantic_retriever_version', '3.0.0-phase3-semantic');
        $ontologyVersion = (string) config('knowledge-ontology.version', '1.0.0');
        $localModeOverride = $evaluationMode === null
            ? $this->localSearchContextMode->override()
            : null;
        $requestedMode = $evaluationMode
            ?? $localModeOverride
            ?? ((bool) config('knowledge-embedding.hybrid_enabled', false) ? 'hybrid' : 'lexical');
        if (! in_array($requestedMode, ['lexical', 'semantic', 'hybrid'], true)) {
            throw new InvalidArgumentException('Unsupported knowledge evaluation mode.');
        }
        $isEvaluation = $evaluationMode !== null;
        $overlayGroupIds = $user->hasPermission('knowledge.read')
            ? $this->scopeResolver->overlayGroupIds($user, $rbacGroupId, $targetVmGroupId)
            : [];
        $scope = [
            'provider' => $provider,
            'os_family' => $osFamily,
            'environment' => $environment,
            'resource_type' => $resourceType,
            'requested_rbac_group_id' => $rbacGroupId,
            'overlay_group_ids' => $overlayGroupIds,
            'target_vm_group_id' => $targetVmGroupId,
        ];
        $timings = ['authorization_ms' => $this->elapsed($started)];

        if (($isEvaluation && ! $user->hasPermission('knowledge.evaluate'))
            || ! $user->hasPermission('knowledge.read')
            || ! $this->scopeResolver->targetIsVisibleTo($user, $targetVmGroupId)) {
            $denialReason = $isEvaluation && ! $user->hasPermission('knowledge.evaluate')
                ? 'evaluation_permission_denied'
                : 'authorization_denied';

            return $this->finish(
                'denied', $queryHash, $phase2Version, $ontologyVersion, $scope,
                [], [], [], hash('sha256', '[]'), $started, $user, $rbacGroupId, $targetVmGroupId, $trigger,
                $requestedMode, 'none', $denialReason, null,
                $this->metadata($timings, null, 0, []),
            );
        }

        $componentStarted = hrtime(true);
        $mandatory = $this->mandatoryContext->resolve(new PolicyApplicabilityContext(
            $provider,
            $osFamily,
            $environment,
            $resourceType,
            $overlayGroupIds,
        ));
        $timings['mandatory_policy_ms'] = $this->elapsed($componentStarted);
        if ($mandatory->blocked()) {
            $scope['policy_blockers'] = $mandatory->blockers;

            return $this->finish(
                'policy_blocked', $queryHash, $phase2Version, $ontologyVersion, $scope,
                [], [], [], hash('sha256', '[]'), $started, $user, $rbacGroupId, $targetVmGroupId, $trigger,
                $requestedMode, 'blocked', 'mandatory_policy_blocked', null,
                $this->metadata($timings, null, 0, $mandatory->blockers),
            );
        }

        $componentStarted = hrtime(true);
        $resolved = $this->aliasResolver->resolve($prompt, $overlayGroupIds, $provider, $osFamily);
        $lexical = $this->lexicalRetriever->retrieve(
            $resolved['terms'],
            $provider,
            $osFamily,
            $overlayGroupIds,
            $resolved['matched_concepts'],
        );
        $mandatoryChunkIds = array_map(
            static fn (array $candidate): int => (int) $candidate['chunk']->id,
            $mandatory->candidates,
        );
        $lexical = $this->withoutChunks($lexical, $mandatoryChunkIds);
        $timings['lexical_ms'] = $this->elapsed($componentStarted);

        $semantic = null;
        $semanticCandidateCount = 0;
        $candidates = $lexical;
        $effectiveMode = 'lexical';
        $fallbackReason = null;
        $retrieverVersion = $phase2Version;
        if (in_array($requestedMode, ['semantic', 'hybrid'], true)) {
            $componentStarted = hrtime(true);
            $semantic = $this->semanticRetriever->retrieve(
                $prompt,
                $provider,
                $osFamily,
                $overlayGroupIds,
                allowLocalHybridOverride: $localModeOverride === 'hybrid',
            );
            $timings['semantic_ms'] = $this->elapsed($componentStarted);

            $semanticCandidates = $this->withoutChunks($semantic->candidates, $mandatoryChunkIds);
            $semanticCandidateCount = count($semanticCandidates);
            if ($semanticCandidates !== []) {
                $semanticCandidates = array_map(
                    static fn (array $candidate, int $index): array => [
                        ...$candidate,
                        'lexical_rank' => null,
                        'lexical_score' => null,
                        'semantic_rank' => $index + 1,
                        'semantic_score' => (float) $candidate['score'],
                        'semantic_distance' => (float) $candidate['distance'],
                    ],
                    $semanticCandidates,
                    array_keys($semanticCandidates),
                );
                if ($requestedMode === 'hybrid') {
                    $componentStarted = hrtime(true);
                    $candidates = $this->rankFusion->fuse($lexical, $semanticCandidates);
                    $timings['fusion_ms'] = $this->elapsed($componentStarted);
                    $effectiveMode = 'hybrid';
                    $retrieverVersion = $hybridVersion;
                } else {
                    $candidates = $semanticCandidates;
                    $effectiveMode = 'semantic';
                    $retrieverVersion = $semanticVersion;
                }
            } else {
                // Preserve the exact Phase 2 candidate list and ordering when
                // semantic retrieval is unavailable or has no qualified match.
                $fallbackReason = $semantic->fallbackReason
                    ?? ($semantic->candidates === [] ? 'no_semantic_matches' : 'no_semantic_supporting_matches');
            }
        }

        $componentStarted = hrtime(true);
        $assembled = $this->contextAssembler->assemble(
            $candidates,
            max(1, min($limit, 20)),
            $mandatory->candidates,
        );
        $timings['assembly_ms'] = $this->elapsed($componentStarted);
        if ($assembled['diagnostic'] !== null) {
            $blockers = collect($mandatory->candidates)
                ->map(fn (array $candidate): array => [
                    'revision_id' => (int) $candidate['chunk']->knowledge_source_revision_id,
                    'reason' => $assembled['diagnostic'],
                ])
                ->unique('revision_id')
                ->values()
                ->all();
            $scope['policy_blockers'] = $blockers;

            return $this->finish(
                'policy_blocked', $queryHash, $phase2Version, $ontologyVersion, $scope,
                [], [], [], hash('sha256', '[]'), $started, $user, $rbacGroupId, $targetVmGroupId, $trigger,
                $requestedMode, 'blocked', $assembled['diagnostic'], $semantic,
                $this->metadata(
                    $timings,
                    $semantic,
                    count($mandatory->candidates),
                    $blockers,
                    count($lexical),
                    $semanticCandidateCount,
                ),
            );
        }

        $candidateTrace = $this->candidateTrace(
            $mandatory->candidates,
            $candidates,
            $assembled['evidence'],
        );

        return $this->finish(
            $assembled['evidence'] === [] ? 'no_results' : 'completed',
            $queryHash,
            $retrieverVersion,
            $ontologyVersion,
            $scope,
            $candidateTrace,
            $assembled['evidence'],
            $assembled['context'],
            $assembled['context_checksum'],
            $started,
            $user,
            $rbacGroupId,
            $targetVmGroupId,
            $trigger,
            $requestedMode,
            $effectiveMode,
            $fallbackReason,
            $semantic,
            $this->metadata(
                $timings,
                $semantic,
                count($mandatory->candidates),
                [],
                count($lexical),
                $semanticCandidateCount,
            ),
        );
    }

    /**
     * @param  array<string, mixed>  $scope
     * @param  array<int, array<string, mixed>>  $candidateTrace
     * @param  array<int, array<string, mixed>>  $evidence
     * @param  array<int, array<string, mixed>>  $context
     * @param  array<string, mixed>  $retrievalMetadata
     */
    private function finish(
        string $status,
        string $queryHash,
        string $retrieverVersion,
        string $ontologyVersion,
        array $scope,
        array $candidateTrace,
        array $evidence,
        array $context,
        string $contextChecksum,
        int $started,
        User $user,
        ?int $rbacGroupId,
        ?int $targetVmGroupId,
        ?array $trigger,
        string $requestedMode,
        string $effectiveMode,
        ?string $fallbackReason,
        ?SemanticRetrievalResult $semantic,
        array $retrievalMetadata,
    ): KnowledgeQueryResult {
        $latencyMs = $this->elapsed($started);
        $event = KnowledgeRetrievalEvent::query()->create([
            'query_hash' => $queryHash,
            'user_id' => $user->id,
            'rbac_group_id' => $rbacGroupId,
            'target_vm_group_id' => $targetVmGroupId,
            'trigger_type' => $this->triggerValue($trigger, 'type', 48),
            'trigger_id' => $this->triggerValue($trigger, 'id', 64),
            'trigger_label' => $this->triggerValue($trigger, 'label', 160),
            'provider' => $scope['provider'],
            'os_family' => $scope['os_family'],
            'resolved_scope' => $scope,
            'retriever_version' => $retrieverVersion,
            'requested_mode' => $requestedMode,
            'effective_mode' => $effectiveMode,
            'fallback_reason' => $fallbackReason,
            'embedding_generation_id' => $semantic?->generationId,
            'retrieval_metadata' => $retrievalMetadata,
            'ontology_version' => $ontologyVersion,
            'candidate_count' => count($candidateTrace),
            'selected_count' => count($evidence),
            'candidate_trace' => $candidateTrace,
            'selected_chunks' => array_map(fn (array $item): array => [
                'source_revision_id' => $item['source_revision_id'],
                'chunk_id' => $item['chunk_id'],
                'chunk_checksum' => $item['chunk_checksum'],
                'excerpt_checksum' => $item['excerpt_checksum'],
                'selection_reason' => $item['retrieval']['selection_reason'] ?? 'supporting',
                'lexical_rank' => $item['retrieval']['lexical_rank'] ?? null,
                'semantic_rank' => $item['retrieval']['semantic_rank'] ?? null,
                'fusion_rank' => $item['retrieval']['fusion_rank'] ?? null,
            ], $evidence),
            'latency_ms' => $latencyMs,
            'context_checksum' => $contextChecksum,
            'status' => $status,
        ]);

        return new KnowledgeQueryResult(
            $status,
            $queryHash,
            $retrieverVersion,
            $ontologyVersion,
            $scope,
            $evidence,
            $context,
            $contextChecksum,
            (int) $event->id,
            $latencyMs,
            $requestedMode,
            $effectiveMode,
            $fallbackReason,
            $semantic?->generationId,
            $retrievalMetadata,
        );
    }

    /**
     * @param  array<int, array<string, mixed>>  $mandatory
     * @param  array<int, array<string, mixed>>  $candidates
     * @param  array<int, array<string, mixed>>  $evidence
     * @return array<int, array<string, mixed>>
     */
    private function candidateTrace(array $mandatory, array $candidates, array $evidence): array
    {
        $selected = collect($evidence)->keyBy('chunk_id');
        $trace = [];
        $seen = [];
        foreach ([...$mandatory, ...$candidates] as $index => $candidate) {
            $chunk = $candidate['chunk'];
            if (isset($seen[(int) $chunk->id])) {
                continue;
            }
            $seen[(int) $chunk->id] = true;
            $revision = $chunk->revision;
            if (! $revision) {
                continue;
            }
            $isMandatory = ($candidate['selection_reason'] ?? null) === 'mandatory';
            $lexicalRank = array_key_exists('lexical_rank', $candidate)
                ? $candidate['lexical_rank']
                : ($isMandatory ? null : $index - count($mandatory) + 1);
            $selectedEvidence = $selected->get((int) $chunk->id);
            $trace[] = [
                'chunk_id' => (int) $chunk->id,
                'source_revision_id' => (int) $chunk->knowledge_source_revision_id,
                'source_id' => (int) $revision->automation_knowledge_source_id,
                'selected' => $selectedEvidence !== null,
                'selection_reason' => $selectedEvidence['retrieval']['selection_reason'] ?? null,
                'policy_authority' => $candidate['policy_authority'] ?? null,
                'validator_key' => $candidate['validator_key'] ?? null,
                'lexical_rank' => $lexicalRank,
                'lexical_score' => array_key_exists('lexical_score', $candidate)
                    ? $this->rounded($candidate['lexical_score'])
                    : ($isMandatory ? null : $this->rounded($candidate['score'])),
                'semantic_rank' => $candidate['semantic_rank'] ?? null,
                'semantic_score' => $this->rounded($candidate['semantic_score'] ?? null),
                'semantic_distance' => $this->rounded($candidate['semantic_distance'] ?? null),
                'fusion_rank' => $candidate['fusion_rank'] ?? null,
                'fusion_score' => $this->rounded($candidate['fusion_score'] ?? null),
                'matched_concepts' => $candidate['matched_concepts'] ?? [],
                'chunk_checksum' => $chunk->checksum,
                'reasons' => $candidate['reasons'] ?? [],
            ];
        }

        return $trace;
    }

    /**
     * @param  array<string, float>  $timings
     * @param  array<int, array{revision_id: int, reason: string}>  $blockers
     * @return array<string, mixed>
     */
    private function metadata(
        array $timings,
        ?SemanticRetrievalResult $semantic,
        int $mandatoryCount,
        array $blockers,
        int $lexicalCandidateCount = 0,
        int $semanticCandidateCount = 0,
    ): array {
        return [
            'configuration_version' => (string) config('knowledge-retrieval.configuration_version', '3.4.0'),
            'embedding_model' => $semantic?->model,
            'embedding_model_revision' => $semantic?->modelRevision,
            'embedding_provider' => $semantic?->embeddingProvider,
            'semantic_max_distance' => $semantic?->maxDistance,
            'rrf_constant' => (int) config('knowledge-retrieval.rrf.constant', 60),
            'candidate_depth_limit' => (int) config('knowledge-retrieval.max_candidates', 50),
            'lexical_candidate_count' => $lexicalCandidateCount,
            'semantic_candidate_count' => $semanticCandidateCount,
            'fusion_tie_break' => 'best_rank_then_chunk_id',
            'component_timings_ms' => [
                ...$timings,
                ...($semantic?->componentTimings ?? []),
            ],
            'mandatory_candidate_count' => $mandatoryCount,
            'policy_blockers' => $blockers,
        ];
    }

    private function queryHash(string $prompt): string
    {
        return hash_hmac('sha256', $prompt, (string) config('app.key'));
    }

    private function triggerValue(?array $trigger, string $key, int $maximum): ?string
    {
        $value = trim((string) ($trigger[$key] ?? ''));

        return $value === '' ? null : mb_substr($value, 0, $maximum);
    }

    private function elapsed(int $started): float
    {
        return round((hrtime(true) - $started) / 1_000_000, 3);
    }

    private function rounded(mixed $value): ?float
    {
        return is_numeric($value) ? round((float) $value, 6) : null;
    }

    /**
     * @param  array<int, array<string, mixed>>  $candidates
     * @param  array<int, int>  $excludedChunkIds
     * @return array<int, array<string, mixed>>
     */
    private function withoutChunks(array $candidates, array $excludedChunkIds): array
    {
        if ($excludedChunkIds === []) {
            return $candidates;
        }

        return array_values(array_filter(
            $candidates,
            static fn (array $candidate): bool => ! in_array((int) $candidate['chunk']->id, $excludedChunkIds, true),
        ));
    }
}
