<?php

namespace App\Services;

use App\Enums\JobStatus;
use App\Models\BlueprintExecutionObservation;
use App\Models\ProvisioningJob;
use App\Support\Audit;
use Illuminate\Support\Facades\DB;
use Throwable;

class BlueprintExecutionEvidenceService
{
    private const PROVIDER_FIELDS = ['name', 'region', 'size', 'os_disk_gb', 'status'];

    public function __construct(private readonly BlueprintSourceService $sources) {}

    public function captureBefore(ProvisioningJob $job, CloudWorker $worker): void
    {
        if ($job->executionDecision?->decision !== 'released' || $job->executionObservations()->where('phase', 'before')->exists()) {
            return;
        }
        $provider = $this->observeProvider($job, $worker, []);
        $this->record($job, 'before', $provider['status'], ['provider' => $provider, 'health_checks' => []]);
    }

    public function captureAfter(ProvisioningJob $job, CloudWorker $worker): void
    {
        $job = $job->fresh();
        if (! $job || $job->executionDecision?->decision !== 'released'
            || ! in_array($job->status, [JobStatus::Succeeded, JobStatus::Failed, JobStatus::Cancelled, JobStatus::Rejected], true)
            || $job->executionObservations()->where('phase', 'after')->exists()) {
            return;
        }

        // A failed observation must not change the infrastructure operation's outcome or cause it to run again.
        try {
            $params = $job->requestSnapshot->request_params;
            $expected = $job->action === 'create'
                ? array_intersect_key($params, array_flip(['name', 'region', 'size', 'os_disk_gb']))
                : [];
            $expected['status'] = 'running';
            $provider = $this->observeProvider($job, $worker, $expected);
            $health = $this->healthChecks($job);
            $statuses = [$provider['status'], ...array_column($health, 'status')];
            $status = match (true) {
                in_array('mismatch', $statuses, true) => 'mismatch',
                $job->status !== JobStatus::Succeeded => 'inconclusive',
                $job->action !== 'create' && $health === [] => 'inconclusive',
                collect($statuses)->every(fn ($value) => $value === 'verified') => 'verified',
                collect($statuses)->every(fn ($value) => $value === 'unavailable') => 'unavailable',
                default => 'inconclusive',
            };
            $this->record($job, 'after', $status, ['provider' => $provider, 'health_checks' => $health]);
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    private function observeProvider(ProvisioningJob $job, CloudWorker $worker, array $expected): array
    {
        $vm = $job->virtualMachine;
        $base = ['source' => 'provider_read', 'provider' => $vm?->provider, 'expected' => $expected, 'observed' => [], 'checks' => []];
        if (! $vm?->cloudAccount?->enabled || blank($vm->external_id)) {
            return [...$base, 'status' => 'unavailable', 'reason' => 'No active account and recorded provider resource identity are available.'];
        }
        // The current AWS drift implementation uses a fixed region/profile, and GCP is
        // not implemented. Do not issue a read against an unverified account or region.
        if ($vm->provider !== 'azure') {
            return [...$base, 'status' => 'unavailable', 'reason' => 'Independent provider observation is currently supported for Azure only.'];
        }
        try {
            $response = $worker->detectDrift($vm->cloudAccount, $vm->only(['external_id', 'resource_group_name', 'name']), null, 30);
        } catch (Throwable) {
            return [...$base, 'status' => 'unavailable', 'reason' => 'The read-only provider request failed.'];
        }
        if (! ($response['ok'] ?? false) || ($response['identity_verified'] ?? false) !== true || ! is_string($response['external_id'] ?? null)
            || strcasecmp($vm->external_id, $response['external_id']) !== 0 || ! is_array($response['observed_state'] ?? null)) {
            return [...$base, 'status' => 'unavailable', 'reason' => 'The provider did not return an observation for the recorded resource.'];
        }
        $observed = $this->safeFields($response['observed_state']);
        $checks = [];
        foreach ($expected as $field => $value) {
            $actual = $observed[$field] ?? null;
            $checks[$field] = ['expected' => $value, 'observed' => $actual, 'status' => $actual === null || $actual === 'unknown' ? 'inconclusive' : ($actual === $value ? 'verified' : 'mismatch')];
        }
        $statuses = array_column($checks, 'status');

        return [...$base, 'observed' => $observed, 'checks' => $checks, 'status' => match (true) {
            $observed === [] => 'unavailable',
            $expected === [] => 'observed',
            in_array('mismatch', $statuses, true) => 'mismatch',
            in_array('inconclusive', $statuses, true) => 'inconclusive',
            default => 'verified',
        }];
    }

    private function safeFields(array $state): array
    {
        return collect($state)->only(self::PROVIDER_FIELDS)->filter(fn ($value) => is_int($value) || is_string($value))
            ->map(fn ($value) => is_string($value) ? str($value)->limit(255, '')->toString() : $value)->all();
    }

    private function healthChecks(ProvisioningJob $job): array
    {
        $checks = [];
        foreach ($job->workflowRun?->steps()->where('step_type', 'health_check')->orderBy('sequence')->get() ?? [] as $step) {
            $config = $step->definition['config'] ?? [];
            $expectedStatus = $config['expected_status'] ?? 200;
            $expectedContent = isset($config['expected_content']);
            $observedStatus = data_get($step->outputs, 'details.http_status');
            $contentConfirmed = data_get($step->outputs, 'details.content_confirmed');
            $status = match (true) {
                $step->status === 'skipped' => 'not_applicable',
                $step->status !== 'succeeded' || ! is_int($observedStatus) => 'inconclusive',
                $observedStatus !== $expectedStatus || ($expectedContent && $contentConfirmed !== true) => 'mismatch',
                default => 'verified',
            };
            $checks[] = ['source' => 'worker_http_health_check', 'step_key' => $step->step_key, 'status' => $status,
                'expected_http_status' => $expectedStatus, 'observed_http_status' => is_int($observedStatus) ? $observedStatus : null,
                'expected_content_check' => $expectedContent, 'content_confirmed' => is_bool($contentConfirmed) ? $contentConfirmed : null];
        }

        return $checks;
    }

    private function record(ProvisioningJob $job, string $phase, string $status, array $details): void
    {
        DB::transaction(function () use ($job, $phase, $status, $details) {
            $locked = ProvisioningJob::query()->lockForUpdate()->findOrFail($job->id);
            if ($locked->executionObservations()->where('phase', $phase)->exists()) {
                return;
            }
            $at = now();
            $payload = ['schema_version' => 1, 'job_id' => $locked->id, 'execution_decision_id' => $locked->executionDecision->id,
                'blueprint_version_id' => $locked->requestSnapshot->blueprint_version_id, 'bundle_checksum' => $locked->requestSnapshot->bundle_checksum,
                'request_checksum' => $locked->executionDecision->request_checksum, 'target_vm_id' => $locked->virtual_machine_id,
                'phase' => $phase, 'operational_status' => $locked->status->value, 'verification_status' => $status,
                'observed_at' => $at->toIso8601String(), ...$details];
            $observation = $locked->executionObservations()->create(['blueprint_execution_decision_id' => $locked->executionDecision->id,
                'phase' => $phase, 'verification_status' => $status, 'payload' => $payload,
                'payload_checksum' => $this->sources->checksum($payload), 'observed_at' => $at]);
            Audit::record('blueprint.execution_observed', $observation, null, ['job_id' => $locked->id, 'phase' => $phase, 'verification_status' => $status, 'payload_checksum' => $observation->payload_checksum]);
        });
    }

    public function manifest(ProvisioningJob $job): array
    {
        $job->loadMissing(['requestSnapshot.blueprintVersion.approvedReview.decisions', 'executionDecision', 'executionObservations', 'operationalDecisions', 'workerExecutionGrants']);
        $review = $job->requestSnapshot?->blueprintVersion?->approvedReview;
        $decision = $job->executionDecision;
        $manifest = [
            'schema_version' => 1, 'job_id' => $job->id, 'operational_status' => $job->status->value,
            'blueprint_version_id' => $job->requestSnapshot?->blueprint_version_id, 'bundle_checksum' => $job->requestSnapshot?->bundle_checksum,
            'target_vm_id' => $job->virtual_machine_id, 'requested_by' => $job->requested_by,
            'review_id' => $review?->id, 'review_decisions' => $review?->decisions->map(fn ($entry) => ['decision' => $entry->decision, 'actor' => $entry->actor_snapshot, 'at' => $entry->created_at->toIso8601String()])->all() ?? [],
            'operational_decisions' => $job->operationalDecisions->map(fn ($entry) => ['subject' => $entry->subject_type, 'subject_reference' => $entry->subject_reference, 'decision' => $entry->decision, 'actor' => $entry->actor_snapshot, 'request_checksum' => $entry->request_checksum, 'plan_hash' => $entry->plan_hash, 'at' => $entry->created_at->toIso8601String()])->all(),
            'operator_decision' => $decision ? ['id' => $decision->id, 'decision' => $decision->decision, 'actor' => $decision->actor_snapshot, 'request_checksum' => $decision->request_checksum, 'at' => $decision->created_at->toIso8601String(), 'expires_at' => $decision->decision === 'released' ? $decision->effectiveExpiry()->toIso8601String() : null] : null,
            'worker_grants' => $job->workerExecutionGrants->map(fn ($grant) => [
                'id' => $grant->id, 'endpoint' => $grant->endpoint, 'body_checksum' => $grant->body_checksum,
                'subject' => $grant->claims['subject'], 'issued_at' => $grant->created_at->toIso8601String(),
                'expires_at' => $grant->expires_at->toIso8601String(), 'consumed_at' => $grant->consumed_at?->toIso8601String(),
                'response_received_at' => $grant->response_received_at?->toIso8601String(), 'response_status' => $grant->response_status,
            ])->all(),
            'free_text_comments_included' => false,
            'observations' => $job->executionObservations->map(fn (BlueprintExecutionObservation $observation) => ['payload' => $observation->payload, 'checksum' => $observation->payload_checksum])->all(),
        ];

        return [...$manifest, 'manifest_checksum' => $this->sources->checksum($manifest)];
    }
}
