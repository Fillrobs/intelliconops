<?php

namespace App\Services\Knowledge\Policy;

use App\Models\KnowledgeSourceRevision;

class MandatoryPolicySelector
{
    public function select(PolicyApplicabilityContext $context): PolicySelectionResult
    {
        $policies = KnowledgeSourceRevision::query()
            ->with('source')
            ->where('state', KnowledgeSourceRevision::APPROVED)
            ->whereIn('policy_authority', [
                KnowledgeSourceRevision::AUTHORITY_MANDATORY,
                KnowledgeSourceRevision::AUTHORITY_PROHIBITED,
            ])
            ->where(fn ($query) => $query->whereNull('valid_from')->orWhere('valid_from', '<=', now()))
            ->where(fn ($query) => $query->whereNull('valid_until')->orWhere('valid_until', '>', now()))
            ->where(function ($scope) use ($context): void {
                $scope->whereNull('rbac_group_id');
                if ($context->overlayGroupIds !== []) {
                    $scope->orWhereIn('rbac_group_id', $context->overlayGroupIds);
                }
            })
            ->whereHas('source', fn ($source) => $source->whereNull('deleted_at')
                ->whereColumn('automation_knowledge_sources.current_revision_id', 'knowledge_source_revisions.id'))
            ->orderBy('id')
            ->get();

        $selected = [];
        $blockers = [];
        foreach ($policies as $policy) {
            $outcome = $this->applicability($policy, $context);
            if ($outcome === 'not_applicable') {
                continue;
            }
            if ($outcome !== 'applicable') {
                $blockers[] = ['revision_id' => (int) $policy->id, 'reason' => $outcome];

                continue;
            }
            if (! is_string($policy->validator_key) || ! array_key_exists($policy->validator_key, config('automation-knowledge.policy_validators', []))) {
                $blockers[] = ['revision_id' => (int) $policy->id, 'reason' => 'unsupported_or_missing_validator'];

                continue;
            }
            $selected[] = $policy;
        }

        foreach (collect($selected)->groupBy('validator_key') as $sameContract) {
            if ($sameContract->pluck('policy_authority')->unique()->count() > 1) {
                foreach ($sameContract as $policy) {
                    $blockers[] = ['revision_id' => (int) $policy->id, 'reason' => 'conflicting_policy_authority'];
                }
            }
        }

        return new PolicySelectionResult($selected, $this->uniqueBlockers($blockers));
    }

    private function applicability(KnowledgeSourceRevision $policy, PolicyApplicabilityContext $context): string
    {
        foreach ([
            'provider' => $context->provider,
            'os_family' => $context->osFamily,
            'environment' => $context->environment,
            'resource_type' => $context->resourceType,
        ] as $field => $actual) {
            $required = $policy->getAttribute($field);
            if ($required === null || $required === '') {
                continue;
            }
            if ($actual === null || $actual === '') {
                return 'unknown_'.$field;
            }
            if (mb_strtolower((string) $required) !== mb_strtolower($actual)) {
                return 'not_applicable';
            }
        }

        return 'applicable';
    }

    /**
     * @param  array<int, array{revision_id: int, reason: string}>  $blockers
     * @return array<int, array{revision_id: int, reason: string}>
     */
    private function uniqueBlockers(array $blockers): array
    {
        return collect($blockers)
            ->unique(fn (array $blocker): string => $blocker['revision_id'].'|'.$blocker['reason'])
            ->values()
            ->all();
    }
}
