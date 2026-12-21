<?php

namespace Tests\Feature;

use App\Enums\GroupRole;
use App\Enums\JobStatus;
use App\Jobs\ManageVirtualMachine;
use App\Jobs\ProvisionVirtualMachine;
use App\Models\CloudAccount;
use App\Models\ProvisioningJob;
use App\Models\Role;
use App\Models\User;
use App\Models\VirtualMachine;
use App\Models\VmGroup;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class IdempotencyTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private VmGroup $group;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withSession(['_token' => 'test-token']);

        $admin = User::factory()->create(['role_id' => Role::where('name', 'administrator')->value('id')]);
        $this->owner = User::factory()->create(['role_id' => Role::where('name', 'vm_owner')->value('id')]);
        $member = User::factory()->create(['role_id' => Role::where('name', 'vm_group_member')->value('id')]);

        $account = CloudAccount::create([
            'name' => 'Simulator',
            'provider' => 'mock',
            'created_by' => $admin->id,
        ]);

        $this->group = VmGroup::create([
            'name' => 'Idempotency Test Group',
            'slug' => 'idempotency-test',
            'owner_user_id' => $this->owner->id,
            'cloud_account_id' => $account->id,
            'region' => 'uksouth',
            'resource_group_name' => 'rg-idempotency',
        ]);
        $this->group->members()->sync([
            $this->owner->id => ['role' => GroupRole::Owner->value],
            $member->id => ['role' => GroupRole::Member->value],
        ]);
    }

    private function vmPayload(): array
    {
        return [
            '_token' => 'test-token',
            'vm_group_id' => $this->group->id,
            'name' => 'idem-web-01',
            'size' => 'sim-small',
            'image' => 'Canonical:ubuntu-24_04-lts:server:latest',
            'os_disk_gb' => 32,
        ];
    }

    public function test_duplicate_create_requests_return_the_same_job(): void
    {
        Queue::fake();

        // First request — creates a new job.
        $first = $this->actingAs($this->owner)->post(route('virtual-machines.store'), $this->vmPayload());
        $first->assertRedirect();
        $job = ProvisioningJob::firstOrFail();
        $this->assertNotNull($job->idempotency_key);
        $this->assertSame(JobStatus::Queued, $job->status);

        // Second identical request — returns the same job, does not create a duplicate.
        $second = $this->actingAs($this->owner)->post(route('virtual-machines.store'), $this->vmPayload());
        $second->assertRedirect(route('jobs.show', $job));

        $this->assertDatabaseCount('provisioning_jobs', 1);
        Queue::assertPushed(ProvisionVirtualMachine::class, 1);
    }

    public function test_different_vm_names_create_different_jobs(): void
    {
        Queue::fake();

        $this->actingAs($this->owner)->post(route('virtual-machines.store'), $this->vmPayload())->assertRedirect();

        $secondPayload = array_merge($this->vmPayload(), ['name' => 'idem-web-02']);
        $this->actingAs($this->owner)->post(route('virtual-machines.store'), $secondPayload)->assertRedirect();

        $this->assertDatabaseCount('provisioning_jobs', 2);
        Queue::assertPushed(ProvisionVirtualMachine::class, 2);
    }

    public function test_create_does_not_arbitrarily_reuse_a_duplicate_inventory_name(): void
    {
        Queue::fake();
        foreach (['old-instance', 'new-instance'] as $externalId) {
            VirtualMachine::create([
                'vm_group_id' => $this->group->id,
                'cloud_account_id' => $this->group->cloud_account_id,
                'owner_user_id' => $this->owner->id,
                'name' => 'idem-web-01',
                'provider' => 'mock',
                'status' => 'running',
                'external_id' => $externalId,
            ]);
        }

        $this->actingAs($this->owner)
            ->post(route('virtual-machines.store'), $this->vmPayload())
            ->assertSessionHasErrors('name');

        $this->assertDatabaseCount('virtual_machines', 2);
        $this->assertDatabaseCount('provisioning_jobs', 0);
        Queue::assertNothingPushed();
    }

    public function test_duplicate_day2_action_returns_existing_in_flight_job(): void
    {
        Queue::fake();

        $vm = VirtualMachine::create([
            'vm_group_id' => $this->group->id,
            'cloud_account_id' => $this->group->cloud_account_id,
            'owner_user_id' => $this->owner->id,
            'name' => 'day2-web-01',
            'provider' => 'mock',
            'status' => 'running',
            'region' => 'uksouth',
            'resource_group_name' => 'rg-day2',
            'external_id' => '/subscriptions/test/vm/day2-web-01',
        ]);

        // First stop action.
        $first = $this->actingAs($this->owner)->post(route('virtual-machines.actions', $vm), [
            'action' => 'stop',
        ]);
        $first->assertRedirect();
        $job = ProvisioningJob::firstWhere('action', 'stop');
        $this->assertNotNull($job);
        $this->assertNotNull($job->idempotency_key);

        // Second stop action (duplicate) should redirect to the existing job.
        $second = $this->actingAs($this->owner)->post(route('virtual-machines.actions', $vm), [
            'action' => 'stop',
        ]);
        $second->assertRedirect(route('jobs.show', $job));
        $second->assertSessionHas('info');

        $this->assertDatabaseCount('provisioning_jobs', 1);
    }

    public function test_different_day2_actions_for_same_vm_create_separate_jobs(): void
    {
        Queue::fake();

        $vm = VirtualMachine::create([
            'vm_group_id' => $this->group->id,
            'cloud_account_id' => $this->group->cloud_account_id,
            'owner_user_id' => $this->owner->id,
            'name' => 'multi-action-web-01',
            'provider' => 'mock',
            'status' => 'running',
            'region' => 'uksouth',
            'resource_group_name' => 'rg-multi',
            'external_id' => '/subscriptions/test/vm/multi-action',
        ]);

        $this->actingAs($this->owner)->post(route('virtual-machines.actions', $vm), ['action' => 'stop'])->assertRedirect();
        $this->assertDatabaseCount('provisioning_jobs', 1);

        // A different action is allowed after the first completed.
        ProvisioningJob::firstWhere('action', 'stop')->update(['status' => JobStatus::Succeeded]);

        $this->actingAs($this->owner)->post(route('virtual-machines.actions', $vm), ['action' => 'start'])->assertRedirect();
        $this->assertDatabaseCount('provisioning_jobs', 2);
    }

    public function test_idempotency_key_is_unique_and_prevents_insert_race(): void
    {
        $vm = VirtualMachine::create([
            'vm_group_id' => $this->group->id,
            'cloud_account_id' => $this->group->cloud_account_id,
            'owner_user_id' => $this->owner->id,
            'name' => 'race-web-01',
            'provider' => 'mock',
            'status' => 'requested',
            'region' => 'uksouth',
            'resource_group_name' => 'rg-race',
        ]);

        $payload = $vm->only(['name', 'region', 'resource_group_name', 'size', 'image', 'os_disk_gb', 'network', 'metadata']);

        // Create the first job.
        $job1 = ProvisioningJob::create([
            'virtual_machine_id' => $vm->id,
            'requested_by' => $this->owner->id,
            'action' => 'create',
            'status' => JobStatus::Queued,
            'request' => $payload,
            'idempotency_key' => hash('sha256', json_encode(['vm_id' => $vm->id, 'action' => 'create'])),
        ]);

        $this->assertNotNull($job1->idempotency_key);

        // Attempting to create a second job with the same idempotency_key
        // must fail at the database level.
        $this->expectException(UniqueConstraintViolationException::class);

        ProvisioningJob::create([
            'virtual_machine_id' => $vm->id,
            'requested_by' => $this->owner->id,
            'action' => 'create',
            'status' => JobStatus::Queued,
            'request' => $payload,
            'idempotency_key' => $job1->idempotency_key,
        ]);
    }

    public function test_queue_jobs_have_unique_ids(): void
    {
        $job1 = new ProvisionVirtualMachine(42);
        $job2 = new ProvisionVirtualMachine(42);
        $manageJob1 = new ManageVirtualMachine(42);
        $manageJob2 = new ManageVirtualMachine(42);

        $this->assertSame('provision:42', $job1->uniqueId());
        $this->assertSame('provision:42', $job2->uniqueId());
        $this->assertSame('manage:42', $manageJob1->uniqueId());
        $this->assertSame('manage:42', $manageJob2->uniqueId());
    }
}
