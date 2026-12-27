<?php

namespace Tests\Feature;

use App\Enums\JobStatus;
use App\Jobs\ProvisionVirtualMachine;
use App\Models\ApiToken;
use App\Models\Blueprint;
use App\Models\BlueprintChangeReview;
use App\Models\CloudAccount;
use App\Models\ProvisioningJob;
use App\Models\Role;
use App\Models\User;
use App\Models\VmGroup;
use App\Services\BlueprintSourceService;
use App\Services\CloudWorker;
use App\Services\WorkerExecutionGrantService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class BlueprintChangeReviewTest extends TestCase
{
    use RefreshDatabase;

    public function test_portable_import_requires_review_and_preserves_identical_local_versions(): void
    {
        $schema = ['type' => 'object', 'properties' => [], 'required' => []];
        $data = ['exported_at' => '2026-12-26', 'app_name' => 'Test', 'app_url' => 'https://example.test', 'data' => ['blueprints' => [[
            'name' => 'imported-baseline', 'label' => 'Imported baseline', 'category' => 'Compute', 'description' => null, 'icon' => null,
            'version' => '1.0.0', 'status' => 'published', 'provider' => 'mock', 'schema' => $schema,
            'versions' => [['version' => '1.0.0', 'status' => 'published', 'schema' => $schema, 'published_at' => '2026-10-01T00:00:00Z']],
        ]]]];
        $path = tempnam(sys_get_temp_dir(), 'blueprint-adoption-');
        try {
            file_put_contents($path, json_encode($data, JSON_THROW_ON_ERROR));
            $this->artisan('import:definitions', ['file' => $path, '--force' => true])->assertSuccessful();
            $blueprint = Blueprint::where('name', 'imported-baseline')->firstOrFail();
            $version = $blueprint->versions()->sole();
            $this->assertTrue($blueprint->catalogue_review_required);
            $this->assertNull($blueprint->requestableVersion());
            $this->artisan('import:definitions', ['file' => $path, '--force' => true])->assertSuccessful();
            $this->assertSame($version->id, $blueprint->versions()->sole()->id);
            $data['data']['blueprints'][0]['label'] = 'Changed incoming label';
            file_put_contents($path, json_encode($data, JSON_THROW_ON_ERROR));
            $this->artisan('import:definitions', ['file' => $path, '--force' => true])->assertFailed();
            $this->assertSame('Imported baseline', $blueprint->fresh()->label);
        } finally {
            unlink($path);
        }
    }

    public function test_catalogue_adoption_preserves_version_identity_and_history_and_requires_independent_review(): void
    {
        Queue::fake();
        $author = $this->actor('baseline-author', ['blueprints.view_any', 'blueprints.author', 'blueprints.submit', 'blueprints.validate', 'blueprints.review', 'blueprints.approve', 'virtual_machines.create']);
        $reviewer = $this->actor('baseline-reviewer', ['blueprints.view_any', 'blueprints.review', 'blueprints.approve', 'blueprints.reject']);
        $blueprint = Blueprint::create([
            'name' => 'legacy-baseline', 'label' => 'Legacy baseline', 'category' => 'Compute', 'version' => '1.0.0', 'provider' => 'mock',
            'status' => 'published', 'schema' => ['type' => 'object', 'properties' => [], 'required' => []], 'defaults' => [],
        ]);
        $previous = $blueprint->publishVersion('Historical source', $author->id);
        $blueprint->update(['version' => '1.1.0']);
        $version = $blueprint->publishVersion('Historical release', $author->id);
        $publication = $version->published_at;
        $checksum = app(BlueprintSourceService::class)->checksum(app(BlueprintSourceService::class)->fromVersion($version));
        $this->assertTrue($blueprint->fresh()->isRequestable());
        config(['governance.require_approved_versions' => true]);
        $this->assertNull($blueprint->fresh()->requestableVersion());
        $this->artisan('intelliconops:blueprint-adoption', ['--check-ready' => true])->assertFailed();
        config(['governance.require_approved_versions' => false]);
        $account = CloudAccount::create(['name' => 'Baseline simulator', 'provider' => 'mock', 'created_by' => $author->id]);
        $group = VmGroup::create(['name' => 'Baseline group', 'slug' => 'baseline-group', 'owner_user_id' => $author->id, 'cloud_account_id' => $account->id, 'region' => 'uksouth', 'resource_group_name' => 'rg-baseline']);
        $group->members()->attach($author, ['role' => 'vm_owner']);
        $blueprint->groupAccesses()->create(['vm_group_id' => $group->id, 'allowed_roles' => ['vm_owner']]);
        $this->actingAs($author)->post(route('virtual-machines.store'), [
            'blueprint_id' => $blueprint->id, 'vm_group_id' => $group->id, 'name' => 'legacy-queued',
            'size' => 'sim-medium', 'image' => 'ubuntu-24.04', 'os_disk_gb' => 32,
        ])->assertRedirect()->assertSessionHasNoErrors();
        $oldJob = ProvisioningJob::latest('id')->firstOrFail();
        $this->assertSame(JobStatus::Queued, $oldJob->status);
        $this->actingAs($author)->get(route('blueprints.adoption.index'))->assertOk()->assertSee('Legacy compatibility');
        $this->postJson(route('blueprints.adoption.submit', $version), ['bundle_checksum' => str_repeat('0', 64)])->assertConflict();
        $response = $this->postJson(route('blueprints.adoption.submit', $version), ['bundle_checksum' => $checksum, 'comment' => 'Adopt existing baseline'])->assertCreated();
        $review = BlueprintChangeReview::findOrFail($response->json('id'));
        $this->assertSame($version->id, $review->adoption_version_id);
        $this->assertNull($blueprint->fresh()->requestableVersion());
        $this->assertFalse($previous->fresh()->isExecutionEligible());
        Http::fake();
        app(CloudWorker::class)->execute($oldJob);
        Http::assertNothingSent();
        $this->assertSame(JobStatus::Failed, $oldJob->fresh()->status);
        $this->postJson(route('blueprints.reviews.decide', [$review, 'approved']), ['bundle_checksum' => $checksum])->assertForbidden();
        $this->actingAs($reviewer)->get(route('blueprints.reviews.show', $review))->assertOk()->assertSee('Catalogue baseline adoption')->assertSee('Original metadata cannot be verified.');
        $this->postJson(route('blueprints.reviews.decide', [$review, 'approved']), ['bundle_checksum' => $checksum, 'comment' => 'Validated baseline'])->assertOk()->assertJsonPath('approved_version_id', $version->id);
        $version->refresh();
        $this->assertSame($review->id, $version->approved_review_id);
        $this->assertSame($publication->toIso8601String(), $version->published_at->toIso8601String());
        $this->assertSame('Historical release', $version->change_log);
        $this->assertSame($author->id, $version->created_by);
        $this->assertSame($checksum, $version->bundle_checksum);
        $this->assertSame($version->id, $blueprint->fresh()->requestableVersion()->id);
        $this->assertFalse($previous->fresh()->isExecutionEligible());
        $this->assertSame(2, $blueprint->versions()->count());
    }

    public function test_declined_adoption_requires_fresh_review_and_rejects_changed_baseline(): void
    {
        $author = $this->actor('baseline-author', ['blueprints.view_any', 'blueprints.author', 'blueprints.submit', 'blueprints.validate']);
        $reviewer = $this->actor('baseline-reviewer', ['blueprints.review', 'blueprints.approve', 'blueprints.reject']);
        $blueprint = Blueprint::create([
            'name' => 'legacy-declined', 'label' => 'Legacy declined', 'category' => 'Compute', 'version' => '1.0.0', 'provider' => 'mock',
            'status' => 'published', 'schema' => ['type' => 'object', 'properties' => [], 'required' => []],
        ]);
        $version = $blueprint->publishVersion('Historical source', $author->id);
        $sources = app(BlueprintSourceService::class);
        $checksum = $sources->checksum($sources->fromVersion($version));
        $response = $this->actingAs($author)->postJson(route('blueprints.adoption.submit', $version), ['bundle_checksum' => $checksum])->assertCreated();
        $review = BlueprintChangeReview::findOrFail($response->json('id'));
        $this->actingAs($reviewer)->postJson(route('blueprints.reviews.decide', [$review, 'declined']), ['bundle_checksum' => $checksum, 'comment' => 'Baseline needs revision'])->assertOk();
        $this->assertNull($version->fresh()->approved_review_id);
        $this->assertNull($blueprint->fresh()->requestableVersion());
        $this->assertDatabaseHas('blueprint_change_decisions', ['blueprint_change_review_id' => $review->id, 'decision' => 'declined', 'comment' => 'Baseline needs revision']);
        $response = $this->actingAs($author)->postJson(route('blueprints.adoption.submit', $version), ['bundle_checksum' => $checksum])->assertCreated();
        $newReview = BlueprintChangeReview::findOrFail($response->json('id'));
        $blueprint->update(['description' => 'Changed historical metadata']);
        $this->actingAs($reviewer)->postJson(route('blueprints.reviews.decide', [$newReview, 'approved']), ['bundle_checksum' => $checksum])->assertConflict();
        $this->assertSame('pending', $newReview->fresh()->status);
        $this->assertNull($blueprint->fresh()->requestableVersion());
    }

    public function test_independent_reviewer_can_approve_exact_revision_with_optional_comment(): void
    {
        $author = $this->actor('author', ['blueprints.author', 'blueprints.submit', 'blueprints.validate', 'blueprints.review', 'blueprints.approve']);
        $reviewer = $this->actor('reviewer', ['blueprints.review', 'blueprints.approve', 'blueprints.reject']);
        $blueprint = $this->draft($author);
        $review = $this->submit($blueprint, $author, 'Add governed compute.');

        $this->actingAs($author)->postJson(route('blueprints.reviews.decide', [$review, 'approved']), ['bundle_checksum' => $review->bundle_checksum])->assertForbidden();
        $this->actingAs($reviewer)->get(route('blueprints.reviews.show', $review))->assertOk()->assertSee('Approve and publish')->assertSee('Add governed compute.');
        $this->actingAs($reviewer)->postJson(route('blueprints.reviews.decide', [$review, 'approved']), ['bundle_checksum' => $review->bundle_checksum, 'comment' => 'Reviewed the exact contract.'])->assertOk()->assertJsonPath('status', 'approved');

        $version = $blueprint->fresh()->requestableVersion();
        $this->assertSame($review->id, $version->approved_review_id);
        $this->assertSame($review->bundle_checksum, $version->bundle_checksum);
        $this->assertSame($review->source_bundle, app(BlueprintSourceService::class)->fromVersion($version));
        $this->assertDatabaseHas('blueprint_change_decisions', ['blueprint_change_review_id' => $review->id, 'actor_id' => $reviewer->id, 'decision' => 'approved', 'comment' => 'Reviewed the exact contract.']);
        $this->actingAs($reviewer)->postJson(route('blueprints.reviews.decide', [$review, 'declined']), ['bundle_checksum' => $review->bundle_checksum])->assertConflict();

        $this->expectException(\RuntimeException::class);
        $version->update(['defaults' => ['unexpected' => true]]);
    }

    public function test_database_protects_frozen_review_decision_and_approved_version_history(): void
    {
        $author = $this->actor('database-author', ['blueprints.author', 'blueprints.submit', 'blueprints.validate']);
        $reviewer = $this->actor('database-reviewer', ['blueprints.review', 'blueprints.approve']);
        $blueprint = $this->draft($author);
        $review = $this->submit($blueprint, $author);
        $this->actingAs($reviewer)->postJson(route('blueprints.reviews.decide', [$review, 'approved']), [
            'bundle_checksum' => $review->bundle_checksum,
        ])->assertOk();

        $decisionId = $review->decisions()->where('decision', 'approved')->sole()->id;
        $version = $blueprint->fresh()->requestableVersion();

        $this->assertDatabaseMutationRejected(fn () => DB::table('blueprint_change_reviews')
            ->where('id', $review->id)->update(['bundle_checksum' => str_repeat('0', 64)]));
        $this->assertDatabaseMutationRejected(fn () => DB::table('blueprint_change_reviews')
            ->where('id', $review->id)->delete());
        $this->assertDatabaseMutationRejected(fn () => DB::table('blueprint_change_decisions')
            ->where('id', $decisionId)->update(['comment' => 'Rewritten decision']));
        $this->assertDatabaseMutationRejected(fn () => DB::table('blueprint_change_decisions')
            ->where('id', $decisionId)->delete());
        $this->assertDatabaseMutationRejected(fn () => DB::table('blueprint_versions')
            ->where('id', $version->id)->update(['change_log' => 'Rewritten release']));
        $this->assertDatabaseMutationRejected(fn () => DB::table('blueprint_versions')
            ->where('id', $version->id)->delete());

        // Live actor foreign keys may be cleared while the retained snapshots
        // and immutable reviewed content continue to carry attribution.
        $this->assertSame(1, DB::table('blueprint_change_reviews')->where('id', $review->id)
            ->update(['submitted_by' => null]));
        $this->assertSame(1, DB::table('blueprint_change_decisions')->where('id', $decisionId)
            ->update(['actor_id' => null]));
        $this->assertSame(1, DB::table('blueprint_versions')->where('id', $version->id)
            ->update(['created_by' => null, 'validated_by' => null]));

        $this->assertSame($review->bundle_checksum, $review->fresh()->bundle_checksum);
        $this->assertDatabaseHas('blueprint_change_decisions', ['id' => $decisionId, 'actor_id' => null, 'comment' => null]);
        $this->assertDatabaseHas('blueprint_versions', ['id' => $version->id, 'approved_review_id' => $review->id, 'created_by' => null]);
    }

    public function test_decline_and_withdraw_preserve_history_without_publishing(): void
    {
        $author = $this->actor('author', ['blueprints.author', 'blueprints.submit', 'blueprints.validate']);
        $reviewer = $this->actor('reviewer', ['blueprints.review', 'blueprints.reject']);
        $blueprint = $this->draft($author);
        $review = $this->submit($blueprint, $author);
        $this->actingAs($reviewer)->postJson(route('blueprints.reviews.decide', [$review, 'declined']), ['bundle_checksum' => $review->bundle_checksum])->assertOk();
        $this->assertDatabaseHas('blueprint_change_decisions', ['blueprint_change_review_id' => $review->id, 'decision' => 'declined', 'comment' => null]);
        $this->assertNull($blueprint->fresh()->requestableVersion());
        $newReview = $this->submit($blueprint, $author);
        $this->actingAs($author)->postJson(route('blueprints.reviews.decide', [$newReview, 'withdrawn']), ['bundle_checksum' => $newReview->bundle_checksum, 'comment' => 'Rework proposal.'])->assertOk();
        $this->assertSame('withdrawn', $newReview->fresh()->status);
        $this->assertSame(2, $blueprint->changeReviews()->count());
    }

    public function test_stale_or_unvalidated_submission_and_api_without_decision_scope_are_blocked(): void
    {
        $author = $this->actor('author', ['blueprints.author', 'blueprints.submit', 'blueprints.validate']);
        $reviewer = $this->actor('reviewer', ['blueprints.review', 'blueprints.approve']);
        $blueprint = $this->draft($author);
        $this->actingAs($author)->postJson(route('blueprints.reviews.store', $blueprint), ['revision' => $blueprint->revision, 'bundle_checksum' => str_repeat('0', 64)])->assertConflict();
        $review = $this->submit($blueprint, $author);

        $raw = 'scoped-review-token';
        ApiToken::create(['user_id' => $reviewer->id, 'name' => 'Review only', 'token' => ApiToken::hashToken($raw), 'permissions' => ['blueprints.review']]);
        $this->withToken($raw)->postJson('/api/blueprint-reviews/'.$review->id.'/approved', ['bundle_checksum' => $review->bundle_checksum])->assertForbidden();

        $blueprint->update(['description' => 'Unexpected source change']);
        $this->actingAs($reviewer)->postJson(route('blueprints.reviews.decide', [$review, 'approved']), ['bundle_checksum' => $review->bundle_checksum])->assertConflict();
        $this->assertSame('pending', $review->fresh()->status);
        $this->assertNull($blueprint->fresh()->requestableVersion());
    }

    public function test_direct_build_waits_for_separate_operator_release_or_decline(): void
    {
        Queue::fake();
        $author = $this->actor('author', ['blueprints.author', 'blueprints.submit', 'blueprints.validate', 'blueprints.execute', 'virtual_machines.create']);
        $reviewer = $this->actor('reviewer', ['blueprints.review', 'blueprints.approve', 'blueprints.execute', 'virtual_machines.create']);
        $operator = $this->actor('operator', ['blueprints.execute', 'virtual_machines.create', 'virtual_machines.view', 'jobs.view']);
        $blueprint = $this->draft($author, 'mock');
        $review = $this->submit($blueprint, $author);
        $this->actingAs($reviewer)->postJson(route('blueprints.reviews.decide', [$review, 'approved']), ['bundle_checksum' => $review->bundle_checksum])->assertOk();
        $account = CloudAccount::create(['name' => 'Governance simulator', 'provider' => 'mock', 'created_by' => $author->id]);
        $group = VmGroup::create(['name' => 'Governance group', 'slug' => 'governance-group', 'owner_user_id' => $operator->id, 'cloud_account_id' => $account->id, 'region' => 'uksouth', 'resource_group_name' => 'rg-governance']);
        foreach ([$author, $reviewer, $operator] as $user) {
            $group->members()->attach($user, ['role' => 'vm_owner']);
        }
        $blueprint->groupAccesses()->create(['vm_group_id' => $group->id, 'allowed_roles' => ['vm_owner']]);

        foreach (['released', 'declined'] as $decision) {
            $this->actingAs($operator)->post(route('virtual-machines.store'), [
                'blueprint_id' => $blueprint->id, 'vm_group_id' => $group->id, 'name' => 'governed-'.$decision,
                'size' => 'sim-medium', 'image' => 'ubuntu-24.04', 'os_disk_gb' => 32,
            ])->assertRedirect()->assertSessionHasNoErrors();
            $job = ProvisioningJob::latest('id')->firstOrFail();
            $this->assertSame(JobStatus::PendingRelease, $job->status);
            app(CloudWorker::class)->execute($job);
            $this->assertSame(JobStatus::PendingRelease, $job->fresh()->status);
            $this->actingAs($author)->postJson(route('jobs.execution.decision', [$job, 'released']))->assertForbidden();
            $this->actingAs($reviewer)->postJson(route('jobs.execution.decision', [$job, 'released']))->assertForbidden();
            $this->actingAs($operator)->get(route('jobs.show', $job))->assertOk()->assertSee('Approve execution')->assertSee('Decline execution');
            $this->actingAs($operator)->postJson(route('jobs.execution.decision', [$job, $decision]), ['comment' => 'Operator '.$decision])->assertOk();
            $this->assertSame($decision === 'released' ? JobStatus::Queued : JobStatus::Rejected, $job->fresh()->status);
            $this->assertDatabaseHas('blueprint_execution_decisions', ['provisioning_job_id' => $job->id, 'actor_id' => $operator->id, 'decision' => $decision, 'comment' => 'Operator '.$decision]);
            $this->postJson(route('jobs.execution.decision', [$job, $decision]))->assertConflict();
            if ($decision === 'released') {
                Http::fake(['*/v1/jobs/execute' => function (Request $request) {
                    app(WorkerExecutionGrantService::class)->consume($request->header(WorkerExecutionGrantService::HEADER)[0]);

                    return Http::response(['result' => [
                        'status' => 'running', 'external_id' => 'mock-governed-instance', 'private_ip' => '10.0.0.20',
                    ], 'resources' => []]);
                }]);
                app(CloudWorker::class)->execute($job->fresh());
                $this->assertSame(JobStatus::Succeeded, $job->fresh()->status);
                $this->assertSame('mock-governed-instance', $job->fresh()->result['external_id']);
                Http::assertSent(fn ($request) => str_ends_with($request->url(), '/v1/jobs/execute'));
            }
        }
        Queue::assertPushed(ProvisionVirtualMachine::class, 1);
    }

    public function test_required_operational_decision_precedes_release_and_allows_empty_comment(): void
    {
        Queue::fake();
        $author = $this->actor('author', ['blueprints.author', 'blueprints.submit', 'blueprints.validate']);
        $reviewer = $this->actor('reviewer', ['blueprints.review', 'blueprints.approve']);
        $operator = $this->actor('operator', ['blueprints.execute', 'virtual_machines.create', 'jobs.approve']);
        $approver = $this->actor('operational_approver', ['jobs.approve', 'jobs.reject', 'virtual_machines.view']);
        $blueprint = $this->draft($author, 'mock', true);
        $review = $this->submit($blueprint, $author);
        $this->actingAs($reviewer)->postJson(route('blueprints.reviews.decide', [$review, 'approved']), ['bundle_checksum' => $review->bundle_checksum])->assertOk();
        $account = CloudAccount::create(['name' => 'Approval simulator', 'provider' => 'mock', 'created_by' => $author->id]);
        $group = VmGroup::create(['name' => 'Approval group', 'slug' => 'approval-group', 'owner_user_id' => $operator->id, 'cloud_account_id' => $account->id, 'region' => 'uksouth', 'resource_group_name' => 'rg-approval']);
        $group->members()->attach($operator, ['role' => 'vm_owner']);
        $group->members()->attach($approver, ['role' => 'vm_owner']);
        $blueprint->groupAccesses()->create(['vm_group_id' => $group->id, 'allowed_roles' => ['vm_owner']]);

        foreach (['approve', 'reject'] as $decision) {
            $this->actingAs($operator)->post(route('virtual-machines.store'), [
                'blueprint_id' => $blueprint->id, 'vm_group_id' => $group->id, 'name' => 'governed-'.$decision,
                'size' => 'sim-medium', 'image' => 'ubuntu-24.04', 'os_disk_gb' => 32,
            ])->assertRedirect()->assertSessionHasNoErrors();
            $job = ProvisioningJob::latest('id')->firstOrFail();
            $this->assertSame(JobStatus::PendingApproval, $job->status);
            $this->postJson(route('jobs.execution.decision', [$job, 'released']))->assertConflict();
            $this->post(route('jobs.approve', $job))->assertForbidden();
            $this->actingAs($approver)->post(route('jobs.'.$decision, $job))->assertRedirect()->assertSessionHas('success');
            $this->assertSame($decision === 'approve' ? JobStatus::PendingRelease : JobStatus::Rejected, $job->fresh()->status);
        }
        Queue::assertNotPushed(ProvisionVirtualMachine::class);
    }

    private function actor(string $name, array $permissions): User
    {
        $role = Role::create(['name' => $name, 'label' => ucfirst($name), 'permissions' => $permissions]);

        return User::factory()->create(['role_id' => $role->id, 'active' => true]);
    }

    private function draft(User $author, string $provider = 'azure', bool $requiresApproval = false): Blueprint
    {
        $blueprint = Blueprint::create([
            'name' => 'governed-test', 'label' => 'Governed test', 'category' => 'Compute', 'version' => '1.0.0', 'provider' => $provider,
            'status' => 'draft', 'schema' => ['type' => 'object', 'properties' => [], 'required' => []], 'defaults' => [],
            'requires_approval' => $requiresApproval,
            'governance_required' => true, 'draft_contributors' => [$author->id], 'last_edited_by' => $author->id,
        ]);
        $this->actingAs($author)->post(route('blueprints.studio.validate', $blueprint))->assertRedirect()->assertSessionHas('success');

        return $blueprint->fresh();
    }

    private function submit(Blueprint $blueprint, User $author, ?string $comment = null): BlueprintChangeReview
    {
        $this->actingAs($author)->postJson(route('blueprints.reviews.store', $blueprint), [
            'revision' => $blueprint->revision, 'bundle_checksum' => $blueprint->bundle_checksum, 'comment' => $comment,
        ])->assertCreated();

        return $blueprint->changeReviews()->firstOrFail();
    }

    private function assertDatabaseMutationRejected(callable $mutation): void
    {
        try {
            $mutation();
            $this->fail('Expected the database governance trigger to reject the mutation.');
        } catch (QueryException $exception) {
            $this->assertNotEmpty($exception->getMessage());
        }
    }
}
