<?php

namespace App\Services\Knowledge;

use Illuminate\Contracts\Support\Arrayable;
use JsonSerializable;

/** @implements Arrayable<string, mixed> */
final class KnowledgeQueryResult implements Arrayable, JsonSerializable
{
    /**
     * @param  array<string, mixed>  $scope
     * @param  array<int, array<string, mixed>>  $evidence
     * @param  array<int, array<string, mixed>>  $context
     */
    public function __construct(
        public readonly string $status,
        public readonly string $queryHash,
        public readonly string $retrieverVersion,
        public readonly string $ontologyVersion,
        public readonly array $scope,
        public readonly array $evidence,
        public readonly array $context,
        public readonly string $contextChecksum,
        public readonly ?int $eventId,
        public readonly float $latencyMs,
        public readonly string $requestedMode = 'lexical',
        public readonly string $effectiveMode = 'lexical',
        public readonly ?string $fallbackReason = null,
        public readonly ?string $embeddingGenerationId = null,
        public readonly array $retrievalMetadata = [],
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'status' => $this->status,
            'query_hash' => $this->queryHash,
            'retriever_version' => $this->retrieverVersion,
            'ontology_version' => $this->ontologyVersion,
            'scope' => $this->scope,
            'evidence' => $this->evidence,
            'context' => $this->context,
            'context_checksum' => $this->contextChecksum,
            'event_id' => $this->eventId,
            'latency_ms' => $this->latencyMs,
            'requested_mode' => $this->requestedMode,
            'effective_mode' => $this->effectiveMode,
            'fallback_reason' => $this->fallbackReason,
            'embedding_generation_id' => $this->embeddingGenerationId,
            'retrieval_metadata' => $this->retrievalMetadata,
        ];
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
