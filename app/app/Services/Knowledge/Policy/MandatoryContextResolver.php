<?php

namespace App\Services\Knowledge\Policy;

class MandatoryContextResolver
{
    public function __construct(private readonly MandatoryPolicySelector $selector) {}

    public function resolve(PolicyApplicabilityContext $context): MandatoryContextResult
    {
        $selection = $this->selector->select($context);
        if ($selection->blocked()) {
            return new MandatoryContextResult([], $selection->blockers);
        }

        $permitted = array_values((array) config('knowledge-embedding.eligibility.permitted', []));
        $candidates = [];
        $blockers = [];
        foreach ($selection->policies as $policy) {
            if (! in_array($policy->data_classification, $permitted, true)) {
                $blockers[] = [
                    'revision_id' => (int) $policy->id,
                    'reason' => 'mandatory_context_ineligible_classification',
                ];

                continue;
            }

            $chunks = $policy->chunks()
                ->where('chunker_version', (string) config('knowledge-retrieval.chunker_version', '1.0.0'))
                ->where(function ($query) use ($policy): void {
                    $query->whereNull('rbac_group_id');
                    if ($policy->rbac_group_id !== null) {
                        $query->orWhere('rbac_group_id', $policy->rbac_group_id);
                    }
                })
                ->orderBy('ordinal')
                ->get();

            if ($chunks->isEmpty()) {
                $blockers[] = [
                    'revision_id' => (int) $policy->id,
                    'reason' => 'mandatory_context_unavailable',
                ];

                continue;
            }

            foreach ($chunks as $chunk) {
                if ($chunk->rbac_group_id !== $policy->rbac_group_id) {
                    continue;
                }
                $chunk->setRelation('revision', $policy);
                $candidates[] = [
                    'chunk' => $chunk,
                    'score' => 0.0,
                    'reasons' => [sprintf('applicable %s policy', $policy->policy_authority)],
                    'matched_terms' => [],
                    'matched_concepts' => [],
                    'selection_reason' => 'mandatory',
                    'policy_authority' => (string) $policy->policy_authority,
                    'validator_key' => (string) $policy->validator_key,
                    'lexical_rank' => null,
                    'lexical_score' => null,
                    'semantic_rank' => null,
                    'semantic_score' => null,
                    'semantic_distance' => null,
                    'fusion_rank' => null,
                    'fusion_score' => null,
                ];
            }

            if (! collect($candidates)->contains(
                fn (array $candidate): bool => (int) $candidate['chunk']->knowledge_source_revision_id === (int) $policy->id
            )) {
                $blockers[] = [
                    'revision_id' => (int) $policy->id,
                    'reason' => 'mandatory_context_scope_mismatch',
                ];
            }
        }

        if ($blockers !== []) {
            return new MandatoryContextResult([], $blockers);
        }

        return new MandatoryContextResult($candidates, []);
    }
}
