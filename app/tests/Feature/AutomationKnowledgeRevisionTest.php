<?php

namespace Tests\Feature;

use App\Models\AutomationKnowledgeSource;
use App\Models\KnowledgeSourceRevision;
use App\Models\Role;
use App\Models\User;
use App\Services\AutomationKnowledgeRetriever;
use Illuminate\Foundation\Testing\RefreshDatabase;
use LogicException;
use Tests\TestCase;

class AutomationKnowledgeRevisionTest extends TestCase
{
    use RefreshDatabase;

    public function test_new_sources_receive_an_immutable_revision_with_matching_governance_state(): void
    {
        $admin = $this->administrator();
        $content = 'Use approved modules and preserve saved-plan evidence for every infrastructure change.';
        $source = $this->source($admin, $content, true);
        $revision = $source->currentRevision;

        $this->assertNotNull($revision);
        $this->assertSame(1, $revision->revision);
        $this->assertSame(KnowledgeSourceRevision::APPROVED, $revision->state);
        $this->assertSame($source->checksum, $revision->checksum);
        $this->assertSame($content, $revision->content);
        $this->assertSame($admin->id, $revision->owner_user_id);
        $this->assertNull($revision->rbac_group_id);

        $retrieved = app(AutomationKnowledgeRetriever::class)
            ->context(app(AutomationKnowledgeRetriever::class)->retrieve('approved modules saved plan', 'azure', 'linux'));

        $this->assertSame($source->id, $retrieved[0]['id']);
        $this->assertSame($revision->id, $retrieved[0]['source_revision_id']);
        $this->assertSame(1, $retrieved[0]['revision']);
    }

    public function test_approval_and_withdrawal_update_the_revision_lifecycle(): void
    {
        $admin = $this->administrator();

        $this->actingAs($admin)->post(route('automation-knowledge.store'), [
            'title' => 'Linux monitoring standard',
            'category' => 'Monitoring standard',
            'provider' => 'azure',
            'os_family' => 'linux',
            'tags' => 'monitoring, agent',
            'content' => 'Install only the approved monitoring agent and retain its health verification evidence.',
        ])->assertRedirect();

        $source = AutomationKnowledgeSource::firstOrFail();
        $this->assertFalse($source->is_approved);
        $this->assertSame(KnowledgeSourceRevision::REVIEW_REQUIRED, $source->currentRevision->state);

        $this->actingAs($admin)->post(route('automation-knowledge.toggle', $source))->assertRedirect();
        $source->refresh();
        $this->assertTrue($source->is_approved);
        $this->assertSame(KnowledgeSourceRevision::APPROVED, $source->currentRevision->state);
        $this->assertSame($admin->id, $source->currentRevision->approved_by);
        $this->assertNotNull($source->currentRevision->valid_from);

        $this->actingAs($admin)->post(route('automation-knowledge.toggle', $source))->assertRedirect();
        $source->refresh();
        $this->assertFalse($source->is_approved);
        $this->assertSame(KnowledgeSourceRevision::WITHDRAWN, $source->currentRevision->state);
        $this->assertNotNull($source->currentRevision->withdrawn_at);
        $this->assertNotNull($source->currentRevision->valid_until);
    }

    public function test_changed_content_without_reapproval_creates_a_review_required_revision(): void
    {
        $admin = $this->administrator();
        $source = $this->source($admin, 'Original approved standard content for Azure Linux workloads.', true);
        $first = $source->currentRevision;
        $replacement = 'Replacement approved standard content with stronger private-network requirements.';

        $source->update([
            'content' => $replacement,
            'checksum' => hash('sha256', $replacement),
        ]);
        $source->refresh();

        $this->assertCount(2, $source->revisions);
        $this->assertSame(2, $source->currentRevision->revision);
        $this->assertSame($replacement, $source->currentRevision->content);
        $this->assertSame(KnowledgeSourceRevision::REVIEW_REQUIRED, $source->currentRevision->state);
        $this->assertNull($source->currentRevision->approved_by);
        $this->assertFalse($source->is_approved);
        $this->assertSame(KnowledgeSourceRevision::SUPERSEDED, $first->fresh()->state);
        $this->assertSame($source->current_revision_id, $first->fresh()->superseded_by_id);
        $this->assertCount(0, app(AutomationKnowledgeRetriever::class)->retrieve('private-network requirements', 'azure', 'linux'));

        $this->expectException(LogicException::class);
        $first->fresh()->update(['content' => 'A forbidden in-place revision edit.']);
    }

    public function test_changed_content_with_explicit_reapproval_creates_an_approved_revision(): void
    {
        $admin = $this->administrator();
        $source = $this->source($admin, 'Original approved standard content for Azure Linux workloads.', true);
        $first = $source->currentRevision;
        $replacement = 'Re-approved replacement standard content carrying explicit approval provenance.';

        $source->update([
            'content' => $replacement,
            'checksum' => hash('sha256', $replacement),
            'approved_by' => $admin->id,
            'approved_at' => now()->addSecond(),
        ]);
        $source->refresh();

        $this->assertTrue($source->is_approved);
        $this->assertSame(2, $source->currentRevision->revision);
        $this->assertSame(KnowledgeSourceRevision::APPROVED, $source->currentRevision->state);
        $this->assertSame($admin->id, $source->currentRevision->approved_by);
        $this->assertSame(KnowledgeSourceRevision::SUPERSEDED, $first->fresh()->state);
    }

    public function test_archiving_removes_a_source_from_retrieval_but_preserves_its_revision(): void
    {
        $admin = $this->administrator();
        $source = $this->source($admin, 'Archive this approved monitoring standard without losing its evidence.', true);
        $revisionId = $source->current_revision_id;

        $this->actingAs($admin)
            ->delete(route('automation-knowledge.destroy', $source))
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertSoftDeleted('automation_knowledge_sources', ['id' => $source->id]);
        $this->assertDatabaseHas('knowledge_source_revisions', [
            'id' => $revisionId,
            'state' => KnowledgeSourceRevision::WITHDRAWN,
        ]);
        $this->assertCount(0, app(AutomationKnowledgeRetriever::class)->retrieve('monitoring standard', 'azure', 'linux'));
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'automation_knowledge.archived',
            'auditable_id' => $source->id,
        ]);
    }

    public function test_archived_sources_can_be_viewed_and_restored_for_explicit_review(): void
    {
        $admin = $this->administrator();
        $source = $this->source($admin, 'Restore this archived monitoring standard only after a fresh review.', true);

        $this->actingAs($admin)
            ->delete(route('automation-knowledge.destroy', $source))
            ->assertRedirect();

        $this->actingAs($admin)
            ->get(route('automation-knowledge.index'))
            ->assertOk()
            ->assertSee('Archived <span class="badge text-bg-secondary ms-1">1</span>', false)
            ->assertDontSee($source->title);

        $this->actingAs($admin)
            ->get(route('automation-knowledge.index', ['view' => 'archived']))
            ->assertOk()
            ->assertSee('Archived planning guidance')
            ->assertSee($source->title)
            ->assertSee('Restore for review')
            ->assertSee('excluded from AI retrieval');

        $this->actingAs($admin)
            ->post(route('automation-knowledge.restore', $source->id))
            ->assertRedirect(route('automation-knowledge.index'))
            ->assertSessionHas('success');

        $restored = AutomationKnowledgeSource::findOrFail($source->id);
        $this->assertFalse($restored->is_approved);
        $this->assertSame(KnowledgeSourceRevision::REVIEW_REQUIRED, $restored->currentRevision->state);
        $this->assertNull($restored->currentRevision->withdrawn_at);
        $this->assertCount(0, app(AutomationKnowledgeRetriever::class)->retrieve('archived monitoring standard', 'azure', 'linux'));
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'automation_knowledge.restored',
            'auditable_id' => $source->id,
        ]);

        $this->actingAs($admin)
            ->post(route('automation-knowledge.toggle', $restored))
            ->assertRedirect();

        $this->assertCount(1, app(AutomationKnowledgeRetriever::class)->retrieve('archived monitoring standard', 'azure', 'linux'));
    }

    private function administrator(): User
    {
        return User::factory()->create([
            'role_id' => Role::where('name', 'administrator')->firstOrFail()->id,
        ]);
    }

    private function source(User $user, string $content, bool $approved): AutomationKnowledgeSource
    {
        return AutomationKnowledgeSource::create([
            'title' => 'Azure infrastructure standard',
            'slug' => 'azure-infrastructure-standard-'.str()->random(6),
            'category' => 'OpenTofu standard',
            'provider' => 'azure',
            'os_family' => 'linux',
            'tags' => ['azure', 'approved', 'modules', 'monitoring'],
            'content' => $content,
            'checksum' => hash('sha256', $content),
            'is_approved' => $approved,
            'created_by' => $user->id,
            'approved_by' => $approved ? $user->id : null,
            'approved_at' => $approved ? now() : null,
        ]);
    }
}
