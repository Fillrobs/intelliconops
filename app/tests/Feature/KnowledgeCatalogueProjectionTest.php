<?php

namespace Tests\Feature;

use App\Models\Blueprint;
use App\Models\KnowledgeAssertion;
use App\Models\KnowledgeConcept;
use App\Models\KnowledgeEdge;
use App\Models\Role;
use App\Models\User;
use App\Services\AiDay2PlanValidator;
use App\Services\AutomationContractCatalog;
use App\Services\BlueprintWorkflowValidator;
use App\Services\IacModuleCatalog;
use App\Services\Knowledge\KnowledgeCatalogueProjector;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class KnowledgeCatalogueProjectionTest extends TestCase
{
    use RefreshDatabase;

    public function test_sync_projects_catalogues_into_approved_concepts_and_edges(): void
    {
        $admin = $this->administrator();
        $this->publishedBlueprint('linux-nginx', 'azure', $admin);

        $this->artisan('automation-knowledge:sync-catalogues')->assertExitCode(0);

        foreach (app(IacModuleCatalog::class)->all() as $module) {
            $moduleKey = "iac-module:{$module['module_key']}@{$module['module_version']}";
            $this->assertDatabaseHas('knowledge_concepts', [
                'key' => $moduleKey,
                'concept_type' => 'iac_module',
                'state' => KnowledgeConcept::APPROVED,
                'origin' => 'catalogue',
                'origin_version' => $moduleKey,
                'rbac_group_id' => null,
            ]);

            $moduleConcept = KnowledgeConcept::where('key', $moduleKey)->firstOrFail();
            $provider = KnowledgeConcept::where('key', "provider:{$module['provider']}")->firstOrFail();
            $this->assertDatabaseHas('knowledge_edges', [
                'subject_concept_id' => $moduleConcept->id,
                'predicate' => 'COMPATIBLE_WITH',
                'object_concept_id' => $provider->id,
            ]);

            foreach ($module['capabilities'] as $capability) {
                $capabilityConcept = KnowledgeConcept::where('key', "capability:{$capability}")->firstOrFail();
                $this->assertSame(KnowledgeConcept::APPROVED, $capabilityConcept->state);
                $this->assertDatabaseHas('knowledge_edges', [
                    'subject_concept_id' => $moduleConcept->id,
                    'predicate' => 'IMPLEMENTS',
                    'object_concept_id' => $capabilityConcept->id,
                ]);
            }
        }

        $blueprintConcept = KnowledgeConcept::where('key', 'blueprint:linux-nginx')->firstOrFail();
        $this->assertSame(KnowledgeConcept::APPROVED, $blueprintConcept->state);
        $this->assertSame('catalogue', $blueprintConcept->origin);
        $this->assertStringStartsWith('blueprint-version:', $blueprintConcept->origin_version);
        $this->assertDatabaseHas('knowledge_edges', [
            'subject_concept_id' => $blueprintConcept->id,
            'predicate' => 'COMPATIBLE_WITH',
            'object_concept_id' => KnowledgeConcept::where('key', 'provider:azure')->value('id'),
        ]);

        $this->assertDatabaseHas('knowledge_edges', [
            'subject_concept_id' => KnowledgeConcept::where('key', 'iac-module:azure/linux_vm@1.0.0')->value('id'),
            'predicate' => 'VALIDATED_BY',
            'object_concept_id' => KnowledgeConcept::where('key', 'validation-rule:iac-module-selection')->value('id'),
        ]);

        // Every approved assertion is projected; nothing unapproved leaks in.
        $this->assertSame(
            KnowledgeAssertion::where('state', KnowledgeAssertion::APPROVED)->count(),
            KnowledgeEdge::count(),
        );
    }

    public function test_sync_projects_the_enforced_automation_contracts_and_audits_the_acting_user(): void
    {
        $admin = $this->administrator();
        $contractVersion = app(AutomationContractCatalog::class)->originVersion();

        $this->artisan('automation-knowledge:sync-catalogues')->assertExitCode(0);

        $validator = KnowledgeConcept::where('key', 'validation-rule:blueprint-workflow-validator')->firstOrFail();
        foreach (BlueprintWorkflowValidator::TYPES as $type) {
            $step = KnowledgeConcept::where('key', "workflow-step:{$type}")->firstOrFail();
            $this->assertSame([KnowledgeConcept::APPROVED, 'catalogue', $contractVersion], [$step->state, $step->origin, $step->origin_version]);
            $this->assertDatabaseHas('knowledge_edges', [
                'subject_concept_id' => $step->id,
                'predicate' => 'VALIDATED_BY',
                'object_concept_id' => $validator->id,
            ]);
        }

        $linux = KnowledgeConcept::where('key', 'os:linux')->firstOrFail();
        foreach (array_keys(AiDay2PlanValidator::actionEngines()) as $action) {
            $this->assertDatabaseHas('knowledge_edges', [
                'subject_concept_id' => KnowledgeConcept::where('key', "action:{$action}")->value('id'),
                'predicate' => 'COMPATIBLE_WITH',
                'object_concept_id' => $linux->id,
            ]);
        }
        $this->assertDatabaseMissing('knowledge_concepts', ['key' => 'action:shell_command']);

        // Console synchronisation leaves the same attributed audit evidence as web review.
        foreach (['concept_proposed', 'concept_approved'] as $event) {
            $this->assertDatabaseHas('audit_logs', [
                'action' => "knowledge_ontology.{$event}",
                'auditable_id' => (string) $validator->id,
                'user_id' => $admin->id,
            ]);
        }
        $this->assertSame(
            KnowledgeAssertion::where('state', KnowledgeAssertion::APPROVED)->count(),
            DB::table('audit_logs')->where('action', 'knowledge_ontology.assertion_approved')->where('user_id', $admin->id)->count(),
        );
        $this->artisan('automation-knowledge:lint-ontology --strict')->assertSuccessful();
    }

    public function test_sync_is_idempotent(): void
    {
        $admin = $this->administrator();
        $this->publishedBlueprint('linux-nginx', 'azure', $admin);
        $projector = app(KnowledgeCatalogueProjector::class);

        $first = $projector->sync($admin);
        $this->assertSame([], $first['errors']);
        $this->assertGreaterThan(0, $first['concepts_created']);
        $this->assertGreaterThan(0, $first['assertions_created']);

        $conceptCount = KnowledgeConcept::count();
        $edgeCount = KnowledgeEdge::count();

        $second = $projector->sync($admin);
        $this->assertSame(0, $second['concepts_created']);
        $this->assertSame(0, $second['assertions_created']);
        $this->assertSame(0, $second['assertions_withdrawn']);
        $this->assertSame(0, $second['concepts_deprecated']);
        $this->assertSame([], $second['errors']);
        $this->assertSame($conceptCount, KnowledgeConcept::count());
        $this->assertSame($edgeCount, KnowledgeEdge::count());
    }

    public function test_sync_withdraws_catalogue_facts_that_leave_the_catalogue(): void
    {
        $admin = $this->administrator();
        $blueprint = $this->publishedBlueprint('linux-nginx', 'azure', $admin);
        $projector = app(KnowledgeCatalogueProjector::class);
        $projector->sync($admin);

        $blueprintConcept = KnowledgeConcept::where('key', 'blueprint:linux-nginx')->firstOrFail();
        $this->assertDatabaseHas('knowledge_edges', ['subject_concept_id' => $blueprintConcept->id]);

        $blueprint->update(['status' => 'retired']);
        $summary = $projector->sync($admin);

        $this->assertSame(1, $summary['assertions_withdrawn']);
        $this->assertSame(1, $summary['concepts_deprecated']);
        $this->assertSame([], $summary['errors']);
        $this->assertSame(KnowledgeConcept::DEPRECATED, $blueprintConcept->fresh()->state);
        $this->assertDatabaseMissing('knowledge_edges', ['subject_concept_id' => $blueprintConcept->id]);
        $this->assertDatabaseHas('knowledge_assertions', [
            'subject_concept_id' => $blueprintConcept->id,
            'state' => KnowledgeAssertion::WITHDRAWN,
        ]);

        // Module projections are untouched by the blueprint change.
        $this->assertDatabaseHas('knowledge_concepts', [
            'key' => 'iac-module:azure/linux_vm@1.0.0',
            'state' => KnowledgeConcept::APPROVED,
        ]);
    }

    public function test_refuse_removals_fails_without_writing_when_catalogue_facts_would_leave(): void
    {
        $admin = $this->administrator();
        $blueprint = $this->publishedBlueprint('linux-nginx', 'azure', $admin);
        app(KnowledgeCatalogueProjector::class)->sync($admin);
        $blueprint->update(['status' => 'retired']);

        $this->artisan('automation-knowledge:sync-catalogues --refuse-removals')->assertExitCode(1);

        $concept = KnowledgeConcept::where('key', 'blueprint:linux-nginx')->firstOrFail();
        $this->assertSame(KnowledgeConcept::APPROVED, $concept->state);
        $this->assertDatabaseHas('knowledge_edges', ['subject_concept_id' => $concept->id]);

        $blueprint->update(['status' => 'published']);
        $this->artisan('automation-knowledge:sync-catalogues --refuse-removals')->assertExitCode(0);
    }

    public function test_dry_run_reports_the_plan_without_writing(): void
    {
        $admin = $this->administrator();
        $this->publishedBlueprint('linux-nginx', 'azure', $admin);

        $summary = app(KnowledgeCatalogueProjector::class)->sync($admin, dryRun: true);

        $this->assertGreaterThan(0, $summary['concepts_created']);
        $this->assertGreaterThan(0, $summary['assertions_created']);
        $this->assertDatabaseCount('knowledge_concepts', 0);
        $this->assertDatabaseCount('knowledge_assertions', 0);
        $this->assertDatabaseCount('knowledge_edges', 0);
    }

    public function test_sync_requires_the_ontology_management_permission(): void
    {
        $viewer = User::factory()->create();

        $this->expectException(AuthorizationException::class);
        app(KnowledgeCatalogueProjector::class)->sync($viewer);
    }

    private function administrator(): User
    {
        return User::factory()->create([
            'role_id' => Role::where('name', 'administrator')->firstOrFail()->id,
        ]);
    }

    private function publishedBlueprint(string $name, string $provider, User $admin): Blueprint
    {
        $schema = [
            'type' => 'object',
            'properties' => ['name' => ['type' => 'string']],
            'required' => ['name'],
            'additionalProperties' => false,
        ];
        $outputSchema = [
            'type' => 'object',
            'properties' => ['resource_id' => ['type' => 'string']],
            'required' => ['resource_id'],
            'additionalProperties' => false,
        ];
        $workflow = [
            'version' => 1,
            'steps' => [[
                'key' => 'execute_component',
                'name' => 'Execute component',
                'type' => 'ansible',
                'depends_on' => [],
                'timeout_seconds' => 60,
                'retries' => 0,
                'on_failure' => 'fail',
                'config' => [
                    'playbook' => "---\n- hosts: all\n  tasks:\n    - ansible.builtin.debug:\n        msg: complete\n",
                ],
            ]],
        ];

        $blueprint = Blueprint::create([
            'name' => $name,
            'label' => ucfirst(str_replace('-', ' ', $name)),
            'category' => 'Web Servers',
            'version' => '1.0.0',
            'status' => 'published',
            'provider' => $provider,
            'schema' => $schema,
            'output_schema' => $outputSchema,
            'workflow_definition' => $workflow,
        ]);

        $blueprint->versions()->create([
            'version' => '1.0.0',
            'status' => 'published',
            'schema' => $schema,
            'output_schema' => $outputSchema,
            'workflow_definition' => $workflow,
            'workflow_checksum' => hash('sha256', json_encode($workflow, JSON_UNESCAPED_SLASHES)),
            'created_by' => $admin->id,
            'published_at' => now(),
        ]);

        return $blueprint;
    }
}
