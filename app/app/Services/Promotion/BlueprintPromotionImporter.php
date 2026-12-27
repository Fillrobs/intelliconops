<?php

namespace App\Services\Promotion;

use App\Models\Blueprint;
use App\Models\BlueprintVersion;
use App\Models\CataloguePromotionBatch;
use App\Models\User;
use App\Models\WorkflowSecret;
use App\Services\BlueprintSourceService;
use App\Services\BlueprintWorkflowValidator;
use App\Support\Audit;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

final class BlueprintPromotionImporter
{
    public function __construct(
        private readonly BlueprintPromotionArtifact $artifacts,
        private readonly BlueprintSourceService $sources,
        private readonly BlueprintWorkflowValidator $workflows,
        private readonly CanonicalJson $json,
    ) {}

    /**
     * @param  array<string, mixed>  $artifact
     * @return array<string, mixed>
     */
    public function plan(array $artifact): array
    {
        $inspection = $this->artifacts->inspect($artifact);
        $this->assertCompatibility($artifact);

        $actions = [];
        $counts = ['create' => 0, 'update' => 0, 'unchanged' => 0, 'conflict' => 0, 'versions_create' => 0];
        foreach ($artifact['items'] as $item) {
            $record = $item['record'];
            $blueprint = Blueprint::query()->with(['versions' => fn ($query) => $query->orderBy('version')])->where('name', $record['name'])->first();
            $conflicts = [];
            $versionsCreate = 0;

            if ($blueprint && version_compare($record['current_version'], $blueprint->version, '<')) {
                $conflicts[] = "would downgrade current version {$blueprint->version} to {$record['current_version']}";
            }
            foreach ($record['versions'] as $versionRecord) {
                $existing = $blueprint?->versions->firstWhere('version', $versionRecord['version']);
                if (! $existing) {
                    $versionsCreate++;

                    continue;
                }
                if (! hash_equals($this->existingVersionChecksum($existing), $versionRecord['checksum'])) {
                    $conflicts[] = "published version {$versionRecord['version']} has different immutable content";
                }
            }
            if ($blueprint && ($blueprint->status === 'draft' || $blueprint->hasPendingReview())) {
                $conflicts[] = 'a local draft or review is already in progress';
            }

            if ($conflicts !== []) {
                $action = 'conflict';
            } elseif (! $blueprint) {
                $action = 'create';
            } elseif ($versionsCreate > 0 || $blueprint->version !== $record['current_version'] || (int) $blueprint->sort_order !== $record['sort_order']) {
                $action = 'update';
            } else {
                $action = 'unchanged';
            }
            $counts[$action]++;
            $counts['versions_create'] += $versionsCreate;
            $actions[] = [
                'natural_key' => $record['name'],
                'action' => $action,
                'versions_create' => $versionsCreate,
                'conflicts' => $conflicts,
                'before_checksum' => $blueprint ? $this->existingBlueprintChecksum($blueprint) : null,
                'after_checksum' => $item['checksum'],
            ];
        }

        $availableSecrets = WorkflowSecret::query()
            ->where('active', true)
            ->whereNull('revoked_at')
            ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->pluck('name')
            ->all();
        $missingSecrets = array_values(array_diff($inspection['vault_references'], $availableSecrets));

        return [
            'manifest_checksum' => $this->json->checksum($artifact),
            'payload_checksum' => $artifact['payload_checksum'],
            'signed' => $inspection['signed'],
            'counts' => $counts,
            'actions' => $actions,
            'vault_references' => $inspection['vault_references'],
            'missing_vault_references' => $missingSecrets,
            'expected_catalogue_projection' => [
                'concepts_created' => $counts['create'],
                'assertions_created' => $counts['create'],
                'concepts_deprecated' => 0,
                'assertions_withdrawn' => 0,
            ],
        ];
    }

    /**
     * Reasons a plan must not be applied; an empty list means it is ready.
     *
     * @param  array<string, mixed>  $plan
     * @return array<int, string>
     */
    public function blockers(array $plan, ?string $expectedManifest = null): array
    {
        $blockers = [];
        if ($expectedManifest !== null && ! hash_equals($expectedManifest, $plan['manifest_checksum'])) {
            $blockers[] = 'Promotion manifest checksum does not match the reviewed checksum; apply was refused.';
        }
        if ($plan['counts']['conflict'] > 0) {
            $blockers[] = 'Promotion contains immutable Blueprint conflicts; apply was refused.';
        }
        if ($plan['missing_vault_references'] !== []) {
            $blockers[] = 'Destination vault entries are missing: '.implode(', ', $plan['missing_vault_references']).'.';
        }

        return $blockers;
    }

    /**
     * @param  array<string, mixed>  $artifact
     * @return array{batch: CataloguePromotionBatch, plan: array<string, mixed>}
     */
    public function apply(array $artifact, User $actor, ?string $expectedManifest = null): array
    {
        if (! $actor->active || ! $actor->hasPermission('catalogue.promote')) {
            throw new AuthorizationException('Applying a catalogue promotion requires an active user with catalogue.promote.');
        }

        $lock = Cache::lock('intelliconops:catalogue-promotion', max(30, (int) config('promotion.lock_seconds', 300)));
        if (! $lock->get()) {
            throw new RuntimeException('Another catalogue promotion is already in progress.');
        }

        try {
            $plan = $this->plan($artifact);
            $blockers = $this->blockers($plan, $expectedManifest);
            if ($blockers !== []) {
                throw new RuntimeException($blockers[0]);
            }

            $batch = DB::transaction(function () use ($artifact, $actor, $plan): CataloguePromotionBatch {
                foreach ($artifact['items'] as $index => $item) {
                    if (($plan['actions'][$index]['action'] ?? null) === 'unchanged') {
                        continue;
                    }
                    $this->applyBlueprint($item['record'], $actor);
                }

                $batch = CataloguePromotionBatch::create([
                    'uuid' => (string) Str::uuid(),
                    'manifest_checksum' => $plan['manifest_checksum'],
                    'artifact_version' => $artifact['version'],
                    'source_environment' => $artifact['source']['environment'],
                    'source_release_sha' => $artifact['source']['release_sha'],
                    'status' => 'applied',
                    'summary' => [
                        'counts' => $plan['counts'],
                        'payload_checksum' => $plan['payload_checksum'],
                        'signed' => $plan['signed'],
                    ],
                    'created_by' => $actor->id,
                    'applied_at' => now(),
                ]);
                Audit::record('catalogue.promotion_applied', $batch, null, [
                    'uuid' => $batch->uuid,
                    'manifest_checksum' => $plan['manifest_checksum'],
                    'payload_checksum' => $plan['payload_checksum'],
                    'source_release_sha' => $artifact['source']['release_sha'],
                    'counts' => $plan['counts'],
                    'signed' => $plan['signed'],
                ], $actor->id);

                return $batch;
            });

            return ['batch' => $batch, 'plan' => $plan];
        } finally {
            $lock->release();
        }
    }

    /** @param array<string, mixed> $record */
    private function applyBlueprint(array $record, User $actor): void
    {
        $blueprint = Blueprint::query()->where('name', $record['name'])->lockForUpdate()->first();
        if ($blueprint && ($blueprint->status === 'draft' || $blueprint->hasPendingReview())) {
            throw new RuntimeException('A local draft or review is already in progress.');
        }
        $current = null;
        foreach ($record['versions'] as $candidate) {
            if ($candidate['version'] === $record['current_version']) {
                $current = $candidate;
                break;
            }
        }
        if (! is_array($current)) {
            throw new RuntimeException("Promotion Blueprint '{$record['name']}' is missing its current version.");
        }
        $source = $current['source'];
        $metadata = $source['metadata'];
        $spec = $source['spec'];
        $attributes = [
            'label' => $metadata['label'],
            'category' => $metadata['category'],
            'description' => $metadata['description'],
            'version' => $record['current_version'],
            'base_version' => null,
            'status' => 'published',
            'provider' => $spec['provider'],
            'schema' => $spec['schema'],
            'output_schema' => $spec['output_schema'],
            'defaults' => $spec['defaults'],
            'ui_hints' => $spec['ui_hints'],
            'day2_actions' => $spec['day2_actions'],
            'workflow_definition' => $spec['workflow_definition'],
            'maintenance_actions' => $spec['maintenance_actions'],
            'requires_approval' => $spec['requires_approval'],
            'icon' => $metadata['icon'],
            'sort_order' => $record['sort_order'],
            'bundle_checksum' => $this->sources->checksum($source),
            'last_edited_by' => $actor->id,
            'governance_required' => true,
            'catalogue_review_required' => true,
        ];
        if (! $blueprint) {
            $blueprint = Blueprint::create(['name' => $record['name'], ...$attributes]);
        } else {
            $blueprint->update($attributes);
        }

        foreach ($record['versions'] as $versionRecord) {
            $existing = $blueprint->versions()->where('version', $versionRecord['version'])->first();
            if ($existing) {
                if (! hash_equals($this->existingVersionChecksum($existing), $versionRecord['checksum'])) {
                    throw new RuntimeException('An existing Blueprint version changed since the promotion was planned.');
                }
                continue;
            }
            $versionSource = $versionRecord['source'];
            $versionSpec = $versionSource['spec'];
            $blueprint->versions()->create([
                'version' => $versionRecord['version'],
                'status' => 'published',
                'schema' => $versionSpec['schema'],
                'output_schema' => $versionSpec['output_schema'],
                'defaults' => $versionSpec['defaults'],
                'ui_hints' => $versionSpec['ui_hints'],
                'day2_actions' => $versionSpec['day2_actions'],
                'workflow_definition' => $versionSpec['workflow_definition'],
                'maintenance_actions' => $versionSpec['maintenance_actions'],
                'workflow_checksum' => $this->workflows->checksum($versionSpec['workflow_definition']),
                'change_log' => $versionRecord['change_log'],
                'created_by' => $actor->id,
                'published_at' => $versionRecord['published_at'],
                'source_bundle' => $versionSource,
                'bundle_checksum' => $this->sources->checksum($versionSource),
            ]);
        }
    }

    private function existingVersionChecksum(BlueprintVersion $version): string
    {
        $source = $this->sources->fromVersion($version);
        $record = [
            'version' => $version->version,
            'status' => $version->status,
            'source' => $source,
            'change_log' => $version->change_log,
        ];

        return $this->json->checksum($record);
    }

    private function existingBlueprintChecksum(Blueprint $blueprint): string
    {
        $record = [
            'name' => $blueprint->name,
            'provider' => $blueprint->provider,
            'current_version' => $blueprint->version,
            'status' => $blueprint->status,
            'sort_order' => (int) $blueprint->sort_order,
            'versions' => $blueprint->versions()->orderBy('version')->get()->map(function (BlueprintVersion $version): array {
                $withoutChecksum = [
                    'version' => $version->version,
                    'status' => $version->status,
                    'source' => $this->sources->fromVersion($version),
                    'change_log' => $version->change_log,
                ];

                return [
                    ...$withoutChecksum,
                    'published_at' => $version->published_at ? Carbon::parse($version->published_at)->utc()->toIso8601String() : null,
                    'checksum' => $this->json->checksum($withoutChecksum),
                ];
            })->values()->all(),
        ];

        return $this->json->checksum($record);
    }

    /** @param array<string, mixed> $artifact */
    private function assertCompatibility(array $artifact): void
    {
        if (($artifact['compatibility']['ontology_version'] ?? null) !== (string) config('knowledge-ontology.version')) {
            throw new RuntimeException('Promotion ontology version is incompatible with this destination.');
        }
        $required = (string) ($artifact['compatibility']['destination_release_sha'] ?? '');
        $current = (string) config('app.release_sha');
        if ($this->isReleaseSha($current)) {
            if (! $this->isReleaseSha($required)) {
                throw new RuntimeException('Production promotion does not name an exact destination release SHA.');
            }
            if (! hash_equals($required, $current)) {
                throw new RuntimeException("Promotion was built for release {$required}, but destination runs {$current}.");
            }
        }
    }

    private function isReleaseSha(string $value): bool
    {
        return preg_match('/^[a-f0-9]{40}$/', $value) === 1;
    }
}
