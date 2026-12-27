<?php

namespace Tests\Feature;

use App\Models\Blueprint;
use App\Models\BlueprintAiGeneration;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BlueprintAiGenerationProvenanceTest extends TestCase
{
    use RefreshDatabase;

    public function test_blueprint_author_can_inspect_an_audited_ai_request_but_viewer_cannot(): void
    {
        $author = $this->userWithPermissions('test_blueprint_author', ['blueprints.view', 'blueprints.author']);
        $viewer = $this->userWithPermissions('blueprint_viewer_custom', ['blueprints.view']);
        $blueprint = Blueprint::create([
            'name' => 'provenance-test-blueprint',
            'label' => 'Provenance test Blueprint',
            'description' => 'Exercises protected AI request provenance.',
            'provider' => 'aws',
            'status' => 'draft',
        ]);
        $snapshot = [
            'version' => 1,
            'driver' => 'gateway',
            'description' => 'Request sent to configured LLM gateway',
            'request_body' => [
                'task' => 'create_blueprint_draft',
                'prompt' => 'Build the auditable Ubuntu web server.',
                'knowledge' => [['id' => 42, 'title' => 'Approved Linux standard']],
            ],
        ];
        $generation = BlueprintAiGeneration::create([
            'blueprint_id' => $blueprint->id,
            'user_id' => $author->id,
            'generator' => 'configured_llm_service',
            'model' => 'test-model',
            'prompt_sha256' => hash('sha256', 'Build the auditable Ubuntu web server.'),
            'output_checksum' => hash('sha256', 'output'),
            'llm_request_snapshot' => $snapshot,
            'llm_request_checksum' => hash('sha256', json_encode($snapshot, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)),
            'status' => 'succeeded',
        ]);

        $this->actingAs($author)->get(route('blueprints.show', $blueprint))
            ->assertOk()
            ->assertSee('AI generation provenance')
            ->assertSee('Build the auditable Ubuntu web server.')
            ->assertSee('blueprints.author');
        $this->actingAs($author)->get(route('blueprints.studio', $blueprint))
            ->assertOk()
            ->assertSee('AI provenance')
            ->assertSee('Generation #'.$generation->id)
            ->assertSee('Build the auditable Ubuntu web server.')
            ->assertSee('Request settings')
            ->assertSee('User intent')
            ->assertSee('Approved Automation Knowledge')
            ->assertSee('Complete request JSON')
            ->assertSee('ai-provenance-json', false);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'blueprint.ai_generation_requests_viewed',
            'auditable_id' => $blueprint->id,
        ]);

        $this->actingAs($viewer)->get(route('blueprints.show', $blueprint))
            ->assertOk()
            ->assertDontSee('AI generation provenance')
            ->assertDontSee('Build the auditable Ubuntu web server.');
        $this->actingAs($viewer)->get(route('blueprints.studio', $blueprint))
            ->assertOk()
            ->assertDontSee('data-bs-target="#studio-ai-provenance"', false)
            ->assertDontSee('Build the auditable Ubuntu web server.');
        $this->assertSame($snapshot, $generation->fresh()->llm_request_snapshot);
    }

    public function test_roles_page_offers_blueprint_authoring_and_lifecycle_permissions(): void
    {
        $admin = User::factory()->create([
            'role_id' => Role::where('name', 'administrator')->firstOrFail()->id,
        ]);

        $this->actingAs($admin)->get(route('roles.index'))
            ->assertOk()
            ->assertSee('blueprints.author')
            ->assertSee('Author Blueprints and inspect their AI generation requests')
            ->assertSee('blueprints.validate')
            ->assertSee('blueprints.publish');
    }

    private function userWithPermissions(string $name, array $permissions): User
    {
        $role = Role::create([
            'name' => $name,
            'label' => (string) str($name)->replace('_', ' ')->title(),
            'permissions' => $permissions,
            'is_system' => false,
        ]);

        return User::factory()->create(['role_id' => $role->id]);
    }
}
