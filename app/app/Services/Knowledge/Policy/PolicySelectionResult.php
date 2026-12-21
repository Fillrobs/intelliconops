<?php

namespace App\Services\Knowledge\Policy;

use App\Models\KnowledgeSourceRevision;

final class PolicySelectionResult
{
    /**
     * @param  array<int, KnowledgeSourceRevision>  $policies
     * @param  array<int, array{revision_id: int, reason: string}>  $blockers
     */
    public function __construct(
        public readonly array $policies,
        public readonly array $blockers,
    ) {}

    public function blocked(): bool
    {
        return $this->blockers !== [];
    }
}
