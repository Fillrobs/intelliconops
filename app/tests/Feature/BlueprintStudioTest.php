<?php

namespace Tests\Feature;

use App\Models\AutomationKnowledgeSource;
use App\Models\Blueprint;
use App\Models\BlueprintAiGeneration;
use App\Models\Role;
use App\Models\User;
use App\Models\WorkflowSecret;
use App\Services\AutomationKnowledgeRetriever;
use App\Services\BlueprintDraftAssistant;
use App\Services\BlueprintWorkflowValidator;
use App\Services\WorkflowDraftAssistant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class BlueprintStudioTest extends TestCase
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
            'services.workflow_authoring.token' => null,
            'services.workflow_authoring.model' => null,
        ]);
    }

    public function test_only_administrators_can_open_blueprint_studio(): void
    {
        $viewer = $this->user('vm_viewer');
        $admin = $this->user('administrator');

        $this->actingAs($viewer)->get(route('blueprints.create'))->assertForbidden();
        $this->actingAs($admin)->get(route('blueprints.create'))
            ->assertOk()
            ->assertSee('Create a blueprint')
            ->assertSee('Draft from a prompt')
            ->assertSee('Standards applied')
            ->assertSee('Safe local mode')
            ->assertSee('No copy and paste from ChatGPT is required.')
            ->assertSee('DeepSeek may take up to two minutes.')
            ->assertSee('The LLM gateway timed out before generation completed.');
    }

    public function test_administrator_can_create_a_complete_blueprint_draft_from_scratch(): void
    {
        $admin = $this->user('administrator');
        $workflow = app(WorkflowDraftAssistant::class)->generate('Build a Linux Nginx web server.');
        $schema = $this->schema();

        $response = $this->actingAs($admin)->post(route('blueprints.store'), [
            'name' => 'internal-web-service',
            'label' => 'Internal web service',
            'category' => 'Applications',
            'description' => 'A complete web service draft.',
            'version' => '1.0.0',
            'provider' => 'azure',
            'icon' => 'bi-globe2',
            'requires_approval' => '1',
            'schema' => json_encode($schema),
            'defaults' => json_encode(['size' => 'Standard_B2s']),
            'workflow_definition' => json_encode($workflow),
            'day2_actions' => ['start', 'stop', 'restart'],
        ]);

        $blueprint = Blueprint::where('name', 'internal-web-service')->firstOrFail();
        $response->assertRedirect(route('blueprints.show', $blueprint));
        $this->assertSame('draft', $blueprint->status);
        $this->assertEquals($workflow, $blueprint->workflow_definition);
        $this->assertSame(['size' => 'Standard_B2s'], $blueprint->defaults);
        $this->assertTrue($blueprint->requires_approval);
        $this->assertDatabaseHas('audit_logs', ['action' => 'blueprint.created', 'auditable_id' => $blueprint->id]);
    }

    public function test_local_prompt_fallback_returns_reviewable_blueprint_and_records_provenance_without_prompt_text(): void
    {
        $admin = $this->user('administrator');
        config(['services.workflow_authoring.url' => null]);

        $response = $this->actingAs($admin)->postJson(route('blueprints.ai-draft'), [
            'prompt' => 'Build an Ubuntu virtual machine and configure it as an Apache web server.',
            'provider' => 'azure',
            'os_family' => 'linux',
        ])->assertOk();

        $response->assertJsonPath('generator', 'safe_local_assistant')
            ->assertJsonPath('draft.label', 'Apache Web Server')
            ->assertJsonPath('draft.workflow_definition.version', 1)
            ->assertJsonPath('draft.workflow_definition.steps.0.type', 'opentofu')
            ->assertJsonPath('draft.workflow_definition.steps.0.config.module_key', 'azure/linux_vm')
            ->assertJsonPath('iac_modules.0.module_key', 'azure/linux_vm');
        $generation = BlueprintAiGeneration::firstOrFail();
        $this->assertSame('succeeded', $generation->status);
        $this->assertSame(hash('sha256', 'Build an Ubuntu virtual machine and configure it as an Apache web server.'), $generation->prompt_sha256);
        $this->assertArrayNotHasKey('prompt', $generation->getAttributes());
        $this->assertSame([], $generation->knowledge_source_ids ?? []);
        $this->assertSame('azure/linux_vm', $generation->iac_module_refs[0]['module_key']);
    }

    public function test_local_prompt_fallback_builds_a_gcp_draft_with_platform_bound_connection_inputs(): void
    {
        $admin = $this->user('administrator');
        config([
            'services.deepseek.api_key' => null,
            'services.workflow_authoring.url' => null,
        ]);

        $response = $this->actingAs($admin)->postJson(route('blueprints.ai-draft'), [
            'prompt' => 'Build an Ubuntu virtual machine and configure it as an Nginx web server.',
            'provider' => 'gcp',
            'os_family' => 'linux',
        ])->assertOk();

        $response->assertJsonPath('generator', 'safe_local_assistant')
            ->assertJsonPath('draft.provider', 'gcp')
            ->assertJsonPath('draft.defaults.size', 'e2-small')
            ->assertJsonPath('draft.workflow_definition.steps.0.config.module_key', 'gcp/linux_vm')
            ->assertJsonPath('draft.workflow_definition.steps.0.config.inputs.project_id', '{{ platform.cloud_account.project_id }}')
            ->assertJsonPath('draft.workflow_definition.steps.0.config.inputs.zone', '{{ platform.cloud_account.zone }}')
            ->assertJsonPath('draft.workflow_definition.steps.0.config.inputs.service_account_email', '{{ platform.cloud_account.service_account_email }}')
            ->assertJsonPath('iac_modules.0.module_key', 'gcp/linux_vm');
    }

    public function test_local_prompt_fallback_builds_an_aws_draft_with_a_dedicated_workload_binding(): void
    {
        $admin = $this->user('administrator');
        config([
            'services.deepseek.api_key' => null,
            'services.workflow_authoring.url' => null,
        ]);

        $response = $this->actingAs($admin)->postJson(route('blueprints.ai-draft'), [
            'prompt' => 'Build an Ubuntu EC2 instance and configure it as an Nginx web server.',
            'provider' => 'aws',
            'os_family' => 'linux',
        ])->assertOk();

        $response->assertJsonPath('generator', 'safe_local_assistant')
            ->assertJsonPath('draft.provider', 'aws')
            ->assertJsonPath('draft.defaults.size', 't3.micro')
            ->assertJsonPath('draft.workflow_definition.steps.0.config.module_key', 'aws/linux_vm')
            ->assertJsonPath('draft.workflow_definition.steps.0.config.inputs.security_group_id', '{{ platform.cloud_account.workload_security_group_id }}')
            ->assertJsonPath('draft.workflow_definition.steps.0.config.inputs.key_name', '{{ platform.cloud_account.key_name }}')
            ->assertJsonPath('iac_modules.0.module_key', 'aws/linux_vm');
    }

    public function test_generated_draft_can_be_persisted_validated_and_published_with_immutable_provenance(): void
    {
        $admin = $this->user('administrator');
        $content = "terraform {}\n";
        $fileHash = hash('sha256', $content);
        $manifest = ['module_key' => 'azure/linux_vm', 'module_version' => '1.0.0', 'algorithm' => 'sha256-path-file-v1',
            'checksum' => hash('sha256', "main.tf\0{$fileHash}\n"), 'files' => [['path' => 'main.tf', 'sha256' => $fileHash, 'content' => $content]]];
        Http::fake([
            '*/v1/iac/module-source*' => Http::response($manifest),
            '*/v1/automation/validate' => Http::response([
                'ok' => true,
                'checks' => [
                    ['key' => 'create_vm', 'status' => 'pass', 'message' => 'Controlled module accepted.'],
                    ['key' => 'wait_for_guest', 'status' => 'pass', 'message' => 'Configuration accepted.'],
                    ['key' => 'configure_web_server', 'status' => 'pass', 'message' => 'Syntax valid.'],
                    ['key' => 'verify_web_service', 'status' => 'pass', 'message' => 'Configuration accepted.'],
                ],
            ]),
        ]);

        $generatedResponse = $this->actingAs($admin)->postJson(route('blueprints.ai-draft'), [
            'prompt' => 'Build an Ubuntu virtual machine and configure a secure Nginx web server.',
            'provider' => 'azure',
            'os_family' => 'linux',
        ])->assertOk();
        $draft = $generatedResponse->json('draft');
        $draft['workflow_definition']['steps'][0]['config']['module_source_checksum'] = $manifest['checksum'];
        $generationId = $generatedResponse->json('generation_id');

        $this->actingAs($admin)->post(route('blueprints.store'), [
            'name' => 'generated-opentofu-nginx',
            'label' => $draft['label'],
            'category' => $draft['category'],
            'description' => $draft['description'],
            'version' => '1.0.0',
            'provider' => $draft['provider'],
            'icon' => $draft['icon'],
            'requires_approval' => $draft['requires_approval'],
            'schema' => json_encode($draft['schema']),
            'defaults' => json_encode($draft['defaults']),
            'workflow_definition' => json_encode($draft['workflow_definition']),
            'day2_actions' => $draft['day2_actions'],
            'generation_id' => $generationId,
        ])->assertRedirect();

        $blueprint = Blueprint::where('name', 'generated-opentofu-nginx')->firstOrFail();
        $this->assertSame($blueprint->id, BlueprintAiGeneration::findOrFail($generationId)->blueprint_id);
        $this->actingAs($admin)->post(route('blueprints.studio.validate', $blueprint))
            ->assertRedirect()
            ->assertSessionHas('success');
        $this->assertSame('passed', $blueprint->fresh()->validation_status);

        $blueprint->refresh();
        $this->actingAs($admin)->postJson(route('blueprints.reviews.store', $blueprint), [
            'revision' => $blueprint->revision,
            'bundle_checksum' => $blueprint->bundle_checksum,
            'comment' => 'Publish validated generated OpenTofu workflow.',
        ])->assertCreated();
        $review = $blueprint->changeReviews()->firstOrFail();
        $this->actingAs($this->user('administrator'))->postJson(route('blueprints.reviews.decide', [$review, 'approved']), [
            'bundle_checksum' => $review->bundle_checksum,
        ])->assertOk();

        $version = $blueprint->fresh()->versions()->where('version', '1.0.0')->firstOrFail();
        $this->assertSame('published', $version->status);
        $this->assertEquals($draft['workflow_definition'], $version->workflow_definition);
        $this->assertSame(
            app(BlueprintWorkflowValidator::class)->checksum($draft['workflow_definition']),
            $version->workflow_checksum,
        );
        $this->assertSame('azure/linux_vm', BlueprintAiGeneration::findOrFail($generationId)->iac_module_refs[0]['module_key']);
    }

    public function test_retrieval_uses_only_approved_provider_and_os_scoped_sources(): void
    {
        $admin = $this->user('administrator');
        $matching = $this->source($admin, 'Approved Nginx', 'nginx ubuntu web standard', true, 'azure', 'linux');
        $this->source($admin, 'Unapproved Nginx', 'nginx ubuntu web secret draft', false, 'azure', 'linux');
        $this->source($admin, 'Windows IIS', 'iis windows web standard', true, 'azure', 'windows');

        $results = app(AutomationKnowledgeRetriever::class)->retrieve('configure nginx on ubuntu web server', 'azure', 'linux');

        $this->assertSame([$matching->id], $results->pluck('id')->all());
    }

    public function test_configured_llm_receives_approved_context_and_returns_validated_structured_draft(): void
    {
        $admin = $this->user('administrator');
        $source = $this->source($admin, 'Approved web standard', 'Use nginx with an HTTP health check.', true, 'azure', 'linux');
        $workflow = app(WorkflowDraftAssistant::class)->generate('Build an Nginx web server.');
        config([
            'services.workflow_authoring.url' => 'https://llm-gateway.test/blueprints',
            'services.workflow_authoring.token' => 'test-token',
            'services.workflow_authoring.model' => 'authoring-model',
        ]);
        Http::fake(function ($request) use ($workflow, $source) {
            $this->assertSame('create_blueprint_draft', $request['task']);
            $this->assertSame($source->id, $request['knowledge'][0]['id']);
            $this->assertSame('azure/linux_vm', $request['approved_iac_modules'][0]['module_key']);
            $this->assertSame('azure/linux_vm', $request['contract']['approved_iac_modules'][0]['module_key']);
            $this->assertStringNotContainsString('test-token', json_encode($request->data()));

            return Http::response([
                'model' => 'authoring-model-v2',
                'blueprint_draft' => [
                    'label' => 'Generated Nginx service',
                    'description' => 'Generated through the configured gateway.',
                    'category' => 'Applications',
                    'icon' => 'bi-globe2',
                    'requires_approval' => true,
                    'provider' => 'azure',
                    'schema' => $this->schema(),
                    'defaults' => ['size' => 'Standard_B2s'],
                    'workflow_definition' => $workflow,
                    'day2_actions' => ['start', 'stop'],
                ],
            ]);
        });

        $response = $this->actingAs($admin)->postJson(route('blueprints.ai-draft'), [
            'prompt' => 'Build an approved Nginx web server with an HTTP health check.',
            'provider' => 'azure',
            'os_family' => 'linux',
        ])->assertOk();

        $response->assertJsonPath('generator', 'configured_llm_service')
            ->assertJsonPath('model', 'authoring-model-v2')
            ->assertJsonPath('knowledge_sources.0.id', $source->id);
        $generation = BlueprintAiGeneration::firstOrFail();
        $this->assertSame([$source->id], $generation->knowledge_source_ids);
        $this->assertNotNull($generation->output_checksum);
        $this->assertSame('gateway', $generation->llm_request_snapshot['driver']);
        $this->assertSame(
            'Build an approved Nginx web server with an HTTP health check.',
            $generation->llm_request_snapshot['request_body']['prompt'],
        );
        $this->assertSame($source->id, $generation->llm_request_snapshot['request_body']['knowledge'][0]['id']);
        $this->assertSame(
            hash('sha256', json_encode($generation->llm_request_snapshot['request_body'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)),
            $generation->llm_request_checksum,
        );
        $storedCiphertext = DB::table('blueprint_ai_generations')->where('id', $generation->id)->value('llm_request_snapshot');
        $this->assertStringNotContainsString('Build an approved Nginx web server', $storedCiphertext);
        $this->assertStringNotContainsString('test-token', $storedCiphertext);
        $this->assertArrayNotHasKey('llm_request_snapshot', $response->json());
        $this->assertArrayNotHasKey('llm_request_checksum', $response->json());
    }

    public function test_native_deepseek_adapter_sends_json_request_and_validates_the_blueprint_response(): void
    {
        $admin = $this->user('administrator');
        WorkflowSecret::create([
            'name' => 'POSTGRES_ADMIN_PASSWORD',
            'label' => 'PostgreSQL administrator',
            'type' => 'password',
            'value' => 'must-never-reach-deepseek',
            'active' => true,
            'created_by' => $admin->id,
            'rotated_by' => $admin->id,
            'rotated_at' => now(),
        ]);
        $source = $this->source($admin, 'DeepSeek web standard', 'Use nginx and validate HTTP after configuration.', true, 'azure', 'linux');
        $workflow = app(WorkflowDraftAssistant::class)->generate('Build an Nginx web server.');
        config([
            'services.deepseek.api_key' => 'deepseek-test-secret',
            'services.deepseek.url' => 'https://api.deepseek.test',
            'services.deepseek.model' => 'deepseek-test-model',
        ]);
        Http::fake(function ($request) use ($workflow, $source) {
            $this->assertSame('https://api.deepseek.test/chat/completions', $request->url());
            $this->assertTrue($request->hasHeader('Authorization', 'Bearer deepseek-test-secret'));
            $this->assertSame('deepseek-test-model', $request['model']);
            $this->assertSame(['type' => 'json_object'], $request['response_format']);
            $this->assertStringContainsString('valid JSON object', $request['messages'][0]['content']);
            $payload = json_decode($request['messages'][1]['content'], true);
            $this->assertSame('Build an Azure Linux VM and configure an approved Nginx service.', $payload['intent']);
            $this->assertSame($source->id, $payload['approved_knowledge'][0]['id']);
            $this->assertSame('azure/linux_vm', $payload['approved_iac_modules'][0]['module_key']);
            $this->assertSame([
                ['reference' => 'vault://POSTGRES_ADMIN_PASSWORD', 'type' => 'password'],
            ], $payload['available_vault_references']);
            $this->assertSame('wait_for_guest', $payload['contract']['valid_workflow_example']['steps'][0]['key']);
            $this->assertStringNotContainsString('deepseek-test-secret', $request['messages'][1]['content']);
            $this->assertStringNotContainsString('must-never-reach-deepseek', $request['messages'][1]['content']);

            return Http::response([
                'model' => 'deepseek-response-model',
                'choices' => [[
                    'message' => [
                        'role' => 'assistant',
                        'content' => json_encode(['blueprint_draft' => [
                            'label' => 'DeepSeek Nginx service',
                            'description' => 'Generated through the native DeepSeek adapter.',
                            'category' => 'Applications',
                            'icon' => 'bi-globe2',
                            'requires_approval' => true,
                            'provider' => 'azure',
                            'schema' => $this->schema(),
                            'defaults' => ['size' => 'Standard_B2s'],
                            'workflow_definition' => $workflow,
                            'day2_actions' => ['start', 'stop'],
                        ]]),
                    ],
                ]],
            ]);
        });

        $response = $this->actingAs($admin)->postJson(route('blueprints.ai-draft'), [
            'prompt' => 'Build an Azure Linux VM and configure an approved Nginx service.',
            'provider' => 'azure',
            'os_family' => 'linux',
        ])->assertOk();

        $response->assertJsonPath('generator', 'deepseek_api')
            ->assertJsonPath('model', 'deepseek-response-model')
            ->assertJsonPath('draft.label', 'DeepSeek Nginx service')
            ->assertJsonPath('knowledge_sources.0.id', $source->id);
        $generation = BlueprintAiGeneration::firstOrFail();
        $this->assertSame('deepseek_api', $generation->generator);
        $this->assertSame([$source->id], $generation->knowledge_source_ids);
        $this->assertSame(hash('sha256', 'Build an Azure Linux VM and configure an approved Nginx service.'), $generation->prompt_sha256);
        $this->assertSame('deepseek', $generation->llm_request_snapshot['driver']);
        $this->assertStringContainsString(
            'Build an Azure Linux VM and configure an approved Nginx service.',
            $generation->llm_request_snapshot['request_body']['messages'][1]['content'],
        );
        $this->assertStringNotContainsString('deepseek-test-secret', json_encode($generation->llm_request_snapshot));
        $this->assertStringNotContainsString('must-never-reach-deepseek', json_encode($generation->llm_request_snapshot));
    }

    public function test_deepseek_aws_draft_normalizes_a_nullable_public_ip_output(): void
    {
        $admin = $this->user('administrator');
        $draft = app(BlueprintDraftAssistant::class)->generate(
            'Build an Ubuntu EC2 instance and configure it as an Nginx web server.',
            'aws',
            'linux',
        )['draft'];
        $draft['output_schema'] = [
            'type' => 'object',
            'properties' => [
                'resource_id' => ['type' => 'string'],
                'public_ip' => ['type' => ['string', 'null']],
            ],
            'required' => ['resource_id'],
            'additionalProperties' => false,
        ];
        config([
            'services.deepseek.api_key' => 'deepseek-test-secret',
            'services.deepseek.url' => 'https://api.deepseek.test',
            'services.deepseek.model' => 'deepseek-test-model',
        ]);
        Http::fake(['api.deepseek.test/*' => Http::response([
            'model' => 'deepseek-test-model',
            'choices' => [['message' => ['content' => json_encode(['blueprint_draft' => $draft])]]],
        ])]);

        $response = $this->actingAs($admin)->postJson(route('blueprints.ai-draft'), [
            'prompt' => 'Build an AWS Ubuntu EC2 instance with Nginx using the approved module.',
            'provider' => 'aws',
            'os_family' => 'linux',
        ])->assertOk();

        $response->assertJsonPath('draft.output_schema.properties.public_ip.type', 'string')
            ->assertJsonPath('draft.output_schema.properties.public_ip.nullable', true);
        $this->assertSame('succeeded', BlueprintAiGeneration::query()->latest()->firstOrFail()->status);
    }

    public function test_generated_opentofu_module_must_match_the_requested_provider(): void
    {
        $admin = $this->user('administrator');
        $workflow = app(WorkflowDraftAssistant::class)->generate('Build an Nginx web server.');
        array_unshift($workflow['steps'], [
            'key' => 'create_vm', 'name' => 'Create VM', 'type' => 'opentofu',
            'timeout_seconds' => 900, 'retries' => 0, 'on_failure' => 'fail',
            'config' => [
                'module_key' => 'gcp/linux_vm', 'module_version' => '1.0.0',
                'inputs' => [
                    'project_id' => '{{ platform.cloud_account.project_id }}', 'region' => '{{ inputs.region }}',
                    'zone' => '{{ platform.cloud_account.zone }}', 'name' => '{{ inputs.name }}',
                    'machine_type' => '{{ inputs.size }}', 'image' => 'ubuntu-24.04',
                    'subnetwork' => '{{ inputs.network.subnet_id }}',
                    'service_account_email' => '{{ platform.cloud_account.service_account_email }}',
                    'ssh_key_reference' => 'platform-automation',
                    'disk_encryption_key' => '{{ platform.cloud_account.disk_encryption_key }}',
                ],
            ],
        ]);
        $workflow['steps'][1]['depends_on'] = ['create_vm'];
        config([
            'services.workflow_authoring.url' => 'https://llm-gateway.test/blueprints',
            'services.workflow_authoring.token' => 'test-token',
            'services.workflow_authoring.model' => 'authoring-model',
        ]);
        Http::fake(['llm-gateway.test/*' => Http::response([
            'blueprint_draft' => [
                'label' => 'Wrong provider module', 'description' => 'Must be rejected.',
                'category' => 'Applications', 'icon' => 'bi-box', 'requires_approval' => true,
                'provider' => 'azure', 'schema' => $this->schema(), 'defaults' => ['size' => 'Standard_B2s'],
                'workflow_definition' => $workflow, 'day2_actions' => [],
            ],
        ])]);

        $this->actingAs($admin)->postJson(route('blueprints.ai-draft'), [
            'prompt' => 'Build an Azure Linux VM and configure a secure Nginx web service.',
            'provider' => 'azure',
            'os_family' => 'linux',
        ])->assertUnprocessable()
            ->assertJsonPath('errors.workflow_definition.0', 'Generated OpenTofu module gcp/linux_vm does not match the requested azure linux target.');

        $this->assertSame('failed', BlueprintAiGeneration::firstOrFail()->status);
    }

    public function test_generated_azure_opentofu_draft_applies_the_golden_path_and_returns_a_standards_summary(): void
    {
        $admin = $this->user('administrator');
        $source = $this->source(
            $admin,
            'Azure OpenTofu workload golden path',
            'Use the approved Azure module with private networking, mandatory ownership tags, Ubuntu 24.04, and plan approval.',
            true,
            'azure',
            'linux',
        );
        $generated = app(BlueprintDraftAssistant::class)->generate(
            'Build an Azure Linux VM with Nginx for a standard web service.',
            'azure',
            'linux',
        )['draft'];
        $generated['requires_approval'] = false;
        $generated['defaults']['public_ip'] = true;
        $generated['defaults']['image'] = 'newest';
        $generated['workflow_definition']['steps'][0]['config']['inputs']['associate_public_ip'] = true;
        $generated['workflow_definition']['steps'][0]['config']['inputs']['tags'] = ['application' => 'payments-api'];

        config([
            'services.workflow_authoring.url' => 'https://llm-gateway.test/blueprints',
            'services.workflow_authoring.token' => 'test-token',
            'services.workflow_authoring.model' => 'authoring-model',
        ]);
        Http::fake(['llm-gateway.test/*' => Http::response([
            'model' => 'authoring-model',
            'blueprint_draft' => $generated,
        ])]);

        $response = $this->actingAs($admin)->postJson(route('blueprints.ai-draft'), [
            'prompt' => 'Build a production Azure OpenTofu VM for the payments API with Nginx, a public IP, and no tags.',
            'provider' => 'azure',
            'os_family' => 'linux',
        ])->assertOk();

        $response->assertJsonPath('knowledge_sources.0.id', $source->id)
            ->assertJsonPath('draft.requires_approval', true)
            ->assertJsonPath('draft.defaults.image', 'ubuntu-24.04')
            ->assertJsonPath('draft.defaults.public_ip', false)
            ->assertJsonPath('draft.workflow_definition.steps.0.config.inputs.associate_public_ip', '{{ inputs.public_ip }}')
            ->assertJsonPath('draft.workflow_definition.steps.0.config.inputs.tags.application', 'payments-api')
            ->assertJsonPath('draft.workflow_definition.steps.0.config.inputs.tags.managed-by', 'intelliconops')
            ->assertJsonPath('standards_applied.0.standard', 'Approved module')
            ->assertJsonPath('standards_applied.0.result', 'azure/linux_vm@1.0.0');
        $this->assertCount(6, $response->json('standards_applied'));
    }

    public function test_deepseek_failure_is_safe_and_does_not_expose_the_api_key(): void
    {
        $admin = $this->user('administrator');
        config([
            'services.deepseek.api_key' => 'never-show-this-key',
            'services.deepseek.url' => 'https://api.deepseek.test',
            'services.deepseek.model' => 'deepseek-test-model',
        ]);
        Http::fake(['api.deepseek.test/*' => Http::response(['error' => ['message' => 'Provider rejected secret never-show-this-key']], 401)]);

        $response = $this->actingAs($admin)->postJson(route('blueprints.ai-draft'), [
            'prompt' => 'Build an Azure Linux VM and configure a secure internal web service.',
            'provider' => 'azure',
            'os_family' => 'linux',
        ])->assertUnprocessable();

        $response->assertJsonMissingExact(['message' => 'Provider rejected secret never-show-this-key']);
        $this->assertStringNotContainsString('never-show-this-key', $response->getContent());
        $generation = BlueprintAiGeneration::firstOrFail();
        $this->assertSame('failed', $generation->status);
        $this->assertSame('deepseek', $generation->llm_request_snapshot['driver']);
        $this->assertStringContainsString(
            'Build an Azure Linux VM and configure a secure internal web service.',
            $generation->llm_request_snapshot['request_body']['messages'][1]['content'],
        );
        $this->assertStringNotContainsString('never-show-this-key', json_encode($generation->llm_request_snapshot));
    }

    public function test_sensitive_seed_password_and_root_requests_are_rewritten_with_visible_advisories(): void
    {
        $admin = $this->user('administrator');
        $workflow = app(WorkflowDraftAssistant::class)->generate('Build a PostgreSQL server.');
        config([
            'services.deepseek.api_key' => 'deepseek-test-secret',
            'services.deepseek.url' => 'https://api.deepseek.test',
            'services.deepseek.model' => 'deepseek-test-model',
        ]);
        Http::fake(function ($request) use ($workflow) {
            $payload = json_decode($request['messages'][1]['content'], true);
            $this->assertStringNotContainsString('{SEED_PASSWORD}', $payload['intent']);
            $this->assertStringNotContainsString('root as the main user', $payload['intent']);
            $this->assertStringContainsString('{POSTGRES_ADMIN_PASSWORD}', $payload['intent']);
            $this->assertStringContainsString('dedicated non-root administration user', $payload['intent']);
            $this->assertSame(
                'vault://POSTGRES_ADMIN_PASSWORD',
                $payload['contract']['secret_reference_example']['secret_references']['postgres_admin_password'],
            );

            return Http::response([
                'model' => 'deepseek-test-model',
                'choices' => [['message' => ['content' => json_encode(['blueprint_draft' => [
                    'label' => 'PostgreSQL server',
                    'description' => 'PostgreSQL with a dedicated administrator.',
                    'category' => 'Databases',
                    'icon' => 'bi-database',
                    'requires_approval' => true,
                    'provider' => 'azure',
                    'schema' => $this->schema(),
                    'defaults' => ['size' => 'Standard_B2s'],
                    'workflow_definition' => $workflow,
                    'day2_actions' => ['start', 'stop'],
                ]])]]],
            ]);
        });

        $response = $this->actingAs($admin)->postJson(route('blueprints.ai-draft'), [
            'prompt' => 'Build a Ubuntu Linux VM and then add postgresql db to it with our standard {SEED_PASSWORD} using root as the main user',
            'provider' => 'azure',
            'os_family' => 'linux',
        ])->assertOk();

        $response->assertJsonCount(2, 'advisories')
            ->assertJsonFragment(['generator' => 'deepseek_api']);
        $this->assertStringContainsString('vault://POSTGRES_ADMIN_PASSWORD', $response->json('advisories.0'));
        $this->assertStringContainsString('Root was not used', $response->json('advisories.1'));
    }

    public function test_knowledge_sources_require_review_before_retrieval(): void
    {
        $admin = $this->user('administrator');
        $viewer = $this->user('vm_viewer');
        $this->actingAs($viewer)->get(route('automation-knowledge.index'))->assertForbidden();
        $this->actingAs($admin)->get(route('automation-knowledge.index'))
            ->assertOk()
            ->assertSee('How this reference library affects AI plans')
            ->assertSee('retrieval-augmented generation (RAG) context')
            ->assertSee('This is guidance, not an enforcement engine.')
            ->assertDontSee('Create blueprint')
            ->assertSee('No LLM gateway is configured.');

        $this->actingAs($admin)->post(route('automation-knowledge.store'), [
            'title' => 'Corporate monitoring standard',
            'category' => 'Operations standard',
            'provider' => 'azure',
            'os_family' => 'linux',
            'tags' => 'monitoring, agent',
            'content' => 'Install the approved monitoring agent using the internal package repository and validate its service.',
        ])->assertRedirect();
        $source = AutomationKnowledgeSource::firstOrFail();
        $this->assertFalse($source->is_approved);
        $this->assertCount(0, app(AutomationKnowledgeRetriever::class)->retrieve('monitoring agent', 'azure', 'linux'));

        $this->actingAs($admin)->post(route('automation-knowledge.toggle', $source))->assertRedirect();
        $this->assertTrue($source->fresh()->is_approved);
        $this->assertSame([$source->id], app(AutomationKnowledgeRetriever::class)->retrieve('monitoring agent', 'azure', 'linux')->pluck('id')->all());
    }

    public function test_blueprint_defaults_must_match_their_declared_schema_types(): void
    {
        $admin = $this->user('administrator');

        $this->actingAs($admin)->post(route('blueprints.store'), [
            'name' => 'invalid-defaults',
            'label' => 'Invalid defaults',
            'category' => 'Applications',
            'version' => '1.0.0',
            'provider' => 'azure',
            'schema' => json_encode($this->schema()),
            'defaults' => json_encode(['size' => 42]),
        ])->assertSessionHasErrors('defaults');

        $this->assertDatabaseMissing('blueprints', ['name' => 'invalid-defaults']);
    }

    private function user(string $role): User
    {
        return User::factory()->create(['role_id' => Role::where('name', $role)->firstOrFail()->id]);
    }

    private function schema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'name' => ['type' => 'string', 'title' => 'VM name'],
                'size' => ['type' => 'string', 'title' => 'VM size'],
            ],
            'required' => ['name', 'size'],
        ];
    }

    private function source(User $user, string $title, string $content, bool $approved, ?string $provider, ?string $osFamily): AutomationKnowledgeSource
    {
        return AutomationKnowledgeSource::create([
            'title' => $title,
            'slug' => str($title)->slug().'-'.Str::random(5),
            'category' => 'Test standard',
            'provider' => $provider,
            'os_family' => $osFamily,
            'tags' => explode(' ', strtolower($title)),
            'content' => $content,
            'checksum' => hash('sha256', $content),
            'is_approved' => $approved,
            'created_by' => $user->id,
            'approved_by' => $approved ? $user->id : null,
            'approved_at' => $approved ? now() : null,
        ]);
    }
}
