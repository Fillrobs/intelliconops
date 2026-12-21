<?php

namespace App\Services\Knowledge\Embedding;

use LogicException;

final class ApprovedEmbeddingInput
{
    private function __construct(
        public readonly string $text,
        public readonly string $kind,
        public readonly string $classification,
        public readonly string $policyVersion,
        public readonly string $checksum,
    ) {}

    public static function fromDecision(string $text, string $kind, EmbeddingEligibility $decision): self
    {
        if (! $decision->eligible) {
            throw new LogicException('Blocked content cannot become an approved embedding input.');
        }
        if (! in_array($kind, ['document', 'query'], true)) {
            throw new LogicException('Embedding input kind must be document or query.');
        }

        return new self(
            text: $text,
            kind: $kind,
            classification: $decision->classification,
            policyVersion: $decision->policyVersion,
            checksum: hash('sha256', $text),
        );
    }

    public function withPrefix(string $prefix): self
    {
        return new self(
            text: $prefix.$this->text,
            kind: $this->kind,
            classification: $this->classification,
            policyVersion: $this->policyVersion,
            checksum: hash('sha256', $prefix.$this->text),
        );
    }
}
