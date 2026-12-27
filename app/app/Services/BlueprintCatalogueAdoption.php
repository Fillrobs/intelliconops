<?php

namespace App\Services;

use App\Models\AutomationWorkflowVersionStep;
use App\Models\BlueprintVersion;

class BlueprintCatalogueAdoption
{
    public function __construct(private readonly BlueprintSourceService $sources) {}

    public function inventory(): array
    {
        return BlueprintVersion::query()->with(['blueprint', 'approvedReview'])
            ->where('status', 'published')->orderBy('blueprint_id')->orderBy('version')->get()
            ->map(function (BlueprintVersion $version) {
                $blueprint = $version->blueprint;
                $latestReview = $blueprint->changeReviews()->where('adoption_version_id', $version->id)->first();
                $pending = $latestReview?->status === 'pending';
                $checksum = $this->sources->checksum($this->sources->fromVersion($version));
                $validation = $blueprint->validationRuns()->where('bundle_checksum', $checksum)->orderByDesc('id')->first();
                $status = match (true) {
                    $version->approvedReview?->status === 'approved' => 'approved',
                    $version->approvedReview?->status === 'revoked' => 'revoked',
                    $pending => 'pending',
                    default => 'unreviewed',
                };

                return [
                    'id' => $version->id, 'blueprint_id' => $blueprint->id, 'name' => $blueprint->name,
                    'label' => $blueprint->label, 'version' => $version->version,
                    'status' => $status, 'execution_eligible' => $version->isExecutionEligible(),
                    'review_required' => (bool) $blueprint->catalogue_review_required,
                    'current_catalogue_version' => $blueprint->status !== 'retired' && $version->version === ($blueprint->status === 'draft' ? $blueprint->base_version : $blueprint->version),
                    'bundle_checksum' => $checksum,
                    'validation_status' => $validation?->status ?? 'not_validated',
                    'source_provenance' => $version->approvedReview?->source_provenance['source'] ?? ($version->source_bundle === null ? 'reconstructed_from_version_and_current_metadata' : 'stored_version_source'),
                    'review_id' => $version->approved_review_id ?? $latestReview?->id,
                    'review_status' => $version->approvedReview?->status ?? $latestReview?->status,
                    'review_submitter_id' => $version->approvedReview?->submitted_by ?? $latestReview?->submitted_by,
                    'workflow_references' => AutomationWorkflowVersionStep::query()->where('blueprint_version_id', $version->id)->whereHas('version', fn ($query) => $query->where('status', 'published'))->count(),
                    'can_submit' => $status === 'unreviewed' && $blueprint->status !== 'retired' && ! $blueprint->hasPendingReview(),
                ];
            })->all();
    }
}
