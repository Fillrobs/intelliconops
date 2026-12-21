<?php

namespace Tests\Unit;

use App\Services\Knowledge\Embedding\EmbeddingRolloutScope;
use InvalidArgumentException;
use Tests\TestCase;

class Phase3EmbeddingRolloutScopeTest extends TestCase
{
    public function test_empty_rollout_scopes_disable_semantic_queries_and_backfills(): void
    {
        config()->set('knowledge-embedding.rollout_scopes', '');
        $scope = app(EmbeddingRolloutScope::class);

        $this->assertNull($scope->queryOverlayGroupIds([12]));
        $this->assertFalse($scope->allowsRebuildScope(null));
        $this->assertFalse($scope->allowsRebuildScope(12));
    }

    public function test_named_group_rollout_filters_authorized_groups_to_the_allowlist(): void
    {
        config()->set('knowledge-embedding.rollout_scopes', '12,27');
        $scope = app(EmbeddingRolloutScope::class);

        $this->assertSame([12, 27], $scope->queryOverlayGroupIds([12, 27, 35]));
        $this->assertNull($scope->queryOverlayGroupIds([35]));
        $this->assertTrue($scope->allowsRebuildScope(12));
        $this->assertFalse($scope->allowsRebuildScope(35));
        $this->assertTrue($scope->allowsRebuildScope(null));
    }

    public function test_global_rollout_uses_only_global_vectors_for_all_callers(): void
    {
        config()->set('knowledge-embedding.rollout_scopes', 'global');
        $scope = app(EmbeddingRolloutScope::class);

        $this->assertSame([], $scope->queryOverlayGroupIds([12, 27]));
        $this->assertSame([], $scope->queryOverlayGroupIds([]));
        $this->assertTrue($scope->allowsRebuildScope(null));
        $this->assertFalse($scope->allowsRebuildScope(12));
    }

    public function test_invalid_rollout_scope_configuration_is_reported(): void
    {
        config()->set('knowledge-embedding.rollout_scopes', '12,not-a-group');

        $this->expectException(InvalidArgumentException::class);
        app(EmbeddingRolloutScope::class)->queryOverlayGroupIds([12]);
    }
}
