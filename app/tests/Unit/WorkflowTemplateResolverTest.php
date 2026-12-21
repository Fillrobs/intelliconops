<?php

namespace Tests\Unit;

use App\Services\WorkflowTemplateResolver;
use RuntimeException;
use Tests\TestCase;

class WorkflowTemplateResolverTest extends TestCase
{
    public function test_resolves_snapshot_inputs_and_prior_step_outputs_without_touching_ansible_jinja(): void
    {
        $resolved = app(WorkflowTemplateResolver::class)->resolve([
            'database' => '{{ inputs.db_name }}',
            'legacy' => '{{ blueprint.db_user }}',
            'changed' => '{{ steps.configure.outputs.changed }}',
            'project' => '{{ platform.cloud_account.project_id }}',
            'playbook_value' => '{{ db_name }}',
        ], [
            'inputs' => ['db_name' => 'appdb', 'db_user' => 'appuser'],
            'steps' => ['configure' => ['outputs' => ['changed' => true]]],
            'platform' => ['cloud_account' => ['project_id' => 'example-project']],
        ]);

        $this->assertSame('appdb', $resolved['database']);
        $this->assertSame('appuser', $resolved['legacy']);
        $this->assertTrue($resolved['changed']);
        $this->assertSame('example-project', $resolved['project']);
        $this->assertSame('{{ db_name }}', $resolved['playbook_value']);
    }

    public function test_missing_workflow_reference_fails_with_an_actionable_error(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage("Workflow reference 'inputs.missing'");

        app(WorkflowTemplateResolver::class)->resolve('{{ inputs.missing }}', ['inputs' => []]);
    }
}
