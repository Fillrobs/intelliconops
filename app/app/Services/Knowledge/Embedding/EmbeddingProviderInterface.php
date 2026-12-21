<?php

namespace App\Services\Knowledge\Embedding;

/**
 * Provider-neutral embedding contract.
 *
 * Implementations must record, on every result, the model, immutable revision,
 * dimensions and input checksum so vectors are never compared across
 * incompatible generations. Failures must raise EmbeddingProviderException so
 * callers can fall back to lexical retrieval.
 */
interface EmbeddingProviderInterface
{
    public function embedDocument(ApprovedEmbeddingInput $input): EmbeddingVector;

    public function embedQuery(ApprovedEmbeddingInput $input): EmbeddingVector;

    public function name(): string;
}
