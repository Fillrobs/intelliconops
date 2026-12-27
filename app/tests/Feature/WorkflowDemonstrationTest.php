<?php

namespace Tests\Feature;

use App\Enums\GroupRole;
use App\Enums\JobStatus;
use App\Jobs\ManageVirtualMachine;
use App\Models\AutomationRun;
use App\Models\AutomationWorkflow;
use App\Models\Blueprint;
use App\Models\CloudAccount;
use App\Models\Role;
use App\Models\User;
use App\Models\VirtualMachine;
use App\Models\VmGroup;
use App\Services\AutomationWorkflowRunner;
use App\Services\BlueprintChangeReviewService;
use App\Services\BlueprintSourceService;
use App\Services\CloudWorker;
use App\Services\WorkflowDemonstrationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class WorkflowDemonstrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_new_demonstration_publishes_only_after_its_components_are_independently_adopted(): void
    {
        $roleId = Role::where('name', 'administrator')->value('id');
        $author = User::factory()->create(['role_id' => $roleId]);
        $reviewer = User::factory()->create(['role_id' => $roleId]);
        $demo = app(WorkflowDemonstrationService::class);
        $draft = $demo->install('mock', $author);
        $this->assertSame('draft', $draft->status);
        $this->assertNull($demo->published('mock'));
        Http::fake(function (Request $request) {
            return Http::response(['checks' => collect($request['steps'])->map(fn ($step) => ['key' => $step['key'], 'status' => 'pass', 'message' => 'Valid'])->all()]);
        });
        $reviews = app(BlueprintChangeReviewService::class);
        $sources = app(BlueprintSourceService::class);
        foreach ($draft->steps as $step) {
            $version = $step->blueprintVersion;
            $checksum = $sources->checksum($sources->fromVersion($version));
            $review = $reviews->submitAdoption($version, $author, $checksum, 'Adopt demonstration component');
            $reviews->decide($review, $reviewer, 'approved', $checksum, null);
        }
        $published = $demo->install('mock', $author);
        $this->assertSame($draft->id, $published->id);
        $this->assertTrue($published->is_published);
        $this->assertSame($draft->steps->pluck('blueprint_version_id')->all(), $published->steps->pluck('blueprint_version_id')->all());
    }

    public function test_demo_installs_idempotently_and_executes_through_the_supported_command(): void
    {
        $admin = User::factory()->create([
            'role_id' => Role::where('name', 'administrator')->value('id'),
        ]);
        $vm = $this->virtualMachine($admin);

        $installed = app(WorkflowDemonstrationService::class)->install('mock', $admin);
        $this->assertSame('draft', $installed->status);
        $this->assertTrue($installed->steps->every(fn ($step) => ! $step->blueprintVersion->isExecutionEligible()));
        $this->assertSame(
            ['Gather Facts', 'Install Apache', 'Deploy Hello World', 'Verify Website'],
            $installed->steps->pluck('name')->all(),
        );
        $gatherVersion = $installed->steps->first()->blueprintVersion;
        DB::table('blueprint_versions')->where('id', $gatherVersion->id)->update([
            'output_schema' => json_encode([
                'additionalProperties' => false,
                'required' => $gatherVersion->output_schema['required'],
                'properties' => array_reverse($gatherVersion->output_schema['properties'], true),
                'type' => 'object',
            ], JSON_THROW_ON_ERROR),
        ]);
        // Exercise the supported legacy-compatibility path for installations
        // whose demonstration components predate catalogue adoption.
        Blueprint::whereIn('id', $installed->steps->pluck('blueprintVersion.blueprint_id'))->update(['catalogue_review_required' => false]);
        $this->artisan('intelliconops:workflow-demo', [
            'action' => 'install',
            '--provider' => 'mock',
            '--user' => (string) $admin->id,
        ])->assertSuccessful();

        $workflow = AutomationWorkflow::query()
            ->with('currentVersion.steps.blueprintVersion.blueprint')
            ->where('name', 'mock-apache-hello-world-demo')
            ->sole();
        $this->assertSame('published', $workflow->status);
        $this->assertSame(4, $workflow->currentVersion->steps->count());
        $this->assertSame(4, Blueprint::where('name', 'like', 'mock-workflow-demo-%')->count());
        $this->assertSame(
            ['gather_facts', 'install_apache', 'deploy_hello_world', 'verify_website'],
            $workflow->currentVersion->steps->pluck('step_key')->all(),
        );

        Queue::fake();
        Http::fake(function (Request $request) {
            if (! str_ends_with($request->url(), '/v1/automation/execute')) {
                return Http::response(['ok' => true], 200);
            }

            return Http::response(match ($request['step']['key']) {
                'gather_linux_facts' => $this->workerResponse([
                    'operating_system' => 'Ubuntu 24.04',
                    'package_manager' => 'apt',
                ]),
                'install_apache' => $this->workerResponse([
                    'package_manager' => $request['step']['config']['variables']['package_manager'],
                    'service_name' => $request['step']['config']['variables']['service_name'],
                    'service_state' => 'running',
                ], changed: true),
                'deploy_hello_world' => $this->workerResponse([
                    'deployment_path' => '/var/www/html/index.html',
                    'expected_content' => 'Hello World confirmed',
                    'path' => '/',
                ], changed: true),
                'verify_website' => $this->workerResponse(details: [
                    'url' => 'http://192.0.2.80:80/',
                    'status' => 200,
                    'http_status' => 200,
                    'content_confirmed' => true,
                    'body_preview' => '<h1>Hello World confirmed</h1>',
                ]),
                default => throw new \RuntimeException('Unexpected demonstration step.'),
            }, 200);
        });

        $this->artisan('intelliconops:workflow-demo', [
            'action' => 'start',
            '--vm' => (string) $vm->id,
            '--user' => $admin->email,
        ])->assertSuccessful()
            ->expectsOutputToContain('Automation Run #1 started');

        $run = AutomationRun::query()->sole();
        foreach (range(0, 3) as $sequence) {
            $step = $run->stepRuns()->where('sequence', $sequence)->firstOrFail();
            $job = $step->provisioningJob()->firstOrFail();
            $this->assertSame(JobStatus::Queued, $job->status);

            (new ManageVirtualMachine($job->id))->handle(
                app(CloudWorker::class),
                app(AutomationWorkflowRunner::class),
            );
        }

        $run = $run->fresh('stepRuns.versionStep');
        $this->assertSame(AutomationRun::SUCCEEDED, $run->status);
        $this->assertSame(
            ['package_manager' => 'apt', 'service_name' => 'apache2'],
            $run->stepRuns->where('sequence', 1)->first()->resolved_inputs,
        );
        $this->assertSame(
            ['expected_content' => 'Hello World confirmed', 'path' => '/'],
            $run->stepRuns->where('sequence', 3)->first()->resolved_inputs,
        );
        $this->assertSame(
            ['url' => 'http://192.0.2.80:80/', 'http_status' => 200, 'content_confirmed' => true],
            $run->stepRuns->where('sequence', 3)->first()->outputs,
        );

        $this->artisan('intelliconops:workflow-demo', [
            'action' => 'status',
            '--run' => (string) $run->id,
        ])->assertSuccessful()
            ->expectsOutputToContain('HTTP 200')
            ->expectsOutputToContain('Hello World confirmed');
    }

    private function virtualMachine(User $admin): VirtualMachine
    {
        $account = CloudAccount::create([
            'name' => 'Demonstration simulator',
            'provider' => 'mock',
            'enabled' => true,
            'credentials' => [],
            'created_by' => $admin->id,
        ]);
        $group = VmGroup::create([
            'name' => 'Demonstration targets',
            'slug' => 'demonstration-targets',
            'owner_user_id' => $admin->id,
            'cloud_account_id' => $account->id,
            'region' => 'uksouth',
            'resource_group_name' => 'rg-demonstration',
        ]);
        $group->members()->attach($admin, ['role' => GroupRole::Owner->value]);

        return VirtualMachine::create([
            'vm_group_id' => $group->id,
            'cloud_account_id' => $account->id,
            'owner_user_id' => $admin->id,
            'name' => 'workflow-demo-01',
            'provider' => 'mock',
            'status' => 'running',
            'external_id' => 'mock/workflow-demo-01',
            'region' => 'uksouth',
            'resource_group_name' => 'rg-demonstration',
            'size' => 'sim-medium',
            'image' => 'mock:ubuntu:24.04',
            'os_disk_gb' => 32,
            'private_ip' => '192.0.2.80',
        ]);
    }

    private function workerResponse(
        array $declaredOutputs = [],
        bool $changed = false,
        array $details = [],
    ): array {
        return [
            'ok' => true,
            'changed' => $changed,
            'output' => 'Demonstration step completed.',
            'declared_outputs' => $declaredOutputs,
            'details' => $details,
        ];
    }
}
