<?php

namespace Tests\Feature;

use App\Models\AutomationWorkflow;
use App\Models\AutomationWorkflowVersion;
use App\Models\Blueprint;
use App\Models\BlueprintVersion;
use App\Models\Role;
use App\Models\User;
use App\Services\AutomationWorkflowDefinitionValidator;
use App\Services\AutomationWorkflowPublicationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class AutomationWorkflowDefinitionValidatorTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_validates_and_publishes_a_canonical_backward_only_definition(): void
    {
        [$admin, $workflow, $version] = $this->draftWorkflow();

        $validated = app(AutomationWorkflowDefinitionValidator::class)->validateVersion($version);

        $this->assertSame(1, $validated['definition']['version']);
        $this->assertSame(['gather_facts', 'install_service'], array_column($validated['definition']['steps'], 'step_key'));
        $this->assertSame(
            '{{ steps.gather_facts.outputs.package_manager }}',
            $validated['definition']['steps'][1]['input_mapping']['package_manager'],
        );
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $validated['checksum']);

        $version->steps->last()->update(['input_mapping' => [
            'package_manager' => '{{ steps.gather_facts.outputs.package_manager }}',
            'service_name' => '{{ workflow.inputs.service_name }}',
        ]]);
        $this->assertSame(
            $validated['checksum'],
            app(AutomationWorkflowDefinitionValidator::class)->validateVersion($version->fresh())['checksum'],
        );

        $published = app(AutomationWorkflowPublicationService::class)->publish($version, $admin, 'Validated chain.');

        $this->assertTrue($published->is_published);
        $this->assertSame($validated['checksum'], $published->definition_checksum);
        $this->assertSame('published', $workflow->fresh()->status);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'automation_workflow.published',
            'auditable_id' => $workflow->id,
        ]);
    }

    public function test_it_rejects_missing_unknown_and_type_incompatible_input_mappings(): void
    {
        [, , $version] = $this->draftWorkflow(consumerPackageType: 'integer');
        $install = $version->steps->last();
        $install->update(['input_mapping' => [
            'package_manager' => '{{ steps.gather_facts.outputs.package_manager }}',
            'invented_input' => true,
        ]]);

        $messages = $this->validationMessages(fn () => app(AutomationWorkflowDefinitionValidator::class)->validateVersion($version->fresh()));

        $this->assertStringContainsString('maps undeclared Blueprint inputs: invented_input', $messages);
        $this->assertStringContainsString('missing required Blueprint inputs: service_name', $messages);
        $this->assertStringContainsString('expects integer, but its mapping provides string', $messages);
    }

    public function test_it_rejects_forward_unknown_and_interpolated_references(): void
    {
        [, , $version] = $this->draftWorkflow();
        $gather = $version->steps->first();
        $gather->blueprintVersion->update([
            'schema' => $this->schema([
                'future_value' => ['type' => 'string'],
                'unknown_value' => ['type' => 'string'],
                'interpolated_value' => ['type' => 'string'],
            ], ['future_value', 'unknown_value', 'interpolated_value']),
        ]);
        $gather->update(['input_mapping' => [
            'future_value' => '{{ steps.install_service.outputs.service_state }}',
            'unknown_value' => '{{ steps.not_a_step.outputs.value }}',
            'interpolated_value' => 'prefix-{{ workflow.inputs.service_name }}',
        ]]);

        $messages = $this->validationMessages(fn () => app(AutomationWorkflowDefinitionValidator::class)->validateVersion($version->fresh()));

        $this->assertStringContainsString("references a non-earlier step 'install_service'", $messages);
        $this->assertStringContainsString("references an unknown step 'not_a_step'", $messages);
        $this->assertStringContainsString('must use one exact Workflow reference, without interpolation', $messages);
    }

    public function test_it_rejects_unpublished_blueprints_sequence_gaps_and_sensitive_workflow_inputs(): void
    {
        [, , $version] = $this->draftWorkflow();
        $version->update(['input_schema' => $this->schema([
            'api_token' => ['type' => 'string'],
        ], ['api_token'])]);
        $version->steps->first()->blueprintVersion->update([
            'status' => 'draft',
            'published_at' => null,
        ]);
        $version->steps->last()->update(['sequence' => 3]);

        $messages = $this->validationMessages(fn () => app(AutomationWorkflowDefinitionValidator::class)->validateVersion($version->fresh()));

        $this->assertStringContainsString("Workflow input 'api_token' appears sensitive", $messages);
        $this->assertStringContainsString('sequences must be contiguous and start at zero', $messages);
        $this->assertStringContainsString('must reference a published Blueprint version', $messages);
    }

    public function test_it_canonicalizes_a_typed_condition_over_an_earlier_declared_output(): void
    {
        [, , $version] = $this->draftWorkflow();
        $version->steps->last()->update(['condition' => [
            'value' => ['apt', 'dnf'],
            'operator' => 'in',
            'source' => '{{ steps.gather_facts.outputs.package_manager }}',
        ]]);

        $validated = app(AutomationWorkflowDefinitionValidator::class)->validateVersion($version->fresh());
        $condition = collect($validated['definition']['steps'])->last()['condition'];

        $this->assertSame([
            'operator' => 'in',
            'source' => '{{ steps.gather_facts.outputs.package_manager }}',
            'value' => ['apt', 'dnf'],
        ], $condition);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $validated['checksum']);
    }

    public function test_it_rejects_invalid_condition_references_operators_and_types(): void
    {
        [, , $version] = $this->draftWorkflow();
        $version->steps->first()->update(['condition' => [
            'source' => '{{ steps.install_service.outputs.service_state }}',
            'operator' => 'contains',
            'value' => 'running',
        ]]);
        $version->steps->last()->update(['condition' => [
            'source' => '{{ workflow.inputs.service_name }}',
            'operator' => 'equals',
            'value' => 42,
            'executable' => 'return true',
        ]]);

        $messages = $this->validationMessages(fn () => app(AutomationWorkflowDefinitionValidator::class)->validateVersion($version->fresh()));

        $this->assertStringContainsString("condition references a non-earlier step 'install_service'", $messages);
        $this->assertStringContainsString('condition operator must be equals, not_equals, in, or not_in', $messages);
        $this->assertStringContainsString('condition contains unsupported fields: executable', $messages);
        $this->assertStringContainsString('condition source is string, but its comparison value is integer', $messages);
    }

    public function test_it_rejects_downstream_output_references_from_a_conditional_step(): void
    {
        [, , $version] = $this->draftWorkflow();
        $version->steps->first()->update(['condition' => [
            'source' => '{{ workflow.inputs.service_name }}',
            'operator' => 'equals',
            'value' => 'apache2',
        ]]);

        $messages = $this->validationMessages(fn () => app(AutomationWorkflowDefinitionValidator::class)->validateVersion($version->fresh()));

        $this->assertStringContainsString(
            "input 'package_manager' cannot reference outputs from conditional step 'gather_facts'",
            $messages,
        );
    }

    public function test_it_rejects_interpolated_and_oversized_condition_values(): void
    {
        [, , $version] = $this->draftWorkflow();
        $version->steps->last()->update(['condition' => [
            'source' => 'prefix-{{ workflow.inputs.service_name }}',
            'operator' => 'equals',
            'value' => str_repeat('x', 5000).'{{ executable }}',
        ]]);

        $messages = $this->validationMessages(fn () => app(AutomationWorkflowDefinitionValidator::class)->validateVersion($version->fresh()));

        $this->assertStringContainsString('condition source must be one exact Workflow reference, without interpolation', $messages);
        $this->assertStringContainsString('condition comparison must be a literal JSON value', $messages);
        $this->assertStringContainsString('condition comparison cannot exceed 4 KiB', $messages);
    }

    public function test_an_invalid_draft_cannot_bypass_validation_by_changing_its_status_directly(): void
    {
        [, , $version] = $this->draftWorkflow();
        $version->steps->last()->update(['input_mapping' => ['invented_input' => true]]);

        try {
            $version->update([
                'status' => AutomationWorkflowVersion::PUBLISHED,
                'published_at' => now(),
            ]);
            $this->fail('Invalid Workflow publication should have been rejected.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString(
                'maps undeclared Blueprint inputs: invented_input',
                implode(' ', $exception->errors()['automation_workflow_definition']),
            );
        }

        $this->assertSame(AutomationWorkflowVersion::DRAFT, $version->fresh()->status);
    }

    public function test_it_canonicalizes_bounded_retry_and_timeout_policy(): void
    {
        [, , $version] = $this->draftWorkflow();
        $version->steps->first()->update([
            'retry_policy' => ['backoff_seconds' => 45, 'max_attempts' => 3],
            'timeout_seconds' => 900,
        ]);

        $step = app(AutomationWorkflowDefinitionValidator::class)
            ->validateVersion($version->fresh())['definition']['steps'][0];

        $this->assertSame(['backoff_seconds' => 45, 'max_attempts' => 3], $step['retry_policy']);
        $this->assertSame(900, $step['timeout_seconds']);
    }

    public function test_it_rejects_unbounded_or_executable_recovery_policy(): void
    {
        [, , $version] = $this->draftWorkflow();
        $version->steps->first()->update([
            'retry_policy' => [
                'max_attempts' => 99,
                'backoff_seconds' => -1,
                'callback' => 'run arbitrary code',
            ],
            'timeout_seconds' => 10,
        ]);

        $messages = $this->validationMessages(
            fn () => app(AutomationWorkflowDefinitionValidator::class)->validateVersion($version->fresh()),
        );

        $this->assertStringContainsString('retry_policy contains unsupported fields: callback', $messages);
        $this->assertStringContainsString('max_attempts must be an integer between 1 and 5', $messages);
        $this->assertStringContainsString('backoff_seconds must be an integer between 0 and 3600', $messages);
        $this->assertStringContainsString('timeout_seconds must be an integer between 30 and 86400', $messages);
    }

    public function test_it_canonicalizes_a_target_role_binding_and_derives_the_role_execution_target(): void
    {
        [, , $version] = $this->draftWorkflow();
        $version->steps->last()->update(['target_role' => 'db']);

        $validated = app(AutomationWorkflowDefinitionValidator::class)->validateVersion($version->fresh());
        $steps = $validated['definition']['steps'];

        $this->assertArrayNotHasKey('target_role', $steps[0]);
        $this->assertSame('selected_vm', $steps[0]['execution_target']);
        $this->assertSame('db', $steps[1]['target_role']);
        $this->assertSame('db', $steps[1]['execution_target']);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $validated['checksum']);
    }

    public function test_it_canonicalizes_a_fan_out_step_over_a_role(): void
    {
        [, , $version] = $this->draftWorkflow();
        $version->steps->last()->update([
            'target_role' => 'web',
            'fan_out' => true,
        ]);

        $validated = app(AutomationWorkflowDefinitionValidator::class)->validateVersion($version->fresh());
        $step = $validated['definition']['steps'][1];

        $this->assertSame('web', $step['target_role']);
        $this->assertSame('web', $step['execution_target']);
        $this->assertTrue($step['fan_out']);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $validated['checksum']);
    }

    public function test_it_rejects_fan_out_without_a_target_role(): void
    {
        [, , $version] = $this->draftWorkflow();
        $version->steps->last()->update(['fan_out' => true]);

        $messages = $this->validationMessages(
            fn () => app(AutomationWorkflowDefinitionValidator::class)->validateVersion($version->fresh()),
        );

        $this->assertStringContainsString('fan_out requires a target_role', $messages);
    }

    public function test_it_canonicalizes_a_fan_in_aggregate_over_an_earlier_fan_out_step(): void
    {
        [, , $version] = $this->draftWorkflow();
        $version->steps->first()->update(['fan_out' => true, 'target_role' => 'web']);
        $consumer = $version->steps->last();
        $consumer->blueprintVersion->update(['schema' => $this->schema([
            'service_name' => ['type' => 'string'],
            'backends' => ['type' => 'array'],
        ], ['service_name', 'backends'])]);
        $consumer->update([
            'input_mapping' => ['service_name' => '{{ workflow.inputs.service_name }}'],
            'aggregate_inputs' => [
                'backends' => ['source' => '{{ steps.gather_facts.outputs[*].package_manager }}'],
            ],
        ]);

        $validated = app(AutomationWorkflowDefinitionValidator::class)->validateVersion($version->fresh());
        $step = $validated['definition']['steps'][1];

        $this->assertSame([
            'backends' => ['source' => '{{ steps.gather_facts.outputs[*].package_manager }}'],
        ], $step['aggregate_inputs']);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $validated['checksum']);
    }

    public function test_it_rejects_aggregate_inputs_with_invalid_shape_and_sources(): void
    {
        [, , $version] = $this->draftWorkflow();
        $consumer = $version->steps->last();
        $consumer->blueprintVersion->update(['schema' => $this->schema([
            'service_name' => ['type' => 'string'],
            'package_manager' => ['type' => 'string'],
            'backends' => ['type' => 'array'],
        ], ['service_name', 'package_manager', 'backends'])]);

        $consumer->update(['aggregate_inputs' => [
            'backends' => '{{ steps.gather_facts.outputs[*].package_manager }}',
            'unknown' => ['source' => '{{ steps.gather_facts.outputs[*].package_manager }}'],
        ]]);

        $messages = $this->validationMessages(
            fn () => app(AutomationWorkflowDefinitionValidator::class)->validateVersion($version->fresh()),
        );

        $this->assertStringContainsString("aggregate_inputs 'backends' must be an object with a 'source' key", $messages);
        $this->assertStringContainsString("aggregate_inputs maps undeclared Blueprint input 'unknown'", $messages);
    }

    public function test_it_rejects_aggregate_inputs_targeting_a_non_fan_out_step_or_non_array_input(): void
    {
        [, , $version] = $this->draftWorkflow();
        $consumer = $version->steps->last();
        $consumer->blueprintVersion->update(['schema' => $this->schema([
            'service_name' => ['type' => 'string'],
            'package_manager' => ['type' => 'string'],
            'backends' => ['type' => 'array'],
        ], ['service_name', 'package_manager', 'backends'])]);

        $consumer->update(['aggregate_inputs' => [
            'backends' => ['source' => '{{ steps.gather_facts.outputs[*].package_manager }}'],
            'package_manager' => ['source' => '{{ steps.gather_facts.outputs[*].package_manager }}'],
        ]]);

        $messages = $this->validationMessages(
            fn () => app(AutomationWorkflowDefinitionValidator::class)->validateVersion($version->fresh()),
        );

        $this->assertStringContainsString("references 'gather_facts', which is not a fan-out step", $messages);
        $this->assertStringContainsString("aggregate_inputs target 'package_manager' must be an array input, not string", $messages);
    }

    public function test_it_canonicalizes_a_join_on_declaration_over_an_earlier_fan_out_step(): void
    {
        [, , $version] = $this->draftWorkflow();
        $version->steps->first()->update(['fan_out' => true, 'target_role' => 'web']);
        $consumer = $version->steps->last();
        $consumer->blueprintVersion->update(['schema' => $this->schema([
            'service_name' => ['type' => 'string'],
        ], ['service_name'])]);
        $consumer->update([
            'input_mapping' => ['service_name' => '{{ workflow.inputs.service_name }}'],
            'join_on' => ['gather_facts'],
        ]);

        $validated = app(AutomationWorkflowDefinitionValidator::class)->validateVersion($version->fresh());
        $step = $validated['definition']['steps'][1];

        $this->assertSame(['gather_facts'], $step['join_on']);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $validated['checksum']);
    }

    public function test_it_rejects_join_on_references_to_non_fan_out_unknown_or_duplicate_steps(): void
    {
        [, , $version] = $this->draftWorkflow();
        $version->steps->last()->update(['join_on' => ['gather_facts', 'missing_step', 'gather_facts']]);

        $messages = $this->validationMessages(
            fn () => app(AutomationWorkflowDefinitionValidator::class)->validateVersion($version->fresh()),
        );

        $this->assertStringContainsString("references 'gather_facts', which is not a fan-out step", $messages);
        $this->assertStringContainsString("references an unknown step 'missing_step'", $messages);
        $this->assertStringContainsString("references 'gather_facts' more than once", $messages);
    }

    public function test_it_rejects_downstream_references_to_fan_out_outputs(): void
    {
        [, , $version] = $this->draftWorkflow();
        $version->steps->first()->update(['fan_out' => true, 'target_role' => 'web']);
        $version->steps->last()->update([
            'input_mapping' => [
                'service_name' => '{{ workflow.inputs.service_name }}',
                'package_manager' => '{{ steps.gather_facts.outputs.package_manager }}',
            ],
        ]);

        $messages = $this->validationMessages(
            fn () => app(AutomationWorkflowDefinitionValidator::class)->validateVersion($version->fresh()),
        );

        $this->assertStringContainsString(
            "cannot reference outputs from fan-out step 'gather_facts' until fan-in aggregation is available",
            $messages,
        );
    }

    public function test_it_rejects_invalid_target_roles_and_mismatched_execution_targets(): void
    {
        [, , $version] = $this->draftWorkflow();
        $version->steps->first()->update([
            'target_role' => 'DB',
            'execution_target' => 'selected_vm',
        ]);
        $version->steps->last()->update([
            'target_role' => 'web',
            'execution_target' => 'db',
        ]);

        $messages = $this->validationMessages(
            fn () => app(AutomationWorkflowDefinitionValidator::class)->validateVersion($version->fresh()),
        );

        $this->assertStringContainsString('target_role must be a 1-64 character lowercase role name', $messages);
        $this->assertStringContainsString("execution_target must be 'web' when it binds to target_role 'web'", $messages);
    }

    /** @return array{User, AutomationWorkflow, AutomationWorkflowVersion} */
    private function draftWorkflow(string $consumerPackageType = 'string'): array
    {
        $admin = User::factory()->create([
            'role_id' => Role::where('name', 'administrator')->value('id'),
        ]);
        $gather = $this->blueprintVersion(
            'validator-gather-facts',
            $this->schema([]),
            $this->schema(['package_manager' => ['type' => 'string']], ['package_manager']),
            $admin,
        );
        $install = $this->blueprintVersion(
            'validator-install-service',
            $this->schema([
                'service_name' => ['type' => 'string'],
                'package_manager' => ['type' => $consumerPackageType],
            ], ['service_name', 'package_manager']),
            $this->schema(['service_state' => ['type' => 'string']], ['service_state']),
            $admin,
        );
        $workflow = AutomationWorkflow::create([
            'name' => 'validator-workflow-'.strtolower((string) str()->ulid()),
            'label' => 'Validator workflow',
            'version' => 1,
            'status' => 'draft',
            'created_by' => $admin->id,
            'updated_by' => $admin->id,
        ]);
        $version = $workflow->versions()->create([
            'version' => 1,
            'status' => AutomationWorkflowVersion::DRAFT,
            'input_schema' => $this->schema([
                'service_name' => ['type' => 'string'],
            ], ['service_name']),
            'definition_checksum' => str_repeat('0', 64),
            'created_by' => $admin->id,
        ]);
        $version->steps()->createMany([
            [
                'blueprint_version_id' => $gather->id,
                'step_key' => 'gather_facts',
                'name' => 'Gather facts',
                'sequence' => 0,
                'input_mapping' => [],
            ],
            [
                'blueprint_version_id' => $install->id,
                'step_key' => 'install_service',
                'name' => 'Install service',
                'sequence' => 1,
                'input_mapping' => [
                    'service_name' => '{{ workflow.inputs.service_name }}',
                    'package_manager' => '{{ steps.gather_facts.outputs.package_manager }}',
                ],
            ],
        ]);

        return [$admin, $workflow, $version->fresh(['steps.blueprintVersion'])];
    }

    private function blueprintVersion(
        string $name,
        array $inputSchema,
        array $outputSchema,
        User $user,
    ): BlueprintVersion {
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
            'label' => str($name)->headline(),
            'category' => 'Workflow Components',
            'version' => '1.0.0',
            'status' => 'published',
            'provider' => 'mock',
            'schema' => $inputSchema,
            'output_schema' => $outputSchema,
            'workflow_definition' => $workflow,
        ]);

        return $blueprint->versions()->create([
            'version' => '1.0.0',
            'status' => 'published',
            'schema' => $inputSchema,
            'output_schema' => $outputSchema,
            'workflow_definition' => $workflow,
            'workflow_checksum' => hash('sha256', json_encode($workflow, JSON_UNESCAPED_SLASHES)),
            'created_by' => $user->id,
            'published_at' => now(),
        ]);
    }

    private function schema(array $properties, array $required = []): array
    {
        return [
            'type' => 'object',
            'properties' => $properties,
            'required' => $required,
            'additionalProperties' => false,
        ];
    }

    private function validationMessages(callable $callback): string
    {
        try {
            $callback();
            $this->fail('Workflow definition should have failed validation.');
        } catch (ValidationException $exception) {
            return implode(' ', $exception->errors()['automation_workflow_definition']);
        }
    }
}
