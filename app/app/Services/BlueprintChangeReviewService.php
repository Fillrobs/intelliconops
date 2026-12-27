<?php

namespace App\Services;

use App\Models\Blueprint;
use App\Models\BlueprintChangeReview;
use App\Models\BlueprintVersion;
use App\Models\ProvisioningJob;
use App\Models\User;
use App\Enums\JobStatus;
use App\Services\Knowledge\Policy\KnowledgePolicyEnforcer;
use App\Services\Knowledge\Policy\PolicyApplicabilityContext;
use App\Support\Audit;
use Illuminate\Support\Facades\DB;

class BlueprintChangeReviewService
{
    public function __construct(
        private readonly BlueprintSourceService $sources,
        private readonly BlueprintWorkflowValidator $workflows,
        private readonly KnowledgePolicyEnforcer $policy,
    ) {}

    public function submit(Blueprint $blueprint, User $actor, int $revision, string $checksum, ?string $comment): BlueprintChangeReview
    {
        $this->authorize($actor, 'blueprints.submit');
        $this->authorize($actor, 'blueprints.author');

        return DB::transaction(function () use ($blueprint, $actor, $revision, $checksum, $comment) {
            $draft = Blueprint::query()->lockForUpdate()->findOrFail($blueprint->id);
            abort_unless($draft->status === 'draft', 409, 'Only an editable draft can be submitted.');
            abort_if($draft->hasPendingReview(), 409, 'This draft already has a pending review.');
            $source = $this->sources->fromBlueprint($draft);
            abort_unless((int) $draft->revision === $revision && hash_equals($this->sources->checksum($source), $checksum), 409, 'The draft changed. Reload and validate the current revision.');
            abort_if($draft->versions()->where('version', $draft->version)->exists(), 409, 'This version number is already in use.');

            $validation = $draft->validationRuns()->where('blueprint_revision', $revision)
                ->where('bundle_checksum', $checksum)->orderByDesc('id')->first();
            abort_unless($validation?->status === 'passed', 409, 'The exact draft revision must pass validation before review.');
            $this->verifyModuleSources($source['spec']);

            $base = $draft->base_version ? $draft->versions()->where('version', $draft->base_version)->first() : null;
            $draft->recordDraftContributor($actor->id);
            $contributors = array_values(array_unique(array_filter([...$draft->draft_contributors, $draft->getOriginal('last_edited_by')])));
            $draft->governance_required = true;
            $draft->save();

            $review = $draft->changeReviews()->create([
                'validation_run_id' => $validation->id,
                'version' => $draft->version,
                'revision' => $revision,
                'bundle_checksum' => $checksum,
                'source_bundle' => $source,
                'base_source' => $base ? $this->sources->fromVersion($base) : null,
                'contributor_ids' => $contributors,
                'submitted_by' => $actor->id,
                'status' => BlueprintChangeReview::PENDING,
            ]);
            $this->record($review, $actor, 'submitted', $comment, 'blueprints.submit');

            return $review;
        });
    }

    public function submitAdoption(BlueprintVersion $version, User $actor, string $checksum, ?string $comment): BlueprintChangeReview
    {
        foreach (['blueprints.author', 'blueprints.submit', 'blueprints.validate'] as $permission) {
            $this->authorize($actor, $permission);
        }
        $version = $version->fresh(['blueprint']);
        $blueprint = $version->blueprint;
        $source = $this->adoptionSource($version, $checksum);
        abort_if($blueprint->hasPendingReview(), 409, 'This Blueprint already has a pending review.');
        $provenance = $this->adoptionProvenance($version);
        $validation = app(BlueprintStudioValidationService::class)->runAdoption($blueprint, $actor, $source);
        abort_unless($validation->status === 'passed', 422, 'The baseline did not pass current validation. '.$validation->error_message);

        return DB::transaction(function () use ($version, $actor, $checksum, $comment, $validation, $provenance) {
            $blueprint = Blueprint::query()->lockForUpdate()->findOrFail($version->blueprint_id);
            $locked = BlueprintVersion::query()->lockForUpdate()->findOrFail($version->id);
            $locked->setRelation('blueprint', $blueprint);
            $source = $this->adoptionSource($locked, $checksum);
            abort_if($blueprint->hasPendingReview(), 409, 'This Blueprint already has a pending review.');
            abort_unless($provenance == $this->adoptionProvenance($locked), 409, 'The baseline provenance changed during validation.');
            $contributors = array_values(array_unique(array_filter([$actor->id, $locked->created_by, $blueprint->last_edited_by, ...($blueprint->draft_contributors ?? [])])));
            $blueprint->update(['catalogue_review_required' => true, 'governance_required' => true]);
            $review = $blueprint->changeReviews()->create([
                'adoption_version_id' => $locked->id,
                'source_provenance' => $provenance,
                'validation_run_id' => $validation->id,
                'version' => $locked->version,
                'revision' => $validation->blueprint_revision,
                'bundle_checksum' => $checksum,
                'source_bundle' => $source,
                'contributor_ids' => $contributors,
                'submitted_by' => $actor->id,
                'status' => BlueprintChangeReview::PENDING,
            ]);
            $this->record($review, $actor, 'submitted', $comment, 'blueprints.submit');

            return $review;
        });
    }

    private function adoptionSource(BlueprintVersion $version, string $checksum): array
    {
        abort_unless($version->status === 'published' && $version->approved_review_id === null
            && $version->blueprint->status !== 'retired', 409, 'Only an unreviewed published baseline can be adopted.');
        $source = $this->sources->fromVersion($version);
        abort_unless(hash_equals($this->sources->checksum($source), $checksum), 409, 'The baseline changed. Reload its source before submitting.');
        $snapshot = clone $version;
        $snapshot->source_bundle = null;
        $versionFields = ['schema', 'output_schema', 'defaults', 'ui_hints', 'day2_actions', 'workflow_definition', 'maintenance_actions'];
        $storedSpec = array_intersect_key($source['spec'], array_flip($versionFields));
        $snapshotSpec = array_intersect_key($this->sources->fromVersion($snapshot)['spec'], array_flip($versionFields));
        abort_unless($this->sources->checksum($storedSpec) === $this->sources->checksum($snapshotSpec)
            && $source['metadata']['version'] === $version->version && $source['metadata']['name'] === $version->blueprint->name
            && $source['spec']['provider'] === $version->blueprint->provider, 409, 'Stored source differs from the actual version snapshot.');
        abort_if($version->workflow_checksum !== null && ! hash_equals($version->workflow_checksum, (string) $this->workflows->checksum($version->workflow_definition)), 409, 'The historical workflow checksum is inconsistent.');

        return $source;
    }

    private function adoptionProvenance(BlueprintVersion $version): array
    {
        return [
            'source' => $version->source_bundle === null ? 'reconstructed_from_version_and_current_metadata' : 'stored_version_source',
            'previous_bundle_checksum' => $version->bundle_checksum,
            'historical_created_by' => $version->created_by,
            'historical_published_at' => $version->published_at?->toIso8601String(),
            'current_metadata_editor' => $version->blueprint->last_edited_by,
            'known_metadata_contributors' => $version->blueprint->draft_contributors ?? [],
        ];
    }

    public function decide(BlueprintChangeReview $review, User $actor, string $decision, string $checksum, ?string $comment): BlueprintChangeReview
    {
        abort_unless(in_array($decision, ['approved', 'declined', 'withdrawn'], true), 422, 'Invalid review decision.');
        $permission = match ($decision) {
            'approved' => 'blueprints.approve',
            'declined' => 'blueprints.reject',
            'withdrawn' => 'blueprints.submit',
        };
        $this->authorize($actor, $permission);
        if ($decision !== 'withdrawn') {
            $this->authorize($actor, 'blueprints.review');
        }

        return DB::transaction(function () use ($review, $actor, $decision, $checksum, $comment, $permission) {
            $draft = Blueprint::query()->lockForUpdate()->findOrFail($review->blueprint_id);
            $locked = BlueprintChangeReview::query()->lockForUpdate()->findOrFail($review->id);
            abort_unless($locked->status === BlueprintChangeReview::PENDING, 409, 'This review has already been decided.');
            abort_unless(hash_equals($locked->bundle_checksum, $checksum), 409, 'The review checksum does not match.');

            if ($decision === 'withdrawn') {
                abort_unless((int) $locked->submitted_by === (int) $actor->id, 403, 'Only the submitter can withdraw this proposal.');
            } else {
                abort_if($locked->involvesContributor($actor), 403, 'A contributor cannot decide their own change review.');
            }

            if ($decision === 'approved') {
                $this->verifyModuleSources($locked->source_bundle['spec']);
                if ($locked->adoption_version_id !== null) {
                    $this->approveAdoption($draft, $locked, $actor);
                } else {
                    $this->publish($draft, $locked, $actor);
                }
            }
            $locked->update(['status' => $decision]);
            $this->record($locked, $actor, $decision, $comment, $permission);

            return $locked;
        });
    }

    public function revoke(BlueprintVersion $version, User $actor, string $checksum, string $reason): BlueprintChangeReview
    {
        $this->authorize($actor, 'blueprints.revoke');
        $this->authorize($actor, 'blueprints.review');
        abort_unless(filled(trim($reason)), 422, 'A revocation reason is required.');

        return DB::transaction(function () use ($version, $actor, $checksum, $reason) {
            Blueprint::query()->lockForUpdate()->findOrFail($version->blueprint_id);
            $version = $version->fresh();
            $review = $version->approved_review_id ? BlueprintChangeReview::query()->lockForUpdate()->find($version->approved_review_id) : null;
            abort_unless($review?->status === BlueprintChangeReview::APPROVED && hash_equals($review->bundle_checksum, $checksum)
                && hash_equals((string) $version->bundle_checksum, $checksum), 409, 'The version approval is missing, revoked or stale.');
            $review->update(['status' => BlueprintChangeReview::REVOKED]);
            $this->record($review, $actor, 'revoked', $reason, 'blueprints.revoke');
            DB::afterCommit(fn () => $this->blockRevokedJobs($version->id));

            return $review;
        });
    }

    private function blockRevokedJobs(int $versionId): void
    {
        ProvisioningJob::query()->whereHas('requestSnapshot', fn ($query) => $query->where('blueprint_version_id', $versionId))
            ->whereIn('status', [JobStatus::PendingApproval, JobStatus::PendingRelease, JobStatus::Queued, JobStatus::Running])->eachById(function (ProvisioningJob $job) {
                $cancelled = DB::transaction(function () use ($job) {
                    $locked = ProvisioningJob::query()->lockForUpdate()->findOrFail($job->id);
                    $message = 'The independent approval for this Blueprint version was revoked.';
                    if (in_array($locked->status, [JobStatus::PendingApproval, JobStatus::PendingRelease, JobStatus::Queued], true)) {
                        $locked->update(['status' => JobStatus::Cancelled, 'error' => $message, 'finished_at' => now()]);
                        if ($locked->action === 'create' && blank($locked->virtualMachine?->external_id)
                            && ! $locked->workerExecutionGrants()->whereNotNull('consumed_at')->exists()) {
                            $locked->virtualMachine?->update(['status' => 'cancelled']);
                        }
                        $locked->events()->create(['phase' => 'approval_revoked', 'level' => 'warning', 'message' => $message, 'progress' => 100, 'created_at' => now()]);

                        return true;
                    }
                    if ($locked->status === JobStatus::Running) {
                        $locked->events()->create(['phase' => 'approval_revoked', 'level' => 'warning', 'message' => $message.' Any subsequent worker operation will require valid authority.', 'created_at' => now()]);
                    }

                    return false;
                });
                if ($cancelled) {
                    app(AutomationWorkflowRunner::class)->advanceForJob($job->id);
                }
            });
    }

    private function approveAdoption(Blueprint $blueprint, BlueprintChangeReview $review, User $actor): void
    {
        $version = $blueprint->versions()->lockForUpdate()->findOrFail($review->adoption_version_id);
        $version->setRelation('blueprint', $blueprint);
        $source = $this->adoptionSource($version, $review->bundle_checksum);
        abort_unless($review->source_provenance == $this->adoptionProvenance($version)
            && hash_equals($review->bundle_checksum, $this->sources->checksum($review->source_bundle))
            && $source['metadata']['version'] === $review->version, 409, 'The baseline or its provenance changed after submission.');
        $validation = $review->validationRun;
        abort_unless($validation?->status === 'passed' && hash_equals($review->bundle_checksum, $validation->bundle_checksum), 409, 'The baseline validation is no longer valid.');
        $this->validatePublicationPolicy($blueprint, $review->source_bundle['spec'], $actor);

        $version->update([
            'source_bundle' => $review->source_bundle,
            'bundle_checksum' => $review->bundle_checksum,
            'workflow_checksum' => $this->workflows->checksum($version->workflow_definition),
            'validation_summary' => $validation->checks,
            'validated_by' => $validation->requested_by,
            'approved_review_id' => $review->id,
        ]);
        $blueprint->update(['catalogue_review_required' => true, 'governance_required' => true]);
    }

    private function publish(Blueprint $draft, BlueprintChangeReview $review, User $actor): void
    {
        $source = $this->sources->fromBlueprint($draft);
        abort_unless($draft->status === 'draft' && (int) $draft->revision === $review->revision
            && $draft->version === $review->version && hash_equals($review->bundle_checksum, $this->sources->checksum($source))
            && hash_equals($review->bundle_checksum, $this->sources->checksum($review->source_bundle)), 409, 'The reviewed draft is stale. Decline or withdraw it and submit a new review.');

        $validation = $review->validationRun;
        abort_unless($validation?->status === 'passed' && hash_equals($review->bundle_checksum, $validation->bundle_checksum), 409, 'The reviewed validation is no longer valid.');
        abort_if($draft->versions()->where('version', $review->version)->exists(), 409, 'This version already exists.');

        $spec = $review->source_bundle['spec'];
        $this->validatePublicationPolicy($draft, $spec, $actor);

        $draft->versions()->create([
            ...collect($spec)->only(['schema', 'output_schema', 'defaults', 'ui_hints', 'day2_actions', 'workflow_definition', 'maintenance_actions'])->all(),
            'version' => $review->version,
            'status' => 'published',
            'workflow_checksum' => $this->workflows->checksum($spec['workflow_definition']),
            'bundle_checksum' => $review->bundle_checksum,
            'source_bundle' => $review->source_bundle,
            'validation_summary' => $validation->checks,
            'validated_by' => $validation->requested_by,
            'approved_review_id' => $review->id,
            'created_by' => $review->submitted_by,
            'change_log' => $review->decisions()->where('decision', 'submitted')->first()?->comment,
            'published_at' => now(),
        ]);
        $draft->update(['status' => 'published', 'base_version' => null, 'governance_required' => true, 'catalogue_review_required' => true]);
    }

    private function validatePublicationPolicy(Blueprint $blueprint, array $spec, User $actor): void
    {
        if ($spec['workflow_definition'] !== null) {
            $evidence = $this->policy->enforce($spec['workflow_definition'], new PolicyApplicabilityContext(
                provider: $spec['provider'], osFamily: 'linux',
                environment: is_string($spec['defaults']['environment'] ?? null) ? $spec['defaults']['environment'] : null,
                resourceType: 'virtual_machine',
            ));
            Audit::record('blueprint.policy_validated', $blueprint, null, ['stage' => 'publication', 'policy_evidence' => $evidence], $actor->id);
        }
    }

    private function verifyModuleSources(array $spec): void
    {
        try {
            app(IacModuleSourceService::class)->verifySpec($spec);
        } catch (\RuntimeException $exception) {
            abort(409, $exception->getMessage());
        }
    }

    private function authorize(User $actor, string $permission): void
    {
        abort_unless($actor->active && $actor->hasPermission($permission), 403);
    }

    private function record(BlueprintChangeReview $review, User $actor, string $decision, ?string $comment, string $permission): void
    {
        $review->decisions()->create([
            'actor_id' => $actor->id,
            'actor_snapshot' => ['user_id' => $actor->id, 'name' => $actor->name, 'permission' => $permission, 'authority' => $actor->permissionResolution()['sources']],
            'decision' => $decision,
            'comment' => filled($comment) ? trim($comment) : null,
        ]);
        Audit::record('blueprint.change_'.$decision, $review, null, [
            'blueprint_id' => $review->blueprint_id, 'version' => $review->version, 'bundle_checksum' => $review->bundle_checksum,
        ], $actor->id);
    }
}
