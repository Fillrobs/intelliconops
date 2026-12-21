<?php

namespace Tests\Feature;

use App\Models\AutomationKnowledgeSource;
use App\Models\CloudAccount;
use App\Models\KnowledgeRetrievalEvent;
use App\Models\RbacGroup;
use App\Models\Role;
use App\Models\User;
use App\Models\VmGroup;
use App\Services\Knowledge\KnowledgeOntologyService;
use App\Services\Knowledge\KnowledgeQueryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class KnowledgeRetrievalExplanationTest extends TestCase
{
    use RefreshDatabase;

    public function test_retrieval_list_and_detail_explain_what_a_retrieval_record_is(): void
    {
        $admin = $this->userWithPermissions('*');
        $this->source($admin, 'SSH hardening standard', 'Forbid public SSH access and retain verification evidence.');
        $result = app(KnowledgeQueryService::class)->query('forbid public ssh', 'azure', 'linux', $admin, 1);

        foreach ([
            route('automation-knowledge.retrievals.index'),
            route('automation-knowledge.retrievals.show', $result->eventId),
        ] as $url) {
            $this->actingAs($admin)
                ->get($url)
                ->assertOk()
                ->assertSee('What is a retrieval record?')
                ->assertSee('data-bs-target="#knowledgeRetrievalHelp"', false)
                ->assertSee('id="knowledgeRetrievalHelp"', false)
                ->assertSee('keyed fingerprint', false)
                ->assertSee('Candidates shown in the same record are not permanently grouped together.')
                ->assertSee('The score is the search engine')
                ->assertSee('They do not edit an existing Blueprint or workflow by themselves.')
                ->assertSee('It explains why the search happened; the candidates themselves still come from Automation Knowledge.')
                ->assertSee('This explains evidence selection, not authority.');
        }
    }

    public function test_retrieval_history_records_and_filters_the_triggering_consumer(): void
    {
        $admin = $this->userWithPermissions('*');
        $this->source($admin, 'SSH hardening standard', 'Forbid public SSH access and retain verification evidence.');
        $blueprintResult = app(KnowledgeQueryService::class)->query(
            'forbid public ssh',
            'azure',
            'linux',
            $admin,
            trigger: [
                'type' => 'blueprint_revision',
                'id' => '162',
                'label' => 'Ubuntu AWS VM Blueprint revision',
            ],
        );
        app(KnowledgeQueryService::class)->query(
            'forbid public ssh',
            'azure',
            'linux',
            $admin,
            trigger: [
                'type' => 'workflow_composition',
                'id' => '91',
                'label' => 'Workflow composition plan #91',
            ],
        );

        $event = KnowledgeRetrievalEvent::findOrFail($blueprintResult->eventId);
        $this->assertSame('blueprint_revision', $event->trigger_type);
        $this->assertSame('162', $event->trigger_id);
        $this->assertSame('Ubuntu AWS VM Blueprint revision', $event->trigger_label);

        $this->actingAs($admin)
            ->get(route('automation-knowledge.retrievals.index', [
                'trigger_type' => 'blueprint_revision',
                'provider' => 'azure',
                'os_family' => 'linux',
            ]))
            ->assertOk()
            ->assertSee('Ubuntu AWS VM Blueprint revision')
            ->assertSee('#162')
            ->assertDontSee('Workflow composition plan #91');

        $this->actingAs($admin)
            ->get(route('automation-knowledge.retrievals.show', $event))
            ->assertOk()
            ->assertSee('TRIGGERED BY')
            ->assertSee('Ubuntu AWS VM Blueprint revision')
            ->assertSee('reference #162');
    }

    public function test_user_can_inspect_only_their_own_retrieval_explanations(): void
    {
        $admin = $this->userWithPermissions('*');
        $this->source($admin, 'SSH hardening standard', 'Forbid public SSH access and retain verification evidence.');
        $this->source($admin, 'SSH access procedure', 'Forbid public SSH access and record verification evidence.');
        $result = app(KnowledgeQueryService::class)->query('forbid public ssh', 'azure', 'linux', $admin, 1);
        $event = KnowledgeRetrievalEvent::findOrFail($result->eventId);

        $this->actingAs($admin)
            ->get(route('automation-knowledge.retrievals.show', $event))
            ->assertOk()
            ->assertSee('Candidates and selection reasons')
            ->assertSee('Excludes event write')
            ->assertSee('SSH hardening standard')
            ->assertSee('approved scoped lexical chunk match')
            ->assertSee('Selected')
            ->assertSee('Not selected')
            ->assertSee('Not included after ranking due to the result, context, or per-source limit.')
            ->assertDontSee('forbid public ssh');

        $reader = $this->userWithPermissions('knowledge.read');
        $this->actingAs($reader)
            ->get(route('automation-knowledge.retrievals.show', $event))
            ->assertNotFound();
    }

    public function test_overlay_excerpt_is_hidden_after_the_callers_group_access_is_removed(): void
    {
        $admin = $this->userWithPermissions('*');
        $reader = $this->userWithPermissions('knowledge.read');
        $groupRole = Role::create([
            'name' => 'explanation_overlay_role',
            'label' => 'Explanation overlay role',
            'description' => 'Scoped knowledge access.',
            'permissions' => ['knowledge.read'],
            'is_system' => false,
        ]);
        $group = RbacGroup::create([
            'name' => 'Restricted operations',
            'slug' => 'restricted-operations',
            'description' => 'Restricted operational knowledge.',
            'role_id' => $groupRole->id,
            'is_active' => true,
        ]);
        $reader->rbacGroups()->attach($group);
        $source = $this->source(
            $admin,
            'Private SSH rule',
            'Restricted rule: never expose the private SSH control token.',
            $group,
        );
        $result = app(KnowledgeQueryService::class)->query(
            'private ssh control token',
            'azure',
            'linux',
            $reader,
            rbacGroupId: $group->id,
        );
        $event = KnowledgeRetrievalEvent::findOrFail($result->eventId);
        $reader->rbacGroups()->detach($group);
        $reader->refresh();

        $this->actingAs($reader)
            ->get(route('automation-knowledge.retrievals.show', $event))
            ->assertOk()
            ->assertSee('Evidence unavailable')
            ->assertSee('Current authorised overlays: 0')
            ->assertDontSee($source->title)
            ->assertDontSee('never expose the private SSH control token');
    }

    public function test_retrieval_explanations_require_knowledge_read_permission(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->get(route('automation-knowledge.retrievals.index'))
            ->assertForbidden();

        $reader = $this->userWithPermissions('knowledge.read');
        $this->actingAs($reader)
            ->get(route('automation-knowledge.retrievals.index'))
            ->assertOk()
            ->assertSee(route('automation-knowledge.retrievals.index'));
    }

    public function test_global_evidence_does_not_expose_concept_keys_after_overlay_access_is_revoked(): void
    {
        $admin = $this->userWithPermissions('*');
        $reader = $this->userWithPermissions('knowledge.read');
        $group = RbacGroup::create([
            'name' => 'Private concept team',
            'slug' => 'private-concept-team',
            'role_id' => $reader->role_id,
            'is_active' => true,
        ]);
        $reader->rbacGroups()->attach($group);
        $global = $this->source($admin, 'Global network guidance', 'Use private network access.');
        $overlay = $this->source($admin, 'Private network guidance', 'Use private network access.', $group);
        $ontology = app(KnowledgeOntologyService::class);
        foreach ([
            [$global, 'policy:global-network', null],
            [$overlay, 'policy:private-team-network', $group->id],
        ] as [$source, $key, $groupId]) {
            $concept = $ontology->proposeConcept([
                'concept_type' => 'policy',
                'key' => $key,
                'label' => 'Private network access',
                'aliases' => ['secure connectivity'],
                'origin' => 'knowledge',
                'source_revision_id' => $source->current_revision_id,
                'rbac_group_id' => $groupId,
            ], $admin);
            $ontology->approveConcept($concept, $admin);
        }
        $result = app(KnowledgeQueryService::class)->query(
            'secure connectivity', 'azure', 'linux', $reader, rbacGroupId: $group->id,
        );
        $url = route('automation-knowledge.retrievals.show', $result->eventId);

        $this->actingAs($reader)->get($url)->assertOk()
            ->assertSee('policy:global-network')
            ->assertSee('policy:private-team-network');

        $reader->rbacGroups()->detach($group);
        $reader->refresh();
        $this->actingAs($reader)->get($url)->assertOk()
            ->assertSee($global->title)
            ->assertSee('policy:global-network')
            ->assertDontSee('policy:private-team-network');

        $reader->rbacGroups()->attach($group);
        $reader->refresh();
        $overlay->update(['is_approved' => false, 'approved_by' => null, 'approved_at' => null]);
        $this->actingAs($reader)->get($url)->assertOk()
            ->assertSee($global->title)
            ->assertSee('policy:global-network')
            ->assertDontSee('policy:private-team-network');
    }

    public function test_evidence_is_hidden_when_access_to_the_original_target_is_revoked(): void
    {
        $admin = $this->userWithPermissions('*');
        $reader = $this->userWithPermissions('knowledge.read');
        $account = CloudAccount::create([
            'name' => 'Explanation test account',
            'provider' => 'mock',
            'enabled' => true,
            'created_by' => $admin->id,
        ]);
        $target = VmGroup::create([
            'name' => 'Explanation target',
            'slug' => 'explanation-target',
            'owner_user_id' => $admin->id,
            'cloud_account_id' => $account->id,
            'region' => 'uksouth',
            'resource_group_name' => 'explanation-target-rg',
        ]);
        $target->members()->attach($reader->id, ['role' => 'viewer']);
        $source = $this->source($admin, 'Global network guidance', 'Use private network access.');
        $result = app(KnowledgeQueryService::class)->query(
            'private network access', 'azure', 'linux', $reader, targetVmGroupId: $target->id,
        );
        $url = route('automation-knowledge.retrievals.show', $result->eventId);

        $this->actingAs($reader)->get($url)->assertOk()->assertSee($source->title);
        $target->members()->detach($reader->id);
        $reader->refresh();

        $this->actingAs($reader)->get($url)->assertOk()
            ->assertSee('Evidence unavailable')
            ->assertDontSee($source->title)
            ->assertDontSee('Use private network access.');
    }

    public function test_explanation_filters_out_of_scope_concepts_from_older_retrieval_traces(): void
    {
        $admin = $this->userWithPermissions('*');
        $azure = $this->source($admin, 'Azure guidance', 'Use private network access.');
        $aws = $this->source($admin, 'AWS guidance', 'Use private network access.', provider: 'aws');
        $ontology = app(KnowledgeOntologyService::class);
        foreach ([[$azure, 'policy:azure-network'], [$aws, 'policy:aws-network']] as [$source, $key]) {
            $concept = $ontology->proposeConcept([
                'concept_type' => 'policy',
                'key' => $key,
                'label' => 'Private network access',
                'origin' => 'knowledge',
                'source_revision_id' => $source->current_revision_id,
            ], $admin);
            $ontology->approveConcept($concept, $admin);
        }
        $result = app(KnowledgeQueryService::class)->query('private network access', 'azure', 'linux', $admin);
        $event = KnowledgeRetrievalEvent::findOrFail($result->eventId);
        $trace = $event->candidate_trace;
        $trace[0]['matched_concepts'] = ['policy:azure-network', 'policy:aws-network'];
        $event->update(['candidate_trace' => $trace]);

        $this->actingAs($admin)->get(route('automation-knowledge.retrievals.show', $event))
            ->assertOk()
            ->assertSee($azure->title)
            ->assertSee('policy:azure-network')
            ->assertDontSee('policy:aws-network');
    }

    private function userWithPermissions(string ...$permissions): User
    {
        $role = Role::create([
            'name' => 'retrieval_explanation_'.str()->random(8),
            'label' => 'Retrieval explanation reader',
            'description' => 'May inspect own retrieval traces.',
            'permissions' => $permissions,
            'is_system' => false,
        ]);

        return User::factory()->create(['role_id' => $role->id]);
    }

    private function source(
        User $owner,
        string $title,
        string $content,
        ?RbacGroup $group = null,
        ?string $provider = 'azure',
    ): AutomationKnowledgeSource {
        return AutomationKnowledgeSource::create([
            'title' => $title,
            'slug' => str($title)->slug().'-'.str()->random(6),
            'category' => 'Security policy',
            'source_type' => 'security_policy',
            'owner_user_id' => $owner->id,
            'rbac_group_id' => $group?->id,
            'provider' => $provider,
            'os_family' => 'linux',
            'tags' => ['ssh', 'security'],
            'content' => $content,
            'checksum' => hash('sha256', $content),
            'is_approved' => true,
            'created_by' => $owner->id,
            'approved_by' => $owner->id,
            'approved_at' => now(),
        ]);
    }
}
