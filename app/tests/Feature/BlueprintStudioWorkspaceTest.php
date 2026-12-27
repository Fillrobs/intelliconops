<?php

namespace Tests\Feature;

use App\Models\Blueprint;
use App\Models\ApiToken;
use App\Models\Role;
use App\Models\User;
use App\Services\BlueprintSourceRedactor;
use App\Services\BlueprintSourceService;
use App\Services\BlueprintWorkflowValidator;
use App\Services\WorkflowDraftAssistant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class BlueprintStudioWorkspaceTest extends TestCase
{
    use RefreshDatabase;

    public function test_version_migration_requires_confirmation_and_preserves_draft_content(): void
    {
        $author = $this->user('administrator');
        $blueprint = Blueprint::create([
            'name' => 'version-migration-test',
            'label' => 'Version migration',
            'category' => 'Compute',
            'version' => '1.0.3',
            'base_version' => '1.0.2',
            'status' => 'draft',
            'provider' => 'aws',
            'schema' => $this->schema(),
            'defaults' => ['size' => 't3.micro'],
            'workflow_definition' => ['version' => 1, 'steps' => []],
        ]);

        $this->actingAs($author)->post(route('blueprints.draft', $blueprint), [
            'expected_version' => '1.0.3',
        ])->assertSessionHasErrors('confirm_version_migration');
        $this->assertSame('1.0.3', $blueprint->fresh()->version);

        $this->post(route('blueprints.draft', $blueprint), [
            'expected_version' => '1.0.3',
            'confirm_version_migration' => '1',
        ])->assertRedirect(route('blueprints.studio', $blueprint))
            ->assertSessionHas('success');

        $migrated = $blueprint->fresh();
        $this->assertSame('1.0.4', $migrated->version);
        $this->assertSame('1.0.2', $migrated->base_version);
        $this->assertSame(['size' => 't3.micro'], $migrated->defaults);
        $this->assertSame('not_validated', $migrated->validation_status);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'blueprint.version_migrated',
            'auditable_id' => $blueprint->id,
        ]);

        $migrated->update(['version' => '1.0.9']);
        $this->assertSame('1.1.0', $migrated->fresh()->nextMigrationVersion());
    }

    public function test_manual_opentofu_bindings_and_internal_notes_are_saved_and_frozen_for_review(): void
    {
        $author = $this->user('administrator');
        $reviewer = $this->user('blueprint_reviewer');
        $workflow = ['version' => 1, 'steps' => [[
            'key' => 'provision_vm', 'name' => 'Provision Ubuntu AWS VM', 'type' => 'opentofu',
            'config' => ['module_key' => 'aws/linux_vm', 'module_version' => '1.0.0', 'inputs' => [
                'region' => 'eu-west-2', 'name' => '{{ inputs.name }}', 'instance_type' => '{{ inputs.size }}',
                'image' => 'ubuntu-24.04', 'subnet_id' => 'subnet-example',
                'security_group_id' => '{{ platform.cloud_account.workload_security_group_id }}',
                'key_name' => '{{ platform.cloud_account.key_name }}', 'root_volume_gb' => 32,
            ]],
        ]]];
        $blueprint = Blueprint::create([
            'name' => 'manual-opentofu-studio', 'label' => 'Manual OpenTofu', 'category' => 'Compute',
            'version' => '1.0.0', 'status' => 'draft', 'provider' => 'aws', 'schema' => $this->schema(),
            'defaults' => ['size' => 't3.micro'], 'workflow_definition' => $workflow,
        ]);
        $blueprint->refresh();
        $this->actingAs($author)->get(route('blueprints.studio', $blueprint))->assertOk()
            ->assertSee('Controlled module reference')
            ->assertSee('Internal notes')
            ->assertSee('Studio help')
            ->assertSee('Explain these fields')
            ->assertSee('data-studio-help-tab="studioHelpOpenTofuTab"', false)
            ->assertSee('{{ blueprint.instance_type }}')
            ->assertSee('All Studio tabs');

        $this->post(route('blueprints.studio.validate', $blueprint))
            ->assertRedirect(route('blueprints.studio', $blueprint).'#studio-validation')
            ->assertSessionHas('error');
        $this->get(route('blueprints.studio', $blueprint))
            ->assertOk()
            ->assertSee('Validation failed for revision')
            ->assertSee('Open validation details')
            ->assertSee('OpenTofu module source is not pinned', false)
            ->assertSee('Confirm version migration to v1.0.1');
        $content = "terraform {}\n";
        $fileHash = hash('sha256', $content);
        $manifest = ['module_key' => 'aws/linux_vm', 'module_version' => '1.0.0', 'algorithm' => 'sha256-path-file-v1',
            'checksum' => hash('sha256', "main.tf\0{$fileHash}\n"), 'files' => [['path' => 'main.tf', 'sha256' => $fileHash, 'content' => $content]]];
        $currentManifest = $manifest;
        Http::fake(['*/v1/iac/module-source*' => function () use (&$currentManifest) {
            return Http::response($currentManifest);
        }]);
        $this->getJson(route('blueprints.studio.module-source', ['blueprint' => $blueprint, 'module_key' => 'aws/linux_vm', 'module_version' => '1.0.0']))
            ->assertOk()->assertJsonPath('checksum', $manifest['checksum'])->assertJsonPath('files.0.content', $content);
        $workflow['steps'][0]['config']['module_source_checksum'] = $manifest['checksum'];

        $workflow['steps'][0]['config']['inputs']['root_volume_gb'] = 64;
        $workflow['steps'][0]['input_notes'] = ['root_volume_gb' => 'Allow room for application logs.', 'tags' => 'Optional for this environment.'];
        $form = [
            'revision' => $blueprint->revision, 'label' => $blueprint->label, 'category' => $blueprint->category,
            'schema' => json_encode($blueprint->schema), 'defaults' => json_encode($blueprint->defaults),
            'ui_hints' => '{}', 'maintenance_actions' => '[]', 'workflow_definition' => json_encode($workflow),
        ];
        $invalid = $workflow;
        $invalid['steps'][0]['input_notes']['unknown_input'] = 'Invalid note';
        $this->put(route('blueprints.studio.update', $blueprint), [...$form, 'workflow_definition' => json_encode($invalid)])
            ->assertSessionHasErrors('workflow_definition');
        $invalid = $workflow;
        $invalid['steps'][0]['config']['inputs']['key_name'] = 'unapproved-key';
        $this->put(route('blueprints.studio.update', $blueprint), [...$form, 'workflow_definition' => json_encode($invalid)])
            ->assertSessionHasErrors('workflow_definition');
        $this->put(route('blueprints.studio.update', $blueprint), $form)->assertRedirect()->assertSessionHasNoErrors();
        $blueprint->refresh();
        $this->assertSame('stale', $blueprint->validation_status);
        $this->assertSame($workflow, $blueprint->workflow_definition);
        $this->assertArrayNotHasKey('input_notes', $blueprint->workflow_definition['steps'][0]['config']['inputs']);

        config(['services.deepseek.api_key' => null, 'services.workflow_authoring.url' => 'https://authoring.example.test/revise']);
        $proposal = app(BlueprintSourceService::class)->fromBlueprint($blueprint);
        unset($proposal['spec']['workflow_definition']['steps'][0]['input_notes']);
        $proposal['spec']['workflow_definition']['steps'][0]['config']['inputs']['root_volume_gb'] = 128;
        Http::fake(['https://authoring.example.test/*' => function ($request) use ($proposal) {
            $this->assertStringNotContainsString('Allow room for application logs.', $request->body());

            return Http::response(['blueprint_revision' => [
                'change_summary' => 'Increase the boot disk.', 'changed_sections' => ['workflow_definition'], 'blueprint_draft' => $proposal,
            ]]);
        }]);
        $this->postJson(route('blueprints.studio.ai-proposal', $blueprint), ['prompt' => 'Increase the boot disk to 128 GiB.'])
            ->assertOk()
            ->assertJsonPath('proposal.workflow_definition.steps.0.config.inputs.root_volume_gb', 128)
            ->assertJsonPath('proposal.workflow_definition.steps.0.input_notes.root_volume_gb', 'Allow room for application logs.');
        $this->assertSame($workflow, $blueprint->fresh()->workflow_definition);
        $this->post(route('blueprints.studio.validate', $blueprint))->assertSessionHas('success');
        $blueprint->refresh();
        $this->postJson(route('blueprints.reviews.store', $blueprint), [
            'revision' => $blueprint->revision, 'bundle_checksum' => $blueprint->bundle_checksum,
        ])->assertCreated();
        $review = $blueprint->changeReviews()->sole();
        $this->actingAs($reviewer)->get(route('blueprints.reviews.show', $review))->assertOk()
            ->assertSee('Allow room for application logs.')
            ->assertSee('Optional for this environment.')
            ->assertSee($manifest['checksum']);
        $projection = $this->getJson(route('blueprints.reviews.show', $review))
            ->assertOk()
            ->assertJsonPath('open_tofu.step_count', 1)
            ->assertJsonPath('open_tofu.steps.0.position', 1)
            ->assertJsonPath('open_tofu.steps.0.source_checksum', $manifest['checksum'])
            ->assertJsonPath('open_tofu.all_sources_pinned', true)
            ->json('open_tofu.steps.0.inputs');
        $this->assertSame(
            'Optional for this environment.',
            collect($projection)->firstWhere('name', 'tags')['internal_note'],
        );
        $this->getJson(route('blueprints.reviews.module-source', ['review' => $review, 'module_key' => 'aws/linux_vm', 'module_version' => '1.0.0']))
            ->assertOk()->assertJsonPath('checksum', $manifest['checksum']);
        $this->assertSame($workflow, $review->source_bundle['spec']['workflow_definition']);

        $changedContent = "terraform {}\n# changed in the worker\n";
        $changedHash = hash('sha256', $changedContent);
        $currentManifest['files'][0] = ['path' => 'main.tf', 'sha256' => $changedHash, 'content' => $changedContent];
        $currentManifest['checksum'] = hash('sha256', "main.tf\0{$changedHash}\n");
        $reviewSource = route('blueprints.reviews.module-source', ['review' => $review, 'module_key' => 'aws/linux_vm', 'module_version' => '1.0.0']);
        $this->getJson($reviewSource)->assertConflict()->assertJsonMissing(['content' => $changedContent]);
        $this->postJson(route('blueprints.reviews.decide', [$review, 'approved']), ['bundle_checksum' => $review->bundle_checksum])->assertConflict();
        $this->assertSame('pending', $review->fresh()->status);
        $this->actingAs($this->user('blueprint_operator'))->getJson($reviewSource)->assertForbidden();
        $currentManifest = $manifest;
        $this->actingAs($reviewer)->postJson(route('blueprints.reviews.decide', [$review, 'approved']), ['bundle_checksum' => $review->bundle_checksum])->assertOk();
        $version = $blueprint->fresh()->requestableVersion();
        $this->assertSame($manifest['checksum'], $version->workflow_definition['steps'][0]['config']['module_source_checksum']);
        $this->get(route('blueprints.versions.source', [$blueprint, $version->version]))
            ->assertOk()
            ->assertSee('Controlled module reference')
            ->assertSee($manifest['checksum']);
        $this->getJson(route('blueprints.versions.module-source', [
            'blueprint' => $blueprint,
            'version' => $version->version,
            'module_key' => 'aws/linux_vm',
            'module_version' => '1.0.0',
        ]))->assertOk()->assertJsonPath('checksum', $manifest['checksum']);
        $this->getJson(route('blueprints.show', $blueprint))
            ->assertOk()
            ->assertJsonPath('open_tofu.identity.version_id', $version->id)
            ->assertJsonPath('open_tofu.steps.0.source_checksum', $manifest['checksum']);
        $raw = 'review-source-token';
        ApiToken::create([
            'user_id' => $reviewer->id,
            'name' => 'Review source',
            'token' => ApiToken::hashToken($raw),
            'permissions' => ['blueprints.review'],
        ]);
        $this->withToken($raw)->getJson('/api/blueprints/'.$blueprint->id.'/versions/'.$version->version.'/module-source?module_key=aws%2Flinux_vm&module_version=1.0.0')
            ->assertOk()
            ->assertJsonPath('checksum', $manifest['checksum']);
        $deniedRaw = 'restricted-source-token';
        ApiToken::create([
            'user_id' => $reviewer->id,
            'name' => 'Jobs only',
            'token' => ApiToken::hashToken($deniedRaw),
            'permissions' => ['jobs.view'],
        ]);
        $this->withToken($deniedRaw)->getJson('/api/blueprints/'.$blueprint->id.'/versions/'.$version->version.'/module-source?module_key=aws%2Flinux_vm&module_version=1.0.0')
            ->assertForbidden();

        $blueprint->createNewDraft('1.1.0', $author->id);
        $this->actingAs($reviewer)->getJson(route('blueprints.versions.module-source', [
            'blueprint' => $blueprint,
            'version' => $version->version,
            'module_key' => 'aws/linux_vm',
            'module_version' => '1.0.0',
        ]))->assertOk()->assertJsonPath('checksum', $manifest['checksum']);
    }

    public function test_published_source_is_visible_and_draft_source_is_revisioned_and_validated(): void
    {
        Http::fake(['*/v1/automation/validate' => Http::response([
            'ok' => true,
            'checks' => [
                ['key' => 'wait_for_guest', 'name' => 'Wait for SSH readiness', 'status' => 'pass', 'message' => 'Configuration accepted.'],
                ['key' => 'configure_web_server', 'name' => 'Configure web server', 'status' => 'pass', 'message' => 'Syntax valid.'],
                ['key' => 'verify_web_service', 'name' => 'Verify HTTP service', 'status' => 'pass', 'message' => 'Configuration accepted.'],
            ],
        ])]);
        $admin = $this->user('administrator');
        $viewer = $this->user('vm_viewer');
        $workflow = app(WorkflowDraftAssistant::class)->generate('Build an Nginx service.');
        $actionWorkflow = ['version' => 1, 'steps' => [$workflow['steps'][0], $workflow['steps'][1]]];
        $blueprint = Blueprint::create([
            'name' => 'studio-postgresql', 'label' => 'Studio PostgreSQL', 'category' => 'Applications',
            'version' => '1.0.0', 'status' => 'published', 'provider' => 'azure',
            'schema' => $this->schema(), 'defaults' => ['size' => 'Standard_B2s'],
            'ui_hints' => ['order' => ['name', 'size']], 'day2_actions' => ['start', 'stop'],
            'workflow_definition' => $workflow,
            'maintenance_actions' => [[
                'key' => 'synchronize_postgres_password', 'label' => 'Synchronize PostgreSQL password',
                'workflow_definition' => $actionWorkflow,
                'workflow_checksum' => app(BlueprintWorkflowValidator::class)->checksum($actionWorkflow),
            ]],
        ]);
        $blueprint->publishVersion('Initial source', $admin->id);

        $this->actingAs($viewer)->get(route('blueprints.studio', $blueprint))
            ->assertOk()
            ->assertSee('Blueprint Studio')
            ->assertSee('Blueprint Studio help')
            ->assertSee('Editing and approval')
            ->assertSee('synchronize_postgres_password')
            ->assertSee('Published versions and executed job snapshots are immutable');

        $this->actingAs($admin)->post(route('blueprints.draft', $blueprint), [
            'expected_version' => '1.0.0',
            'confirm_version_migration' => '1',
        ])->assertRedirect();
        $draft = $blueprint->fresh();
        $this->assertTrue($draft->isRequestable());
        $this->assertSame('1.0.0', $draft->requestableVersion()?->version);
        $this->actingAs($admin)->get(route('blueprints.show', $draft))
            ->assertOk()
            ->assertSee('Continue in Blueprint Studio')
            ->assertDontSee('Draft assistant prompt')
            ->assertDontSee('Save workflow draft');
        $revision = $draft->revision;
        $updatedDefaults = ['size' => 'Standard_D2s_v5'];

        $this->actingAs($admin)->put(route('blueprints.studio.update', $draft), [
            'revision' => $revision,
            'label' => $draft->label,
            'category' => $draft->category,
            'description' => 'Edited inside Blueprint Studio.',
            'icon' => 'bi-database',
            'requires_approval' => '1',
            'day2_actions' => ['start', 'stop'],
            'schema' => json_encode($this->schema()),
            'defaults' => json_encode($updatedDefaults),
            'ui_hints' => json_encode(['order' => ['name', 'size']]),
            'workflow_definition' => json_encode($workflow),
            'maintenance_actions' => json_encode($draft->maintenance_actions),
        ])->assertRedirect(route('blueprints.studio', $draft))->assertSessionHasNoErrors();

        $draft->refresh();
        $this->assertSame($revision + 1, $draft->revision);
        $this->assertSame('stale', $draft->validation_status);
        $this->assertSame($updatedDefaults, $draft->defaults);
        $this->assertNotNull($draft->bundle_checksum);

        $this->actingAs($admin)->put(route('blueprints.studio.update', $draft), [
            'revision' => $revision,
            'label' => $draft->label,
            'category' => $draft->category,
            'schema' => json_encode($this->schema()),
            'defaults' => json_encode($updatedDefaults),
            'ui_hints' => '{}',
            'workflow_definition' => json_encode($workflow),
            'maintenance_actions' => json_encode($draft->maintenance_actions),
        ])->assertSessionHasErrors('revision');

        $this->actingAs($admin)->post(route('blueprints.studio.validate', $draft))->assertRedirect();
        $draft->refresh();
        $this->assertSame('passed', $draft->validation_status);
        $this->assertDatabaseHas('blueprint_validation_runs', [
            'blueprint_id' => $draft->id, 'blueprint_revision' => $draft->revision, 'status' => 'passed',
        ]);
        $this->actingAs($admin)->get(route('blueprints.studio', $draft))
            ->assertOk()
            ->assertSee('Submit for review')
            ->assertSee('publishBlueprintModal')
            ->assertSee('will be frozen for review');
    }

    public function test_deepseek_studio_proposal_is_reviewable_and_does_not_modify_the_draft(): void
    {
        config()->set('services.deepseek', ['api_key' => 'deepseek-test-key', 'url' => 'https://api.deepseek.test', 'model' => 'deepseek-chat']);
        $admin = $this->user('administrator');
        $workflow = app(WorkflowDraftAssistant::class)->generate('Build an Nginx service.');
        $blueprint = Blueprint::create([
            'name' => 'ai-studio', 'label' => 'AI Studio', 'category' => 'Applications',
            'version' => '1.1.0', 'base_version' => '1.0.0', 'status' => 'draft', 'provider' => 'azure',
            'schema' => $this->schema(), 'defaults' => ['size' => 'Standard_B2s'],
            'ui_hints' => ['order' => ['name', 'size']], 'day2_actions' => ['start'],
            'workflow_definition' => $workflow, 'maintenance_actions' => [],
        ]);
        $proposal = [
            'label' => 'AI Studio revised', 'description' => 'Proposed by DeepSeek.', 'category' => 'Applications',
            'icon' => 'bi-server', 'requires_approval' => true, 'provider' => 'azure',
            'schema' => $this->schema(), 'defaults' => ['size' => 'Standard_B2s'],
            'workflow_definition' => $workflow, 'day2_actions' => ['start', 'stop'],
        ];
        Http::fake(['https://api.deepseek.test/*' => Http::response([
            'model' => 'deepseek-chat',
            'choices' => [['message' => ['content' => json_encode(['blueprint_revision' => [
                'change_summary' => 'Revise the metadata and add a safe stop operation.',
                'changed_sections' => ['label', 'description', 'icon', 'requires_approval', 'day2_actions'],
                'blueprint_draft' => $proposal,
            ]])]]],
        ])]);

        $response = $this->actingAs($admin)->postJson(route('blueprints.studio.ai-proposal', $blueprint), [
            'prompt' => 'Add a safe stop operation while preserving the existing service.',
        ])->assertOk()
            ->assertJsonPath('generator', 'deepseek_api')
            ->assertJsonPath('proposal.label', 'AI Studio revised')
            ->assertJsonPath('changed_sections.0', 'label');

        $this->assertStringContainsString('unsaved proposal', strtolower($response->json('notice')));
        $this->assertSame('AI Studio', $blueprint->fresh()->label);
        $this->assertDatabaseHas('blueprint_ai_generations', ['blueprint_id' => $blueprint->id, 'status' => 'succeeded', 'model' => 'deepseek-chat']);
        Http::assertSent(function ($request) use ($blueprint) {
            $payload = json_decode($request['messages'][1]['content'], true);

            return $request->url() === 'https://api.deepseek.test/chat/completions'
                && $request->hasHeader('Authorization', 'Bearer deepseek-test-key')
                && $payload['intent'] === 'Add a safe stop operation while preserving the existing service.'
                && $payload['current_blueprint']['metadata']['name'] === $blueprint->name
                && $payload['current_blueprint']['spec']['workflow_definition'] == $blueprint->workflow_definition
                && $payload['contract']['response_key'] === 'blueprint_revision';
        });
    }

    public function test_deepseek_studio_normalizes_and_validates_generated_maintenance_action_labels(): void
    {
        config()->set('services.deepseek', ['api_key' => 'deepseek-test-key', 'url' => 'https://api.deepseek.test', 'model' => 'deepseek-chat']);
        $admin = $this->user('administrator');
        $workflow = app(WorkflowDraftAssistant::class)->generate('Build an Nginx service.');
        $blueprint = Blueprint::create([
            'name' => 'maintenance-ai-studio', 'label' => 'Maintenance AI Studio', 'category' => 'Applications',
            'description' => 'An Ubuntu service.', 'icon' => 'bi-server', 'requires_approval' => true,
            'version' => '1.1.0', 'base_version' => '1.0.0', 'status' => 'draft', 'provider' => 'aws',
            'schema' => $this->schema(), 'defaults' => ['size' => 't3.small'],
            'ui_hints' => ['order' => ['name', 'size']], 'day2_actions' => ['start', 'stop'],
            'workflow_definition' => $workflow, 'maintenance_actions' => [],
        ]);
        $proposal = app(BlueprintSourceService::class)->fromBlueprint($blueprint);
        $proposal['spec']['maintenance_actions'] = [[
            'key' => 'ubuntu_security_patch',
            'label' => str_repeat('Apply approved Ubuntu security patches safely and verify service health. ', 3),
            'workflow_definition' => $workflow,
        ]];
        Http::fake(['https://api.deepseek.test/*' => Http::response([
            'model' => 'deepseek-chat',
            'choices' => [['message' => ['content' => json_encode(['blueprint_revision' => [
                'change_summary' => 'Add an approved Ubuntu patch maintenance action.',
                'changed_sections' => ['maintenance_actions'],
                'blueprint_draft' => $proposal,
            ]])]]],
        ])]);

        $response = $this->actingAs($admin)->postJson(route('blueprints.studio.ai-proposal', $blueprint), [
            'prompt' => 'Add a safe Ubuntu security patch maintenance action with service verification.',
        ])->assertOk()
            ->assertJsonPath('changed_sections.0', 'maintenance_actions')
            ->assertJsonPath('proposal.maintenance_actions.0.label', 'Ubuntu Security Patch');

        $this->assertLessThanOrEqual(128, mb_strlen($response->json('proposal.maintenance_actions.0.label')));
        $this->assertNotEmpty($response->json('proposal.maintenance_actions.0.workflow_checksum'));
        $this->assertSame([], $blueprint->fresh()->maintenance_actions);
    }

    public function test_deepseek_studio_proposal_reports_an_unsaved_landing_page_workflow_change(): void
    {
        config()->set('services.deepseek', ['api_key' => 'deepseek-test-key', 'url' => 'https://api.deepseek.test', 'model' => 'deepseek-chat']);
        $admin = $this->user('administrator');
        $workflow = app(WorkflowDraftAssistant::class)->generate('Build an Nginx service.');
        $revisedWorkflow = json_decode(str_replace(
            'IntelliconOps managed web service',
            'Hello World from IntelliconOps',
            json_encode($workflow, JSON_THROW_ON_ERROR),
        ), true, 512, JSON_THROW_ON_ERROR);
        $blueprint = Blueprint::create([
            'name' => 'ai-landing-page', 'label' => 'AI Landing Page', 'category' => 'Applications',
            'description' => 'An Nginx service.', 'icon' => 'bi-server', 'requires_approval' => false,
            'version' => '1.1.0', 'base_version' => '1.0.0', 'status' => 'draft', 'provider' => 'azure',
            'schema' => $this->schema(), 'defaults' => ['size' => 'Standard_B2s'],
            'ui_hints' => ['order' => ['name', 'size']], 'day2_actions' => ['start'],
            'workflow_definition' => $workflow, 'maintenance_actions' => [],
        ]);
        $proposal = [
            'label' => $blueprint->label, 'description' => $blueprint->description, 'category' => $blueprint->category,
            'icon' => $blueprint->icon, 'requires_approval' => false, 'provider' => 'azure',
            'schema' => [
                'required' => $blueprint->schema['required'],
                'properties' => $blueprint->schema['properties'],
                'type' => $blueprint->schema['type'],
            ],
            'defaults' => $blueprint->defaults,
            'workflow_definition' => $revisedWorkflow, 'day2_actions' => $blueprint->day2_actions,
        ];
        $canonicalProposal = app(BlueprintSourceService::class)->fromBlueprint($blueprint);
        $canonicalProposal['spec']['schema'] = $proposal['schema'];
        $canonicalProposal['spec']['workflow_definition'] = $revisedWorkflow;
        Http::fake(['https://api.deepseek.test/*' => Http::response([
            'model' => 'deepseek-chat',
            'choices' => [['message' => ['content' => json_encode(['blueprint_revision' => [
                'change_summary' => 'Replace the Nginx landing page content.',
                'changed_sections' => ['workflow_definition'],
                'blueprint_draft' => $canonicalProposal,
            ]])]]],
        ])]);

        $response = $this->actingAs($admin)->postJson(route('blueprints.studio.ai-proposal', $blueprint), [
            'prompt' => 'Add a Hello World from IntelliconOps page to index.html for the nginx service.',
        ])->assertOk()
            ->assertJsonPath('changed_sections.0', 'workflow_definition')
            ->assertJsonPath('change_summary', 'Replace the Nginx landing page content.');

        $this->assertEquals($workflow, $response->json('proposal_changes.0.before'));
        $this->assertEquals($revisedWorkflow, $response->json('proposal_changes.0.after'));
        $this->assertEquals($revisedWorkflow, $response->json('proposal.workflow_definition'));
        $this->assertEquals($workflow, $blueprint->fresh()->workflow_definition);
    }

    public function test_deepseek_studio_rejects_a_valid_but_unchanged_proposal(): void
    {
        config()->set('services.deepseek', ['api_key' => 'deepseek-test-key', 'url' => 'https://api.deepseek.test', 'model' => 'deepseek-chat']);
        $admin = $this->user('administrator');
        $workflow = app(WorkflowDraftAssistant::class)->generate('Build an Nginx service.');
        $blueprint = Blueprint::create([
            'name' => 'unchanged-ai-studio', 'label' => 'AI Studio', 'category' => 'Applications',
            'description' => 'An Nginx service.', 'icon' => 'bi-server', 'requires_approval' => false,
            'version' => '1.1.0', 'base_version' => '1.0.0', 'status' => 'draft', 'provider' => 'azure',
            'schema' => $this->schema(), 'defaults' => ['size' => 'Standard_B2s'],
            'ui_hints' => ['order' => ['name', 'size']], 'day2_actions' => ['start'],
            'workflow_definition' => $workflow, 'maintenance_actions' => [],
        ]);
        $proposal = [
            'label' => $blueprint->label, 'description' => $blueprint->description, 'category' => $blueprint->category,
            'icon' => $blueprint->icon, 'requires_approval' => false, 'provider' => 'azure',
            'schema' => $blueprint->schema, 'defaults' => $blueprint->defaults,
            'workflow_definition' => $workflow, 'day2_actions' => $blueprint->day2_actions,
        ];
        Http::fake(['https://api.deepseek.test/*' => Http::response([
            'model' => 'deepseek-chat',
            'choices' => [['message' => ['content' => json_encode(['blueprint_revision' => [
                'change_summary' => 'No change was made.',
                'changed_sections' => [],
                'blueprint_draft' => $proposal,
            ]])]]],
        ])]);

        $this->actingAs($admin)->postJson(route('blueprints.studio.ai-proposal', $blueprint), [
            'prompt' => 'Make a visible landing page change while preserving the existing service.',
        ])->assertUnprocessable()
            ->assertJsonPath('errors.prompt.0', 'The AI returned a valid but unchanged Blueprint revision.');

        $this->assertDatabaseHas('blueprint_ai_generations', [
            'blueprint_id' => $blueprint->id, 'status' => 'failed',
        ]);
    }

    public function test_deepseek_studio_rejects_a_change_manifest_that_hides_an_unrelated_mutation(): void
    {
        config()->set('services.deepseek', ['api_key' => 'deepseek-test-key', 'url' => 'https://api.deepseek.test', 'model' => 'deepseek-chat']);
        $admin = $this->user('administrator');
        $workflow = app(WorkflowDraftAssistant::class)->generate('Build an Nginx service.');
        $revisedWorkflow = json_decode(str_replace(
            'IntelliconOps managed web service',
            'Hello World from IntelliconOps',
            json_encode($workflow, JSON_THROW_ON_ERROR),
        ), true, 512, JSON_THROW_ON_ERROR);
        $blueprint = Blueprint::create([
            'name' => 'hidden-ai-mutation', 'label' => 'AI Studio', 'category' => 'Applications',
            'description' => 'An Nginx service.', 'icon' => 'bi-server', 'requires_approval' => false,
            'version' => '1.1.0', 'base_version' => '1.0.0', 'status' => 'draft', 'provider' => 'azure',
            'schema' => $this->schema(), 'defaults' => ['size' => 'Standard_B2s'],
            'ui_hints' => ['order' => ['name', 'size']], 'day2_actions' => ['start'],
            'workflow_definition' => $workflow, 'maintenance_actions' => [],
        ]);
        $proposal = [
            'label' => 'Unrequested label change', 'description' => $blueprint->description, 'category' => $blueprint->category,
            'icon' => $blueprint->icon, 'requires_approval' => false, 'provider' => 'azure',
            'schema' => $blueprint->schema, 'defaults' => $blueprint->defaults,
            'workflow_definition' => $revisedWorkflow, 'day2_actions' => $blueprint->day2_actions,
        ];
        Http::fake(['https://api.deepseek.test/*' => Http::response([
            'model' => 'deepseek-chat',
            'choices' => [['message' => ['content' => json_encode(['blueprint_revision' => [
                'change_summary' => 'Replace the Nginx landing page content.',
                'changed_sections' => ['workflow_definition'],
                'blueprint_draft' => $proposal,
            ]])]]],
        ])]);

        $this->actingAs($admin)->postJson(route('blueprints.studio.ai-proposal', $blueprint), [
            'prompt' => 'Add a Hello World from IntelliconOps page to index.html for the nginx service.',
        ])->assertUnprocessable()
            ->assertJsonPath(
                'errors.changed_sections.0',
                'The AI change manifest did not exactly match the modified Blueprint sections. Declared: workflow_definition. Actual: label, workflow_definition.',
            );

        $this->assertSame('AI Studio', $blueprint->fresh()->label);
    }

    public function test_invalid_deepseek_studio_proposal_returns_json_validation_details(): void
    {
        config()->set('services.deepseek', ['api_key' => 'deepseek-test-key', 'url' => 'https://api.deepseek.test', 'model' => 'deepseek-chat']);
        $admin = $this->user('administrator');
        $workflow = app(WorkflowDraftAssistant::class)->generate('Build an Nginx service.');
        $blueprint = Blueprint::create([
            'name' => 'invalid-ai-studio', 'label' => 'AI Studio', 'category' => 'Applications',
            'version' => '1.1.0', 'base_version' => '1.0.0', 'status' => 'draft', 'provider' => 'azure',
            'schema' => $this->schema(), 'defaults' => ['size' => 'Standard_B2s'],
            'ui_hints' => ['order' => ['name', 'size']], 'day2_actions' => ['start'],
            'workflow_definition' => $workflow, 'maintenance_actions' => [],
        ]);
        $proposal = [
            'label' => 'Invalid AI revision', 'description' => 'Must be rejected.', 'category' => 'Applications',
            'icon' => 'bi-server', 'requires_approval' => true, 'provider' => 'azure',
            'schema' => $this->schema(), 'defaults' => ['size' => 'Standard_B2s', 'run_ansible' => false],
            'workflow_definition' => $workflow, 'day2_actions' => ['start'],
        ];
        Http::fake(['https://api.deepseek.test/*' => Http::response([
            'model' => 'deepseek-chat',
            'choices' => [['message' => ['content' => json_encode(['blueprint_revision' => [
                'change_summary' => 'Add a safe landing page.',
                'changed_sections' => ['label', 'description', 'icon', 'requires_approval', 'defaults'],
                'blueprint_draft' => $proposal,
            ]])]]],
        ])]);

        $this->actingAs($admin)->postJson(route('blueprints.studio.ai-proposal', $blueprint), [
            'prompt' => 'Add a safe page while preserving the existing service configuration.',
        ])->assertUnprocessable()
            ->assertJsonPath('message', 'The AI revision proposal did not pass Blueprint validation.')
            ->assertJsonPath('errors.defaults.0', 'Defaults contain unknown fields: run_ansible.');

        $this->assertDatabaseHas('blueprint_ai_generations', [
            'blueprint_id' => $blueprint->id, 'status' => 'failed',
        ]);
        $this->assertSame('AI Studio', $blueprint->fresh()->label);
    }

    public function test_job_source_redactor_hides_values_but_preserves_vault_references(): void
    {
        $redacted = app(BlueprintSourceRedactor::class)->redact([
            'database_password' => 'do-not-display',
            'secret_references' => ['database_password' => 'vault://POSTGRES_ADMIN_PASSWORD'],
            'ordinary_input' => 'appdb',
        ]);

        $this->assertSame('[REDACTED]', $redacted['database_password']);
        $this->assertSame('vault://POSTGRES_ADMIN_PASSWORD', $redacted['secret_references']['database_password']);
        $this->assertSame('appdb', $redacted['ordinary_input']);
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
}
