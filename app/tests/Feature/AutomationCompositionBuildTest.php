<?php

namespace Tests\Feature;

use App\Jobs\BuildAutomationComposition;
use App\Models\AutomationCompositionPlan;
use App\Models\AutomationCompositionPlanStep;
use App\Models\AutomationWorkflow;
use App\Models\AutomationWorkflowVersion;
use App\Models\Blueprint;
use App\Models\BlueprintVersion;
use App\Models\Role;
use App\Models\User;
use App\Services\AutomationCompositionPlanValidator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class AutomationCompositionBuildTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // Force the deterministic safe-local assistant so authoring never calls an LLM.
        config([
            'services.deepseek.api_key' => null,
            'services.deepseek.url' => null,
            'services.deepseek.model' => null,
            'services.workflow_authoring.url' => null,
        ]);
    }

    public function test_admin_can_build_and_publish_a_reuse_only_workflow(): void
    {
        $admin = $this->administrator();
        $gather = $this->publishedBlueprint('test-gather-facts', $this->closedSchema([]), $this->closedSchema(['package_manager' => ['type' => 'string']], ['package_manager']), $admin);
        $install = $this->publishedBlueprint('test-install-service', $this->closedSchema(['package_manager' => ['type' => 'string']], ['package_manager']), $this->closedSchema(['service_state' => ['type' => 'string']], ['service_state']), $admin);

        $plan = $this->approvedPlan($admin, [
            [
                'step_key' => 'gather', 'name' => 'Gather', 'sequence' => 0, 'resolution' => 'reuse',
                'approval_required' => false, 'produces' => ['package_manager'], 'input_mapping' => [],
                'blueprint' => ['blueprint_version_id' => $gather->id], 'output_types' => ['package_manager' => 'string'],
            ],
            [
                'step_key' => 'install', 'name' => 'Install', 'sequence' => 1, 'resolution' => 'reuse',
                'approval_required' => false, 'produces' => ['service_state'],
                'input_mapping' => ['package_manager' => '{{ steps.gather.outputs.package_manager }}'],
                'blueprint' => ['blueprint_version_id' => $install->id], 'output_types' => ['service_state' => 'string'],
            ],
        ]);

        $response = $this->actingAs($admin)->post(route('workflows.compose.plans.build', $plan));

        $plan->refresh();
        $this->assertSame(AutomationCompositionPlan::PUBLISHED, $plan->status);
        $this->assertNotNull($plan->automation_workflow_version_id);
        $response->assertRedirect(route('workflows.show', $plan->workflow));

        $version = AutomationWorkflowVersion::findOrFail($plan->automation_workflow_version_id);
        $this->assertSame('published', $version->status);
        $this->assertSame(
            [$gather->id, $install->id],
            $version->steps()->orderBy('sequence')->pluck('blueprint_version_id')->all(),
        );
        $this->assertSame(
            [AutomationCompositionPlanStep::RESOLVED, AutomationCompositionPlanStep::RESOLVED],
            $plan->steps()->orderBy('sequence')->pluck('status')->all(),
        );
        $this->assertSame('published', $plan->workflow->status);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'automation_composition.workflow_published',
            'auditable_id' => $plan->id,
        ]);

        // A repeated build is idempotent and does not create a second Workflow.
        $this->actingAs($admin)->post(route('workflows.compose.plans.build', $plan));
        $this->assertSame(1, AutomationWorkflow::query()->count());

        // The published Workflow links back to the composition plan that built it.
        $this->actingAs($admin)
            ->get(route('workflows.show', $plan->workflow))
            ->assertOk()
            ->assertSee('Composition plan #'.$plan->id);
    }

    public function test_build_copies_multi_node_step_fields_into_the_version(): void
    {
        $admin = $this->administrator();
        $web = $this->publishedBlueprint('mn-web', $this->closedSchema([]), $this->closedSchema(['primary_ip' => ['type' => 'string']], ['primary_ip']), $admin);
        $lb = $this->publishedBlueprint('mn-lb', $this->closedSchema(['backends' => ['type' => 'array']], ['backends']), $this->closedSchema(['lb_status' => ['type' => 'string']], ['lb_status']), $admin);

        $plan = $this->approvedPlan($admin, [
            [
                'step_key' => 'install_web', 'name' => 'Install web', 'sequence' => 0, 'resolution' => 'reuse',
                'approval_required' => false, 'produces' => ['primary_ip'], 'input_mapping' => [],
                'blueprint' => ['blueprint_version_id' => $web->id], 'output_types' => ['primary_ip' => 'string'],
                'target_role' => 'web', 'fan_out' => true,
            ],
            [
                'step_key' => 'configure_lb', 'name' => 'Configure LB', 'sequence' => 1, 'resolution' => 'reuse',
                'approval_required' => false, 'produces' => ['lb_status'], 'input_mapping' => [],
                'blueprint' => ['blueprint_version_id' => $lb->id], 'output_types' => ['lb_status' => 'string'],
                'target_role' => 'lb', 'join_on' => ['install_web'],
                'aggregate_inputs' => ['backends' => ['source' => '{{ steps.install_web.outputs[*].primary_ip }}']],
            ],
        ], ['target_roles' => ['web' => ['count' => 2], 'lb' => ['count' => 1]]]);

        $this->actingAs($admin)->post(route('workflows.compose.plans.build', $plan));

        $version = AutomationWorkflowVersion::findOrFail($plan->fresh()->automation_workflow_version_id);
        $steps = $version->steps()->orderBy('sequence')->get();

        $this->assertSame('web', $steps[0]->target_role);
        $this->assertTrue($steps[0]->fan_out);
        $this->assertSame('web', $steps[0]->execution_target);
        $this->assertNull($steps[0]->aggregate_inputs);
        $this->assertNull($steps[0]->join_on);

        $this->assertSame('lb', $steps[1]->target_role);
        $this->assertFalse($steps[1]->fan_out);
        $this->assertSame('lb', $steps[1]->execution_target);
        $this->assertSame(['install_web'], $steps[1]->join_on);
        $this->assertSame(
            ['backends' => ['source' => '{{ steps.install_web.outputs[*].primary_ip }}']],
            $steps[1]->aggregate_inputs,
        );
        $this->assertSame(
            ['lb' => ['count' => 1], 'web' => ['count' => 2]],
            $version->target_roles,
        );
    }

    public function test_build_is_queued_and_the_plan_reports_building(): void
    {
        Queue::fake();
        $admin = $this->administrator();
        $gather = $this->publishedBlueprint('queued-gather', $this->closedSchema([]), $this->closedSchema(['package_manager' => ['type' => 'string']], ['package_manager']), $admin);
        $plan = $this->approvedPlan($admin, [[
            'step_key' => 'gather', 'name' => 'Gather', 'sequence' => 0, 'resolution' => 'reuse',
            'approval_required' => false, 'produces' => ['package_manager'], 'input_mapping' => [],
            'blueprint' => ['blueprint_version_id' => $gather->id], 'output_types' => ['package_manager' => 'string'],
        ]]);

        $this->actingAs($admin)
            ->post(route('workflows.compose.plans.build', $plan))
            ->assertRedirect(route('workflows.compose.plans.show', $plan))
            ->assertSessionHas('success');

        Queue::assertPushed(BuildAutomationComposition::class, fn (BuildAutomationComposition $job) => $job->planId === $plan->id);
        $this->assertSame(AutomationCompositionPlan::EXECUTING, $plan->fresh()->status);

        $this->actingAs($admin)
            ->getJson(route('workflows.compose.plans.status', $plan))
            ->assertOk()
            ->assertJsonPath('status', AutomationCompositionPlan::EXECUTING);
    }

    public function test_build_requires_an_approved_plan(): void
    {
        $admin = $this->administrator();
        $gather = $this->publishedBlueprint('ready-gather', $this->closedSchema([]), $this->closedSchema(['package_manager' => ['type' => 'string']], ['package_manager']), $admin);
        $plan = $this->approvedPlan($admin, [[
            'step_key' => 'gather', 'name' => 'Gather', 'sequence' => 0, 'resolution' => 'reuse',
            'approval_required' => false, 'produces' => ['package_manager'], 'input_mapping' => [],
            'blueprint' => ['blueprint_version_id' => $gather->id], 'output_types' => ['package_manager' => 'string'],
        ]]);
        $plan->update(['status' => AutomationCompositionPlan::PLAN_READY, 'approved_by' => null, 'approved_at' => null]);

        $this->actingAs($admin)
            ->from(route('workflows.compose.plans.show', $plan))
            ->post(route('workflows.compose.plans.build', $plan))
            ->assertRedirect(route('workflows.compose.plans.show', $plan))
            ->assertSessionHas('error');

        $this->assertSame(AutomationCompositionPlan::PLAN_READY, $plan->fresh()->status);
        $this->assertSame(0, AutomationWorkflow::query()->count());
    }

    public function test_a_failed_build_can_be_retried(): void
    {
        Queue::fake();
        $admin = $this->administrator();
        $gather = $this->publishedBlueprint('retry-gather', $this->closedSchema([]), $this->closedSchema(['package_manager' => ['type' => 'string']], ['package_manager']), $admin);
        $plan = $this->approvedPlan($admin, [[
            'step_key' => 'gather', 'name' => 'Gather', 'sequence' => 0, 'resolution' => 'reuse',
            'approval_required' => false, 'produces' => ['package_manager'], 'input_mapping' => [],
            'blueprint' => ['blueprint_version_id' => $gather->id], 'output_types' => ['package_manager' => 'string'],
        ]]);
        $plan->update(['status' => AutomationCompositionPlan::FAILED, 'error' => 'transient authoring timeout']);

        $this->actingAs($admin)
            ->post(route('workflows.compose.plans.build', $plan))
            ->assertRedirect(route('workflows.compose.plans.show', $plan))
            ->assertSessionHas('success');

        Queue::assertPushed(BuildAutomationComposition::class, fn (BuildAutomationComposition $job) => $job->planId === $plan->id);
        $this->assertSame(AutomationCompositionPlan::EXECUTING, $plan->fresh()->status);
    }

    public function test_build_fails_closed_when_a_missing_blueprint_cannot_be_authored(): void
    {
        $admin = $this->administrator();
        $plan = $this->approvedPlan($admin, [[
            'step_key' => 'configure', 'name' => 'Configure target', 'sequence' => 0, 'resolution' => 'author',
            'approval_required' => true, 'produces' => ['status'], 'input_mapping' => [],
            'blueprint_spec' => [
                'name' => 'mock-composed-configure', 'label' => 'Configure target',
                'sub_prompt' => 'Configure the target service on the existing VM and report a status.',
                'input_schema_fields' => [], 'output_schema_fields' => ['status' => 'string'],
            ],
        ]]);

        $this->actingAs($admin)
            ->from(route('workflows.compose.plans.show', $plan))
            ->post(route('workflows.compose.plans.build', $plan))
            ->assertRedirect(route('workflows.compose.plans.show', $plan))
            ->assertSessionHas('error');

        $plan->refresh();
        $this->assertSame(AutomationCompositionPlan::FAILED, $plan->status);
        $this->assertStringContainsString('could not be authored', (string) $plan->error);
        $this->assertSame(0, AutomationWorkflow::query()->count());
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'automation_composition.build_failed',
            'auditable_id' => $plan->id,
        ]);
    }

    public function test_build_is_administrator_only(): void
    {
        $admin = $this->administrator();
        $gather = $this->publishedBlueprint('guard-gather', $this->closedSchema([]), $this->closedSchema(['package_manager' => ['type' => 'string']], ['package_manager']), $admin);
        $plan = $this->approvedPlan($admin, [[
            'step_key' => 'gather', 'name' => 'Gather', 'sequence' => 0, 'resolution' => 'reuse',
            'approval_required' => false, 'produces' => ['package_manager'], 'input_mapping' => [],
            'blueprint' => ['blueprint_version_id' => $gather->id], 'output_types' => ['package_manager' => 'string'],
        ]]);
        $viewer = User::factory()->create(['role_id' => Role::where('name', 'vm_viewer')->value('id')]);

        $this->actingAs($viewer)->post(route('workflows.compose.plans.build', $plan))->assertForbidden();
        $this->actingAs($viewer)->post(route('workflows.compose.plans.approve', $plan))->assertForbidden();
    }

    /**
     * @param  array<int, array<string, mixed>>  $steps
     * @param  array<string, mixed>  $extra
     */
    private function approvedPlan(User $admin, array $steps, array $extra = []): AutomationCompositionPlan
    {
        $rawPlan = array_merge([
            'goal' => 'Composed test workflow.',
            'provider' => 'mock',
            'os_family' => 'linux',
            'risk_level' => 'medium',
            'workflow' => [
                'name' => 'mock-composed-'.strtolower((string) str()->ulid()),
                'label' => 'Composed test workflow',
                'input_schema' => $this->closedSchema([]),
            ],
            'steps' => $steps,
        ], $extra);
        $validated = app(AutomationCompositionPlanValidator::class)->validate($rawPlan);

        $plan = AutomationCompositionPlan::create([
            'prompt_sha256' => hash('sha256', 'test'),
            'goal' => $validated['plan']['goal'],
            'provider' => 'mock',
            'os_family' => 'linux',
            'risk_level' => $validated['plan']['risk_level'],
            'plan_json' => $validated['plan'],
            'plan_checksum' => $validated['checksum'],
            'generator' => 'safe_local_planner',
            'status' => AutomationCompositionPlan::APPROVED,
            'created_by' => $admin->id,
            'approved_by' => $admin->id,
            'approved_at' => now(),
        ]);
        foreach ($validated['plan']['steps'] as $step) {
            $plan->steps()->create([
                'step_key' => $step['step_key'],
                'sequence' => $step['sequence'],
                'resolution' => $step['resolution'],
                'blueprint_version_id' => $step['resolution'] === 'reuse'
                    ? ($step['blueprint']['blueprint_version_id'] ?? null)
                    : null,
                'status' => AutomationCompositionPlanStep::PENDING,
                'step_json' => $step,
            ]);
        }

        return $plan->fresh();
    }

    private function publishedBlueprint(string $name, array $schema, array $outputSchema, User $admin): BlueprintVersion
    {
        $blueprint = Blueprint::create([
            'name' => $name,
            'label' => ucfirst(str_replace('-', ' ', $name)),
            'category' => 'Test Components',
            'version' => '1.0.0',
            'status' => 'published',
            'provider' => 'mock',
            'schema' => $schema,
            'output_schema' => $outputSchema,
            'workflow_definition' => $this->blueprintWorkflow(),
        ]);

        return $blueprint->versions()->create([
            'version' => '1.0.0',
            'status' => 'published',
            'schema' => $schema,
            'output_schema' => $outputSchema,
            'workflow_definition' => $this->blueprintWorkflow(),
            'workflow_checksum' => hash('sha256', json_encode($this->blueprintWorkflow(), JSON_UNESCAPED_SLASHES)),
            'created_by' => $admin->id,
            'published_at' => now(),
        ]);
    }

    private function closedSchema(array $properties, array $required = []): array
    {
        return [
            'type' => 'object',
            'properties' => $properties,
            'required' => $required,
            'additionalProperties' => false,
        ];
    }

    private function blueprintWorkflow(): array
    {
        return [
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
    }

    private function administrator(): User
    {
        return User::factory()->create([
            'role_id' => Role::where('name', 'administrator')->value('id'),
        ]);
    }
}
