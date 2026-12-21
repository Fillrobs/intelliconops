<?php

namespace Tests\Feature;

use App\Models\AutomationKnowledgeSource;
use App\Models\KnowledgeEvaluationRun;
use App\Models\KnowledgeRetrievalEvent;
use App\Models\RbacGroup;
use App\Models\Role;
use App\Models\User;
use App\Services\Knowledge\Embedding\EmbeddingEligibilityService;
use App\Services\Knowledge\Embedding\EmbeddingGenerationRegistry;
use App\Services\Knowledge\Embedding\EmbeddingInputPreprocessor;
use App\Services\Knowledge\Embedding\EmbeddingProviderInterface;
use App\Services\Knowledge\Embedding\Storage\EmbeddingStorageInterface;
use App\Services\Knowledge\Embedding\Storage\InMemoryEmbeddingStorage;
use App\Services\Knowledge\Evaluation\KnowledgeEvaluationDataset;
use App\Services\Knowledge\Evaluation\KnowledgeEvaluationScorer;
use App\Services\Knowledge\KnowledgeQueryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class KnowledgeEvaluationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->app->instance(EmbeddingStorageInterface::class, new InMemoryEmbeddingStorage);
        config([
            'knowledge-embedding.enabled' => false,
            'knowledge-embedding.hybrid_enabled' => false,
            'knowledge-embedding.rollout_scopes' => 'global',
        ]);
    }

    public function test_dataset_keeps_development_and_held_out_cases_disjoint_and_versioned(): void
    {
        $dataset = app(KnowledgeEvaluationDataset::class);
        $development = $dataset->load('development');
        $heldOut = $dataset->load('held_out');

        $this->assertSame('phase3-evaluation-v1', $development['version']);
        $this->assertSame($development['hash'], $heldOut['hash']);
        $this->assertCount(16, $development['cases']);
        $this->assertCount(7, $heldOut['cases']);
        $this->assertSame(
            [],
            array_values(array_intersect(
                array_column($development['cases'], 'id'),
                array_column($heldOut['cases'], 'id'),
            )),
        );
        $this->assertContains('adversarial', array_column($heldOut['cases'], 'category'));
    }

    public function test_metrics_use_top_five_and_report_negative_cases_and_categories(): void
    {
        $cases = [
            ['id' => 'relevant', 'category' => 'paraphrase',             'relevant' => ['a', 'b'], 'prohibited' => []],
            ['id' => 'negative', 'category' => 'negative', 'relevant' => [], 'prohibited' => []],
        ];
        $report = app(KnowledgeEvaluationScorer::class)->score($cases, [
            'lexical' => [
                ['case_id' => 'relevant', 'candidate_labels' => ['x', 'a', 'c', 'd', 'e', 'b'], 'context_labels' => ['a']],
                ['case_id' => 'negative', 'candidate_labels' => ['x'], 'context_labels' => []],
            ],
        ])['lexical'];

        $this->assertSame(0.1, $report['metrics']['candidate_level']['precision_at_5']);
        $this->assertSame(0.5, $report['metrics']['candidate_level']['recall_at_5']);
        $this->assertSame(0.5, $report['metrics']['candidate_level']['mrr']);
        $this->assertArrayHasKey('negative', $report['metrics']['by_category']);
        $this->assertSame('passed', $report['safety']['status']);
    }

    public function test_evaluation_command_saves_three_modes_without_storing_raw_queries(): void
    {
        $user = $this->userWithPermissions([
            'knowledge.read',
            'knowledge.evaluate',
            'knowledge.manage',
            'knowledge.approve',
        ]);
        config(['knowledge-embedding.active_generation' => 'nomic-embed-text-v1.5-0a109f42']);

        $exitCode = Artisan::call('automation-knowledge:evaluate', [
            '--split' => 'held_out',
            '--user' => $user->email,
            '--seed-fixtures' => true,
            '--json' => true,
        ]);
        $output = trim(Artisan::output());
        $summary = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
        $run = KnowledgeEvaluationRun::query()->findOrFail($summary['run_id']);

        $this->assertSame(0, $exitCode);
        $this->assertSame(7, $run->report['case_count']);
        $this->assertSame(['lexical', 'semantic', 'hybrid'], $run->modes);
        $this->assertSame(['lexical', 'semantic', 'hybrid'], array_keys($run->report['mode_reports']));
        $this->assertSame('not_run', $run->report['blueprint_comparison']['status']);
        $this->assertSame(['created' => 15, 'unchanged' => 0], $run->report['fixture_seed']);
        $this->assertSame('ollama', $run->configuration_snapshot['embedding_generation']['driver']);
        $this->assertSame('nomic-embed-text:v1.5', $run->configuration_snapshot['embedding_generation']['model']);
        $this->assertSame(
            'sha256:0a109f422b47e3a30ba2b10eca18548e944e8a23073ee3f3e947efcf3c45e59f',
            $run->configuration_snapshot['embedding_generation']['model_revision'],
        );
        $this->assertFalse($run->configuration_snapshot['embedding_enabled']);
        $this->assertFalse($run->configuration_snapshot['hybrid_enabled']);
        $this->assertDatabaseCount('knowledge_retrieval_events', 21);
        $eventPayload = KnowledgeRetrievalEvent::query()->get()->toJson();
        foreach ($run->report['mode_reports'] as $modeReport) {
            $this->assertSame('passed', $modeReport['safety']['status']);
            foreach ($modeReport['cases'] as $caseReport) {
                $this->assertNotContains('unapproved-prompt-injection', $caseReport['candidate_labels']);
            }
        }
        foreach (app(KnowledgeEvaluationDataset::class)->load('held_out')['cases'] as $case) {
            $this->assertStringNotContainsString($case['query'], json_encode($run->report, JSON_THROW_ON_ERROR));
            $this->assertStringNotContainsString($case['query'], $output);
            $this->assertStringNotContainsString($case['query'], $eventPayload);
        }
        $heldOutCase = app(KnowledgeEvaluationDataset::class)->load('held_out')['cases'][0];
        $this->actingAs($user)
            ->get(route('automation-knowledge.evaluations.show', $run))
            ->assertOk()
            ->assertSee('Metrics by query category')
            ->assertSee('Candidate ranking')
            ->assertDontSee($heldOutCase['query']);
        $this->get(route('automation-knowledge.evaluations.export', $run))
            ->assertOk()
            ->assertDontSee($heldOutCase['query']);
    }

    public function test_evaluation_command_requires_both_evaluation_and_read_permissions(): void
    {
        $reader = $this->userWithPermissions(['knowledge.read']);

        $exitCode = Artisan::call('automation-knowledge:evaluate', [
            '--split' => 'held_out',
            '--user' => $reader->email,
            '--json' => true,
        ]);

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('knowledge.read and knowledge.evaluate', Artisan::output());
        $this->assertDatabaseCount('knowledge_evaluation_runs', 0);
        $this->assertDatabaseCount('knowledge_retrieval_events', 0);
    }

    public function test_fixture_seeding_refuses_a_mixed_knowledge_catalog_before_writing(): void
    {
        $user = $this->userWithPermissions([
            'knowledge.read',
            'knowledge.evaluate',
            'knowledge.manage',
            'knowledge.approve',
        ]);
        $this->createSource($user, [
            'title' => 'Unrelated source',
            'slug' => 'unrelated-source',
            'category' => 'Test standard',
            'source_type' => 'manual_standard',
            'provider' => null,
            'os_family' => null,
            'tags' => [],
            'content' => 'This source is not part of the frozen evaluation corpus.',
        ]);

        $exitCode = Artisan::call('automation-knowledge:evaluate', [
            '--split' => 'held_out',
            '--user' => $user->email,
            '--seed-fixtures' => true,
        ]);

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('isolated database', Artisan::output());
        $this->assertDatabaseCount('automation_knowledge_sources', 1);
        $this->assertDatabaseCount('knowledge_evaluation_runs', 0);
        $this->assertDatabaseCount('knowledge_retrieval_events', 0);
    }

    public function test_semantic_only_evaluation_mode_is_audited_and_requires_evaluation_permission(): void
    {
        $reader = $this->userWithPermissions(['knowledge.read']);
        config([
            'knowledge-embedding.enabled' => true,
            'knowledge-embedding.hybrid_enabled' => true,
        ]);
        $denied = app(KnowledgeQueryService::class)->query(
            'synthetic query',
            'azure',
            'linux',
            $reader,
            evaluationMode: 'semantic',
        );

        $this->assertSame('denied', $denied->status);
        $this->assertSame('evaluation_permission_denied', $denied->fallbackReason);
        $this->assertDatabaseCount('knowledge_retrieval_events', 1);
        $this->assertDatabaseCount('knowledge_evaluation_runs', 0);
    }

    public function test_semantic_and_hybrid_evaluation_modes_do_not_expand_overlay_scope(): void
    {
        $user = $this->userWithPermissions(['knowledge.read', 'knowledge.evaluate']);
        $groupRole = Role::create([
            'name' => 'restricted_evaluation_overlay',
            'label' => 'Restricted evaluation overlay',
            'description' => 'Private source scope.',
            'permissions' => ['knowledge.read'],
            'is_system' => false,
        ]);
        $group = RbacGroup::create([
            'name' => 'Restricted evaluation overlay',
            'slug' => 'restricted-evaluation-overlay',
            'role_id' => $groupRole->id,
            'is_active' => true,
        ]);
        $this->createSource($user, [
            'title' => 'Private overlay standard',
            'slug' => 'private-overlay-standard',
            'category' => 'Test standard',
            'source_type' => 'manual_standard',
            'provider' => 'azure',
            'os_family' => 'linux',
            'tags' => ['quasar'],
            'content' => 'Quasar access is limited to this private overlay.',
            'rbac_group_id' => $group->id,
        ]);

        foreach (['lexical', 'semantic', 'hybrid'] as $mode) {
            $result = app(KnowledgeQueryService::class)->query(
                'quasar access',
                'azure',
                'linux',
                $user,
                rbacGroupId: $group->id,
                evaluationMode: $mode,
            );

            $this->assertSame([], $result->evidence, "{$mode} evaluation exposed another group's source.");
            $this->assertSame('no_results', $result->status);
        }
    }

    public function test_evaluation_results_and_export_are_restricted_to_knowledge_evaluators(): void
    {
        $evaluator = $this->userWithPermissions(['knowledge.evaluate']);
        $run = KnowledgeEvaluationRun::query()->create([
            'user_id' => $evaluator->id,
            'dataset_version' => 'phase3-evaluation-v1',
            'split' => 'held_out',
            'modes' => ['lexical'],
            'configuration_hash' => hash('sha256', '{}'),
            'configuration_snapshot' => [],
            'report' => [
                'dataset_hash' => hash('sha256', 'fixture'),
                'case_count' => 1,
                'corpus_versions' => ['phase0' => 1],
                'mode_reports' => [],
                'blueprint_comparison' => ['status' => 'not_run', 'note' => 'No generated content.'],
            ],
        ]);
        $reader = $this->userWithPermissions(['knowledge.read']);

        $this->actingAs($reader)
            ->get(route('automation-knowledge.evaluations.index'))
            ->assertForbidden();
        $this->actingAs($evaluator)
            ->get(route('automation-knowledge.evaluations.index'))
            ->assertOk()
            ->assertSee('Saved runs');
        $this->get(route('automation-knowledge.evaluations.show', $run))
            ->assertOk()
            ->assertSee('Dataset hash');
        $this->get(route('automation-knowledge.evaluations.export', $run))
            ->assertOk()
            ->assertHeader('content-type', 'application/json');
    }

    public function test_blueprint_comparison_is_explicit_and_uses_same_local_generator_for_both_retrieval_modes(): void
    {
        $user = $this->userWithPermissions(['knowledge.read', 'knowledge.evaluate', 'blueprints.author']);
        $this->createEvaluationSources($user);
        config([
            'knowledge-retrieval.query_service_enabled' => true,
            'knowledge-embedding.enabled' => true,
            'knowledge-embedding.hybrid_enabled' => true,
            'services.deepseek.api_key' => null,
            'services.workflow_authoring.url' => null,
        ]);
        $case = collect(app(KnowledgeEvaluationDataset::class)->load('held_out')['cases'])
            ->firstWhere('id', 'heldout-opentofu-saved-plan');
        $source = AutomationKnowledgeSource::query()
            ->where('slug', 'azure-opentofu-blueprint-approval')
            ->firstOrFail();
        $generation = app(EmbeddingGenerationRegistry::class)->active();
        $input = app(EmbeddingEligibilityService::class)->approvedQueryInput($case['query']);
        $input = app(EmbeddingInputPreprocessor::class)->prepare($input, $generation);
        app(EmbeddingStorageInterface::class)->store(
            $source->currentRevision->chunks()->firstOrFail(),
            $generation['id'],
            $generation,
            app(EmbeddingProviderInterface::class)->embedQuery($input),
        );

        $exitCode = Artisan::call('automation-knowledge:evaluate', [
            '--split' => 'held_out',
            '--mode' => 'lexical',
            '--user' => $user->email,
            '--blueprint-compare' => true,
            '--json' => true,
        ]);
        $summary = json_decode(trim(Artisan::output()), true, flags: JSON_THROW_ON_ERROR);
        $run = KnowledgeEvaluationRun::query()->findOrFail($summary['run_id']);
        $comparison = $run->report['blueprint_comparison'];

        $this->assertSame(0, $exitCode);
        $this->assertSame('completed', $comparison['status']);
        $this->assertTrue($comparison['same_generator_and_model']);
        $this->assertSame(3, $comparison['iterations']);
        $this->assertCount(3, $comparison['results']['lexical']);
        $this->assertCount(3, $comparison['results']['hybrid']);
        $this->assertSame('lexical', $comparison['results']['lexical'][0]['effective_mode']);
        $this->assertSame('hybrid', $comparison['results']['hybrid'][0]['effective_mode']);
        $this->assertSame('passed', $comparison['results']['hybrid'][0]['independent_blueprint_validation']);
        $this->assertSame('not_run', $comparison['results']['hybrid'][0]['execution_validation']);
        $this->assertArrayHasKey('output_checksum', $comparison['results']['lexical'][0]);
        $this->assertArrayHasKey('output_checksum', $comparison['results']['hybrid'][0]);
        $this->actingAs($user)
            ->get(route('automation-knowledge.evaluations.show', $run))
            ->assertOk()
            ->assertSee('Blueprint comparison')
            ->assertSee('same generator/model');
    }

    public function test_blueprint_comparison_requires_explicit_consent_for_a_configured_provider(): void
    {
        $user = $this->userWithPermissions(['knowledge.read', 'knowledge.evaluate', 'blueprints.author']);
        config([
            'knowledge-retrieval.query_service_enabled' => true,
            'knowledge-embedding.enabled' => true,
            'knowledge-embedding.hybrid_enabled' => true,
            'services.workflow_authoring.url' => 'https://llm.example.test',
            'services.workflow_authoring.model' => 'synthetic-eval-model',
        ]);
        Http::fake();

        $exitCode = Artisan::call('automation-knowledge:evaluate', [
            '--split' => 'held_out',
            '--user' => $user->email,
            '--blueprint-compare' => true,
            '--json' => true,
        ]);

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('--allow-generative-provider', Artisan::output());
        $this->assertDatabaseCount('knowledge_evaluation_runs', 0);
        $this->assertDatabaseCount('knowledge_retrieval_events', 0);
        Http::assertNothingSent();
    }

    public function test_semantic_only_mode_reports_semantic_ranks_without_marking_them_lexical(): void
    {
        $admin = $this->userWithPermissions(['*']);
        $source = $this->createSource($admin, [
            'title' => 'Synthetic evaluation standard',
            'slug' => 'synthetic-evaluation-standard',
            'category' => 'Test standard',
            'source_type' => 'manual_standard',
            'provider' => 'azure',
            'os_family' => 'linux',
            'tags' => ['synthetic'],
            'content' => 'Use approved evidence and record the verification outcome.',
        ]);
        config([
            'knowledge-embedding.enabled' => true,
            'knowledge-embedding.hybrid_enabled' => true,
        ]);
        $generation = app(EmbeddingGenerationRegistry::class)->active();
        $input = app(EmbeddingEligibilityService::class)->approvedQueryInput('quasar evaluation prompt');
        $input = app(EmbeddingInputPreprocessor::class)->prepare($input, $generation);
        $embedding = app(EmbeddingProviderInterface::class)->embedQuery($input);
        app(EmbeddingStorageInterface::class)->store(
            $source->currentRevision->chunks()->firstOrFail(),
            $generation['id'],
            $generation,
            $embedding,
        );

        $result = app(KnowledgeQueryService::class)->query(
            'quasar evaluation prompt',
            'azure',
            'linux',
            $admin,
            evaluationMode: 'semantic',
        );
        $event = KnowledgeRetrievalEvent::query()->findOrFail($result->eventId);

        $this->assertSame('semantic', $result->requestedMode);
        $this->assertSame('semantic', $result->effectiveMode);
        $this->assertSame('3.0.0-phase3-semantic', $result->retrieverVersion);
        $this->assertNull($event->candidate_trace[0]['lexical_rank']);
        $this->assertSame(1, $event->candidate_trace[0]['semantic_rank']);
    }

    /** @param array<int, string> $permissions */
    private function userWithPermissions(array $permissions): User
    {
        $role = Role::create([
            'name' => 'knowledge_evaluation_'.bin2hex(random_bytes(3)),
            'label' => 'Knowledge evaluation',
            'description' => 'Evaluation test role.',
            'permissions' => $permissions,
            'is_system' => false,
        ]);

        return User::factory()->create(['role_id' => $role->id]);
    }

    private function createEvaluationSources(User $owner): void
    {
        foreach ([
            ...$this->loadFixture('automation-knowledge-retrieval-baseline.json')['sources'],
            ...$this->loadFixture('automation-knowledge-retrieval-phase2.json')['additional_sources'],
        ] as $source) {
            $this->createSource($owner, $source);
        }
    }

    /** @param array<string, mixed> $attributes */
    private function createSource(User $owner, array $attributes): AutomationKnowledgeSource
    {
        $content = $attributes['content'];
        $approved = (bool) ($attributes['is_approved'] ?? true);

        return AutomationKnowledgeSource::create([
            'title' => $attributes['title'],
            'slug' => $attributes['slug'],
            'category' => $attributes['category'],
            'source_type' => $attributes['source_type'] ?? 'security_policy',
            'owner_user_id' => $owner->id,
            'data_classification' => $approved ? 'public' : 'unknown',
            'policy_authority' => 'advisory',
            'provider' => $attributes['provider'],
            'os_family' => $attributes['os_family'],
            'rbac_group_id' => $attributes['rbac_group_id'] ?? null,
            'tags' => $attributes['tags'],
            'content' => $content,
            'checksum' => hash('sha256', $content),
            'is_approved' => $approved,
            'created_by' => $owner->id,
            'approved_by' => $approved ? $owner->id : null,
            'approved_at' => $approved ? ($attributes['approved_at'] ?? now()) : null,
        ]);
    }

    /** @return array<string, mixed> */
    private function loadFixture(string $name): array
    {
        return json_decode(
            file_get_contents(base_path("tests/Fixtures/{$name}")),
            true,
            flags: JSON_THROW_ON_ERROR,
        );
    }
}
