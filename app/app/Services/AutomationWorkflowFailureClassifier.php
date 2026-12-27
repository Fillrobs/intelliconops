<?php

namespace App\Services;

use App\Enums\JobStatus;
use App\Models\ProvisioningJob;

class AutomationWorkflowFailureClassifier
{
    /** @return array{class: string, retryable: bool, reason: string} */
    public function classify(ProvisioningJob $job): array
    {
        if ($job->status === JobStatus::Rejected) {
            return $this->result('approval_rejected', false, 'The immutable execution request was rejected.');
        }
        if ($job->status === JobStatus::Cancelled) {
            return $this->result('cancelled', false, 'The execution was cancelled by an operator.');
        }
        if ($job->workerExecutionGrants()->where('authority', 'blueprint')->whereNotNull('consumed_at')->whereNull('response_received_at')->exists()) {
            return $this->result('unknown_worker_outcome', false, 'A worker claimed an execution grant without a confirmed response. Reconcile the target before requesting a new execution.');
        }

        $code = strtolower((string) $job->provider_error_code);
        $message = strtolower(implode(' ', array_filter([
            $job->error,
            is_array($job->provider_error) ? json_encode($job->provider_error) : null,
        ])));
        $combined = $code.' '.$message;

        if (($code === 'validationexception' && str_contains($combined, 'blueprint output'))
            || data_get($job->workflowRun?->context, 'output_validation.status') === 'failed') {
            return $this->result('output_contract', false, 'The Blueprint output did not satisfy its published contract.');
        }

        if (preg_match('/timeout|timed out|deadline exceeded/', $combined) === 1) {
            return $this->result('timeout', true, 'The execution exceeded a worker or Workflow timeout.');
        }
        if (preg_match('/throttl|too.?many.?requests|rate.?limit|service.?unavailable|\b429\b|\b50[0234]\b/', $combined) === 1) {
            return $this->result('transient_provider', true, 'The provider reported a retryable availability or throttling failure.');
        }
        if (preg_match('/connection|network|workerhttp|requestexception|temporar|unavailable/', $combined) === 1) {
            return $this->result('transient_worker', true, 'The worker could not complete a reliable request.');
        }

        return $this->result('terminal_execution', false, 'The Blueprint execution failed and requires operator review.');
    }

    /** @return array{class: string, retryable: bool, reason: string} */
    private function result(string $class, bool $retryable, string $reason): array
    {
        return compact('class', 'retryable', 'reason');
    }
}
