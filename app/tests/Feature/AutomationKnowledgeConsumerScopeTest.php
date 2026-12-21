<?php

namespace Tests\Feature;

use App\Enums\GroupRole;
use App\Models\AutomationKnowledgeSource;
use App\Models\CloudAccount;
use App\Models\KnowledgeRetrievalEvent;
use App\Models\RbacGroup;
use App\Models\Role;
use App\Models\User;
use App\Models\VirtualMachine;
use App\Models\VmGroup;
use App\Services\AutomationCompositionPlanner;
use App\Services\AutomationKnowledgeRetriever;
use App\Services\BlueprintDraftAssistant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

class AutomationKnowledgeConsumerScopeTest extends TestCase
{
    use RefreshDatabase;

    public function test_roles_that_already_reach_an_ai_consumer_keep_global_knowledge(): void
    {
        $global = $this->source($this->user('administrator'), 'Global baseline', null);
        $retriever = app(AutomationKnowledgeRetriever::class);

        $this->assertSame(
            [$global->id],
            $retriever->retrieve('guidance', 'mock', 'linux', user: $this->user('vm_owner'))->pluck('id')->all(),
        );
        $this->assertSame(
            [],
            $retriever->retrieve('guidance', 'mock', 'linux', user: $this->user('vm_viewer'))->pluck('id')->all(),
        );
    }

    public function test_day2_grounds_a_vm_owner_in_global_knowledge_and_only_the_target_overlay(): void
    {
        $admin = $this->user('administrator');
        $owner = $this->user('vm_owner');
        $account = CloudAccount::create(['name' => 'Simulator', 'provider' => 'mock', 'enabled' => true, 'created_by' => $admin->id]);
        $targetGroup = $this->vmGroup($account, $owner, 'payments');
        $otherGroup = $this->vmGroup($account, $owner, 'analytics');
        $targetTeam = $this->rbacGroup('Payments team', $owner, $targetGroup);
        $otherTeam = $this->rbacGroup('Analytics team', $owner, $otherGroup);
        $vm = VirtualMachine::create([
            'vm_group_id' => $targetGroup->id,
            'cloud_account_id' => $account->id,
            'owner_user_id' => $owner->id,
            'name' => 'payments-vm',
            'provider' => 'mock',
            'status' => 'stopped',
            'region' => 'uksouth',
            'resource_group_name' => 'payments-rg',
            'private_ip' => '10.20.0.8',
        ]);
        $global = $this->source($admin, 'Global baseline', null);
        $targetOverlay = $this->source($admin, 'Payments overlay', $targetTeam);
        $this->source($admin, 'Analytics overlay', $otherTeam);

        config([
            'knowledge-retrieval.query_service_enabled' => true,
            'services.deepseek.api_key' => 'test-key',
            'services.deepseek.model' => 'test-model',
            'services.deepseek.url' => 'https://api.deepseek.test',
        ]);
        Http::fake(['*' => Http::response(['choices' => [['message' => ['content' => json_encode(['day2_plan' => [
            'summary' => 'Restart the web service',
            'risk_level' => 'low',
            'operations' => [[
                'engine' => 'ansible',
                'description' => 'Restart nginx',
                'action' => 'service_control',
                'spec' => ['name' => 'nginx', 'state' => 'restarted'],
            ]],
            'verification' => [],
        ]])]]]])]);

        $this->actingAs($owner)
            ->postJson(route('virtual-machines.ansible-studio.preview', $vm), ['prompt' => 'Apply the restart guidance'])
            ->assertOk();

        $sent = json_decode(Http::recorded()->first()[0]['messages'][1]['content'], true);
        $this->assertEqualsCanonicalizing(
            [$global->id, $targetOverlay->id],
            array_column($sent['approved_knowledge'], 'id'),
        );
        $event = KnowledgeRetrievalEvent::firstOrFail();
        $this->assertSame('completed', $event->status);
        $this->assertSame($targetGroup->id, $event->target_vm_group_id);
    }

    public function test_blueprint_and_composition_authoring_receive_global_knowledge_only(): void
    {
        $admin = $this->user('administrator');
        $author = $this->user('vm_owner');
        $team = $this->rbacGroup('Payments team', $author);
        $global = $this->source($admin, 'Global baseline', null, 'azure');
        $this->source($admin, 'Payments overlay', $team, 'azure');

        config([
            'knowledge-retrieval.query_service_enabled' => true,
            'services.deepseek.api_key' => null,
            'services.workflow_authoring.url' => 'https://llm-gateway.test/author',
            'services.workflow_authoring.token' => 'test-token',
        ]);
        // The gateway returns nothing usable; only the grounding it was sent matters.
        Http::fake(['llm-gateway.test/*' => Http::response([])]);

        foreach ([
            fn () => app(BlueprintDraftAssistant::class)->generate('Follow the guidance', 'azure', 'linux', $author),
            fn () => app(AutomationCompositionPlanner::class)->plan('Follow the guidance', 'azure', 'linux', user: $author),
        ] as $consumer) {
            try {
                $consumer();
                $this->fail('The empty gateway response should have been rejected.');
            } catch (RuntimeException) {
            }
        }

        $this->assertCount(2, Http::recorded());
        foreach (Http::recorded() as [$request]) {
            $this->assertSame([$global->id], array_column($request['knowledge'], 'id'));
        }
        $this->assertDatabaseCount('knowledge_retrieval_events', 2);
        $this->assertSame(
            [null],
            KnowledgeRetrievalEvent::query()->distinct()->pluck('rbac_group_id')->all(),
        );
    }

    private function user(string $role): User
    {
        return User::factory()->create(['role_id' => Role::where('name', $role)->firstOrFail()->id]);
    }

    private function vmGroup(CloudAccount $account, User $owner, string $slug): VmGroup
    {
        $group = VmGroup::create([
            'name' => $slug,
            'slug' => $slug,
            'owner_user_id' => $owner->id,
            'cloud_account_id' => $account->id,
            'region' => 'uksouth',
            'resource_group_name' => $slug.'-rg',
        ]);
        $group->members()->attach($owner->id, ['role' => GroupRole::Owner->value]);

        return $group;
    }

    private function rbacGroup(string $name, User $member, ?VmGroup $vmGroup = null): RbacGroup
    {
        $group = RbacGroup::create([
            'name' => $name,
            'slug' => str($name)->slug(),
            'description' => $name.' knowledge scope.',
            'role_id' => $member->role_id,
            'is_active' => true,
        ]);
        $group->users()->attach($member);
        if ($vmGroup) {
            $group->vmGroups()->attach($vmGroup);
        }

        return $group;
    }

    private function source(User $owner, string $title, ?RbacGroup $group, ?string $provider = null): AutomationKnowledgeSource
    {
        $content = $title.' guidance';

        return AutomationKnowledgeSource::create([
            'title' => $title,
            'slug' => str($title)->slug().'-'.str()->random(5),
            'category' => 'Test standard',
            'source_type' => 'manual_standard',
            'owner_user_id' => $owner->id,
            'rbac_group_id' => $group?->id,
            'provider' => $provider,
            'os_family' => 'linux',
            'tags' => ['guidance'],
            'content' => $content,
            'checksum' => hash('sha256', $content),
            'is_approved' => true,
            'created_by' => $owner->id,
            'approved_by' => $owner->id,
            'approved_at' => now(),
        ]);
    }
}
