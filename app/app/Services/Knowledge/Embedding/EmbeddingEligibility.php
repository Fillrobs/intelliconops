<?php

namespace App\Services\Knowledge\Embedding;

/**
 * The outcome of an eligibility evaluation for one item of content.
 */
final class EmbeddingEligibility
{
    public function __construct(
        public readonly bool $eligible,
        public readonly string $classification,
        public readonly ?string $reason = null,
        public readonly string $policyVersion = '1.0.0',
    ) {}

    public static function allowed(string $classification, string $policyVersion = '1.0.0'): self
    {
        return new self(true, $classification, null, $policyVersion);
    }

    public static function blocked(string $classification, string $reason, string $policyVersion = '1.0.0'): self
    {
        return new self(false, $classification, $reason, $policyVersion);
    }

    /** @return array{eligible: bool, classification: string, reason: ?string, status: string, policy_version: string} */
    public function toArray(): array
    {
        return [
            'eligible' => $this->eligible,
            'classification' => $this->classification,
            'reason' => $this->reason,
            'status' => $this->eligible ? 'eligible' : 'blocked',
            'policy_version' => $this->policyVersion,
        ];
    }
}
