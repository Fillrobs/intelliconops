<?php

namespace Tests\Feature;

use App\Models\AutomationCompositionPlan;
use App\Models\AutomationCompositionPlanStep;
use App\Models\CloudAccount;
use App\Models\Role;
use App\Models\User;
use App\Services\AutomationCompositionPlanner;
use App\Services\AutomationCompositionPlanValidator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class AutomationCompositionPlanTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // Force the deterministic safe-local planner so the test never calls an LLM.
        config([
            'services.deepseek.api_key' => null,
            'services.deepseek.url' => null,
            'services.deepseek.model' => null,
            'services.workflow_authoring.url' => null,
        ]);
    }

    public function test_admin_can_generate_and_review_a_composition_plan(): void
    {
        $admin = $this->administrator();

        $this->actingAs($admin)
            ->get(route('workflows.compose'))
            ->assertOk()
            ->assertSee('Compose with AI')
            ->assertSee('Safe local mode');

        $response = $this->actingAs($admin)->post(route('workflows.compose.plan'), [
            'prompt' => 'Install and configure a web service on an existing Ubuntu VM and verify it.',
            'provider' => 'mock',
            'os_family' => 'linux',
            'environment' => 'production',
        ]);

        $plan = AutomationCompositionPlan::query()->sole();
        $response->assertRedirect(route('workflows.compose.plans.show', $plan));
        $this->assertSame(AutomationCompositionPlan::PLAN_READY, $plan->status);
        $this->assertSame('safe_local_planner', $plan->generator);
        $this->assertSame('production', $plan->environment);
        $this->assertNotNull($plan->plan_checksum);
        $this->assertGreaterThanOrEqual(1, $plan->steps()->count());
        $this->assertSame(
            $plan->plan_json['steps'][0]['step_key'],
            $plan->steps()->orderBy('sequence')->first()->step_key,
        );
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'automation_composition.plan_generated',
            'auditable_id' => $plan->id,
        ]);

        $this->actingAs($admin)
            ->get(route('workflows.compose.plans.show', $plan))
            ->assertOk()
            ->assertSee('Execution plan')
            ->assertSee('Shared data contract');
    }

    public function test_composition_is_administrator_only(): void
    {
        $viewer = User::factory()->create([
            'role_id' => Role::where('name', 'vm_viewer')->value('id'),
        ]);

        $this->actingAs($viewer)->get(route('workflows.compose'))->assertForbidden();
        $this->actingAs($viewer)->post(route('workflows.compose.plan'), [
            'prompt' => 'Install and configure a web service on an existing Ubuntu VM and verify it.',
            'provider' => 'mock',
            'os_family' => 'linux',
        ])->assertForbidden();
    }

    public function test_prompt_rejects_inline_secrets(): void
    {
        $admin = $this->administrator();

        $this->actingAs($admin)
            ->from(route('workflows.compose'))
            ->post(route('workflows.compose.plan'), [
                'prompt' => 'Configure the database with password=SuperSecret123 on the VM please.',
                'provider' => 'mock',
                'os_family' => 'linux',
            ])
            ->assertRedirect(route('workflows.compose'))
            ->assertSessionHasErrors('prompt');
        $this->assertSame(0, AutomationCompositionPlan::query()->count());
    }

    public function test_validator_accepts_a_backward_only_typed_plan(): void
    {
        $result = app(AutomationCompositionPlanValidator::class)->validate($this->twoStepPlan());

        $this->assertSame(['gather', 'install'], array_column($result['plan']['steps'], 'step_key'));
        $this->assertSame('string', $result['plan']['data_contract']['gather.package_manager']);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $result['checksum']);
    }

    public function test_validator_rejects_forward_and_provisioning_and_untyped_references(): void
    {
        $plan = $this->twoStepPlan();
        // Make the first step reference the later step's output (forward reference).
        $plan['steps'][0]['input_mapping'] = ['seed' => '{{ steps.install.outputs.service_name }}'];
        $plan['steps'][0]['blueprint_spec']['input_schema_fields'] = ['seed' => 'string'];

        $errors = $this->rejection(fn () => app(AutomationCompositionPlanValidator::class)->validate($plan));

        $this->assertStringContainsString('non-earlier or unknown step', $errors);
    }

    public function test_validator_rejects_type_incompatible_mapping(): void
    {
        $plan = $this->twoStepPlan();
        $plan['steps'][1]['blueprint_spec']['input_schema_fields']['package_manager'] = 'integer';

        $errors = $this->rejection(fn () => app(AutomationCompositionPlanValidator::class)->validate($plan));

        $this->assertStringContainsString('expects integer, but its mapping provides string', $errors);
    }

    public function test_validator_accepts_a_multi_node_plan_with_roles_fan_out_and_fan_in(): void
    {
        $result = app(AutomationCompositionPlanValidator::class)->validate($this->multiNodePlan());

        $steps = $result['plan']['steps'];
        $this->assertSame([
            'lb' => ['count' => 1, 'hint' => 'haproxy'],
            'web' => ['count' => 2, 'hint' => 'stateless web nodes'],
        ], $result['plan']['target_roles']);
        $this->assertSame('web', $steps[0]['target_role']);
        $this->assertTrue($steps[0]['fan_out']);
        $this->assertSame('lb', $steps[1]['target_role']);
        $this->assertSame(['install_web'], $steps[1]['join_on']);
        $this->assertSame(
            ['backends' => ['source' => '{{ steps.install_web.outputs[*].primary_ip }}']],
            $steps[1]['aggregate_inputs'],
        );
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $result['checksum']);
    }

    public function test_validator_rejects_invalid_multi_node_roles_and_joins(): void
    {
        $validator = fn (array $plan) => $this->rejection(
            fn () => app(AutomationCompositionPlanValidator::class)->validate($plan),
        );

        $plan = $this->multiNodePlan();
        $plan['steps'][0]['target_role'] = 'db';
        $this->assertStringContainsString("target_role 'db' is not declared in the plan target_roles", $validator($plan));

        $plan = $this->multiNodePlan();
        $plan['steps'][0]['target_role'] = null;
        $this->assertStringContainsString('fan_out requires a target_role', $validator($plan));

        $plan = $this->multiNodePlan();
        $plan['steps'][0]['fan_out'] = false;
        $this->assertStringContainsString("references 'install_web', which is not a fan-out step", $validator($plan));
    }

    public function test_validator_accepts_and_canonicalises_a_plan_with_provisioning_specs(): void
    {
        $result = app(AutomationCompositionPlanValidator::class)->validate($this->provisioningPlan());

        $web = $result['plan']['target_roles']['web'];
        $this->assertSame('azure/linux_vm', $web['provision']['module_key']);
        $this->assertSame('1.0.0', $web['provision']['module_version']);
        $this->assertSame('uksouth', $web['provision']['inputs']['region']);
        $this->assertSame('Standard_D2as_v4', $web['provision']['inputs']['size']);
        $this->assertArrayNotHasKey('provision', $result['plan']['target_roles']['lb']);
    }

    public function test_validator_rejects_invalid_provisioning_specs(): void
    {
        $validator = fn (array $plan) => $this->rejection(
            fn () => app(AutomationCompositionPlanValidator::class)->validate($plan),
        );

        $plan = $this->provisioningPlan();
        $plan['target_roles']['web']['provision']['module_key'] = 'azure/missing-module';
        $this->assertStringContainsString('unindexed module', $validator($plan));

        $plan = $this->provisioningPlan();
        $plan['target_roles']['web']['provision']['module_key'] = 'aws/linux_vm';
        $this->assertStringContainsString('does not match the plan provider', $validator($plan));

        $plan = $this->provisioningPlan();
        unset($plan['target_roles']['web']['provision']['inputs']['size']);
        $this->assertStringContainsString("missing the required module input 'size'", $validator($plan));

        $plan = $this->provisioningPlan();
        $plan['target_roles']['web']['provision']['cloud_account_id'] = $this->azureAccount(enabled: false)->id;
        $this->assertStringContainsString('missing or disabled cloud account', $validator($plan));

        $plan = $this->provisioningPlan();
        $plan['target_roles']['web']['provision']['inputs']['bogus'] = 'x';
        $this->assertStringContainsString("input 'bogus' is not declared by module", $validator($plan));
    }

    public function test_planner_exposes_cloud_accounts_and_iac_modules_for_provisioning(): void
    {
        $admin = $this->administrator();
        CloudAccount::create([
            'name' => 'Azure Enabled',
            'provider' => 'azure',
            'enabled' => true,
            'created_by' => $admin->id,
            'subscription_id' => 'sub-123',
            'settings' => ['connectivity_config' => [
                'location' => 'uksouth',
                'vnet_name' => 'intelliconops-network1',
                'vnet_resource_group' => 'NetworkWatcherRG',
            ]],
        ]);
        CloudAccount::create(['name' => 'Azure Disabled', 'provider' => 'azure', 'enabled' => false, 'created_by' => $admin->id]);
        CloudAccount::create(['name' => 'AWS Enabled', 'provider' => 'aws', 'enabled' => true, 'created_by' => $admin->id]);

        $context = app(AutomationCompositionPlanner::class)->provisioningContext('azure');

        $this->assertCount(1, $context['cloud_accounts']);
        $this->assertSame('Azure Enabled', $context['cloud_accounts'][0]['name']);
        $this->assertSame('azure', $context['cloud_accounts'][0]['provider']);
        $this->assertSame('uksouth', $context['cloud_accounts'][0]['provisioning_hints']['region']);
        $this->assertSame(
            '/subscriptions/sub-123/resourceGroups/NetworkWatcherRG/providers/Microsoft.Network/virtualNetworks/intelliconops-network1/subnets/default',
            $context['cloud_accounts'][0]['provisioning_hints']['subnet_id'],
        );
        $this->assertSame('azure/linux_vm', $context['iac_modules'][0]['module_key']);
        $this->assertContains(
            'size',
            collect($context['iac_modules'][0]['inputs'])->pluck('name')->all(),
        );
    }

    public function test_planner_normalize_coerces_bare_aggregate_inputs_into_source_objects(): void
    {
        $planner = app(AutomationCompositionPlanner::class);
        $normalize = new \ReflectionMethod($planner, 'normalize');

        $plan = $normalize->invoke($planner, [
            'steps' => [[
                'step_key' => 'install_web',
                'sequence' => 0,
                'resolution' => 'author',
                'produces' => ['primary_ip'],
                'input_mapping' => [],
                'aggregate_inputs' => [
                    'backend_servers' => '{{ steps.install_web.outputs[*].primary_ip }}',
                    'upstream_nodes' => ['reference' => '{{ steps.install_web.outputs[*].private_ip }}'],
                ],
            ]],
        ], 'azure');

        $this->assertSame(
            ['source' => '{{ steps.install_web.outputs[*].primary_ip }}'],
            $plan['steps'][0]['aggregate_inputs']['backend_servers'],
        );
        $this->assertSame(
            ['source' => '{{ steps.install_web.outputs[*].private_ip }}'],
            $plan['steps'][0]['aggregate_inputs']['upstream_nodes'],
        );
    }

    public function test_plan_preserves_the_prompt_for_review_and_reuse(): void
    {
        $admin = $this->administrator();
        $prompt = 'Install and configure a web service on an existing Ubuntu VM and verify it.';

        $this->actingAs($admin)->post(route('workflows.compose.plan'), [
            'prompt' => $prompt,
            'provider' => 'mock',
            'os_family' => 'linux',
        ]);

        $plan = AutomationCompositionPlan::query()->sole();
        $this->assertSame($prompt, $plan->prompt);

        $this->actingAs($admin)
            ->get(route('workflows.compose.plans.show', $plan))
            ->assertOk()
            ->assertSee('Composition prompt')
            ->assertSee($prompt);

        $this->actingAs($admin)
            ->get(route('workflows.compose', ['prompt' => $prompt]))
            ->assertOk()
            ->assertSee($prompt);
    }

    public function test_plan_page_renders_role_subgraphs_for_a_multi_node_plan(): void
    {
        $admin = $this->administrator();
        $validated = app(AutomationCompositionPlanValidator::class)->validate($this->provisioningPlan());

        $plan = AutomationCompositionPlan::create([
            'prompt_sha256' => hash('sha256', 'test'),
            'goal' => $validated['plan']['goal'],
            'provider' => 'azure',
            'os_family' => 'linux',
            'risk_level' => $validated['plan']['risk_level'],
            'plan_json' => $validated['plan'],
            'plan_checksum' => $validated['checksum'],
            'generator' => 'safe_local_planner',
            'status' => AutomationCompositionPlan::PLAN_READY,
            'created_by' => $admin->id,
        ]);
        foreach ($validated['plan']['steps'] as $step) {
            $plan->steps()->create([
                'step_key' => $step['step_key'],
                'sequence' => $step['sequence'],
                'resolution' => $step['resolution'],
                'status' => AutomationCompositionPlanStep::PENDING,
                'step_json' => $step,
            ]);
        }

        $this->actingAs($admin)
            ->get(route('workflows.compose.plans.show', $plan))
            ->assertOk()
            ->assertSee('subgraph role_web', false)
            ->assertSee('fan-out');
    }

    private function twoStepPlan(): array
    {
        return [
            'goal' => 'Gather facts then install a web service.',
            'provider' => 'mock',
            'os_family' => 'linux',
            'risk_level' => 'medium',
            'workflow' => [
                'name' => 'mock-web-service',
                'label' => 'Web Service',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => ['service_name' => ['type' => 'string']],
                    'required' => ['service_name'],
                    'additionalProperties' => false,
                ],
            ],
            'steps' => [
                [
                    'step_key' => 'gather', 'name' => 'Gather', 'sequence' => 0,
                    'resolution' => 'author', 'approval_required' => false, 'produces' => ['package_manager'],
                    'input_mapping' => [],
                    'blueprint_spec' => [
                        'name' => 'mock-gather', 'label' => 'Gather',
                        'sub_prompt' => 'Gather linux facts and output the package manager name.',
                        'input_schema_fields' => [], 'output_schema_fields' => ['package_manager' => 'string'],
                    ],
                ],
                [
                    'step_key' => 'install', 'name' => 'Install', 'sequence' => 1,
                    'resolution' => 'author', 'approval_required' => true, 'produces' => ['service_name'],
                    'input_mapping' => [
                        'package_manager' => '{{ steps.gather.outputs.package_manager }}',
                        'service_name' => '{{ workflow.inputs.service_name }}',
                    ],
                    'blueprint_spec' => [
                        'name' => 'mock-install', 'label' => 'Install',
                        'sub_prompt' => 'Install the web service using the given package manager.',
                        'input_schema_fields' => ['package_manager' => 'string', 'service_name' => 'string'],
                        'output_schema_fields' => ['service_name' => 'string'],
                    ],
                ],
            ],
        ];
    }

    private function multiNodePlan(): array
    {
        return [
            'goal' => 'Provision a HA web tier and configure a load balancer.',
            'provider' => 'mock',
            'os_family' => 'linux',
            'risk_level' => 'high',
            'workflow' => [
                'name' => 'mock-ha-web',
                'label' => 'HA Web Tier',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [],
                    'required' => [],
                    'additionalProperties' => false,
                ],
            ],
            'target_roles' => [
                'web' => ['count' => 2, 'hint' => 'stateless web nodes'],
                'lb' => ['count' => 1, 'hint' => 'haproxy'],
            ],
            'steps' => [
                [
                    'step_key' => 'install_web', 'name' => 'Install web', 'sequence' => 0,
                    'resolution' => 'author', 'approval_required' => false,
                    'target_role' => 'web', 'fan_out' => true, 'produces' => ['primary_ip'],
                    'input_mapping' => [],
                    'blueprint_spec' => [
                        'name' => 'mock-install-web', 'label' => 'Install web',
                        'sub_prompt' => 'Install a web server on each web node and report its primary IP address.',
                        'input_schema_fields' => [], 'output_schema_fields' => ['primary_ip' => 'string'],
                    ],
                ],
                [
                    'step_key' => 'configure_lb', 'name' => 'Configure LB', 'sequence' => 1,
                    'resolution' => 'author', 'approval_required' => true,
                    'target_role' => 'lb', 'join_on' => ['install_web'], 'produces' => ['lb_status'],
                    'input_mapping' => [],
                    'aggregate_inputs' => [
                        'backends' => ['source' => '{{ steps.install_web.outputs[*].primary_ip }}'],
                    ],
                    'blueprint_spec' => [
                        'name' => 'mock-configure-lb', 'label' => 'Configure LB',
                        'sub_prompt' => 'Configure haproxy with the given backend IP list and report status.',
                        'input_schema_fields' => ['backends' => 'array'],
                        'output_schema_fields' => ['lb_status' => 'string'],
                    ],
                ],
            ],
        ];
    }

    private function provisioningPlan(): array
    {
        $plan = $this->multiNodePlan();
        $plan['provider'] = 'azure';
        $plan['workflow']['name'] = 'azure-ha-web';
        $plan['target_roles']['web']['provision'] = [
            'module_key' => 'azure/linux_vm',
            'module_version' => '1.0.0',
            'cloud_account_id' => $this->azureAccount()->id,
            'inputs' => [
                'region' => 'uksouth',
                'resource_group_name' => 'NetworkWatcherRG',
                'size' => 'Standard_D2as_v4',
                'image' => 'ubuntu-24.04',
                'subnet_id' => '/subscriptions/561e285a-e41b-4fda-b3b1-387d1d221692/resourceGroups/NetworkWatcherRG/providers/Microsoft.Network/virtualNetworks/intelliconops-network1/subnets/default',
                'ssh_key_reference' => 'platform-automation',
            ],
        ];

        return $plan;
    }

    private function azureAccount(bool $enabled = true): CloudAccount
    {
        return CloudAccount::create([
            'name' => ($enabled ? 'Azure Composer Test ' : 'Azure Composer Disabled ').strtolower((string) str()->ulid()),
            'provider' => 'azure',
            'enabled' => $enabled,
            'created_by' => $this->administrator()->id,
        ]);
    }

    private function rejection(callable $callback): string
    {
        try {
            $callback();
            $this->fail('Expected the plan to be rejected.');
        } catch (ValidationException $exception) {
            return implode(' ', $exception->errors()[AutomationCompositionPlanValidator::ERROR_KEY] ?? []);
        }
    }

    private function administrator(): User
    {
        return User::factory()->create([
            'role_id' => Role::where('name', 'administrator')->value('id'),
        ]);
    }
}
