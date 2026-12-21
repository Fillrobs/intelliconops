<?php

namespace App\Services\Knowledge\Embedding;

use InvalidArgumentException;

class EmbeddingResultValidator
{
    /** @param array<string, mixed> $generation */
    public function assertMatches(EmbeddingVector $embedding, array $generation, ApprovedEmbeddingInput $input): void
    {
        if ($embedding->dimensions !== $generation['dimensions']
            || $embedding->provider !== $generation['driver']
            || $embedding->model !== $generation['model']
            || $embedding->modelRevision !== $generation['model_revision']
            || ! hash_equals($input->checksum, $embedding->inputChecksum)) {
            throw new InvalidArgumentException('Embedding result does not match the approved generation and input.');
        }
    }
}
