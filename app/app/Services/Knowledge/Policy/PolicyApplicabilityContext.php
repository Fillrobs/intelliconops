<?php

namespace App\Services\Knowledge\Policy;

final class PolicyApplicabilityContext
{
    /** @param array<int, int> $overlayGroupIds */
    public function __construct(
        public readonly ?string $provider,
        public readonly ?string $osFamily,
        public readonly ?string $environment,
        public readonly ?string $resourceType,
        public readonly array $overlayGroupIds = [],
    ) {}
}
