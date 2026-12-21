<?php

namespace Tests\Feature;

use App\Models\AutomationKnowledgeSource;
use App\Models\KnowledgeChunk;
use App\Models\RbacGroup;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use LogicException;
use Tests\TestCase;

class KnowledgeChunkingTest extends TestCase
{
    use RefreshDatabase;

    public function test_new_revisions_receive_scoped_versioned_chunks_without_bypassing_approval(): void
    {
        $user = User::factory()->create([
            'role_id' => Role::where('name', 'administrator')->firstOrFail()->id,
        ]);
        $group = RbacGroup::create([
            'name' => 'Platform operations',
            'slug' => 'platform-operations',
            'description' => 'Scoped platform guidance.',
            'role_id' => $user->role_id,
            'is_active' => true,
        ]);
        $content = "# Linux hardening\n\nForbid public SSH ingress and use private connectivity.\n\n## Evidence\n\nRetain the plan checksum and verification output.";
        $source = AutomationKnowledgeSource::create([
            'title' => 'Linux hardening standard',
            'slug' => 'linux-hardening-'.str()->random(6),
            'category' => 'Security standard',
            'provider' => 'azure',
            'os_family' => 'linux',
            'tags' => ['linux', 'ssh', 'evidence'],
            'rbac_group_id' => $group->id,
            'content' => $content,
            'checksum' => hash('sha256', $content),
            'is_approved' => false,
            'created_by' => $user->id,
        ]);

        $chunks = $source->currentRevision->chunks()->orderBy('ordinal')->get();

        $this->assertNotEmpty($chunks);
        $this->assertSame('1.0.0', $chunks->first()->chunker_version);
        $this->assertSame(['Linux hardening'], $chunks->first()->heading_path);
        $this->assertSame($group->id, $chunks->first()->rbac_group_id);
        $this->assertStringContainsString('Linux hardening standard', $chunks->first()->search_text);
        $this->assertStringContainsString('ssh', $chunks->first()->search_text);
        $this->assertFalse($source->is_approved);
        $this->assertSame('review_required', $source->currentRevision->state);
        $this->assertTrue(Schema::hasColumns('knowledge_chunks', ['search_text', 'search_vector']));
        $this->assertTrue(Schema::hasColumns('knowledge_retrieval_events', [
            'query_hash', 'retriever_version', 'ontology_version', 'candidate_trace',
            'resolved_scope', 'selected_chunks', 'latency_ms', 'context_checksum',
        ]));

        $this->expectException(LogicException::class);
        $chunks->first()->update(['content' => 'An in-place mutation must fail.']);
    }

    public function test_rebuild_command_is_repeatable_dry_runnable_and_resumable(): void
    {
        $user = User::factory()->create([
            'role_id' => Role::where('name', 'administrator')->firstOrFail()->id,
        ]);
        $content = 'Use approved modules, saved plans, private connectivity, and deterministic verification evidence.';
        $source = AutomationKnowledgeSource::create([
            'title' => 'Infrastructure delivery standard',
            'slug' => 'infrastructure-delivery-'.str()->random(6),
            'category' => 'OpenTofu standard',
            'provider' => null,
            'os_family' => null,
            'tags' => ['opentofu', 'approval'],
            'content' => $content,
            'checksum' => hash('sha256', $content),
            'is_approved' => true,
            'created_by' => $user->id,
            'approved_by' => $user->id,
            'approved_at' => now(),
        ]);
        $revisionId = $source->current_revision_id;
        KnowledgeChunk::query()->delete();

        $this->artisan('automation-knowledge:rebuild-chunks', [
            '--revision' => $revisionId,
            '--dry-run' => true,
            '--json' => true,
        ])
            ->expectsOutputToContain('"dry_run":true')
            ->expectsOutputToContain('"created":1')
            ->assertSuccessful();
        $this->assertDatabaseCount('knowledge_chunks', 0);

        $this->artisan('automation-knowledge:rebuild-chunks', ['--after' => $revisionId - 1, '--limit' => 1])
            ->assertSuccessful();
        $this->assertDatabaseCount('knowledge_chunks', 1);

        $this->artisan('automation-knowledge:rebuild-chunks', ['--revision' => $revisionId, '--json' => true])
            ->expectsOutputToContain('"created":0')
            ->expectsOutputToContain('"existing":1')
            ->expectsOutputToContain('"last_revision_id":'.$revisionId)
            ->assertSuccessful();
    }
}
