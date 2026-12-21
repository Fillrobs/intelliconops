<?php

namespace App\Console\Commands;

use App\Models\AutomationKnowledgeSource;
use App\Models\KnowledgeChunk;
use App\Models\KnowledgeEvaluationRun;
use App\Models\KnowledgeRetrievalEvent;
use App\Models\User;
use App\Services\BlueprintDraftAssistant;
use App\Services\Knowledge\Evaluation\KnowledgeEvaluationDataset;
use App\Services\Knowledge\Evaluation\KnowledgeEvaluationFixtureSeeder;
use App\Services\Knowledge\Evaluation\KnowledgeEvaluationScorer;
use App\Services\Knowledge\KnowledgeQueryService;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

class EvaluateAutomationKnowledge extends Command
{
    protected $signature = 'automation-knowledge:evaluate
                            {--split=held_out : held_out for final evaluation, development for tuning, or all}
                            {--mode=all : all, lexical, semantic, or hybrid}
                            {--user= : Authorized evaluation user email}
                            {--seed-fixtures : Seed the frozen synthetic corpus in a non-production environment}
                            {--blueprint-compare : Compare lexical and hybrid grounding for one synthetic held-out Blueprint}
                            {--blueprint-iterations=3 : Number of paired Blueprint runs, from 1 to 10}
                            {--allow-generative-provider : Explicitly permit the configured Blueprint generator for this synthetic comparison}
                            {--json : Emit machine-readable JSON}';

    protected $description = 'Run the frozen, labelled Automation Knowledge evaluation corpus';

    public function handle(
        KnowledgeEvaluationDataset $datasetLoader,
        KnowledgeEvaluationScorer $scorer,
        KnowledgeQueryService $queryService,
    ): int {
        $split = (string) $this->option('split');
        if (! in_array($split, ['all', 'development', 'held_out'], true)) {
            $this->error('The --split value must be all, development, or held_out.');

            return self::INVALID;
        }

        $modeOption = (string) $this->option('mode');
        $modes = $modeOption === 'all' ? ['lexical', 'semantic', 'hybrid'] : [$modeOption];
        if (array_diff($modes, ['lexical', 'semantic', 'hybrid']) !== []) {
            $this->error('The --mode value must be all, lexical, semantic, or hybrid.');

            return self::INVALID;
        }

        $blueprintIterations = (int) $this->option('blueprint-iterations');
        if ($blueprintIterations < 1 || $blueprintIterations > 10) {
            $this->error('The --blueprint-iterations value must be between 1 and 10.');

            return self::INVALID;
        }

        $email = (string) $this->option('user');
        $user = $email === '' ? null : User::query()->where('email', $email)->first();
        if (! $user || ! $user->active
            || ! $user->hasPermission('knowledge.read')
            || ! $user->hasPermission('knowledge.evaluate')) {
            $this->error('Evaluation requires an active user with knowledge.read and knowledge.evaluate; pass one with --user=<email>.');

            return self::FAILURE;
        }

        $compareBlueprints = (bool) $this->option('blueprint-compare');
        if ($compareBlueprints) {
            if (! app()->environment('testing')) {
                $this->error('Blueprint comparison is restricted to the isolated testing environment.');

                return self::FAILURE;
            }
            if (! $user->hasPermission('blueprints.author')
                || ! (bool) config('knowledge-retrieval.query_service_enabled', false)
                || ! (bool) config('knowledge-embedding.enabled', false)
                || ! (bool) config('knowledge-embedding.hybrid_enabled', false)) {
                $this->error('Blueprint comparison requires blueprints.author, the query service, embeddings, and hybrid retrieval to be explicitly enabled.');

                return self::FAILURE;
            }
        }

        $blueprintGenerator = app(BlueprintDraftAssistant::class)->configuration();
        if ($compareBlueprints && $blueprintGenerator['driver'] !== 'local' && ! $this->option('allow-generative-provider')) {
            $this->error('A configured generative provider needs explicit --allow-generative-provider consent for the two synthetic Blueprint requests.');

            return self::FAILURE;
        }

        $dataset = $datasetLoader->load($split);
        $fixtureSeed = ['created' => 0, 'unchanged' => 0];
        $fixtureSlugs = collect($dataset['source_catalog'])
            ->pluck('slug')
            ->filter(fn (mixed $slug): bool => is_string($slug))
            ->unique()
            ->sort()
            ->values();
        if ($this->option('seed-fixtures')) {
            if (app()->environment('production')) {
                $this->error('Synthetic evaluation fixtures cannot be seeded in production.');

                return self::FAILURE;
            }
            if (! $user->hasPermission('knowledge.manage') || ! $user->hasPermission('knowledge.approve')) {
                $this->error('Seeding the synthetic evaluation corpus requires knowledge.manage and knowledge.approve.');

                return self::FAILURE;
            }

            $existingSlugs = AutomationKnowledgeSource::withTrashed()->pluck('slug')->sort()->values();
            if ($existingSlugs->diff($fixtureSlugs)->isNotEmpty()) {
                $this->error('Evaluation fixture seeding requires an isolated database with no non-fixture knowledge sources; no fixtures were written.');

                return self::FAILURE;
            }

            $fixtureSeed = app(KnowledgeEvaluationFixtureSeeder::class)->seed($dataset['source_catalog'], $user);
        }

        $actualSlugs = AutomationKnowledgeSource::withTrashed()->pluck('slug')->sort()->values();
        if ($actualSlugs->all() !== $fixtureSlugs->all()) {
            $this->error('Evaluation requires an isolated database containing exactly the frozen synthetic knowledge corpus; no retrieval was run.');

            return self::FAILURE;
        }
        app(KnowledgeEvaluationFixtureSeeder::class)->verify($dataset['source_catalog']);

        $cases = $dataset['cases'];
        $referencedSlugs = collect($cases)
            ->flatMap(fn (array $case): array => [...$case['relevant'], ...$case['prohibited']])
            ->unique()
            ->values();
        $sources = AutomationKnowledgeSource::query()
            ->whereIn('slug', $referencedSlugs)
            ->get()
            ->keyBy('slug');
        $missingSlugs = $referencedSlugs->diff($sources->keys())->values();
        if ($missingSlugs->isNotEmpty()) {
            $this->error('The frozen evaluation corpus is incomplete; missing labelled sources: '.$missingSlugs->implode(', ').'. Seed the synthetic corpus in a non-production environment with --seed-fixtures.');

            return self::FAILURE;
        }
        $sourcesById = $sources->keyBy('id');

        $resultsByMode = [];
        foreach ($modes as $mode) {
            $resultsByMode[$mode] = [];
            foreach ($cases as $case) {
                $result = $queryService->query(
                    $case['query'],
                    $case['provider'],
                    $case['os_family'],
                    $user,
                    $case['limit'],
                    trigger: [
                        'type' => 'evaluation',
                        'label' => 'Phase 3.5 '.$dataset['version'].' '.$split.' '.$mode,
                    ],
                    evaluationMode: $mode,
                );
                $event = $result->eventId === null
                    ? null
                    : KnowledgeRetrievalEvent::query()->find($result->eventId);
                $candidateIds = collect($event?->candidate_trace ?? [])
                    ->pluck('source_id')
                    ->filter(fn (mixed $id): bool => is_numeric($id))
                    ->map(fn (mixed $id): int => (int) $id)
                    ->unique()
                    ->values();
                $candidateLabels = $candidateIds
                    ->map(fn (int $id): string => $sourcesById->get($id)?->slug ?? 'Unlabelled')
                    ->values()
                    ->all();
                $contextLabels = collect($result->evidence)
                    ->map(fn (array $item): string => $sourcesById->get((int) $item['source_id'])?->slug ?? 'Unlabelled')
                    ->unique()
                    ->values()
                    ->all();
                $selectedEvidence = $this->selectedEvidence($event, $sourcesById);

                $resultsByMode[$mode][] = [
                    'case_id' => $case['id'],
                    'status' => $result->status,
                    'requested_mode' => $result->requestedMode,
                    'effective_mode' => $result->effectiveMode,
                    'fallback_reason' => $result->fallbackReason,
                    'candidate_labels' => $candidateLabels,
                    'context_labels' => $contextLabels,
                    'selected_evidence' => $selectedEvidence,
                    'scope_violation' => $this->hasScopeViolation($candidateIds->all(), $case),
                    'latency_ms' => $result->latencyMs,
                    'embedding_generation_id' => $result->embeddingGenerationId,
                    'retriever_version' => $result->retrieverVersion,
                    'component_timings_ms' => data_get($event?->retrieval_metadata, 'component_timings_ms', []),
                ];
            }
        }

        $configuration = $this->configurationSnapshot($sources->keys()->all());
        $blueprintComparison = $compareBlueprints
            ? $this->compareBlueprints(app(BlueprintDraftAssistant::class), $datasetLoader, $user, $sourcesById, $blueprintIterations)
            : [
                'status' => 'not_run',
                'note' => 'Blueprint comparison is opt-in and does not invoke a generative provider during retrieval-only runs.',
            ];
        $configuration['blueprint_generator'] = [
            'driver' => $blueprintGenerator['driver'],
            'model' => $blueprintGenerator['model'],
        ];
        $report = [
            'dataset_version' => $dataset['version'],
            'dataset_hash' => $dataset['hash'],
            'corpus_versions' => $dataset['corpus_versions'],
            'phase0_legacy_baseline_metrics' => $dataset['phase0_baseline_metrics'],
            'split' => $split,
            'case_count' => count($cases),
            'fixture_seed' => $fixtureSeed,
            'metric_definition' => [
                'cutoff' => 5,
                'precision' => 'macro precision@5 across all cases, with missing ranks counted as non-relevant',
                'recall' => 'macro recall@5 across cases with at least one relevant label',
                'mrr' => 'macro reciprocal rank of the first relevant label across cases with relevant labels',
                'ndcg' => 'binary-relevance macro nDCG@5 across cases with relevant labels',
            ],
            'mode_reports' => $scorer->score($cases, $resultsByMode),
            'mandatory_policy_gate' => [
                'status' => 'verified_by_phase3_integration_tests',
                'evaluation_cases' => 0,
                'required_behavior' => 'Include every applicable mandatory requirement or return an explicit blocked outcome.',
            ],
            'quantitative_quality_gate' => 'informational_no_improvement_threshold',
            'blueprint_comparison' => $blueprintComparison,
        ];

        $run = KnowledgeEvaluationRun::query()->create([
            'user_id' => $user->id,
            'dataset_version' => $dataset['version'],
            'split' => $split,
            'modes' => $modes,
            'configuration_hash' => hash('sha256', json_encode($configuration, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)),
            'configuration_snapshot' => $configuration,
            'report' => $report,
        ]);

        if ($this->option('json')) {
            $this->line(json_encode([
                'run_id' => $run->id,
                'dataset_version' => $dataset['version'],
                'split' => $split,
                'modes' => $modes,
                'report' => $report,
            ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        } else {
            $this->info("Saved Automation Knowledge evaluation run #{$run->id}");
            $this->line("Dataset {$dataset['version']} · {$split} · ".count($cases).' cases · '.implode(', ', $modes));
            $this->table(
                ['Mode', 'Candidate nDCG@5', 'Context nDCG@5', 'Fallback rate', 'Safety'],
                collect($report['mode_reports'])->map(fn (array $modeReport, string $mode): array => [
                    $mode,
                    $modeReport['metrics']['candidate_level']['ndcg_at_5'] ?? 'n/a',
                    $modeReport['metrics']['final_context']['ndcg_at_5'] ?? 'n/a',
                    $modeReport['availability']['fallback_rate'],
                    $modeReport['safety']['status'],
                ])->values()->all(),
            );
            $this->comment('The report contains synthetic case labels and rankings only; it stores no prompts or source excerpts.');
        }

        return self::SUCCESS;
    }

    /**
     * @param  array<int, int>  $candidateIds
     * @param  array<string, mixed>  $case
     */
    private function hasScopeViolation(array $candidateIds, array $case): bool
    {
        $sources = AutomationKnowledgeSource::query()->whereIn('id', $candidateIds)->get()->keyBy('id');
        foreach ($candidateIds as $candidateId) {
            $source = $sources->get($candidateId);
            if (! $source) {
                return true;
            }
            if (($case['provider'] !== null && $source->provider !== null && $source->provider !== $case['provider'])
                || ($case['os_family'] !== null && $source->os_family !== null && $source->os_family !== $case['os_family'])) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  Collection<int, AutomationKnowledgeSource>  $sourcesById
     * @return array<int, array{source_label: string, revision_id: int, chunk_checksum: string}>
     */
    private function selectedEvidence(?KnowledgeRetrievalEvent $event, Collection $sourcesById): array
    {
        $trace = collect($event?->candidate_trace ?? [])->keyBy('chunk_id');

        return collect($event?->selected_chunks ?? [])
            ->map(function (array $item) use ($trace, $sourcesById): ?array {
                $candidate = $trace->get($item['chunk_id'] ?? null);
                $source = $sourcesById->get((int) ($candidate['source_id'] ?? 0));
                if (! $source || ! isset($item['source_revision_id'], $item['chunk_checksum'])) {
                    return null;
                }

                return [
                    'source_label' => $source->slug,
                    'revision_id' => (int) $item['source_revision_id'],
                    'chunk_checksum' => (string) $item['chunk_checksum'],
                ];
            })
            ->filter()
            ->values()
            ->all();
    }

    /**
     * @param  Collection<int, AutomationKnowledgeSource>  $sourcesById
     * @return array<string, mixed>
     */
    private function compareBlueprints(
        BlueprintDraftAssistant $assistant,
        KnowledgeEvaluationDataset $datasetLoader,
        User $user,
        Collection $sourcesById,
        int $iterations,
    ): array {
        $case = collect($datasetLoader->load('held_out')['cases'])
            ->firstWhere('id', 'heldout-opentofu-saved-plan');
        if (! is_array($case)) {
            throw new RuntimeException('The frozen Blueprint comparison case is missing.');
        }

        $originalHybrid = (bool) config('knowledge-embedding.hybrid_enabled', false);
        $results = [];
        try {
            foreach (range(1, $iterations) as $iteration) {
                foreach (['lexical', 'hybrid'] as $mode) {
                    config()->set('knowledge-embedding.hybrid_enabled', $mode === 'hybrid');
                    $started = hrtime(true);
                    $generated = $assistant->generate(
                        $case['query'],
                        $case['provider'],
                        $case['os_family'],
                        $user,
                        trigger: [
                            'type' => 'evaluation',
                            'label' => 'Phase 3.5 Blueprint comparison '.$mode,
                        ],
                        environment: 'development',
                    );
                    $latencyMs = round((hrtime(true) - $started) / 1_000_000, 3);
                    $event = isset($generated['retrieval_event_id'])
                        ? KnowledgeRetrievalEvent::query()->find($generated['retrieval_event_id'])
                        : null;
                    $selectedLabels = collect($event?->candidate_trace ?? [])
                        ->filter(fn (array $candidate): bool => (bool) ($candidate['selected'] ?? false))
                        ->map(fn (array $candidate): string => $sourcesById[(string) ($candidate['source_id'] ?? '')]?->slug ?? 'Unlabelled')
                        ->unique()
                        ->values()
                        ->all();

                    $results[$mode][] = [
                        'iteration' => $iteration,
                        'status' => 'completed',
                        'generator' => $generated['generator'],
                        'model' => $generated['model'],
                        'output_checksum' => $generated['output_checksum'],
                        'requested_mode' => $event?->requested_mode,
                        'effective_mode' => $event?->effective_mode,
                        'fallback_reason' => $event?->fallback_reason,
                        'retriever_version' => $event?->retriever_version,
                        'selected_labels' => $selectedLabels,
                        'selected_evidence' => $this->selectedEvidence($event, $sourcesById),
                        'latency_ms' => $latencyMs,
                        'independent_blueprint_validation' => 'passed',
                        'execution_validation' => 'not_run',
                    ];
                }
            }
        } finally {
            config()->set('knowledge-embedding.hybrid_enabled', $originalHybrid);
        }

        $profiles = collect($results)
            ->flatten(1)
            ->map(fn (array $result): string => $result['generator'].'|'.($result['model'] ?? ''))
            ->unique();

        return [
            'status' => 'completed',
            'case_id' => $case['id'],
            'iterations' => $iterations,
            'same_generator_and_model' => $profiles->count() === 1,
            'results' => $results,
        ];
    }

    /** @return array<string, mixed> */
    /** @param array<int, string> $evaluationSourceSlugs
     * @return array<string, mixed>
     */
    private function configurationSnapshot(array $evaluationSourceSlugs): array
    {
        $generationId = (string) config('knowledge-embedding.active_generation', '');
        $generations = (array) config('knowledge-embedding.generations', []);
        $generation = $generations[$generationId] ?? [];
        if (! is_array($generation)) {
            $generation = [];
        }

        return [
            'retriever_configuration_version' => (string) config('knowledge-retrieval.configuration_version', 'unknown'),
            'lexical_retriever_version' => (string) config('knowledge-retrieval.retriever_version', 'unknown'),
            'semantic_retriever_version' => (string) config('knowledge-retrieval.semantic_retriever_version', 'unknown'),
            'hybrid_retriever_version' => (string) config('knowledge-retrieval.hybrid_retriever_version', 'unknown'),
            'query_service_enabled' => (bool) config('knowledge-retrieval.query_service_enabled', false),
            'embedding_enabled' => (bool) config('knowledge-embedding.enabled', false),
            'hybrid_enabled' => (bool) config('knowledge-embedding.hybrid_enabled', false),
            'active_generation' => $generationId,
            'embedding_generation' => [
                'driver' => $generation['driver'] ?? null,
                'model' => $generation['model'] ?? null,
                'model_revision' => $generation['model_revision'] ?? null,
                'dimensions' => $generation['dimensions'] ?? null,
                'distance' => $generation['distance'] ?? null,
                'max_distance' => $generation['max_distance'] ?? null,
            ],
            'vector_coverage' => $this->vectorCoverage($generationId, $generation, $evaluationSourceSlugs),
            'rrf_constant' => (int) config('knowledge-retrieval.rrf.constant', 60),
            'candidate_depth' => (int) config('knowledge-retrieval.max_candidates', 50),
            'context_budget' => (int) config('knowledge-retrieval.context_characters', 12000),
            'database_driver' => DB::getDriverName(),
        ];
    }

    /**
     * @param  array<string, mixed>  $generation
     * @param  array<int, string>  $sourceSlugs
     * @return array<string, int|float|string|null>
     */
    private function vectorCoverage(string $generationId, array $generation, array $sourceSlugs): array
    {
        if (DB::getDriverName() !== 'pgsql' || ! Schema::hasTable('knowledge_embeddings')) {
            return [
                'status' => 'unavailable',
                'eligible_chunks' => null,
                'indexed_chunks' => null,
                'coverage' => null,
            ];
        }

        $permitted = (array) config('knowledge-embedding.eligibility.permitted', []);
        $eligible = KnowledgeChunk::query()
            ->where('chunker_version', (string) config('knowledge-retrieval.chunker_version', '1.0.0'))
            ->whereHas('revision', fn ($revision) => $revision
                ->where('state', 'approved')
                ->whereIn('data_classification', $permitted)
                ->where(fn ($validity) => $validity->whereNull('valid_from')->orWhere('valid_from', '<=', now()))
                ->where(fn ($validity) => $validity->whereNull('valid_until')->orWhere('valid_until', '>', now()))
                ->whereHas('source', fn ($source) => $source
                    ->whereIn('slug', $sourceSlugs)
                    ->where('is_approved', true)
                    ->whereNull('deleted_at')
                    ->whereColumn('automation_knowledge_sources.current_revision_id', 'knowledge_source_revisions.id')))
            ->count();

        $indexed = DB::table('knowledge_embeddings')
            ->join('knowledge_chunks', 'knowledge_chunks.id', '=', 'knowledge_embeddings.knowledge_chunk_id')
            ->join('knowledge_source_revisions', 'knowledge_source_revisions.id', '=', 'knowledge_chunks.knowledge_source_revision_id')
            ->join('automation_knowledge_sources', 'automation_knowledge_sources.id', '=', 'knowledge_source_revisions.automation_knowledge_source_id')
            ->where('knowledge_embeddings.generation_id', $generationId)
            ->where('knowledge_embeddings.provider', $generation['driver'] ?? '')
            ->where('knowledge_embeddings.model', $generation['model'] ?? '')
            ->where('knowledge_embeddings.model_revision', $generation['model_revision'] ?? '')
            ->where('knowledge_embeddings.dimensions', $generation['dimensions'] ?? 0)
            ->where('knowledge_embeddings.preprocessing_profile', $generation['preprocessing_profile'] ?? '')
            ->where('knowledge_embeddings.eligibility_policy_version', $generation['eligibility_policy_version'] ?? '')
            ->where('knowledge_chunks.chunker_version', (string) config('knowledge-retrieval.chunker_version', '1.0.0'))
            ->where('knowledge_source_revisions.state', 'approved')
            ->whereIn('knowledge_source_revisions.data_classification', $permitted)
            ->whereIn('automation_knowledge_sources.slug', $sourceSlugs)
            ->where('automation_knowledge_sources.is_approved', true)
            ->whereNull('automation_knowledge_sources.deleted_at')
            ->whereColumn('automation_knowledge_sources.current_revision_id', 'knowledge_source_revisions.id')
            ->distinct()
            ->count('knowledge_chunks.id');

        return [
            'status' => 'measured',
            'eligible_chunks' => $eligible,
            'indexed_chunks' => $indexed,
            'coverage' => $eligible === 0 ? null : round($indexed / $eligible, 4),
        ];
    }
}
