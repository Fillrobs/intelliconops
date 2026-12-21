<?php

namespace Tests\Unit;

use App\Enums\JobStatus;
use App\Models\CloudAccount;
use App\Models\ProvisioningJob;
use App\Models\User;
use App\Models\VirtualMachine;
use App\Models\VmGroup;
use App\Models\WorkflowRun;
use App\Models\WorkflowStep;
use App\Services\BlueprintOutputService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class BlueprintOutputServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_collects_provider_and_reserved_ansible_outputs_against_the_contract(): void
    {
        $run = $this->workflowRun();
        WorkflowStep::create([
            'workflow_run_id' => $run->id,
            'name' => 'Gather facts',
            'step_key' => 'gather_facts',
            'phase' => 'post_provision',
            'step_type' => 'ansible',
            'status' => 'succeeded',
            'sequence' => 1,
            'outputs' => [
                'ok' => true,
                'output' => 'raw stdout is not collected',
                'declared_outputs' => ['os_family' => 'Debian', 'package_manager' => 'apt'],
            ],
        ]);

        $outputs = app(BlueprintOutputService::class)->collect($run, ['private_ip' => '10.0.0.8'], $this->schema());

        $this->assertSame([
            'private_ip' => '10.0.0.8',
            'os_family' => 'Debian',
            'package_manager' => 'apt',
        ], $outputs);
        $this->assertArrayNotHasKey('output', $outputs);
    }

    public function test_missing_required_output_fails_the_run_contract(): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('Blueprint outputs are missing required fields: os_family, package_manager.');

        app(BlueprintOutputService::class)->collect($this->workflowRun(), ['private_ip' => '10.0.0.8'], $this->schema());
    }

    public function test_output_types_and_conflicting_producers_are_rejected(): void
    {
        $run = $this->workflowRun();
        WorkflowStep::create([
            'workflow_run_id' => $run->id,
            'name' => 'Gather facts', 'step_key' => 'gather_facts', 'phase' => 'post_provision',
            'step_type' => 'ansible', 'status' => 'succeeded', 'sequence' => 1,
            'outputs' => ['declared_outputs' => ['private_ip' => '10.0.0.9', 'os_family' => 'Debian', 'package_manager' => 'apt']],
        ]);

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage("Blueprint output 'private_ip' was produced with conflicting values");
        app(BlueprintOutputService::class)->collect($run, ['private_ip' => '10.0.0.8'], $this->schema());
    }

    public function test_nullable_output_accepts_an_explicit_null_value(): void
    {
        $schema = [
            'type' => 'object',
            'properties' => [
                'public_ip' => ['type' => 'string', 'nullable' => true],
            ],
            'required' => ['public_ip'],
            'additionalProperties' => false,
        ];

        $this->assertSame(
            ['public_ip' => null],
            app(BlueprintOutputService::class)->validate(['public_ip' => null], $schema),
        );
    }

    public function test_non_nullable_output_still_rejects_null(): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage("Output 'public_ip' must match its declared string type.");

        app(BlueprintOutputService::class)->validate(['public_ip' => null], [
            'type' => 'object',
            'properties' => ['public_ip' => ['type' => 'string']],
            'required' => [],
            'additionalProperties' => false,
        ]);
    }

    private function workflowRun(): WorkflowRun
    {
        $user = User::factory()->create();
        $account = CloudAccount::create(['name' => 'Output test', 'provider' => 'mock', 'created_by' => $user->id]);
        $group = VmGroup::create([
            'name' => 'Output test', 'slug' => 'output-test-'.str()->random(8),
            'owner_user_id' => $user->id, 'cloud_account_id' => $account->id,
            'region' => 'test', 'resource_group_name' => 'output-test',
        ]);
        $vm = VirtualMachine::create([
            'vm_group_id' => $group->id, 'cloud_account_id' => $account->id,
            'owner_user_id' => $user->id, 'name' => 'output-test-'.str()->random(8),
            'provider' => 'mock', 'status' => 'running', 'region' => 'test',
            'resource_group_name' => 'output-test', 'network' => [], 'metadata' => [],
        ]);
        $job = ProvisioningJob::create([
            'virtual_machine_id' => $vm->id, 'requested_by' => $user->id,
            'action' => 'create', 'status' => JobStatus::Running,
            'idempotency_key' => 'output-test-'.str()->random(12),
        ]);

        return WorkflowRun::create([
            'provisioning_job_id' => $job->id,
            'action' => 'create',
            'status' => 'running',
        ]);
    }

    private function schema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'private_ip' => ['type' => 'string'],
                'os_family' => ['type' => 'string'],
                'package_manager' => ['type' => 'string', 'enum' => ['apt', 'dnf']],
            ],
            'required' => ['private_ip', 'os_family', 'package_manager'],
            'additionalProperties' => false,
        ];
    }
}
