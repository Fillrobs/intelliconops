<?php

namespace Tests\Feature;

use App\Models\AutomationKnowledgeSource;
use App\Models\KnowledgeSourceRevision;
use App\Models\Role;
use App\Models\User;
use App\Services\Knowledge\Embedding\EmbeddingEligibilityService;
use App\Services\Knowledge\Policy\KnowledgePolicyEnforcer;
use App\Services\Knowledge\Policy\MandatoryPolicySelector;
use App\Services\Knowledge\Policy\PolicyApplicabilityContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class Phase3KnowledgePolicyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('knowledge-embedding.rollout_scopes', 'global');
    }

    public function test_governance_metadata_is_copied_to_the_immutable_revision(): void
    {
        $source = $this->policySource();
        $revision = $source->currentRevision;

        $this->assertSame('approved_internal', $revision->data_classification);
        $this->assertSame('mandatory', $revision->policy_authority);
        $this->assertSame('production', $revision->environment);
        $this->assertSame('virtual_machine', $revision->resource_type);
        $this->assertSame('ubuntu_auditd_v1', $revision->validator_key);
        $this->assertTrue(app(EmbeddingEligibilityService::class)->forRevision($revision)->eligible);
    }

    public function test_selector_fails_closed_when_required_applicability_is_unknown(): void
    {
        $policy = $this->policySource()->currentRevision;
        $selection = app(MandatoryPolicySelector::class)->select(new PolicyApplicabilityContext(
            provider: 'azure',
            osFamily: 'linux',
            environment: null,
            resourceType: 'virtual_machine',
        ));

        $this->assertTrue($selection->blocked());
        $this->assertSame($policy->id, $selection->blockers[0]['revision_id']);
        $this->assertSame('unknown_environment', $selection->blockers[0]['reason']);
    }

    public function test_auditd_policy_requires_the_complete_contract(): void
    {
        $this->policySource();
        $context = $this->context();

        $evidence = app(KnowledgePolicyEnforcer::class)->enforce($this->compliantWorkflow(), $context);
        $this->assertCount(1, $evidence);
        $this->assertSame('ubuntu_auditd_v1', $evidence[0]['validator_key']);
        $this->assertNotContains(false, $evidence[0]['checks'], true);

        $this->expectException(ValidationException::class);
        app(KnowledgePolicyEnforcer::class)->enforce($this->nonCompliantWorkflow(), $context);
    }

    public function test_conflicting_policy_authorities_block_enforcement(): void
    {
        $this->policySource();
        $this->policySource([
            'slug' => 'ubuntu-auditd-prohibition',
            'title' => 'Conflicting auditd prohibition',
            'policy_authority' => KnowledgeSourceRevision::AUTHORITY_PROHIBITED,
        ]);

        $selection = app(MandatoryPolicySelector::class)->select($this->context());
        $this->assertTrue($selection->blocked());
        $this->assertContains('conflicting_policy_authority', collect($selection->blockers)->pluck('reason')->all());
    }

    public function test_stale_and_sensitive_revisions_are_not_embedding_eligible(): void
    {
        $source = $this->policySource();
        $old = $source->currentRevision;
        $replacement = 'password=supersecretvalue123 must never leave the trust boundary.';
        $source->update([
            'content' => $replacement,
            'checksum' => hash('sha256', $replacement),
        ]);
        $source->refresh();

        $eligibility = app(EmbeddingEligibilityService::class);
        $this->assertSame('not_approved', $eligibility->forRevision($source->currentRevision)->reason);
        $this->assertSame('not_approved', $eligibility->forRevision($old->fresh())->reason);

        $source->update([
            'is_approved' => true,
            'approved_by' => $source->created_by,
            'approved_at' => now(),
        ]);
        $this->assertSame('sensitive_content_detected', $eligibility->forRevision($source->fresh()->currentRevision)->reason);
    }

    private function policySource(array $overrides = []): AutomationKnowledgeSource
    {
        $admin = User::factory()->create([
            'role_id' => Role::where('name', 'administrator')->firstOrFail()->id,
        ]);
        $content = $overrides['content'] ?? 'Ubuntu systems must install and enable auditd, persist sudoers rules, and verify the loaded audit rules.';

        return AutomationKnowledgeSource::create([
            'title' => 'Ubuntu auditd policy',
            'slug' => 'ubuntu-auditd-policy-'.str()->random(6),
            'category' => 'Security policy',
            'source_type' => 'security_policy',
            'provider' => null,
            'os_family' => 'linux',
            'environment' => 'production',
            'resource_type' => 'virtual_machine',
            'data_classification' => 'approved_internal',
            'policy_authority' => 'mandatory',
            'validator_key' => 'ubuntu_auditd_v1',
            'tags' => ['ubuntu', 'auditd'],
            'content' => $content,
            'checksum' => hash('sha256', $content),
            'is_approved' => true,
            'created_by' => $admin->id,
            'approved_by' => $admin->id,
            'approved_at' => now(),
            ...$overrides,
        ]);
    }

    private function context(): PolicyApplicabilityContext
    {
        return new PolicyApplicabilityContext('azure', 'linux', 'production', 'virtual_machine');
    }

    private function compliantWorkflow(): array
    {
        return ['version' => 1, 'steps' => [[
            'key' => 'configure_auditd',
            'name' => 'Configure auditd',
            'type' => 'ansible',
            'config' => ['playbook' => <<<'YAML'
- hosts: all
  become: true
  tasks:
    - name: Install auditd
      ansible.builtin.apt:
        name: auditd
        state: present
    - name: Persist audit rules
      ansible.builtin.copy:
        dest: /etc/audit/rules.d/intelliconops.rules
        content: |
          -w /etc/sudoers -p wa -k privileged_scope
          -w /etc/sudoers.d/ -p wa -k privileged_scope
    - name: Enable auditd
      ansible.builtin.service:
        name: auditd
        enabled: true
        state: started
    - name: Verify loaded rules
      ansible.builtin.command: auditctl -l
      changed_when: false
YAML],
        ]]];
    }

    private function nonCompliantWorkflow(): array
    {
        return ['version' => 1, 'steps' => [[
            'key' => 'configure_web',
            'name' => 'Configure web server',
            'type' => 'ansible',
            'config' => ['playbook' => '- hosts: all'."\n".'  tasks: []'],
        ]]];
    }
}
