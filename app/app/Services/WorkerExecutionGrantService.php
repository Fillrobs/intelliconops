<?php

namespace App\Services;

use App\Enums\JobStatus;
use App\Models\Blueprint;
use App\Models\BlueprintChangeReview;
use App\Models\IacRun;
use App\Models\ProvisioningJob;
use App\Models\User;
use App\Models\WorkerExecutionGrant;
use App\Models\WorkflowStep;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

class WorkerExecutionGrantService
{
    public const HEADER = 'X-IntelliconOps-Execution-Grant';

    public function __construct(private readonly BlueprintExecutionReleaseService $releases, private readonly BlueprintSourceService $sources) {}

    public function post(PendingRequest $http, string $endpoint, array $payload, ?ProvisioningJob $job = null, ?WorkflowStep $step = null, ?IacRun $iacRun = null): Response
    {
        $jobId = $job?->id ?? $iacRun?->deployment?->workflowStep?->run?->job?->id;
        $key = $this->key();
        $governed = $jobId !== null && $this->releases->governed(ProvisioningJob::findOrFail($jobId));
        if ($key === null) {
            if ($jobId !== null) {
                $this->releases->verifyReleased(ProvisioningJob::findOrFail($jobId));
            }
            abort_if($governed || config('governance.require_approved_versions'), 503, 'Worker execution grants are not configured.');

            return $http->post(config('services.intelliconops_worker.url').$endpoint, $payload);
        }

        // A governed-only route also prevents a previous worker release from
        // accepting the payload while ignoring the authorisation envelope.
        $path = $governed ? '/governed'.$endpoint : $endpoint;
        $body = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        [$grant, $token] = $this->issue($path, $body, $jobId, $step?->id, $iacRun?->id);
        try {
            $response = $http->withHeaders([self::HEADER => $token])->withBody($body, 'application/json')
                ->post(config('services.intelliconops_worker.url').$path);
        } catch (ConnectionException $exception) {
            abort_if($governed, 409, 'The worker operation outcome could not be confirmed. Reconcile the target before requesting another execution.');
            throw $exception;
        }
        $grant->update(['response_received_at' => now(), 'response_status' => $response->status()]);
        abort_if($governed && $grant->fresh()->consumed_at === null, 409, 'The worker did not claim the execution grant. Further mutation is blocked.');

        return $response;
    }

    /** @return array{WorkerExecutionGrant, string} */
    public function issue(string $endpoint, string $body, ?int $jobId, ?int $stepId = null, ?string $iacRunId = null): array
    {
        $key = $this->key();
        abort_unless($key !== null, 503, 'Worker execution grants are not configured.');

        return DB::transaction(function () use ($endpoint, $body, $jobId, $stepId, $iacRunId, $key) {
            $job = $this->lockJob($jobId);
            $subject = $this->subject($endpoint, $job, $stepId, $iacRunId);
            $authority = $subject['authority'];
            abort_unless(str_starts_with($endpoint, '/governed/') === ($authority === 'blueprint'), 409, 'Worker route does not match the execution authority.');
            if ($authority === 'blueprint') {
                $this->verifyPayload($endpoint, json_decode($body, true, flags: JSON_THROW_ON_ERROR), $job, $subject);
            }
            $bodyChecksum = hash('sha256', $body);
            $operationKey = $authority === 'blueprint' ? $this->operationKey($job, $stepId, $iacRunId, $subject) : null;
            if ($operationKey !== null) {
                abort_if(WorkerExecutionGrant::where('operation_key', $operationKey)->exists(), 409, 'A grant has already been issued for this execution attempt. Reconcile its outcome before starting another attempt.');
                if ($stepId !== null && $iacRunId === null) {
                    abort_if(WorkerExecutionGrant::where('provisioning_job_id', $jobId)->where('operation_key', 'like', "job:{$jobId}:step:{$stepId}:%")
                        ->whereNotNull('consumed_at')->whereNull('response_received_at')->exists(), 409, 'A previous attempt has an unknown outcome. Reconcile the target before retrying.');
                }
            }
            $now = now();
            $expires = $now->copy()->addSeconds((int) config('governance.grant_ttl_seconds'));
            if ($authority === 'blueprint' && $job->executionDecision->effectiveExpiry()->lt($expires)) {
                $expires = $job->executionDecision->effectiveExpiry();
            }
            abort_unless($expires->getTimestamp() > $now->getTimestamp(), 409, 'Execution authority has expired.');
            $claims = [
                'v' => 1, 'aud' => 'intelliconops-worker', 'jti' => (string) Str::uuid(),
                'iat' => $now->getTimestamp(), 'exp' => $expires->getTimestamp(),
                'endpoint' => $endpoint, 'body_sha256' => $bodyChecksum, 'subject' => $subject,
            ];
            $grant = WorkerExecutionGrant::create([
                'id' => $claims['jti'], 'provisioning_job_id' => $jobId,
                'blueprint_version_id' => $subject['blueprint_version_id'] ?? null,
                'blueprint_execution_decision_id' => $subject['release_id'] ?? null,
                'operation_key' => $operationKey, 'endpoint' => $endpoint, 'authority' => $authority,
                'body_checksum' => $bodyChecksum, 'claims' => $claims, 'expires_at' => $expires,
            ]);
            $encoded = $this->base64Url(json_encode($claims, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

            return [$grant, $encoded.'.'.$this->base64Url(hash_hmac('sha256', $encoded, $key, true))];
        });
    }

    public function consume(string $token): WorkerExecutionGrant
    {
        $claims = $this->verifyToken($token);

        return DB::transaction(function () use ($claims) {
            $subject = $claims['subject'];
            $job = $this->lockJob($subject['job_id'] ?? null);
            $grant = WorkerExecutionGrant::query()->lockForUpdate()->find($claims['jti']);
            abort_unless($grant && $grant->claims == $claims && $grant->expires_at->isFuture(), 409, 'Worker execution grant is unknown or expired.');
            abort_if($grant->consumed_at !== null, 409, 'Worker execution grant has already been consumed.');
            $current = $this->subject($grant->endpoint, $job, $subject['step_id'] ?? null, $subject['iac_run_id'] ?? null);
            abort_unless($current == $subject, 409, 'The worker execution subject changed.');
            $grant->update(['consumed_at' => now()]);

            return $grant;
        });
    }

    private function lockJob(?int $id): ?ProvisioningJob
    {
        if ($id === null) {
            return null;
        }
        $job = ProvisioningJob::find($id);
        abort_unless($job, 409, 'Worker execution job is no longer available.');
        $reviewId = $job->requestSnapshot?->blueprintVersion?->approved_review_id;
        if ($reviewId !== null) {
            BlueprintChangeReview::query()->whereKey($reviewId)->lockForUpdate()->firstOrFail();
        }

        return ProvisioningJob::query()->lockForUpdate()->findOrFail($id);
    }

    private function subject(string $endpoint, ?ProvisioningJob $job, ?int $stepId, ?string $iacRunId): array
    {
        $subject = ['authority' => 'standalone', 'job_id' => $job?->id, 'step_id' => $stepId, 'iac_run_id' => $iacRunId];
        abort_if(str_ends_with($endpoint, '/jobs/execute') && $job === null, 409, 'Provider execution requires a recorded job.');
        abort_if(str_contains($endpoint, '/iac/') && $iacRunId === null, 409, 'OpenTofu execution requires a recorded run.');
        if ($job !== null) {
            $this->releases->verifyReleased($job);
            abort_unless($job->status === JobStatus::Running || ($iacRunId !== null && $job->status === JobStatus::PendingApproval && str_ends_with($endpoint, '/apply')), 409, 'The execution job is no longer active.');
            $governed = $this->releases->governed($job);
            $subject['authority'] = $governed ? 'blueprint' : ($this->releases->legacyBlueprintId($job) !== null ? 'legacy_blueprint' : 'standalone');
            if ($governed) {
                $snapshot = $job->requestSnapshot;
                $subject += [
                    'blueprint_version_id' => $snapshot->blueprint_version_id, 'bundle_checksum' => $snapshot->bundle_checksum,
                    'request_checksum' => $job->executionDecision->request_checksum, 'release_id' => $job->executionDecision->id,
                    'review_id' => $snapshot->blueprintVersion->approved_review_id, 'operator_id' => $job->executionDecision->actor_id,
                    'target_vm_id' => $job->virtual_machine_id, 'group_id' => $job->virtualMachine->vm_group_id,
                    'cloud_account_id' => $job->virtualMachine->cloud_account_id, 'provider' => $job->virtualMachine->provider,
                    'action' => $job->action, 'external_id' => $job->virtualMachine->external_id,
                    'target_host' => $job->virtualMachine->public_ip ?: $job->virtualMachine->private_ip,
                    'vm_name' => $job->virtualMachine->name, 'region' => $job->virtualMachine->region,
                    'resource_group' => $job->virtualMachine->resource_group_name,
                ];
                if (str_ends_with($endpoint, '/jobs/execute')) {
                    abort_unless($job->action === 'create' && ! collect($snapshot->workflow_definition['steps'] ?? [])->contains(fn ($step) => $step['type'] === 'opentofu'), 409, 'This Blueprint does not authorise native provider provisioning.');
                }
            }
        }
        if ($stepId !== null) {
            $step = WorkflowStep::find($stepId);
            abort_unless($step && $job && (int) $step->run->provisioning_job_id === (int) $job->id && $step->status === 'running', 409, 'The worker step is no longer active.');
            $subject['step_attempt'] = $step->attempts;
            $subject['step_key'] = $step->step_key;
            $subject['step_type'] = $step->step_type;
            if ($subject['authority'] === 'blueprint') {
                $this->verifyStep($job, $step);
            }
        }
        if ($iacRunId !== null) {
            $run = IacRun::with(['deployment.workflowStep.run', 'sourcePlan'])->find($iacRunId);
            abort_unless($run && $run->status === 'running' && $run->deployment && str_ends_with($endpoint, '/'.str_replace('_', '-', $run->operation)), 409, 'The OpenTofu operation is no longer active.');
            $deployment = $run->deployment;
            abort_unless($deployment->workflowStep?->run?->provisioning_job_id == $job?->id && $deployment->configuration_hash === $run->configuration_hash, 409, 'OpenTofu deployment or configuration changed.');
            if ($job === null && $deployment->blueprint_id !== null) {
                $blueprint = Blueprint::find($deployment->blueprint_id);
                abort_if(! $blueprint || $blueprint->catalogue_review_required || config('governance.require_approved_versions'), 409, 'A governed Blueprint execution is required for this deployment.');
                $subject['authority'] = 'legacy_blueprint';
            }
            $subject += ['deployment_id' => $deployment->id, 'deployment_key' => $deployment->working_directory_key, 'provider' => $deployment->cloud_provider,
                'configuration_hash' => $run->configuration_hash, 'plan_hash' => $run->plan_hash, 'source_plan_id' => $run->source_plan_run_id,
                'module_key' => $deployment->module_key, 'module_version' => $deployment->module_version,
                'inputs_checksum' => $this->sources->checksum($deployment->inputs ?? [])];
            if ($subject['authority'] === 'blueprint') {
                $this->verifyStep($job, $deployment->workflowStep);
                $config = $deployment->workflowStep->definition['config'];
                abort_unless($config['module_key'] === $deployment->module_key && $config['module_version'] === $deployment->module_version, 409, 'The OpenTofu module changed after review.');
                abort_unless(IacModuleSourceService::validChecksum($config['module_source_checksum'] ?? null), 409, 'The OpenTofu module source was not pinned in the reviewed Blueprint.');
                $subject['module_source_checksum'] = $config['module_source_checksum'];
                if ($run->operation === 'apply') {
                    $this->verifyPlan($job, $run);
                }
            }
        }

        return $subject;
    }

    private function verifyPayload(string $endpoint, array $payload, ProvisioningJob $job, array $subject): void
    {
        $vm = $job->virtualMachine;
        abort_unless(($payload['provider'] ?? null) === $subject['provider'], 409, 'The worker request provider changed.');
        if (str_ends_with($endpoint, '/jobs/execute')) {
            $expected = [
                'name' => $vm->name, 'external_id' => $vm->external_id, 'region' => $vm->region,
                'resource_group' => $vm->resource_group_name, 'size' => $vm->size, 'image' => $vm->image,
                'os_disk_gb' => $vm->os_disk_gb, 'network' => $vm->network,
                'run_ansible' => $job->requestSnapshot->workflow_definition === null && (bool) ($vm->metadata['run_ansible'] ?? false),
            ];
            abort_unless(($payload['job_id'] ?? null) === $job->id && ($payload['action'] ?? null) === $job->action
                && ($payload['idempotency_key'] ?? null) === $job->idempotency_key
                && $this->sources->checksum($expected) === $this->sources->checksum($payload['vm'] ?? []), 409, 'The worker provisioning request differs from the released VM.');
        } elseif (str_ends_with($endpoint, '/automation/execute')) {
            abort_unless(($payload['job_id'] ?? null) === $job->id && ($payload['host'] ?? null) === $subject['target_host']
                && ($payload['step']['key'] ?? null) === $subject['step_key'] && ($payload['step']['type'] ?? null) === $subject['step_type'], 409, 'The worker guest target or step changed.');
        } else {
            abort_unless(($payload['deployment_id'] ?? null) === $subject['deployment_key'] && ($payload['module_key'] ?? null) === $subject['module_key']
                && ($payload['module_version'] ?? null) === $subject['module_version'] && ($payload['module_source_checksum'] ?? null) === $subject['module_source_checksum']
                && $this->sources->checksum($payload['inputs'] ?? []) === $subject['inputs_checksum'], 409, 'The worker OpenTofu request changed.');
        }
    }

    private function verifyStep(ProvisioningJob $job, ?WorkflowStep $step): void
    {
        $expected = collect($job->requestSnapshot->workflow_definition['steps'] ?? [])->firstWhere('key', $step?->step_key);
        abort_unless($step && $expected && $step->step_type === $expected['type'] && $step->name === $expected['name']
            && $step->timeout_seconds === ($expected['timeout_seconds'] ?? 600) && $step->attempts <= (($expected['retries'] ?? 0) + 1)
            && $this->sources->checksum($expected) === $this->sources->checksum($step->definition ?? []), 409, 'The workflow step does not match the reviewed Blueprint.');
    }

    private function verifyPlan(ProvisioningJob $job, IacRun $run): void
    {
        $plan = $run->sourcePlan;
        $approval = $job->operationalDecisions()->where('subject_type', 'iac_plan')->where('subject_reference', $plan?->id)->where('decision', 'approved')->first();
        $actor = $approval?->actor_id ? User::find($approval->actor_id) : null;
        abort_unless($plan && $plan->approval_status === 'approved' && $plan->plan_expires_at?->isFuture()
            && $plan->plan_hash === $run->plan_hash && $plan->configuration_hash === $run->configuration_hash
            && $approval && $approval->plan_hash === $plan->plan_hash && (int) $approval->actor_id === (int) $plan->approved_by
            && $approval->request_checksum === $job->executionDecision->request_checksum
            && $actor && $actor->active && $actor->hasPermission('iac.apply') && Gate::forUser($actor)->allows('view', $job->virtualMachine), 409, 'The exact saved plan approval is no longer valid.');
    }

    private function operationKey(ProvisioningJob $job, ?int $stepId, ?string $iacRunId, array $subject): string
    {
        if ($iacRunId !== null) {
            return 'iac:'.$iacRunId;
        }
        return $stepId !== null ? "job:{$job->id}:step:{$stepId}:{$subject['step_attempt']}" : "job:{$job->id}:provider";
    }

    private function verifyToken(string $token): array
    {
        $key = $this->key();
        $parts = explode('.', $token);
        abort_unless($key !== null && count($parts) === 2 && strlen($token) <= 8192, 403, 'Invalid worker execution grant.');
        [$encoded, $signature] = $parts;
        abort_unless(hash_equals($this->base64Url(hash_hmac('sha256', $encoded, $key, true)), $signature), 403, 'Invalid worker execution grant signature.');
        $claims = json_decode(base64_decode(strtr($encoded, '-_', '+/'), true) ?: '', true);
        abort_unless(is_array($claims) && ($claims['v'] ?? null) === 1 && ($claims['aud'] ?? null) === 'intelliconops-worker'
            && is_string($claims['jti'] ?? null) && Str::isUuid($claims['jti']) && is_array($claims['subject'] ?? null)
            && is_int($claims['exp'] ?? null) && $claims['exp'] > now()->getTimestamp(), 403, 'Invalid or expired worker execution grant.');

        return $claims;
    }

    private function key(): ?string
    {
        $key = config('governance.worker_signing_key');
        if (blank($key)) {
            return null;
        }
        abort_unless(is_string($key) && strlen($key) >= 32 && ! hash_equals((string) config('services.intelliconops_worker.token'), $key), 503, 'Worker grant signing requires a separate strong key.');

        return $key;
    }

    private function base64Url(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}
