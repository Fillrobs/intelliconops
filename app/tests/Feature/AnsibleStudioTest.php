<?php

namespace Tests\Feature;

use App\Enums\GroupRole;
use App\Jobs\ExecuteAnsibleStudioOperation;
use App\Models\AiDay2Artifact;
use App\Models\AiDay2Operation;
use App\Models\Blueprint;
use App\Models\CloudAccount;
use App\Models\Role;
use App\Models\User;
use App\Models\VirtualMachine;
use App\Models\VmGroup;
use App\Services\AiDay2Service;
use App\Services\BlueprintSourceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class AnsibleStudioTest extends TestCase
{
    use RefreshDatabase;

    private User $administrator;

    private VirtualMachine $vm;

    protected function setUp(): void
    {
        parent::setUp();
        $this->administrator = User::factory()->create([
            'role_id' => Role::where('name', 'administrator')->value('id'),
        ]);
        $account = CloudAccount::create([
            'name' => 'Studio simulator',
            'provider' => 'mock',
            'enabled' => true,
            'created_by' => $this->administrator->id,
        ]);
        $group = VmGroup::create([
            'name' => 'Studio group',
            'slug' => 'studio-group',
            'owner_user_id' => $this->administrator->id,
            'cloud_account_id' => $account->id,
            'region' => 'uksouth',
            'resource_group_name' => 'studio-rg',
        ]);
        $group->members()->attach($this->administrator->id, ['role' => GroupRole::Owner->value]);
        $this->vm = VirtualMachine::create([
            'vm_group_id' => $group->id,
            'cloud_account_id' => $account->id,
            'owner_user_id' => $this->administrator->id,
            'name' => 'studio-vm',
            'provider' => 'mock',
            'status' => 'stopped',
            'region' => 'uksouth',
            'resource_group_name' => 'studio-rg',
            'private_ip' => '10.20.0.8',
        ]);
    }

    public function test_studio_is_available_while_vm_execution_is_unavailable(): void
    {
        $this->actingAs($this->administrator)
            ->get(route('virtual-machines.ansible-studio', $this->vm))
            ->assertOk()
            ->assertSee('Ansible Studio')
            ->assertSee('Generate Plan &amp; Ansible', false)
            ->assertSee('Save Plan &amp; Ansible as new revision', false)
            ->assertSee('Authoring remains available.')
            ->assertSee('currently stopped');
    }

    public function test_vm_page_exposes_paginated_operation_and_job_history_tables(): void
    {
        $this->actingAs($this->administrator)
            ->get(route('virtual-machines.show', $this->vm))
            ->assertOk()
            ->assertSee('id="ai-day2-history-table"', false)
            ->assertSee('id="vm-job-history-table"', false)
            ->assertSee('dataTables.bootstrap5.min.css', false)
            ->assertSee('cdn.jsdelivr.net/npm/datatables.net@2.3.8', false)
            ->assertSee('id="ai-day2-toggle-details"', false)
            ->assertSee('Show details')
            ->assertDontSee('View evidence')
            ->assertDontSee('View Ansible')
            ->assertSee("new DataTable('#vm-job-history-table'", false);
    }

    public function test_ai_preview_populates_editable_content_without_creating_a_revision(): void
    {
        config([
            'services.deepseek.api_key' => 'test-key',
            'services.deepseek.model' => 'test-model',
            'services.deepseek.url' => 'https://api.deepseek.test',
        ]);
        Http::fake([
            '*' => Http::response([
                'choices' => [[
                    'message' => [
                        'content' => json_encode(['day2_plan' => [
                            'summary' => 'Publish a revised page',
                            'risk_level' => 'low',
                            'operations' => [[
                                'engine' => 'ansible',
                                'description' => 'Write revised page',
                                'action' => 'create_file',
                                'spec' => [
                                    'path' => '/var/www/html/index.html',
                                    'content' => '<h1>tweaked title</h1>',
                                    'owner' => 'root',
                                    'group' => 'root',
                                    'mode' => '0644',
                                ],
                            ]],
                            'verification' => [],
                        ]]),
                    ],
                ]],
            ]),
        ]);

        $this->actingAs($this->administrator)
            ->postJson(route('virtual-machines.ansible-studio.preview', $this->vm), [
                'prompt' => 'Publish the tweaked title',
            ])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('draft.summary', 'Publish a revised page')
            ->assertJsonPath('draft.plan_json.operations.0.spec.content', '<h1>tweaked title</h1>')
            ->assertJsonPath('draft.prompt', 'Publish the tweaked title');

        $this->assertDatabaseCount('ai_day2_operations', 0);
    }

    public function test_ai_preview_generates_a_controlled_vm_stats_playbook(): void
    {
        config([
            'services.deepseek.api_key' => 'test-key',
            'services.deepseek.model' => 'test-model',
            'services.deepseek.url' => 'https://api.deepseek.test',
        ]);
        Http::fake([
            '*' => Http::response([
                'choices' => [[
                    'message' => [
                        'content' => json_encode(['day2_plan' => [
                            'summary' => 'Collect VM details into JSON',
                            'risk_level' => 'low',
                            'operations' => [[
                                'engine' => 'ansible',
                                'description' => 'Write VM facts to JSON',
                                'action' => 'collect_vm_stats',
                                'spec' => ['filename' => 'vm_stats.json'],
                            ]],
                            'verification' => [[
                                'type' => 'artifact',
                                'description' => 'Confirm the private JSON artifact exists',
                                'spec' => ['filename' => 'vm_stats.json'],
                            ]],
                        ]]),
                    ],
                ]],
            ]),
        ]);

        $response = $this->actingAs($this->administrator)
            ->postJson(route('virtual-machines.ansible-studio.preview', $this->vm), [
                'prompt' => 'Extract all VM details, IP address, vCPU and RAM into vm_stats.json',
            ])
            ->assertOk()
            ->assertJsonPath('draft.plan_json.operations.0.action', 'collect_vm_stats')
            ->assertJsonPath('draft.plan_json.operations.0.spec.filename', 'vm_stats.json')
            ->assertJsonPath('draft.plan_json.verification.0.type', 'artifact');

        $playbook = $response->json('draft.generated_ansible');
        $this->assertStringContainsString('ansible.builtin.setup:', $playbook);
        $this->assertStringContainsString('no_log: true', $playbook);
        $this->assertStringNotContainsString('ansible.builtin.copy:', $playbook);
        $this->assertStringNotContainsString('/tmp/vm_stats.json', $playbook);
    }

    public function test_vm_facts_are_stored_as_a_private_authorized_operation_artifact(): void
    {
        Storage::fake('ai_day2_artifacts');
        $this->vm->update(['status' => 'running']);
        $plan = [
            'summary' => 'Collect VM facts',
            'mode' => 'diagnostic',
            'operations' => [[
                'engine' => 'ansible', 'action' => 'collect_vm_stats',
                'description' => 'Collect VM facts', 'spec' => ['filename' => 'vm_stats.json'],
            ]],
            'verification' => [[
                'type' => 'artifact', 'description' => 'Verify private artifact',
                'spec' => ['filename' => 'vm_stats.json', 'kind' => 'vm_facts'],
            ]],
        ];
        $operation = $this->operation([
            'status' => 'approved', 'validation_status' => 'passed', 'plan_json' => $plan,
            'generated_ansible' => "---\n- hosts: all\n  tasks:\n    - name: facts\n      ansible.builtin.setup:\n        gather_subset: [min, hardware, network, virtual]\n",
        ]);
        Http::fake(['*/v1/automation/execute' => Http::response([
            'ok' => true, 'changed' => false, 'output' => 'VM facts collected.',
            'details' => ['artifacts' => [$this->workerVmFactsArtifact()]],
        ])]);

        $result = app(AiDay2Service::class)->execute($operation);

        $this->assertSame('completed', $result->status);
        $this->assertTrue($result->verification_result[0]['passed']);
        $artifact = AiDay2Artifact::sole();
        $this->assertStringStartsWith("users/{$this->administrator->id}/operations/{$operation->id}/", $artifact->storage_key);
        $this->assertStringNotContainsString('vm_stats.json', $artifact->storage_key);
        Storage::disk('ai_day2_artifacts')->assertExists($artifact->storage_key);

        $this->actingAs($this->administrator)
            ->getJson(route('ai-day2.artifacts.show', $artifact))
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('content.schema', 'vm_facts/v1')
            ->assertJsonPath('content.facts.vcpus', 2);

        $this->actingAs($this->administrator)
            ->get(route('ai-day2.artifacts.download', $artifact))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/json; charset=UTF-8')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('Cache-Control', 'no-store, private');

        $outsider = User::factory()->create(['role_id' => Role::where('name', 'viewer')->value('id')]);
        $this->actingAs($outsider)->getJson(route('ai-day2.artifacts.show', $artifact))->assertForbidden();
    }

    public function test_manual_saves_create_checksumed_revisions_without_overwriting_source(): void
    {
        $first = $this->actingAs($this->administrator)->post(
            route('virtual-machines.ansible-studio.revisions.store', $this->vm),
            $this->revisionPayload()
        );
        $first->assertRedirect();
        $revisionOne = AiDay2Operation::sole();
        $this->assertSame(1, $revisionOne->revision);
        $this->assertSame($revisionOne->id, $revisionOne->series_id);
        $this->assertSame('draft', $revisionOne->status);
        $this->assertNotNull($revisionOne->content_checksum);

        $payload = $this->revisionPayload();
        $payload['source_operation_id'] = $revisionOne->id;
        $payload['generated_ansible'] = str_replace('debug:', 'ansible.builtin.debug:', $payload['generated_ansible']);
        $this->actingAs($this->administrator)
            ->post(route('virtual-machines.ansible-studio.revisions.store', $this->vm), $payload)
            ->assertRedirect();

        $revisionTwo = AiDay2Operation::latest()->firstOrFail();
        $this->assertSame(2, $revisionTwo->revision);
        $this->assertSame($revisionOne->series_id, $revisionTwo->series_id);
        $this->assertNotSame($revisionOne->content_checksum, $revisionTwo->content_checksum);
        $this->assertDatabaseHas('ai_day2_operations', ['id' => $revisionOne->id]);
    }

    public function test_changing_only_the_plan_regenerates_ansible_for_the_new_revision(): void
    {
        $source = $this->operation();
        $payload = $this->revisionPayload();
        $payload['source_operation_id'] = $source->id;
        $payload['plan_json'] = json_encode([
            'operations' => [[
                'engine' => 'ansible',
                'description' => 'Write revised page',
                'action' => 'create_file',
                'spec' => [
                    'path' => '/var/www/html/index.html',
                    'content' => '<h1>tweaked title</h1>',
                    'owner' => 'root',
                    'group' => 'root',
                    'mode' => '0644',
                ],
            ]],
            'verification' => [],
        ]);

        $this->actingAs($this->administrator)
            ->post(route('virtual-machines.ansible-studio.revisions.store', $this->vm), $payload)
            ->assertRedirect()
            ->assertSessionHas('success', fn (string $message) => str_contains($message, 'Ansible code was regenerated'));

        $revision = AiDay2Operation::latest()->firstOrFail();
        $this->assertStringContainsString('<h1>tweaked title</h1>', $revision->generated_ansible);
        $this->assertStringNotContainsString('msg: ready', $revision->generated_ansible);
    }

    public function test_operator_can_force_ansible_regeneration_from_an_existing_plan(): void
    {
        $source = $this->operation();
        $payload = $this->revisionPayload();
        $payload['source_operation_id'] = $source->id;
        $payload['regenerate_ansible'] = '1';

        $this->actingAs($this->administrator)
            ->post(route('virtual-machines.ansible-studio.revisions.store', $this->vm), $payload)
            ->assertRedirect();

        $revision = AiDay2Operation::latest()->firstOrFail();
        $this->assertStringContainsString('argv: ["uptime"]', $revision->generated_ansible);
        $this->assertStringNotContainsString('msg: ready', $revision->generated_ansible);
    }

    public function test_validation_passes_through_worker_before_approval(): void
    {
        Http::fake([
            '*/v1/automation/validate' => Http::response([
                'ok' => true,
                'checks' => [[
                    'key' => 'ansible_studio',
                    'status' => 'pass',
                    'message' => 'Ansible playbook syntax is valid.',
                ]],
            ]),
        ]);
        $operation = $this->operation();

        $this->actingAs($this->administrator)
            ->post(route('ai-day2.validate', $operation))
            ->assertRedirect();

        $this->assertSame('passed', $operation->fresh()->validation_status);
        $this->assertSame('generated', $operation->fresh()->status);
    }

    public function test_execution_is_rejected_server_side_when_vm_is_stopped(): void
    {
        $operation = $this->operation([
            'status' => 'approved',
            'validation_status' => 'passed',
        ]);

        $this->actingAs($this->administrator)
            ->postJson(route('ai-day2.execute', $operation))
            ->assertUnprocessable()
            ->assertJsonPath('ok', false)
            ->assertJsonFragment(['error' => 'Execution is disabled because the VM is currently stopped. Start it and refresh its state before executing Ansible.']);
    }

    public function test_execution_is_queued_and_returns_immediate_progress_state(): void
    {
        Queue::fake();
        $this->vm->update(['status' => 'running']);
        $operation = $this->operation([
            'status' => 'approved',
            'validation_status' => 'passed',
        ]);

        $this->actingAs($this->administrator)
            ->postJson(route('ai-day2.execute', $operation))
            ->assertAccepted()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('operation.status', 'queued')
            ->assertJsonPath('operation.progress.phase', 'queued')
            ->assertJsonPath('operation.progress.percent', 10);

        Queue::assertPushed(ExecuteAnsibleStudioOperation::class, fn ($job) => $job->operationId === $operation->id);
    }

    public function test_operation_polling_returns_completed_progress_and_worker_output(): void
    {
        $operation = $this->operation([
            'status' => 'completed',
            'execution_log' => "PLAY RECAP\nstudio-vm : ok=1 changed=1 failed=0",
            'completed_at' => now(),
        ]);

        $this->actingAs($this->administrator)
            ->getJson(route('ai-day2.show', $operation))
            ->assertOk()
            ->assertJsonPath('status', 'completed')
            ->assertJsonPath('progress.phase', 'completed')
            ->assertJsonPath('progress.percent', 100)
            ->assertJsonPath('progress.message', 'Execution and verification completed.')
            ->assertJsonPath('progress.steps.0.state', 'completed')
            ->assertJsonPath('execution_log', "PLAY RECAP\nstudio-vm : ok=1 changed=1 failed=0");
    }

    public function test_failed_verification_marks_execution_as_failed(): void
    {
        $this->vm->update(['status' => 'running']);
        $plan = $this->operation()->plan_json;
        $plan['verification'] = [[
            'type' => 'http',
            'description' => 'Check revised title',
            'spec' => [
                'host' => '10.20.0.8',
                'port' => 80,
                'path' => '/',
                'expected_status' => 200,
                'expected_content' => 'tweaked title',
            ],
        ]];
        $operation = $this->operation([
            'status' => 'approved',
            'validation_status' => 'passed',
            'plan_json' => $plan,
        ]);
        Http::fake(fn ($request) => isset($request['step']['config']['expected_content'])
            ? Http::response(['detail' => ['message' => 'Health check response did not contain the expected content.']], 422)
            : Http::response(['ok' => true, 'changed' => false, 'output' => 'PLAY RECAP: failed=0']));

        $result = app(AiDay2Service::class)->execute($operation);

        $this->assertSame('failed', $result->status);
        $this->assertSame('One or more verification checks failed.', $result->error_message);
        $this->assertFalse($result->verification_result[0]['passed']);
        Http::assertSent(fn ($request) => ($request['host'] ?? null) === '10.20.0.8'
            && ($request['step']['config']['expected_content'] ?? null) === 'tweaked title');

        $this->actingAs($this->administrator)
            ->getJson(route('ai-day2.show', $result))
            ->assertJsonPath('progress.steps.0.state', 'completed')
            ->assertJsonPath('progress.steps.1.state', 'failed')
            ->assertJsonPath('progress.message', 'Ansible completed, but one or more verification checks failed.');
    }

    public function test_service_verification_runs_an_ansible_service_state_check(): void
    {
        $this->vm->update(['status' => 'running']);
        $plan = $this->operation()->plan_json;
        $plan['verification'] = [[
            'type' => 'service',
            'description' => 'Check Apache',
            'spec' => ['name' => 'apache2', 'expected' => 'running'],
        ]];
        $operation = $this->operation([
            'status' => 'approved',
            'validation_status' => 'passed',
            'plan_json' => $plan,
        ]);
        Http::fake(['*' => Http::response(['ok' => true, 'changed' => false, 'output' => 'ok'])]);

        $result = app(AiDay2Service::class)->execute($operation);

        $this->assertSame('completed', $result->status);
        $this->assertTrue($result->verification_result[0]['passed']);
        Http::assertSent(fn ($request) => str_starts_with($request['step']['key'] ?? '', 'verify_svc_')
            && ($request['step']['type'] ?? null) === 'ansible'
            && str_contains($request['step']['config']['playbook'] ?? '', '["systemctl", "is-active", "apache2"]')
            && str_contains($request['step']['config']['playbook'] ?? '', "service_state.stdout != 'active'"));
    }

    public function test_authenticated_web_preview_proxies_private_vm_html_in_a_sandbox(): void
    {
        $this->vm->update(['status' => 'running']);
        Http::fake([
            'http://10.20.0.8/*' => Http::response(
                '<html><head><title>Private VM</title></head><body><img src="/logo.png"></body></html>',
                200,
                ['Content-Type' => 'text/html; charset=UTF-8'],
            ),
        ]);

        $this->actingAs($this->administrator)
            ->get(route('virtual-machines.web-preview', $this->vm))
            ->assertOk()
            ->assertHeader('Content-Security-Policy')
            ->assertSee('<title>Private VM</title>', false)
            ->assertSee(route('virtual-machines.web-preview', $this->vm).'/logo.png', false);

        Http::assertSent(fn ($request) => $request->url() === 'http://10.20.0.8/');
    }

    public function test_high_risk_operation_requires_a_different_administrator(): void
    {
        $operation = $this->operation([
            'status' => 'generated',
            'validation_status' => 'passed',
            'risk_level' => 'high',
        ]);

        $this->actingAs($this->administrator)
            ->postJson(route('ai-day2.approve', $operation))
            ->assertUnprocessable()
            ->assertJsonFragment(['error' => 'High-risk operations require approval by a different administrator.']);

        $secondAdministrator = User::factory()->create([
            'role_id' => Role::where('name', 'administrator')->value('id'),
        ]);
        $this->actingAs($secondAdministrator)
            ->postJson(route('ai-day2.approve', $operation))
            ->assertOk()
            ->assertJsonPath('operation.status', 'approved');
    }

    public function test_completed_operation_can_create_a_separately_validated_rollback(): void
    {
        Http::fake(['*/v1/automation/validate' => Http::response([
            'ok' => true,
            'checks' => [['key' => 'ansible_studio', 'status' => 'pass', 'message' => 'Valid.']],
        ])]);
        $rollbackPlan = [
            'summary' => 'Rollback package',
            'risk_level' => 'medium',
            'operations' => [[
                'engine' => 'ansible', 'description' => 'Remove package', 'action' => 'remove_package',
                'spec' => ['name' => 'apache2', 'state' => 'absent'],
            ]],
            'verification' => [],
        ];
        $operation = $this->operation([
            'status' => 'completed',
            'rollback_plan_json' => $rollbackPlan,
            'generated_rollback' => "---\n- hosts: all\n  tasks:\n    - name: Remove package\n      ansible.builtin.apt:\n        name: apache2\n        state: absent\n",
        ]);

        $this->actingAs($this->administrator)
            ->postJson(route('ai-day2.rollback', $operation))
            ->assertCreated()
            ->assertJsonPath('operation.status', 'generated')
            ->assertJsonPath('operation.parent_operation_id', $operation->id)
            ->assertJsonPath('operation.requires_approval', true);
    }

    public function test_successful_operation_can_be_saved_as_a_blueprint_draft(): void
    {
        $operation = $this->operation([
            'status' => 'completed',
            'operation_mode' => 'diagnostic',
            'original_prompt' => 'Collect VM facts into vm_stats.json',
            'plan_json' => [
                'summary' => 'Collect VM facts',
                'operations' => [[
                    'engine' => 'ansible', 'description' => 'Collect VM facts', 'action' => 'collect_vm_stats',
                    'spec' => ['filename' => 'vm_stats.json'],
                ]],
                'verification' => [],
            ],
        ]);

        $this->actingAs($this->administrator)
            ->postJson(route('ai-day2.save-blueprint', $operation), ['label' => 'Reusable diagnostic'])
            ->assertCreated()
            ->assertJsonPath('ok', true);

        $blueprint = Blueprint::where('name', 'like', 'ai-day2-%')->sole();
        $this->assertSame('draft', $blueprint->status);
        $this->assertTrue($blueprint->requires_approval);
        $this->assertSame($operation->generated_ansible, $blueprint->workflow_definition['steps'][0]['config']['playbook']);
        $this->assertSame([['kind' => 'vm_facts', 'display_name' => 'vm_stats.json']], $blueprint->workflow_definition['steps'][0]['config']['artifact_requests']);
        $this->assertSame($operation->original_prompt, $blueprint->origin_context['prompt']);
        $this->assertSame($operation->id, $blueprint->origin_context['operation_id']);
        $this->assertFalse($operation->fresh()->canGenerateRemediation());

        $this->actingAs($this->administrator)->get(route('blueprints.studio', $blueprint))
            ->assertOk()
            ->assertSee('Origin')
            ->assertSee($operation->original_prompt)
            ->assertSee('Ansible')
            ->assertSee('studio_ansible_editors');

        $sources = app(BlueprintSourceService::class);
        $this->assertSame('{}', $sources->prettyObject($blueprint->defaults));
        $this->actingAs($this->administrator)->put(route('blueprints.studio.update', $blueprint), [
            'revision' => $blueprint->revision,
            'label' => $blueprint->label,
            'category' => $blueprint->category,
            'description' => $blueprint->description,
            'icon' => $blueprint->icon,
            'requires_approval' => '1',
            'schema' => $sources->pretty($blueprint->schema),
            'defaults' => $sources->prettyObject($blueprint->defaults),
            'ui_hints' => $sources->prettyObject($blueprint->ui_hints),
            'workflow_definition' => $sources->pretty($blueprint->workflow_definition),
            'maintenance_actions' => '[]',
        ])->assertRedirect(route('blueprints.studio', $blueprint))->assertSessionHasNoErrors();
        $this->assertSame(2, $blueprint->fresh()->revision);
    }

    public function test_fact_export_cannot_generate_a_remediation(): void
    {
        $operation = $this->operation([
            'status' => 'completed',
            'operation_mode' => 'diagnostic',
            'plan_json' => [
                'summary' => 'Collect VM facts',
                'operations' => [[
                    'engine' => 'ansible', 'description' => 'Collect VM facts', 'action' => 'collect_vm_stats',
                    'spec' => ['filename' => 'vm_stats.json'],
                ]],
                'verification' => [],
            ],
        ]);

        $this->actingAs($this->administrator)
            ->postJson(route('ai-day2.generate-remediation', $operation))
            ->assertUnprocessable()
            ->assertJsonFragment(['error' => 'Remediation requires completed diagnostic evidence that identifies an actionable problem.']);

        $this->actingAs($this->administrator)
            ->getJson(route('ai-day2.show', $operation))
            ->assertOk()
            ->assertJsonPath('can_generate_remediation', false);
    }

    private function operation(array $overrides = []): AiDay2Operation
    {
        $id = (string) Str::orderedUuid();

        return AiDay2Operation::create(array_merge([
            'id' => $id,
            'series_id' => $id,
            'revision' => 1,
            'vm_id' => $this->vm->id,
            'user_id' => $this->administrator->id,
            'original_prompt' => 'Show a diagnostic message',
            'risk_level' => 'low',
            'status' => 'draft',
            'plan_json' => ['operations' => [['engine' => 'ansible', 'description' => 'Debug', 'action' => 'shell_command', 'spec' => ['shell' => 'uptime']]], 'verification' => []],
            'generated_ansible' => $this->revisionPayload()['generated_ansible'],
            'requires_approval' => true,
        ], $overrides));
    }

    private function revisionPayload(): array
    {
        return [
            'prompt' => 'Show a diagnostic message',
            'summary' => 'Run a safe diagnostic task',
            'risk_level' => 'low',
            'plan_json' => json_encode(['operations' => [['engine' => 'ansible', 'description' => 'Debug', 'action' => 'shell_command', 'spec' => ['shell' => 'uptime']]], 'verification' => []]),
            'generated_ansible' => "---\n- name: Diagnostic\n  hosts: all\n  gather_facts: false\n  tasks:\n    - name: Report\n      debug:\n        msg: ready\n",
            'change_note' => 'Initial manual draft',
        ];
    }

    private function workerVmFactsArtifact(): array
    {
        return [
            'kind' => 'vm_facts', 'schema_version' => 1, 'display_name' => 'vm_stats.json',
            'content_type' => 'application/json',
            'content' => [
                'hostname' => 'studio-vm', 'fqdn' => 'studio-vm.local',
                'operating_system' => 'Ubuntu 24.04', 'kernel' => '6.8.0', 'architecture' => 'x86_64',
                'vcpus' => 2, 'memory_mb' => 4096,
                'default_ipv4' => ['address' => '10.20.0.8', 'interface' => 'eth0'],
                'all_ipv4_addresses' => ['10.20.0.8'], 'interfaces' => ['eth0'],
                'mounts' => [['device' => '/dev/sda1', 'mount' => '/', 'fstype' => 'ext4', 'size_total' => 100000]],
                'virtualization_type' => 'kvm', 'virtualization_role' => 'guest',
            ],
        ];
    }
}
