<?php

namespace App\Services;

use App\Models\Blueprint;
use App\Models\BlueprintVersion;

/**
 * Indexes published Blueprints so the composition planner can prefer reusing an
 * existing capability over authoring a new Blueprint. The index only exposes the
 * stable, declared input/output contract of each published version; it never
 * exposes internal workflow steps, secrets, or draft content.
 */
class BlueprintCapabilityIndex
{
    /**
     * A catalogue of reusable published Blueprint versions for one provider.
     *
     * @return array<int, array<string, mixed>>
     */
    public function catalogue(string $provider): array
    {
        return Blueprint::query()
            ->where('provider', $provider)
            ->where('status', 'published')
            ->orderBy('category')
            ->orderBy('label')
            ->get()
            ->map(function (Blueprint $blueprint): ?array {
                $version = $this->publishedVersion($blueprint);
                if (! $version) {
                    return null;
                }

                return [
                    'blueprint_version_id' => $version->id,
                    'name' => $blueprint->name,
                    'label' => $blueprint->label,
                    'category' => $blueprint->category,
                    'description' => (string) $blueprint->description,
                    'requires_approval' => (bool) $blueprint->requires_approval,
                    'inputs' => $this->fieldTypes($version->schema),
                    'required_inputs' => array_values($version->schema['required'] ?? []),
                    'outputs' => $this->fieldTypes($version->output_schema),
                ];
            })
            ->filter()
            ->values()
            ->all();
    }

    /**
     * Recommend a reusable published version that declares every required output
     * field with a compatible type. Returns the first strong match, or null.
     *
     * @param  array<string, string>  $requiredOutputs  field => type
     */
    public function recommend(string $provider, array $requiredOutputs): ?array
    {
        foreach ($this->catalogue($provider) as $candidate) {
            if ($this->covers($candidate['outputs'], $requiredOutputs)) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * Find a published version whose outputs cover the required contract with
     * compatible types AND whose required inputs are all satisfiable by the
     * provided input field names. Used to convert an `author` step into `reuse`
     * so a capability that already exists is never re-authored.
     *
     * @param  array<string, string>  $requiredOutputs  field => type
     * @param  array<int, string>  $availableInputs  field names the plan provides
     */
    public function matchForContract(string $provider, array $requiredOutputs, array $availableInputs): ?array
    {
        foreach ($this->catalogue($provider) as $candidate) {
            if (! $this->covers($candidate['outputs'], $requiredOutputs)) {
                continue;
            }
            if (array_diff($candidate['required_inputs'], $availableInputs) !== []) {
                continue;
            }

            return $candidate;
        }

        return null;
    }

    /**
     * Resolve a specific published version for a provider, returning its declared
     * contract, or null when it is not a reusable published version.
     */
    public function resolve(int $blueprintVersionId, string $provider): ?array
    {
        $version = BlueprintVersion::query()
            ->with('blueprint')
            ->where('id', $blueprintVersionId)
            ->where('status', 'published')
            ->where(fn ($query) => $query->whereNotNull('published_at')->orWhereNotNull('approved_review_id'))
            ->first();
        if (! $version || ! $version->isExecutionEligible() || $version->blueprint->provider !== $provider) {
            return null;
        }
        if ($version->blueprint->status === 'retired') {
            return null;
        }

        return [
            'blueprint_version_id' => $version->id,
            'blueprint_id' => $version->blueprint_id,
            'name' => $version->blueprint->name,
            'label' => $version->blueprint->label,
            'requires_approval' => (bool) $version->blueprint->requires_approval,
            'inputs' => $this->fieldTypes($version->schema),
            'required_inputs' => array_values($version->schema['required'] ?? []),
            'outputs' => $this->fieldTypes($version->output_schema),
        ];
    }

    private function publishedVersion(Blueprint $blueprint): ?BlueprintVersion
    {
        return $blueprint->versions()
            ->where('status', 'published')
            ->where(fn ($query) => $query->whereNotNull('published_at')->orWhereNotNull('approved_review_id'))
            ->orderByDesc('version')
            ->get()->first(fn (BlueprintVersion $version) => $version->isExecutionEligible());
    }

    /**
     * @param  array<string, string>  $available  field => type
     * @param  array<string, string>  $required  field => type
     */
    private function covers(array $available, array $required): bool
    {
        foreach ($required as $field => $type) {
            $actual = $available[$field] ?? null;
            if ($actual === null) {
                return false;
            }
            if ($actual !== $type && ! ($type === 'number' && $actual === 'integer')) {
                return false;
            }
        }

        return $required !== [];
    }

    /**
     * @return array<string, string> field => declared JSON Schema type
     */
    private function fieldTypes(mixed $schema): array
    {
        $properties = is_array($schema) ? ($schema['properties'] ?? []) : [];
        if (! is_array($properties)) {
            return [];
        }
        $types = [];
        foreach ($properties as $field => $definition) {
            if (is_string($field) && is_array($definition) && is_string($definition['type'] ?? null)) {
                $types[$field] = $definition['type'];
            }
        }

        return $types;
    }
}
