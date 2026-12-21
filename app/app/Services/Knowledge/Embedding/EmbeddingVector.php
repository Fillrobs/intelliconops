<?php

namespace App\Services\Knowledge\Embedding;

use InvalidArgumentException;

/**
 * A single produced embedding plus the generation it belongs to.
 *
 * The checksum is taken over the exact input text that was embedded, so a
 * stored vector can be verified against the source chunk without retaining
 * extra copies of the embedded text.
 */
final class EmbeddingVector
{
    /**
     * @param  array<int, float>  $vector
     */
    public function __construct(
        public readonly array $vector,
        public readonly int $dimensions,
        public readonly string $model,
        public readonly string $modelRevision,
        public readonly string $inputChecksum,
        public readonly string $provider,
    ) {
        if ($dimensions <= 0) {
            throw new InvalidArgumentException('Embedding dimensions must be positive.');
        }

        if (count($vector) !== $dimensions) {
            throw new InvalidArgumentException(
                'Embedding has '.count($vector)." values but generation declares {$dimensions} dimensions."
            );
        }

        $normSquared = 0.0;
        foreach ($vector as $value) {
            if (! is_finite((float) $value)) {
                throw new InvalidArgumentException('Embedding values must be finite.');
            }
            $normSquared += ((float) $value) ** 2;
        }
        if ($normSquared <= 0.0) {
            throw new InvalidArgumentException('Embedding vector must have a non-zero norm.');
        }
    }

    public static function checksumFor(string $text): string
    {
        return hash('sha256', $text);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'vector' => array_values($this->vector),
            'dimensions' => $this->dimensions,
            'model' => $this->model,
            'model_revision' => $this->modelRevision,
            'input_checksum' => $this->inputChecksum,
            'provider' => $this->provider,
        ];
    }
}
