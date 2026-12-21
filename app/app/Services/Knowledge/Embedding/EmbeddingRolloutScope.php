<?php

namespace App\Services\Knowledge\Embedding;

use App\Models\KnowledgeSourceRevision;

class EmbeddingRolloutScope
{
    /**
     * @return array<int, int>|null Null means semantic retrieval is not enabled for this request.
     */
    public function queryOverlayGroupIds(array $authorizedGroupIds): ?array
    {
        $scopes = $this->configuredScopes();
        $groupScopes = array_values(array_filter($scopes, 'is_int'));
        $authorizedGroupIds = array_values(array_unique(array_map('intval', $authorizedGroupIds)));
        $activeGroupIds = array_values(array_intersect($authorizedGroupIds, $groupScopes));

        if ($activeGroupIds === [] && ! in_array('global', $scopes, true)) {
            return null;
        }

        return $activeGroupIds;
    }

    public function allowsRevision(KnowledgeSourceRevision $revision): bool
    {
        $scopes = $this->configuredScopes();
        if ($scopes === []) {
            return false;
        }

        $groupId = $revision->rbac_group_id;

        return $groupId === null
            || in_array((int) $groupId, array_filter($scopes, 'is_int'), true);
    }

    public function allowsRebuildScope(?int $rbacGroupId): bool
    {
        $scopes = $this->configuredScopes();

        return $rbacGroupId === null
            ? $scopes !== []
            : in_array($rbacGroupId, array_filter($scopes, 'is_int'), true);
    }

    /**
     * @return array<int, int|string>
     */
    private function configuredScopes(): array
    {
        $rawScopes = config('knowledge-embedding.rollout_scopes', '');
        if (! is_string($rawScopes)) {
            throw new EmbeddingRolloutScopeException('Invalid KNOWLEDGE_EMBEDDING_ROLLOUT_SCOPES value.');
        }
        if (trim($rawScopes) === '') {
            return [];
        }

        $scopes = [];
        foreach (explode(',', $rawScopes) as $rawScope) {
            $rawScope = trim($rawScope);
            if (strtolower($rawScope) === 'global') {
                $scopes[] = 'global';

                continue;
            }

            $groupId = filter_var($rawScope, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($groupId === false) {
                throw new EmbeddingRolloutScopeException('Invalid KNOWLEDGE_EMBEDDING_ROLLOUT_SCOPES value.');
            }
            $scopes[] = $groupId;
        }

        return array_values(array_unique($scopes));
    }
}
