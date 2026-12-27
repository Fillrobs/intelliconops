<?php

namespace Tests\Feature;

use App\Models\AutomationCompositionPlan;
use App\Models\AutomationCompositionPlanStep;
use App\Models\AutomationWorkflow;
use App\Models\AutomationWorkflowVersion;
use App\Models\Blueprint;
use App\Models\BlueprintVersion;
use App\Models\Role;
use App\Models\User;
use App\Services\AutomationCompositionPlanner;
use App\Services\AutomationCompositionPlanValidator;
use App\Services\BlueprintDraftAssistant;
use App\Services\BlueprintChangeReviewService;
use App\Services\BlueprintStudioValidationService;
use Illuminate\Support\Facades\Http;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class AutomationCompositionAdvancedTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.deepseek.api_key' => null,
            'services.deepseek.url' => null,
            'services.deepseek.model' => null,
            'services.workflow_authoring.url' => null,
        ]);
    }

    public function test_reuse_ranking_converts_an_author_step_when_a_capability_already_exists(): void
    {
        $admin = $this->administrator();
        $existing = $this->publishedBlueprint(
            'existing-configure-target',
            $this->closedSchema([]),
            $this->closedSchema(['status' => ['type' => 'string']], ['status']),
            $admin,
        );

        $result = app(AutomationCompositionPlanner::class)->plan(
            'Configure the target service on an existing VM and report a status value.',
            'mock',
            'linux',
        );

        $step = $result['plan']['steps'][0];
        $this->assertSame('reuse', $step['resolution']);
        $this->assertSame($existing->id, $step['blueprint']['blueprint_version_id']);
        $this->assertArrayNotHasKey('blueprint_spec', $step);
    }

    public function test_validator_accepts_and_canonicalises_bounded_retry_and_timeout(): void
    {
        $plan = $this->authorPlan([[
            'step_key' => 'configure', 'name' => 'Configure', 'sequence' => 0, 'resolution' => 'author',
            'approval_required' => false, 'produces' => ['status'], 'input_mapping' => [],
            'retry_policy' => ['backoff_seconds' => 30, 'max_attempts' => 3], 'timeout_seconds' => 600,
            'blueprint_spec' => [
                'name' => 'mock-configure', 'label' => 'Configure',
                'sub_prompt' => 'Configure the service on the existing VM and report status.',
                'input_schema_fields' => [], 'output_schema_fields' => ['status' => 'string'],
            ],
        ]]);
        $result = app(AutomationCompositionPlanValidator::class)->validate($plan);

        $this->assertSame(['backoff_seconds' => 30, 'max_attempts' => 3], $result['plan']['steps'][0]['retry_policy']);
        $this->assertSame(600, $result['plan']['steps'][0]['timeout_seconds']);
    }

    public function test_validator_rejects_unbounded_retry_and_timeout(): void
    {
        $plan = $this->authorPlan([[
            'step_key' => 'configure', 'name' => 'Configure', 'sequence' => 0, 'resolution' => 'author',
            'approval_required' => false, 'produces' => ['status'], 'input_mapping' => [],
            'retry_policy' => ['max_attempts' => 99, 'backoff_seconds' => -1, 'callback' => 'x'], 'timeout_seconds' => 5,
            'blueprint_spec' => [
                'name' => 'mock-configure', 'label' => 'Configure',
                'sub_prompt' => 'Configure the service on the existing VM and report status.',
                'input_schema_fields' => [], 'output_schema_fields' => ['status' => 'string'],
            ],
        ]]);

        try {
            app(AutomationCompositionPlanValidator::class)->validate($plan);
            $this->fail('Expected rejection.');
        } catch (ValidationException $exception) {
            $messages = implode(' ', $exception->errors()[AutomationCompositionPlanValidator::ERROR_KEY]);
            $this->assertStringContainsString('max_attempts must be an integer between 1 and 5', $messages);
            $this->assertStringContainsString('backoff_seconds must be an integer between 0 and 3600', $messages);
            $this->assertStringContainsString('retry_policy contains unsupported fields: callback', $messages);
            $this->assertStringContainsString('timeout_seconds must be an integer between 30 and 86400', $messages);
        }
    }

    public function test_low_risk_author_step_also_requires_independent_review(): void
    {
        $this->mockAssistant();
        $admin = $this->administrator();
        $plan = $this->approvedAuthorPlan($admin, approvalRequired: false);

        $this->actingAs($admin)
            ->post(route('workflows.compose.plans.build', $plan))
            ->assertRedirect();

        $plan->refresh();
        $this->assertSame(AutomationCompositionPlan::AWAITING_REVIEW, $plan->status);
        $this->assertNull($plan->automation_workflow_version_id);
        $blueprint = Blueprint::where('name', 'mock-authored-configure')->firstOrFail();
        $this->assertSame('draft', $blueprint->status);
        $this->assertTrue($blueprint->catalogue_review_required);
        $this->assertSame(AutomationCompositionPlanStep::AWAITING_REVIEW, $plan->steps()->first()->status);
    }

    public function test_high_risk_author_step_pauses_for_review_then_resumes(): void
    {
        $this->mockAssistant();
        $admin = $this->administrator();
        $plan = $this->approvedAuthorPlan($admin, approvalRequired: true);

        $this->actingAs($admin)
            ->post(route('workflows.compose.plans.build', $plan))
            ->assertRedirect(route('workflows.compose.plans.show', $plan));

        $plan->refresh();
        $this->assertSame(AutomationCompositionPlan::AWAITING_REVIEW, $plan->status);
        $step = $plan->steps()->first();
        $this->assertSame(AutomationCompositionPlanStep::AWAITING_REVIEW, $step->status);
        $blueprint = Blueprint::where('name', 'mock-authored-configure')->firstOrFail();
        $this->assertSame('draft', $blueprint->status);
        $this->assertSame(0, AutomationWorkflow::query()->count());

        $this->actingAs($admin)
            ->post(route('workflows.compose.plans.steps.review-publish', [$plan, $step]))
            ->assertRedirect(route('workflows.compose.plans.show', $plan))->assertSessionHas('error');
        $this->assertSame('draft', $blueprint->fresh()->status);

        Http::fake(['*/v1/automation/validate' => Http::response(['checks' => [['key' => 'execute_component', 'status' => 'pass', 'message' => 'Valid']]])]);
        $validation = app(BlueprintStudioValidationService::class)->run($blueprint, $admin);
        $this->assertSame('passed', $validation->status);
        $reviews = app(BlueprintChangeReviewService::class);
        $review = $reviews->submit($blueprint->fresh(), $admin, $blueprint->revision, $validation->bundle_checksum, 'Review generated component');
        $reviews->decide($review, $this->administrator(), 'approved', $review->bundle_checksum, 'Approved');

        $this->actingAs($admin)
            ->post(route('workflows.compose.plans.steps.review-publish', [$plan, $step]))
            ->assertRedirect(route('workflows.compose.plans.show', $plan))->assertSessionHas('success');

        $plan->refresh();
        $this->assertSame(AutomationCompositionPlan::APPROVED, $plan->status);
        $this->assertSame(AutomationCompositionPlanStep::PUBLISHED, $step->fresh()->status);
        $this->assertSame('published', $blueprint->fresh()->status);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'automation_composition.blueprint_reviewed',
            'auditable_id' => $step->id,
        ]);

        $this->actingAs($admin)
            ->post(route('workflows.compose.plans.build', $plan))
            ->assertRedirect();
        $this->assertSame(AutomationCompositionPlan::PUBLISHED, $plan->fresh()->status);
        $this->assertSame(1, AutomationWorkflow::query()->count());
    }

    private function mockAssistant(): void
    {
        $this->mock(BlueprintDraftAssistant::class, function ($mock) {
            $mock->shouldReceive('configuration')->andReturn([
                'connected' => true, 'driver' => 'deepseek', 'label' => 'DeepSeek API', 'model' => 'test-model',
            ]);
            $mock->shouldReceive('generate')->andReturn([
                'draft' => ['workflow_definition' => $this->blueprintWorkflow()],
                'generator' => 'deepseek_api',
                'model' => 'test-model',
                'knowledge_sources' => [],
                'iac_modules' => [],
                'output_checksum' => str_repeat('a', 64),
            ]);
        });
    }

    private function approvedAuthorPlan(User $admin, bool $approvalRequired): AutomationCompositionPlan
    {
        $plan = $this->persistPlan($admin, $this->authorPlan([[
            'step_key' => 'configure', 'name' => 'Configure target', 'sequence' => 0, 'resolution' => 'author',
            'approval_required' => $approvalRequired, 'produces' => ['status'], 'input_mapping' => [],
            'blueprint_spec' => [
                'name' => 'mock-authored-configure', 'label' => 'Configure target',
                'sub_prompt' => 'Configure the target service on the existing VM and report a status.',
                'input_schema_fields' => [], 'output_schema_fields' => ['status' => 'string'],
            ],
        ]]));

        return $plan;
    }

    /**
     * @param  array<int, array<string, mixed>>  $steps
     */
    private function authorPlan(array $steps): array
    {
        return [
            'goal' => 'Composed advanced test workflow.',
            'provider' => 'mock',
            'os_family' => 'linux',
            'risk_level' => 'medium',
            'workflow' => [
                'name' => 'mock-advanced-'.strtolower((string) str()->ulid()),
                'label' => 'Composed advanced workflow',
                'input_schema' => $this->closedSchema([]),
            ],
            'steps' => $steps,
        ];
    }

    private function persistPlan(User $admin, array $rawPlan): AutomationCompositionPlan
    {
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
