<?php

namespace Tests\Feature;

use App\Models\AutomationKnowledgeSource;
use App\Models\CloudAccount;
use App\Models\RbacGroup;
use App\Models\Role;
use App\Models\User;
use App\Models\VirtualMachine;
use App\Models\VmGroup;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class DemoSnapshotCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_snapshot_is_sanitised_and_imports_idempotent_display_only_inventory(): void
    {
        $admin = User::factory()->create([
            'email' => 'admin@intelliconops.test',
            'role_id' => Role::where('name', 'administrator')->firstOrFail()->id,
        ]);
        $account = CloudAccount::create([
            'provider' => 'aws',
            'name' => 'AWS Test',
            'credentials' => ['access_token' => 'must-not-leave-development'],
            'settings' => ['connectivity_state' => ['private_key' => 'must-not-leave-development']],
            'enabled' => true,
            'created_by' => $admin->id,
        ]);
        $group = VmGroup::create([
            'name' => 'AWS Group 1',
            'slug' => 'aws-group-1',
            'owner_user_id' => $admin->id,
            'cloud_account_id' => $account->id,
            'region' => 'eu-west-2',
            'resource_group_name' => 'vpc-demo',
        ]);
        foreach ([
            ['name' => 'payments-api-01', 'private_ip' => '10.1.1.20', 'public_ip' => null, 'origin' => 'managed'],
            ['name' => 'intelliconops-wg-router', 'private_ip' => '10.1.0.10', 'public_ip' => '198.51.100.10', 'origin' => 'imported'],
        ] as $vm) {
            VirtualMachine::create([
                ...$vm,
                'vm_group_id' => $group->id,
                'cloud_account_id' => $account->id,
                'owner_user_id' => $admin->id,
                'provider' => 'aws',
                'external_id' => 'must-not-leave-development-'.$vm['name'],
                'status' => 'stopped',
                'region' => 'eu-west-2',
                'resource_group_name' => 'vpc-demo',
                'size' => 't3.micro',
                'image' => 'ubuntu-24.04',
                'os_disk_gb' => 20,
                'network' => ['subnet_id' => 'subnet-demo'],
                'metadata' => ['private_key' => 'must-not-leave-development'],
            ]);
        }
        $content = 'Use approved OpenTofu modules, saved plans, and human approval for infrastructure changes.';
        AutomationKnowledgeSource::create([
            'slug' => 'test-opentofu-standard',
            'title' => 'Test OpenTofu standard',
            'category' => 'OpenTofu standard',
            'provider' => 'aws',
            'os_family' => 'linux',
            'tags' => ['opentofu'],
            'content' => $content,
            'checksum' => hash('sha256', $content),
            'is_approved' => true,
            'created_by' => $admin->id,
            'approved_by' => $admin->id,
            'approved_at' => now(),
        ]);
        $privateGroup = RbacGroup::create([
            'name' => 'Private knowledge',
            'slug' => 'private-knowledge',
            'description' => 'Must not be promoted into a portable global snapshot.',
            'role_id' => $admin->role_id,
            'is_active' => true,
        ]);
        $overlayContent = 'RBAC overlay guidance must remain inside its explicit authorization scope.';
        AutomationKnowledgeSource::create([
            'slug' => 'private-overlay-standard',
            'title' => 'Private overlay standard',
            'category' => 'Security policy',
            'source_type' => 'security_policy',
            'owner_user_id' => $admin->id,
            'rbac_group_id' => $privateGroup->id,
            'provider' => 'aws',
            'os_family' => 'linux',
            'tags' => ['private', 'overlay'],
            'content' => $overlayContent,
            'checksum' => hash('sha256', $overlayContent),
            'is_approved' => true,
            'created_by' => $admin->id,
            'approved_by' => $admin->id,
            'approved_at' => now(),
        ]);

        $path = storage_path('framework/testing/demo-snapshot-'.str()->random(8).'.json');
        try {
            $this->artisan('demo-snapshot:export', ['--file' => $path, '--pretty' => true])->assertSuccessful();
            $json = File::get($path);
            $this->assertStringNotContainsString('must-not-leave-development', $json);
            $this->assertStringNotContainsString('credentials', $json);
            $this->assertStringNotContainsString('external_id', $json);
            $this->assertStringNotContainsString('private-overlay-standard', $json);
            $this->assertStringNotContainsString($overlayContent, $json);
            $this->assertSame('intelliconops-demo-snapshot', json_decode($json, true)['format']);

            $this->artisan('demo-snapshot:import', [
                'file' => $path,
                '--owner-email' => $admin->email,
                '--dry-run' => true,
            ])->expectsOutputToContain('No data was changed.')->assertSuccessful();
            $this->assertDatabaseMissing('cloud_accounts', ['name' => 'Demo snapshot - AWS Test']);

            for ($attempt = 0; $attempt < 2; $attempt++) {
                $this->artisan('demo-snapshot:import', [
                    'file' => $path,
                    '--owner-email' => $admin->email,
                    '--force' => true,
                ])->assertSuccessful();
            }

            $demoAccount = CloudAccount::where('name', 'Demo snapshot - AWS Test')->firstOrFail();
            $this->assertFalse($demoAccount->enabled);
            $this->assertNull($demoAccount->credentials);
            $this->assertSame(['demo_snapshot' => true, 'source' => config('app.url')], $demoAccount->settings);
            $this->assertSame(2, VirtualMachine::where('cloud_account_id', $demoAccount->id)->count());
            $this->assertDatabaseHas('virtual_machines', [
                'cloud_account_id' => $demoAccount->id,
                'name' => 'intelliconops-wg-router',
                'public_ip' => '198.51.100.10',
            ]);
            $this->assertSame(1, AutomationKnowledgeSource::where('slug', 'test-opentofu-standard')->count());
        } finally {
            File::delete($path);
        }
    }
}
