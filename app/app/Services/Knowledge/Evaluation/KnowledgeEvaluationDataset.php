<?php

namespace App\Services\Knowledge\Evaluation;

use RuntimeException;
use UnexpectedValueException;

class KnowledgeEvaluationDataset
{
    /**
     * @return array{
     *     version: string,
     *     hash: string,
     *     corpus_versions: array<string, int>,
     *     phase0_baseline_metrics: array<string, mixed>,
     *     source_catalog: array<int, array<string, mixed>>,
     *     cases: array<int, array<string, mixed>>
     * }
     */
    public function load(string $split = 'all'): array
    {
        if (! in_array($split, ['development', 'held_out', 'all'], true)) {
            throw new UnexpectedValueException('Evaluation split must be development, held_out, or all.');
        }

        $manifestPath = database_path('fixtures/automation-knowledge-phase3-evaluation.json');
        $manifest = $this->readJson($manifestPath);
        $corpora = [];
        $corpusHashes = [];
        $sourceCatalog = [];
        foreach ($manifest['corpora'] ?? [] as $name => $definition) {
            if (! is_string($name) || ! is_array($definition) || ! is_string($definition['fixture'] ?? null)) {
                throw new UnexpectedValueException('Evaluation corpus manifest is invalid.');
            }

            $fixturePath = base_path($definition['fixture']);
            $corpora[$name] = $this->readJson($fixturePath);
            $corpusHashes[$name] = hash_file('sha256', $fixturePath);
            $sourceCatalog = [
                ...$sourceCatalog,
                ...($corpora[$name]['sources'] ?? $corpora[$name]['additional_sources'] ?? []),
            ];
        }

        $cases = [];
        if (in_array($split, ['development', 'all'], true)) {
            foreach ($manifest['development_cases'] ?? [] as $reference) {
                $corpus = $corpora[$reference['corpus'] ?? ''] ?? null;
                $referenceId = $reference['id'] ?? null;
                if (! is_array($corpus) || ! is_string($referenceId) || ! is_string($reference['category'] ?? null)) {
                    throw new UnexpectedValueException('Development evaluation case reference is invalid.');
                }

                $case = collect($corpus['cases'] ?? [])->firstWhere('id', $referenceId);
                if (! is_array($case)) {
                    throw new UnexpectedValueException("Evaluation case [{$referenceId}] is missing from its frozen corpus.");
                }

                $relevant = $case['relevant'] ?? $case['expected'] ?? [];
                $cases[] = $this->normaliseCase($case, $reference['category'], 'development', $relevant);
            }
        }

        if (in_array($split, ['held_out', 'all'], true)) {
            foreach ($manifest['held_out_cases'] ?? [] as $case) {
                if (! is_array($case) || ! is_string($case['category'] ?? null)) {
                    throw new UnexpectedValueException('Held-out evaluation case is invalid.');
                }

                $cases[] = $this->normaliseCase($case, $case['category'], 'held_out', $case['relevant'] ?? []);
            }
        }

        $caseIds = array_column($cases, 'id');
        if ($cases === [] || count($caseIds) !== count(array_unique($caseIds))) {
            throw new UnexpectedValueException('Evaluation dataset is empty or contains duplicate case IDs.');
        }

        $version = $manifest['version'] ?? null;
        if (! is_string($version) || $version === '') {
            throw new UnexpectedValueException('Evaluation dataset version is missing.');
        }

        return [
            'version' => $version,
            'hash' => hash('sha256', json_encode([
                'manifest' => hash_file('sha256', $manifestPath),
                'corpora' => $corpusHashes,
            ], JSON_THROW_ON_ERROR)),
            'corpus_versions' => collect($manifest['corpora'])
                ->map(fn (array $corpus): int => (int) ($corpus['version'] ?? 0))
                ->all(),
            'phase0_baseline_metrics' => $corpora['phase0']['baseline_metrics'] ?? [],
            'source_catalog' => $sourceCatalog,
            'cases' => $cases,
        ];
    }

    /**
     * @param  array<string, mixed>  $case
     * @param  array<int, string>  $relevant
     * @return array<string, mixed>
     */
    private function normaliseCase(array $case, string $category, string $split, array $relevant): array
    {
        foreach (['id', 'query'] as $required) {
            if (! is_string($case[$required] ?? null) || $case[$required] === '') {
                throw new UnexpectedValueException("Evaluation case is missing [{$required}].");
            }
        }
        foreach (['provider', 'os_family'] as $scope) {
            if (isset($case[$scope]) && ! is_string($case[$scope])) {
                throw new UnexpectedValueException("Evaluation case has an invalid [{$scope}].");
            }
        }

        $relevant = $this->labels($relevant);
        $prohibited = $this->labels($case['prohibited'] ?? []);
        if (array_intersect($relevant, $prohibited) !== []) {
            throw new UnexpectedValueException("Evaluation case [{$case['id']}] marks a label both relevant and prohibited.");
        }

        return [
            'id' => $case['id'],
            'split' => $split,
            'category' => $category,
            'query' => $case['query'],
            'provider' => $case['provider'] ?? null,
            'os_family' => $case['os_family'] ?? null,
            'limit' => max(1, min((int) ($case['limit'] ?? 5), 20)),
            'relevant' => $relevant,
            'prohibited' => $prohibited,
        ];
    }

    /**
     * @return array<int, string>
     */
    private function labels(mixed $labels): array
    {
        if (! is_array($labels)) {
            throw new UnexpectedValueException('Evaluation labels must be an array.');
        }

        foreach ($labels as $label) {
            if (! is_string($label) || $label === '') {
                throw new UnexpectedValueException('Evaluation labels must be non-empty strings.');
            }
        }

        return array_values(array_unique($labels));
    }

    /** @return array<string, mixed> */
    private function readJson(string $path): array
    {
        if (! is_file($path)) {
            throw new RuntimeException("Evaluation fixture is unavailable at [{$path}].");
        }

        $content = file_get_contents($path);
        if ($content === false) {
            throw new RuntimeException("Evaluation fixture could not be read at [{$path}].");
        }

        $data = json_decode($content, true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($data)) {
            throw new UnexpectedValueException('Evaluation fixture must contain a JSON object.');
        }

        return $data;
    }
}
