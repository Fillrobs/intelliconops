<?php

namespace App\Services\Knowledge\Policy;

use App\Models\KnowledgeSourceRevision;
use Illuminate\Validation\ValidationException;

class KnowledgePolicyEnforcer
{
    public function __construct(
        private readonly MandatoryPolicySelector $selector,
        private readonly AuditdPolicyValidator $auditd,
    ) {}

    /** @return array<int, array{revision_id: int, validator_key: string, authority: string, passed: bool, checks: array<string, bool>}> */
    public function enforce(array $workflow, PolicyApplicabilityContext $context): array
    {
        $selection = $this->selector->select($context);
        if ($selection->blocked()) {
            $reasons = collect($selection->blockers)->pluck('reason')->unique()->implode(', ');
            throw ValidationException::withMessages([
                'knowledge_policy' => 'Applicable policy could not be determined safely: '.$reasons.'.',
            ]);
        }

        $evidence = [];
        foreach ($selection->policies as $policy) {
            $result = match ($policy->validator_key) {
                'ubuntu_auditd_v1' => $this->auditd->validate($workflow),
                default => throw ValidationException::withMessages([
                    'knowledge_policy' => "Policy revision {$policy->id} uses an unsupported validator.",
                ]),
            };
            $compliant = $policy->policy_authority === KnowledgeSourceRevision::AUTHORITY_PROHIBITED
                ? ! $result['passed']
                : $result['passed'];
            if (! $compliant) {
                throw ValidationException::withMessages([
                    'knowledge_policy' => "Workflow failed {$policy->policy_authority} policy revision {$policy->id} ({$policy->validator_key}).",
                ]);
            }
            $evidence[] = [
                'revision_id' => (int) $policy->id,
                'validator_key' => (string) $policy->validator_key,
                'authority' => (string) $policy->policy_authority,
                'passed' => true,
                'checks' => $result['checks'],
            ];
        }

        return $evidence;
    }
}
