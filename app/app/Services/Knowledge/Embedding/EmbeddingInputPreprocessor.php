<?php

namespace App\Services\Knowledge\Embedding;

use InvalidArgumentException;

class EmbeddingInputPreprocessor
{
    public function __construct(private readonly EmbeddingEligibilityService $eligibility) {}

    /** @param array<string, mixed> $generation */
    public function prepare(ApprovedEmbeddingInput $input, array $generation): ApprovedEmbeddingInput
    {
        $profile = (array) config('knowledge-embedding.preprocessing_profiles.'.$generation['preprocessing_profile'], []);
        $prefix = $profile[$input->kind] ?? null;
        if (! is_string($prefix)) {
            throw new InvalidArgumentException('Embedding preprocessing profile is incomplete.');
        }

        $prepared = $input->withPrefix($prefix);
        $decision = $this->eligibility->forPreparedInput($prepared);
        if (! $decision->eligible) {
            throw new InvalidArgumentException('Preprocessed embedding input is not eligible.');
        }

        return $prepared;
    }
}
