<?php

namespace App\Services\Promotion;

use App\Models\Blueprint;
use App\Services\BlueprintSourceService;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use RuntimeException;

final class BlueprintPromotionArtifact
{
    public function __construct(
        private readonly CanonicalJson $json,
        private readonly PromotionSecretScanner $scanner,
        private readonly PromotionSigner $signer,
        private readonly BlueprintSourceService $sources,
    ) {}

    /**
     * @param  array<int, string>  $names
     * @return array<string, mixed>
     */
    public function export(array $names = [], string $actor = 'cli', ?string $destinationRelease = null): array
    {
        $query = Blueprint::query()
            ->where('status', 'published')
            ->with(['versions' => fn ($query) => $query->where('status', 'published')->whereNotNull('published_at')->orderBy('version')])
            ->orderBy('provider')
            ->orderBy('name');
        if ($names !== []) {
            $query->whereIn('name', $names);
        }
        $blueprints = $query->get();

        if ($names !== []) {
            $missing = collect($names)->diff($blueprints->pluck('name'))->values();
            if ($missing->isNotEmpty()) {
                throw new RuntimeException('Published Blueprints were not found: '.$missing->implode(', ').'.');
            }
        }
        if ($blueprints->isEmpty()) {
            throw new RuntimeException('No published Blueprints matched the export selection.');
        }

        $items = $blueprints->map(fn (Blueprint $blueprint): array => $this->serialize($blueprint))->values()->all();
        $providerSummary = $blueprints->countBy('provider')->sortKeys()->all();
        $artifact = [
            'format' => (string) config('promotion.format'),
            'version' => (int) config('promotion.version'),
            'source' => [
                'environment' => app()->environment(),
                'url' => (string) config('app.url'),
                'release_sha' => (string) config('app.release_sha'),
            ],
            'compatibility' => [
                'feature' => (string) config('promotion.feature'),
                'destination_release_sha' => trim((string) ($destinationRelease ?: config('app.release_sha'))),
                'ontology_version' => (string) config('knowledge-ontology.version'),
            ],
            'exported_at' => now('UTC')->toIso8601String(),
            'exporter' => ['identity' => mb_substr(trim($actor) ?: 'cli', 0, 160)],
            'summary' => [
                'types' => ['blueprints'],
                'blueprints' => count($items),
                'versions' => collect($items)->sum(fn (array $item): int => count($item['record']['versions'])),
                'providers' => $providerSummary,
            ],
            'items' => $items,
        ];
        $this->assertManifestTextSafe($artifact);
        $artifact['payload_checksum'] = $this->json->checksum($items);
        $signature = $this->signer->sign($artifact);
        if ($signature !== null) {
            $artifact['signature'] = $signature;
        }

        return $artifact;
    }

    /**
     * @param  array<string, mixed>  $artifact
     * @return array{artifact: array<string, mixed>, blueprints: int, versions: int, providers: array<string, int>, vault_references: array<int, string>, signed: bool}
     */
    public function inspect(array $artifact): array
    {
        $this->assertKeys($artifact, [
            'format', 'version', 'source', 'compatibility', 'exported_at', 'exporter',
            'summary', 'items', 'payload_checksum', 'signature',
        ], ['signature'], 'artifact');
        if (($artifact['format'] ?? null) !== config('promotion.format')
            || ($artifact['version'] ?? null) !== (int) config('promotion.version')) {
            throw new RuntimeException('Unsupported promotion artifact format or version.');
        }
        foreach (['source', 'compatibility', 'exporter', 'summary'] as $object) {
            if (! is_array($artifact[$object] ?? null) || array_is_list($artifact[$object])) {
                throw new RuntimeException("Promotion {$object} must be a JSON object.");
            }
        }
        $this->assertKeys($artifact['source'], ['environment', 'url', 'release_sha'], [], 'source');
        $this->assertKeys($artifact['compatibility'], ['feature', 'destination_release_sha', 'ontology_version'], [], 'compatibility');
        $this->assertKeys($artifact['exporter'], ['identity'], [], 'exporter');
        $this->assertKeys($artifact['summary'], ['types', 'blueprints', 'versions', 'providers'], [], 'summary');
        if (! is_string($artifact['source']['environment'] ?? null)
            || ! is_string($artifact['source']['url'] ?? null)
            || ! is_string($artifact['source']['release_sha'] ?? null)
            || ! is_string($artifact['compatibility']['destination_release_sha'] ?? null)
            || ! is_string($artifact['compatibility']['ontology_version'] ?? null)
            || ! is_string($artifact['exporter']['identity'] ?? null)
            || trim($artifact['exporter']['identity']) === ''
            || mb_strlen($artifact['exporter']['identity']) > 160) {
            throw new RuntimeException('Promotion manifest identity metadata is invalid.');
        }
        if (($artifact['compatibility']['feature'] ?? null) !== config('promotion.feature')) {
            throw new RuntimeException('Promotion artifact requires an unsupported destination feature.');
        }
        if (! is_string($artifact['exported_at'] ?? null)) {
            throw new RuntimeException('Promotion export time is missing.');
        }
        $this->assertManifestTextSafe($artifact);
        try {
            Carbon::parse($artifact['exported_at']);
        } catch (\Throwable) {
            throw new RuntimeException('Promotion export time is invalid.');
        }
        if (! is_array($artifact['items'] ?? null) || ! array_is_list($artifact['items']) || $artifact['items'] === []) {
            throw new RuntimeException('Promotion artifact must contain at least one item.');
        }
        if (! is_string($artifact['payload_checksum'] ?? null)
            || ! hash_equals($this->json->checksum($artifact['items']), $artifact['payload_checksum'])) {
            throw new RuntimeException('Promotion payload checksum verification failed.');
        }

        $this->signer->verify($artifact);
        $names = [];
        $providers = [];
        $versions = 0;
        $vaultReferences = [];
        foreach ($artifact['items'] as $index => $item) {
            $this->assertKeys($item, ['kind', 'natural_key', 'checksum', 'record'], [], "item {$index}");
            if (($item['kind'] ?? null) !== 'blueprint' || ! is_array($item['record'] ?? null) || array_is_list($item['record'])) {
                throw new RuntimeException("Promotion item {$index} is not a Blueprint record.");
            }
            if (! is_string($item['checksum'] ?? null)
                || ! hash_equals($this->json->checksum($item['record']), $item['checksum'])) {
                throw new RuntimeException("Promotion item {$index} checksum verification failed.");
            }
            $this->validateRecord($item['record'], $item['natural_key'] ?? null);
            $name = $item['record']['name'];
            if (in_array($name, $names, true)) {
                throw new RuntimeException("Promotion Blueprint natural key '{$name}' is duplicated.");
            }
            $names[] = $name;
            $providers[$item['record']['provider']] = ($providers[$item['record']['provider']] ?? 0) + 1;
            $versions += count($item['record']['versions']);
            $vaultReferences = [...$vaultReferences, ...$this->scanner->vaultReferences($item['record'])];
        }
        ksort($providers);

        $expectedSummary = [
            'types' => ['blueprints'],
            'blueprints' => count($names),
            'versions' => $versions,
            'providers' => $providers,
        ];
        if ($artifact['summary'] != $expectedSummary) {
            throw new RuntimeException('Promotion manifest summary does not match its payload.');
        }

        return [
            'artifact' => $artifact,
            'blueprints' => count($names),
            'versions' => $versions,
            'providers' => $providers,
            'vault_references' => array_values(array_unique($vaultReferences)),
            'signed' => isset($artifact['signature']),
        ];
    }

    /** @return array<string, mixed> */
    private function serialize(Blueprint $blueprint): array
    {
        $versions = $blueprint->versions()->where('status', 'published')->whereNotNull('published_at')->orderBy('version')->get()->map(function ($version): array {
            $source = $this->sources->fromVersion($version);
            $this->sources->validateSource($source);
            $versionRecord = [
                'version' => $version->version,
                'status' => $version->status,
                'source' => $source,
                'change_log' => $version->change_log,
                'published_at' => $version->published_at ? Carbon::parse($version->published_at)->utc()->toIso8601String() : null,
            ];

            $versionContent = $versionRecord;
            unset($versionContent['published_at']);

            return [...$versionRecord, 'checksum' => $this->json->checksum($versionContent)];
        })->values()->all();
        if ($versions === []) {
            throw new RuntimeException("Published Blueprint '{$blueprint->name}' has no published version snapshot.");
        }
        if (! collect($versions)->contains(fn (array $version): bool => $version['version'] === $blueprint->version)) {
            throw new RuntimeException("Published Blueprint '{$blueprint->name}' has no current published version snapshot.");
        }

        $record = [
            'name' => $blueprint->name,
            'provider' => $blueprint->provider,
            'current_version' => $blueprint->version,
            'status' => 'published',
            'sort_order' => (int) $blueprint->sort_order,
            'versions' => $versions,
        ];
        $findings = $this->scanner->scan($record);
        if ($findings !== []) {
            $first = $findings[0];
            throw ValidationException::withMessages([
                'promotion' => "Blueprint '{$blueprint->name}' contains forbidden secret-like material at {$first['path']}: {$first['reason']}",
            ]);
        }

        return [
            'kind' => 'blueprint',
            'natural_key' => $blueprint->name,
            'checksum' => $this->json->checksum($record),
            'record' => $record,
        ];
    }

    /** @param array<string, mixed> $record */
    private function validateRecord(array $record, mixed $naturalKey): void
    {
        $this->assertKeys($record, ['name', 'provider', 'current_version', 'status', 'sort_order', 'versions'], [], 'Blueprint record');
        if (! is_string($naturalKey) || $naturalKey !== ($record['name'] ?? null)
            || ($record['status'] ?? null) !== 'published'
            || ! is_int($record['sort_order'] ?? null)
            || ! is_array($record['versions'] ?? null)
            || ! array_is_list($record['versions'])
            || $record['versions'] === []) {
            throw new RuntimeException('Promotion Blueprint record identity or lifecycle is invalid.');
        }

        $versionKeys = [];
        $hasCurrent = false;
        foreach ($record['versions'] as $version) {
            if (! is_array($version) || array_is_list($version)) {
                throw new RuntimeException("Promotion Blueprint '{$record['name']}' has an invalid version record.");
            }
            $this->assertKeys($version, ['version', 'status', 'source', 'change_log', 'published_at', 'checksum'], [], 'Blueprint version');
            $withoutChecksum = $version;
            unset($withoutChecksum['checksum'], $withoutChecksum['published_at']);
            if (($version['status'] ?? null) !== 'published'
                || ! is_string($version['checksum'] ?? null)
                || ! hash_equals($this->json->checksum($withoutChecksum), $version['checksum'])) {
                throw new RuntimeException("Promotion Blueprint '{$record['name']}' has an invalid version checksum or state.");
            }
            if (! is_string($version['published_at'] ?? null)
                || (($version['change_log'] ?? null) !== null && ! is_string($version['change_log']))) {
                throw new RuntimeException("Promotion Blueprint '{$record['name']}' has invalid publication metadata.");
            }
            try {
                Carbon::parse($version['published_at']);
            } catch (\Throwable) {
                throw new RuntimeException("Promotion Blueprint '{$record['name']}' has an invalid publication timestamp.");
            }
            if (! is_array($version['source'] ?? null) || array_is_list($version['source'])) {
                throw new RuntimeException("Promotion Blueprint '{$record['name']}' source is invalid.");
            }
            $this->sources->validateSource($version['source']);
            $metadata = $version['source']['metadata'];
            $spec = $version['source']['spec'];
            if (($metadata['name'] ?? null) !== $record['name']
                || ($metadata['version'] ?? null) !== ($version['version'] ?? null)
                || ($spec['provider'] ?? null) !== ($record['provider'] ?? null)) {
                throw new RuntimeException("Promotion Blueprint '{$record['name']}' version identity is inconsistent.");
            }
            if (in_array($version['version'], $versionKeys, true)) {
                throw new RuntimeException("Promotion Blueprint '{$record['name']}' contains a duplicate version.");
            }
            $versionKeys[] = $version['version'];
            $hasCurrent = $hasCurrent || $version['version'] === $record['current_version'];
        }
        if (! $hasCurrent) {
            throw new RuntimeException("Promotion Blueprint '{$record['name']}' is missing its current version.");
        }

        $findings = $this->scanner->scan($record);
        if ($findings !== []) {
            $first = $findings[0];
            throw new RuntimeException("Promotion contains forbidden secret-like material at {$first['path']}: {$first['reason']}");
        }
    }

    /**
     * @param  array<string, mixed>  $value
     * @param  array<int, string>  $allowed
     * @param  array<int, string>  $optional
     */
    private function assertKeys(array $value, array $allowed, array $optional, string $label): void
    {
        $unexpected = array_diff(array_keys($value), $allowed);
        $required = array_diff($allowed, $optional);
        $missing = array_diff($required, array_keys($value));
        if ($unexpected !== [] || $missing !== []) {
            throw new RuntimeException("Promotion {$label} has missing or unexpected properties.");
        }
    }

    /** @param array<string, mixed> $artifact */
    private function assertManifestTextSafe(array $artifact): void
    {
        $findings = $this->scanner->scan([
            'source_url' => $artifact['source']['url'] ?? null,
            'source_environment' => $artifact['source']['environment'] ?? null,
            'exporter_identity' => $artifact['exporter']['identity'] ?? null,
        ]);
        if ($findings !== []) {
            $first = $findings[0];
            throw new RuntimeException("Promotion manifest contains forbidden secret-like material at {$first['path']}: {$first['reason']}");
        }
    }
}
