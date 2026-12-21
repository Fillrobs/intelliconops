<?php

namespace App\Services\Knowledge\Embedding;

use InvalidArgumentException;

/**
 * Resolves the pinned embedding generation from config.
 *
 * The active generation is the single model/revision/dimension/distance a
 * stored vector belongs to. Comparing vectors across generations is invalid,
 * so callers must always resolve identity through here rather than reading
 * raw config.
 */
class EmbeddingGenerationRegistry
{
    /** @return array{id: string, driver: string, model: string, model_revision: string, dimensions: int, distance: string, preprocessing_profile: string, eligibility_policy_version: string, normalisation: string, max_distance: float} */
    public function active(): array
    {
        $name = (string) config('knowledge-embedding.active_generation', 'default');

        return $this->get($name);
    }

    /** @return array{id: string, driver: string, model: string, model_revision: string, dimensions: int, distance: string, preprocessing_profile: string, eligibility_policy_version: string, normalisation: string, max_distance: float} */
    public function get(string $name): array
    {
        $generations = (array) config('knowledge-embedding.generations', []);
        $generation = $generations[$name] ?? null;

        if (! is_array($generation)) {
            throw new InvalidArgumentException("Unknown embedding generation [{$name}].");
        }

        $dimensions = (int) ($generation['dimensions'] ?? 0);
        if ($dimensions <= 0) {
            throw new InvalidArgumentException("Embedding generation [{$name}] must declare positive dimensions.");
        }
        $distance = (string) ($generation['distance'] ?? 'cosine');
        if ($distance !== 'cosine') {
            throw new InvalidArgumentException("Embedding generation [{$name}] uses an unsupported distance metric.");
        }
        $model = trim((string) ($generation['model'] ?? ''));
        $revision = trim((string) ($generation['model_revision'] ?? ''));
        $preprocessing = trim((string) ($generation['preprocessing_profile'] ?? ''));
        if ($model === '' || $revision === '' || $preprocessing === '') {
            throw new InvalidArgumentException("Embedding generation [{$name}] must pin model, revision and preprocessing profile.");
        }
        $maxDistance = $generation['max_distance'] ?? null;
        if (! is_int($maxDistance) && ! is_float($maxDistance)) {
            throw new InvalidArgumentException("Embedding generation [{$name}] must declare a numeric maximum cosine distance.");
        }
        $maxDistance = (float) $maxDistance;
        if (! is_finite($maxDistance) || $maxDistance < 0.0 || $maxDistance > 2.0) {
            throw new InvalidArgumentException("Embedding generation [{$name}] maximum cosine distance must be between 0 and 2.");
        }

        return [
            'id' => $name,
            'driver' => (string) ($generation['driver'] ?? 'deterministic'),
            'model' => $model,
            'model_revision' => $revision,
            'dimensions' => $dimensions,
            'distance' => $distance,
            'preprocessing_profile' => $preprocessing,
            'eligibility_policy_version' => (string) ($generation['eligibility_policy_version'] ?? '1.0.0'),
            'normalisation' => (string) ($generation['normalisation'] ?? 'l2'),
            'max_distance' => $maxDistance,
        ];
    }

    public function driver(): string
    {
        return $this->active()['driver'];
    }

    public function model(): string
    {
        return $this->active()['model'];
    }

    public function modelRevision(): string
    {
        return $this->active()['model_revision'];
    }

    public function dimensions(): int
    {
        return $this->active()['dimensions'];
    }

    public function distance(): string
    {
        return $this->active()['distance'];
    }

    public function enabled(): bool
    {
        return (bool) config('knowledge-embedding.enabled', false);
    }

    public function hybridEnabled(): bool
    {
        return (bool) config('knowledge-embedding.hybrid_enabled', false);
    }
}
