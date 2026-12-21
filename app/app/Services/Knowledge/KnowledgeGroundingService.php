<?php

namespace App\Services\Knowledge;

use App\Models\User;
use App\Services\AutomationKnowledgeRetriever;
use Illuminate\Validation\ValidationException;

class KnowledgeGroundingService
{
    public function __construct(
        private readonly AutomationKnowledgeRetriever $legacyRetriever,
        private readonly KnowledgeQueryService $queryService,
    ) {}

    /**
     * @return array{
     *     mode: string,
     *     context: array<int, array<string, mixed>>,
     *     sources: array<int, array<string, mixed>>,
     *     query_result: ?KnowledgeQueryResult
     * }
     */
    public function ground(
        string $prompt,
        ?string $provider,
        ?string $osFamily,
        ?User $user,
        ?int $rbacGroupId = null,
        ?int $targetVmGroupId = null,
        ?array $trigger = null,
        ?string $environment = null,
        ?string $resourceType = null,
    ): array {
        if (config('knowledge-retrieval.query_service_enabled') && $user) {
            $result = $this->queryService->query(
                $prompt,
                $provider,
                $osFamily,
                $user,
                rbacGroupId: $rbacGroupId,
                targetVmGroupId: $targetVmGroupId,
                trigger: $trigger,
                environment: $environment,
                resourceType: $resourceType,
            );

            if ($result->status === 'policy_blocked') {
                $reasons = collect($result->scope['policy_blockers'] ?? [])
                    ->pluck('reason')
                    ->filter()
                    ->unique()
                    ->implode(', ');
                throw ValidationException::withMessages([
                    'knowledge_policy' => 'Applicable mandatory knowledge could not be assembled safely'.
                        ($reasons !== '' ? ': '.$reasons : '').'.',
                ]);
            }

            return [
                'mode' => 'knowledge_query_service',
                'context' => $result->context,
                'sources' => $this->sourceReferences($result->evidence),
                'query_result' => $result,
            ];
        }

        $sources = $this->legacyRetriever->retrieve(
            $prompt,
            $provider,
            $osFamily,
            user: $user,
            rbacGroupId: $rbacGroupId,
            targetVmGroupId: $targetVmGroupId,
        );

        return [
            'mode' => 'legacy_retriever',
            'context' => $this->legacyRetriever->context($sources),
            'sources' => $sources->map->only(['id', 'title', 'checksum', 'current_revision_id'])->all(),
            'query_result' => null,
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $evidence
     * @return array<int, array<string, mixed>>
     */
    private function sourceReferences(array $evidence): array
    {
        $references = [];
        foreach ($evidence as $item) {
            if (! isset(
                $item['source_id'],
                $item['title'],
                $item['source_checksum'],
                $item['source_revision_id'],
                $item['chunk_id'],
            )) {
                continue;
            }

            $sourceId = (int) $item['source_id'];
            $references[$sourceId] ??= [
                'id' => $sourceId,
                'title' => $item['title'],
                'checksum' => $item['source_checksum'],
                'source_revision_id' => $item['source_revision_id'],
                'chunk_ids' => [],
            ];
            $references[$sourceId]['chunk_ids'][] = $item['chunk_id'];
        }

        return array_values($references);
    }
}
