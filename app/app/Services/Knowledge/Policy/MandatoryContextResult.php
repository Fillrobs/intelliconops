<?php

namespace App\Services\Knowledge\Policy;

final class MandatoryContextResult
{
    /**
     * @param  array<int, array<string, mixed>>  $candidates
     * @param  array<int, array{revision_id: int, reason: string}>  $blockers
     */
    public function __construct(
        public readonly array $candidates,
        public readonly array $blockers,
    ) {}

    public function blocked(): bool
    {
        return $this->blockers !== [];
    }
}
