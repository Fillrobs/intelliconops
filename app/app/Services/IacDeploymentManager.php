<?php

namespace App\Services;

use App\Enums\JobStatus;
use App\Jobs\ApplyIacPlan;
use App\Models\Blueprint;
use App\Models\CloudAccount;
use App\Models\IacDeployment;
use App\Models\IacLock;
use App\Models\IacRun;
use App\Models\User;
use App\Models\VirtualMachine;
use App\Support\Audit;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

class IacDeploymentManager
{
    public function __construct(
        private CloudWorker $worker,
        private IacConfigurationHasher $hasher,
    ) {}

    /**
     * Persist deployment attributes without advancing the "updated" timestamp.
     *
     * Validate, plan, drift and destroy-plan runs are read-only checks and must
     * not make a deployment appear recently modified in the OpenTofu index.
     */
    private function persistWithoutTouch(IacDeployment $deployment, array $attributes): void
    {
        $deployment->timestamps = false;
        try {
            $deployment->update($attributes);
        } finally {
            $deployment->timestamps = true;
        }
    }

    public function create(User $user, array $data): IacDeployment
    {
        if (isset($data['blueprint_id']) && ! isset($data['workflow_step_id'])) {
            $blueprint = Blueprint::find($data['blueprint_id']);
            abort_if($blueprint?->governance_required || config('governance.require_approved_versions'), 409, 'Use a governed Blueprint execution to create this deployment.');
        }
        $account = CloudAccount::findOrFail($data['cloud_account_id']);
        if (in_array($data['module_key'], ['aws/linux_vm', 'azure/linux_vm', 'gcp/linux_vm'], true)) {
            $moduleProvider = str($data['module_key'])->before('/')->toString();
            if ($account->provider !== $moduleProvider) {
                throw new \InvalidArgumentException('The Linux VM module requires a matching cloud account.');
            }
            $data['inputs']['associate_public_ip'] = filter_var(
                $data['inputs']['associate_public_ip'] ?? false,
                FILTER_VALIDATE_BOOLEAN,
            );
            $data['inputs']['root_volume_gb'] = (int) ($data['inputs']['root_volume_gb'] ?? 32);
            $metadataKey = $data['module_key'] === 'gcp/linux_vm' ? 'labels' : 'tags';
            $filtered = array_filter(
                $data['inputs'][$metadataKey] ?? [],
                fn ($value) => is_string($value) && $value !== '',
            );
            // Drop empty metadata so it is not serialised as a JSON array []; the
            // worker requires an object for tags/labels.
            if ($filtered === []) {
                unset($data['inputs'][$metadataKey]);
            } else {
                $data['inputs'][$metadataKey] = $filtered;
            }
        }
        $configuration = [
            'provider' => $account->provider,
            'module_key' => $data['module_key'],
            'module_version' => $data['module_version'],
            'inputs' => $data['inputs'] ?? [],
        ];

        return DB::transaction(function () use ($account, $configuration, $data, $user) {
            $deployment = IacDeployment::create([
                ...$data,
                'execution_engine' => 'opentofu',
                'cloud_provider' => $account->provider,
                'state_backend_type' => 'local',
                'status' => 'draft',
                'working_directory_key' => (string) Str::uuid(),
                'inputs' => $data['inputs'] ?? [],
                'configuration_hash' => $this->hasher->hash($configuration),
                'created_by' => $user->id,
            ]);
            Audit::record('iac.deployment.created', $deployment, null, $this->deploymentAuditPayload($deployment));

            return $deployment;
        });
    }

    public function updateInputs(IacDeployment $deployment, User $user, array $inputs): IacDeployment
    {
        return DB::transaction(function () use ($deployment, $user, $inputs) {
            $locked = IacDeployment::whereKey($deployment->id)->lockForUpdate()->firstOrFail();
            if ($this->hasActiveLock($locked)) {
                throw new \RuntimeException('Deployment currently has another infrastructure operation in progress.');
            }

            $before = $locked->inputs ?? [];
            $configuration = [
                'provider' => $locked->cloud_provider,
                'module_key' => $locked->module_key,
                'module_version' => $locked->module_version,
                'inputs' => $inputs,
            ];
            $configurationHash = $this->hasher->hash($configuration);
            if (hash_equals($locked->configuration_hash, $configurationHash)) {
                return $locked;
            }
            $linkedJob = $locked->workflowStep?->run?->job;
            abort_if($linkedJob && app(BlueprintExecutionReleaseService::class)->governed($linkedJob), 409, 'Governed deployment inputs are frozen. Submit a new Blueprint execution.');

            $locked->runs()->where('operation', 'plan')
                ->where('approval_status', 'awaiting_approval')
                ->update(['approval_status' => 'superseded']);
            $locked->update([
                'inputs' => $inputs,
                'configuration_hash' => $configurationHash,
                'status' => 'ready',
            ]);
            Audit::record('iac.deployment.inputs_updated', $locked, $before, [
                'inputs' => $inputs,
                'configuration_hash' => $configurationHash,
                'updated_by' => $user->id,
            ]);

            return $locked->fresh();
        });
    }

    /** @return array{run: IacRun, ok: bool, transport_error: bool, conflict: bool} */
    public function validate(IacDeployment $deployment, User $user): array
    {
        $run = $deployment->runs()->create([
            'operation' => 'validate',
            'status' => 'running',
            'started_by' => $user->id,
            'started_at' => now(),
            'configuration_hash' => $deployment->configuration_hash,
        ]);
        Audit::record('iac.validation.started', $run, null, [
            'deployment_id' => $deployment->id,
            'operation' => 'validate',
            'configuration_hash' => $deployment->configuration_hash,
        ]);
        if (! $this->acquireLock($deployment, $run, $user, 'validate', 360)) {
            return $this->lockedOutcome($run, $deployment, 'validate');
        }

        try {
            $result = $this->worker->validateIacDeployment($deployment->loadMissing('cloudAccount'));
            $ok = (bool) ($result['ok'] ?? false);
            $lastStep = collect($result['steps'] ?? [])->filter()->last();
            $run->update([
                'status' => $ok ? 'succeeded' : 'failed',
                'finished_at' => now(),
                'exit_code' => is_array($lastStep) ? ($lastStep['exit_code'] ?? null) : null,
                'opentofu_version' => $result['opentofu_version'] ?? null,
                'error_code' => $result['error_code'] ?? null,
                'error_summary' => $ok ? null : $this->errorSummary($result),
                'result' => $this->sanitizedResult($result),
            ]);
            $this->persistWithoutTouch($deployment, [
                'status' => $ok ? 'ready' : 'failed',
                'last_successful_run_id' => $ok ? $run->id : $deployment->last_successful_run_id,
            ]);
            Audit::record('iac.validation.completed', $run, null, [
                'deployment_id' => $deployment->id,
                'status' => $run->status,
                'error_code' => $run->error_code,
                'opentofu_version' => $run->opentofu_version,
            ]);

            return ['run' => $run->fresh(), 'ok' => $ok, 'transport_error' => false, 'conflict' => false];
        } catch (Throwable $exception) {
            $run->update([
                'status' => 'failed',
                'finished_at' => now(),
                'error_code' => 'IAC_WORKER_ERROR',
                'error_summary' => Str::limit($exception->getMessage(), 1000, ''),
            ]);
            $this->persistWithoutTouch($deployment, ['status' => 'failed']);
            Audit::record('iac.validation.failed', $run, null, [
                'deployment_id' => $deployment->id,
                'status' => 'failed',
                'error_code' => 'IAC_WORKER_ERROR',
            ]);

            return ['run' => $run->fresh(), 'ok' => false, 'transport_error' => true, 'conflict' => false];
        } finally {
            $this->releaseLock($deployment, $run);
        }
    }

    /** @return array{run: IacRun, ok: bool, transport_error: bool, conflict: bool} */
    public function plan(IacDeployment $deployment, User $user): array
    {
        $run = $deployment->runs()->create([
            'operation' => 'plan',
            'status' => 'running',
            'started_by' => $user->id,
            'started_at' => now(),
            'configuration_hash' => $deployment->configuration_hash,
        ]);
        Audit::record('iac.plan.started', $run, null, [
            'deployment_id' => $deployment->id,
            'configuration_hash' => $deployment->configuration_hash,
        ]);
        if (! $this->acquireLock($deployment, $run, $user, 'plan', 720)) {
            return $this->lockedOutcome($run, $deployment, 'plan');
        }

        try {
            $result = $this->worker->planIacDeployment($deployment->loadMissing('cloudAccount'), $run);
            $ok = (bool) ($result['ok'] ?? false);
            $plan = $this->sanitizedPlan($result['plan'] ?? []);
            $summary = $plan['summary'];
            $lastStep = collect($result['steps'] ?? [])->filter()->last();
            if ($ok && ! preg_match('/^[a-f0-9]{64}$/', (string) ($result['plan_hash'] ?? ''))) {
                throw new \RuntimeException('Worker returned an invalid saved plan hash.');
            }
            $run->update([
                'status' => $ok ? 'succeeded' : 'failed',
                'finished_at' => now(),
                'exit_code' => is_array($lastStep) ? ($lastStep['exit_code'] ?? null) : null,
                'opentofu_version' => $result['opentofu_version'] ?? null,
                'plan_hash' => $ok ? $result['plan_hash'] : null,
                'add_count' => $summary['add'],
                'change_count' => $summary['change'],
                'destroy_count' => $summary['destroy'],
                'replace_count' => $summary['replace'],
                'risk_level' => $plan['risk']['level'],
                'approval_status' => $ok ? 'awaiting_approval' : null,
                'plan_expires_at' => $ok ? now()->addMinutes(max(1, config('iac.plan_ttl_minutes', 30))) : null,
                'error_code' => $result['error_code'] ?? null,
                'error_summary' => $ok ? null : $this->errorSummary($result),
                'result' => $this->sanitizedPlanResult($result, $plan),
                'saved_plan_reference' => $ok ? $this->artifactReference($result['saved_plan_reference'] ?? null) : null,
                'plan_json_reference' => $ok ? $this->artifactReference($result['plan_json_reference'] ?? null) : null,
            ]);
            if ($ok) {
                $deployment->runs()->where('operation', 'plan')->where('id', '!=', $run->id)
                    ->where('approval_status', 'awaiting_approval')
                    ->update(['approval_status' => 'superseded']);
            }
            $this->persistWithoutTouch($deployment, ['status' => $ok ? 'awaiting_approval' : 'failed']);
            Audit::record('iac.plan.completed', $run, null, [
                'deployment_id' => $deployment->id,
                'status' => $run->status,
                'summary' => $summary,
                'risk_level' => $run->risk_level,
                'plan_hash' => $run->plan_hash,
                'plan_expires_at' => $run->plan_expires_at?->toIso8601String(),
            ]);

            return ['run' => $run->fresh(), 'ok' => $ok, 'transport_error' => false, 'conflict' => false];
        } catch (Throwable $exception) {
            $run->update([
                'status' => 'failed',
                'finished_at' => now(),
                'error_code' => 'IAC_WORKER_ERROR',
                'error_summary' => Str::limit($exception->getMessage(), 1000, ''),
            ]);
            $this->persistWithoutTouch($deployment, ['status' => 'failed']);
            Audit::record('iac.plan.failed', $run, null, [
                'deployment_id' => $deployment->id,
                'status' => 'failed',
                'error_code' => 'IAC_WORKER_ERROR',
            ]);

            return ['run' => $run->fresh(), 'ok' => false, 'transport_error' => true, 'conflict' => false];
        } finally {
            $this->releaseLock($deployment, $run);
        }
    }

    /** @return array{run: IacRun, ok: bool, transport_error: bool, conflict: bool, drift_status: string|null} */
    public function drift(IacDeployment $deployment, User $user): array
    {
        if (! in_array($deployment->status, ['active', 'drifted'], true)
            || ! $deployment->resources()->exists()) {
            throw new \InvalidArgumentException('Drift checks require an applied OpenTofu deployment with managed resources.');
        }

        $run = $deployment->runs()->create([
            'operation' => 'drift',
            'status' => 'running',
            'started_by' => $user->id,
            'started_at' => now(),
            'configuration_hash' => $deployment->configuration_hash,
        ]);
        Audit::record('iac.drift.started', $run, null, [
            'deployment_id' => $deployment->id,
            'configuration_hash' => $deployment->configuration_hash,
        ]);
        if (! $this->acquireLock($deployment, $run, $user, 'drift', 720)) {
            return [
                ...$this->lockedOutcome($run, $deployment, 'drift'),
                'drift_status' => null,
            ];
        }

        try {
            $result = $this->worker->driftIacDeployment($deployment->loadMissing('cloudAccount'), $run);
            $ok = (bool) ($result['ok'] ?? false);
            $plan = $this->sanitizedPlan($result['plan'] ?? []);
            $summary = $plan['summary'];
            $lastStep = collect($result['steps'] ?? [])->filter()->last();
            $hasDrift = array_sum($summary) > 0;
            $driftStatus = $ok ? ($hasDrift ? 'drifted' : 'in_sync') : null;
            $run->update([
                'status' => $ok ? 'succeeded' : 'failed',
                'finished_at' => now(),
                'exit_code' => is_array($lastStep) ? ($lastStep['exit_code'] ?? null) : null,
                'opentofu_version' => $result['opentofu_version'] ?? null,
                'add_count' => $summary['add'],
                'change_count' => $summary['change'],
                'destroy_count' => $summary['destroy'],
                'replace_count' => $summary['replace'],
                'risk_level' => $plan['risk']['level'],
                'error_code' => $result['error_code'] ?? null,
                'error_summary' => $ok ? null : $this->errorSummary($result),
                'result' => $this->sanitizedPlanResult($result, $plan),
                'plan_json_reference' => $ok
                    ? $this->artifactReference($result['plan_json_reference'] ?? null)
                    : null,
            ]);
            if ($ok) {
                $this->persistWithoutTouch($deployment, ['status' => $hasDrift ? 'drifted' : 'active']);
                $deployment->virtualMachine()->update(['drift_status' => $driftStatus]);
            }
            Audit::record('iac.drift.completed', $run, null, [
                'deployment_id' => $deployment->id,
                'status' => $run->status,
                'drift_status' => $driftStatus,
                'summary' => $summary,
                'risk_level' => $run->risk_level,
            ]);

            return [
                'run' => $run->fresh(),
                'ok' => $ok,
                'transport_error' => false,
                'conflict' => false,
                'drift_status' => $driftStatus,
            ];
        } catch (Throwable $exception) {
            $run->update([
                'status' => 'failed',
                'finished_at' => now(),
                'error_code' => 'IAC_WORKER_ERROR',
                'error_summary' => Str::limit($exception->getMessage(), 1000, ''),
            ]);
            Audit::record('iac.drift.failed', $run, null, [
                'deployment_id' => $deployment->id,
                'error_code' => 'IAC_WORKER_ERROR',
            ]);

            return [
                'run' => $run->fresh(),
                'ok' => false,
                'transport_error' => true,
                'conflict' => false,
                'drift_status' => null,
            ];
        } finally {
            $this->releaseLock($deployment, $run);
        }
    }

    /** @return array{run: IacRun, ok: bool, transport_error: bool, conflict: bool} */
    public function destroyPlan(IacDeployment $deployment, User $user): array
    {
        if (! in_array($deployment->status, ['active', 'drifted'], true)
            || ! $deployment->resources()->exists()) {
            throw new \InvalidArgumentException('Destroy planning requires an applied OpenTofu deployment with managed resources.');
        }

        $run = $deployment->runs()->create([
            'operation' => 'destroy_plan',
            'status' => 'running',
            'started_by' => $user->id,
            'started_at' => now(),
            'configuration_hash' => $deployment->configuration_hash,
        ]);
        Audit::record('iac.destroy_plan.started', $run, null, ['deployment_id' => $deployment->id]);
        if (! $this->acquireLock($deployment, $run, $user, 'destroy_plan', 720)) {
            return $this->lockedOutcome($run, $deployment, 'destroy_plan');
        }

        try {
            $result = $this->worker->planIacDestroy($deployment->loadMissing('cloudAccount'), $run);
            $ok = (bool) ($result['ok'] ?? false);
            $plan = $this->sanitizedPlan($result['plan'] ?? []);
            $summary = $plan['summary'];
            if ($ok && ($summary['destroy'] < 1 || $summary['add'] > 0 || $summary['replace'] > 0)) {
                $ok = false;
                $result['error_code'] = 'IAC_DESTROY_PLAN_INVALID';
            }
            if ($ok && ! preg_match('/^[a-f0-9]{64}$/', (string) ($result['plan_hash'] ?? ''))) {
                throw new \RuntimeException('Worker returned an invalid saved destroy plan hash.');
            }
            $lastStep = collect($result['steps'] ?? [])->filter()->last();
            $run->update([
                'status' => $ok ? 'succeeded' : 'failed',
                'finished_at' => now(),
                'exit_code' => is_array($lastStep) ? ($lastStep['exit_code'] ?? null) : null,
                'opentofu_version' => $result['opentofu_version'] ?? null,
                'plan_hash' => $ok ? $result['plan_hash'] : null,
                'add_count' => $summary['add'],
                'change_count' => $summary['change'],
                'destroy_count' => $summary['destroy'],
                'replace_count' => $summary['replace'],
                'risk_level' => 'critical',
                'approval_status' => $ok ? 'awaiting_approval' : null,
                'plan_expires_at' => $ok ? now()->addMinutes(max(1, config('iac.plan_ttl_minutes', 30))) : null,
                'error_code' => $result['error_code'] ?? null,
                'error_summary' => $ok ? null : $this->errorSummary($result),
                'result' => $this->sanitizedPlanResult($result, $plan),
                'saved_plan_reference' => $ok ? $this->artifactReference($result['saved_plan_reference'] ?? null) : null,
                'plan_json_reference' => $ok ? $this->artifactReference($result['plan_json_reference'] ?? null) : null,
            ]);
            if ($ok) {
                $deployment->runs()->where('operation', 'destroy_plan')->where('id', '!=', $run->id)
                    ->where('approval_status', 'awaiting_approval')->update(['approval_status' => 'superseded']);
                $this->persistWithoutTouch($deployment, ['status' => 'destroy_planned']);
            }
            Audit::record('iac.destroy_plan.completed', $run, null, [
                'deployment_id' => $deployment->id,
                'status' => $run->status,
                'summary' => $summary,
                'plan_hash' => $run->plan_hash,
            ]);

            return ['run' => $run->fresh(), 'ok' => $ok, 'transport_error' => false, 'conflict' => false];
        } catch (Throwable $exception) {
            $run->update([
                'status' => 'failed', 'finished_at' => now(), 'error_code' => 'IAC_WORKER_ERROR',
                'error_summary' => Str::limit($exception->getMessage(), 1000, ''),
            ]);
            Audit::record('iac.destroy_plan.failed', $run, null, [
                'deployment_id' => $deployment->id, 'error_code' => 'IAC_WORKER_ERROR',
            ]);

            return ['run' => $run->fresh(), 'ok' => false, 'transport_error' => true, 'conflict' => false];
        } finally {
            $this->releaseLock($deployment, $run);
        }
    }

    /** @return array{run: IacRun|null, ok: bool, conflict: bool, message: string|null} */
    public function approveDestroy(IacDeployment $deployment, IacRun $planRun, User $user): array
    {
        return DB::transaction(function () use ($deployment, $planRun, $user) {
            $lockedDeployment = IacDeployment::whereKey($deployment->id)->lockForUpdate()->firstOrFail();
            $lockedPlan = IacRun::whereKey($planRun->id)->lockForUpdate()->firstOrFail();
            $message = $this->planConflict($lockedDeployment, $lockedPlan, 'awaiting_approval', 'destroy_plan');
            if ($message || $this->hasActiveLock($lockedDeployment)) {
                return ['run' => null, 'ok' => false, 'conflict' => true, 'message' => $message ?: 'Deployment currently has another infrastructure operation in progress.'];
            }
            if (($lockedPlan->destroy_count ?? 0) < 1) {
                return ['run' => null, 'ok' => false, 'conflict' => true, 'message' => 'Destroy plan contains no resources to remove.'];
            }

            $lockedPlan->update([
                'approval_status' => 'approved', 'approved_by' => $user->id, 'approved_at' => now(),
            ]);
            $destroyRun = $lockedDeployment->runs()->create([
                'source_plan_run_id' => $lockedPlan->id,
                'operation' => 'destroy',
                'status' => 'queued',
                'started_by' => $user->id,
                'configuration_hash' => $lockedPlan->configuration_hash,
                'plan_hash' => $lockedPlan->plan_hash,
            ]);
            $lockedDeployment->update(['status' => 'destroying']);
            Audit::record('iac.destroy_plan.approved', $lockedPlan, null, [
                'deployment_id' => $lockedDeployment->id,
                'destroy_run_id' => $destroyRun->id,
                'plan_hash' => $lockedPlan->plan_hash,
                'approved_by' => $user->id,
            ]);
            Audit::record('iac.destroy.queued', $destroyRun, null, [
                'deployment_id' => $lockedDeployment->id,
                'plan_id' => $lockedPlan->id,
                'plan_hash' => $lockedPlan->plan_hash,
            ]);
            ApplyIacPlan::dispatch($destroyRun->id)->afterCommit();

            return ['run' => $destroyRun, 'ok' => true, 'conflict' => false, 'message' => null];
        });
    }

    /** @return array{run: IacRun|null, ok: bool, conflict: bool, message: string|null} */
    public function approve(IacDeployment $deployment, IacRun $planRun, User $user, bool $dispatch = true, ?string $comment = null): array
    {
        $outcome = DB::transaction(function () use ($deployment, $planRun, $user, $dispatch, $comment) {
            $lockedDeployment = IacDeployment::whereKey($deployment->id)->lockForUpdate()->firstOrFail();
            $lockedPlan = IacRun::whereKey($planRun->id)->lockForUpdate()->firstOrFail();
            $linkedJob = $lockedDeployment->workflowStep?->run?->job;
            if ($linkedJob) {
                app(BlueprintExecutionReleaseService::class)->verifyReleased($linkedJob);
            } else {
                abort_if($lockedDeployment->blueprint_id && (Blueprint::find($lockedDeployment->blueprint_id)?->catalogue_review_required || config('governance.require_approved_versions')), 409, 'Submit a new governed Blueprint execution for this deployment.');
            }
            if ($linkedJob && app(BlueprintExecutionReleaseService::class)->governed($linkedJob)) {
                Gate::forUser($user)->authorize('view', $linkedJob->virtualMachine);
                abort_unless($user->hasPermission('iac.apply'), 403);
                abort_if((int) $linkedJob->executionDecision?->actor_id === (int) $user->id || (int) $linkedJob->requested_by === (int) $user->id, 403, 'A separate approver must review the saved plan.');
            }
            $message = $this->planConflict($lockedDeployment, $lockedPlan, 'awaiting_approval');
            if ($message || $this->hasActiveLock($lockedDeployment)) {
                return ['run' => null, 'ok' => false, 'conflict' => true, 'message' => $message ?: 'Deployment currently has another infrastructure operation in progress.'];
            }

            $lockedPlan->update([
                'approval_status' => 'approved',
                'approved_by' => $user->id,
                'approved_at' => now(),
            ]);
            if ($linkedJob) {
                app(BlueprintExecutionReleaseService::class)->recordOperationalDecision($linkedJob, $user, 'approved', $comment, 'iac_plan', $lockedPlan->id, $lockedPlan->plan_hash);
            }
            $applyRun = $lockedDeployment->runs()->create([
                'source_plan_run_id' => $lockedPlan->id,
                'operation' => 'apply',
                'status' => 'queued',
                'started_by' => $user->id,
                'configuration_hash' => $lockedPlan->configuration_hash,
                'plan_hash' => $lockedPlan->plan_hash,
            ]);
            $lockedDeployment->update(['status' => 'applying']);
            Audit::record('iac.plan.approved', $lockedPlan, null, [
                'deployment_id' => $lockedDeployment->id,
                'plan_id' => $lockedPlan->id,
                'apply_run_id' => $applyRun->id,
                'plan_hash' => $lockedPlan->plan_hash,
                'configuration_hash' => $lockedPlan->configuration_hash,
                'approved_by' => $user->id,
            ]);
            Audit::record('iac.apply.queued', $applyRun, null, [
                'deployment_id' => $lockedDeployment->id,
                'plan_id' => $lockedPlan->id,
                'plan_hash' => $lockedPlan->plan_hash,
            ]);

            if ($dispatch) {
                ApplyIacPlan::dispatch($applyRun->id)->afterCommit();
            }

            return ['run' => $applyRun, 'ok' => true, 'conflict' => false, 'message' => null];
        });

        return $outcome;
    }

    /** @return array{ok: bool, conflict: bool, message: string|null} */
    public function reject(IacDeployment $deployment, IacRun $planRun, User $user, ?string $reason = null): array
    {
        return DB::transaction(function () use ($deployment, $planRun, $user, $reason) {
            $lockedDeployment = IacDeployment::whereKey($deployment->id)->lockForUpdate()->firstOrFail();
            $lockedPlan = IacRun::whereKey($planRun->id)->lockForUpdate()->firstOrFail();
            $expectedOperation = $lockedPlan->operation === 'destroy_plan' ? 'destroy_plan' : 'plan';
            $message = $this->planConflict($lockedDeployment, $lockedPlan, 'awaiting_approval', $expectedOperation);
            if ($message) {
                return ['ok' => false, 'conflict' => true, 'message' => $message];
            }

            $lockedPlan->update([
                'approval_status' => 'rejected',
                'rejected_by' => $user->id,
                'rejected_at' => now(),
            ]);
            $lockedDeployment->update([
                'status' => $lockedDeployment->resources()->exists() ? 'active' : 'ready',
            ]);
            Audit::record($expectedOperation === 'destroy_plan' ? 'iac.destroy_plan.rejected' : 'iac.plan.rejected', $lockedPlan, null, [
                'deployment_id' => $lockedDeployment->id,
                'plan_id' => $lockedPlan->id,
                'plan_hash' => $lockedPlan->plan_hash,
                'rejected_by' => $user->id,
            ]);

            $workflowStep = $lockedDeployment->workflowStep()
                ->with('run.job.virtualMachine')->first();
            if ($expectedOperation === 'plan' && $workflowStep?->status === 'waiting_approval') {
                $message = 'OpenTofu plan rejected'.($reason ? ': '.$reason : '.');
                $workflowStep->fail($message);
                $workflowStep->run->steps()->where('status', 'pending')->get()
                    ->each(fn ($step) => $step->skip('The infrastructure plan was rejected.'));
                $workflowStep->run->finish('rejected');
                $job = $workflowStep->run->job;
                $release = app(BlueprintExecutionReleaseService::class);
                abort_if($release->governed($job) && ! $release->canOperationalDecide($job, $user, 'jobs.reject'), 403, 'A separate approver must decide this saved plan.');
                $release->recordOperationalDecision($job, $user, 'declined', $reason, 'iac_plan', $lockedPlan->id, $lockedPlan->plan_hash);
                $job->update([
                    'status' => JobStatus::Rejected,
                    'approved_by' => $user->id,
                    'finished_at' => now(),
                    'error' => $reason ?: 'The OpenTofu infrastructure plan was rejected.',
                ]);
                $job->virtualMachine->update(['status' => 'rejected']);
                $job->events()->create([
                    'level' => 'warning', 'phase' => 'iac_approval', 'message' => $message,
                    'progress' => 100, 'created_at' => now(),
                ]);
                Audit::record('blueprint.iac_plan_rejected', $job, null, [
                    'deployment_id' => $lockedDeployment->id,
                    'plan_id' => $lockedPlan->id,
                    'reason' => $reason,
                ]);
            }

            return ['ok' => true, 'conflict' => false, 'message' => null];
        });
    }

    /** @return array{run: IacRun, ok: bool, conflict: bool, transport_error: bool} */
    public function applyQueued(IacRun $applyRun): array
    {
        $applyRun->loadMissing(['deployment.cloudAccount', 'sourcePlan', 'starter']);
        $deployment = $applyRun->deployment;
        $planRun = $applyRun->sourcePlan;
        $user = $applyRun->starter;
        $isDestroy = $applyRun->operation === 'destroy';
        if (! $deployment || ! $planRun || ! $user
            || ! in_array($applyRun->operation, ['apply', 'destroy'], true)
            || $applyRun->status !== 'queued') {
            return $this->failApply($applyRun, $deployment, 'IAC_APPLY_REQUEST_INVALID', 'Queued apply metadata is invalid.', false);
        }
        if (! $this->acquireLock($deployment, $applyRun, $user, $isDestroy ? 'destroy' : 'apply', 960)) {
            return $this->failApply(
                $applyRun,
                $deployment,
                'IAC_DEPLOYMENT_LOCKED',
                'Deployment currently has another infrastructure operation in progress.',
                false,
            );
        }

        try {
            $linkedJob = $deployment->workflowStep?->run?->job;
            try {
                if ($linkedJob) {
                    app(BlueprintExecutionReleaseService::class)->verifyReleased($linkedJob);
                } else {
                    abort_if($deployment->blueprint_id && (Blueprint::find($deployment->blueprint_id)?->catalogue_review_required || config('governance.require_approved_versions')), 409, 'Submit a new governed Blueprint execution for this deployment.');
                }
                if ($linkedJob && app(BlueprintExecutionReleaseService::class)->governed($linkedJob)) {
                    $planDecision = $linkedJob->operationalDecisions()->where('subject_type', 'iac_plan')->where('subject_reference', $planRun->id)->where('decision', 'approved')->first();
                    abort_unless($planDecision && (int) $planDecision->actor_id === (int) $planRun->approved_by && hash_equals((string) $planDecision->plan_hash, (string) $planRun->plan_hash)
                        && hash_equals($planDecision->request_checksum, $linkedJob->executionDecision->request_checksum), 409, 'The exact saved plan has no matching governed approval decision.');
                }
            } catch (HttpException $exception) {
                return $this->failApply($applyRun, $deployment, 'BLUEPRINT_RELEASE_INVALID', $exception->getMessage(), false);
            }
            $message = $this->planConflict(
                $deployment->fresh(),
                $planRun->fresh(),
                'approved',
                $isDestroy ? 'destroy_plan' : 'plan',
            );
            if ($message) {
                return $this->failApply($applyRun, $deployment, 'IAC_PLAN_STALE', $message, false);
            }

            $applyRun->update(['status' => 'running', 'started_at' => now()]);
            $deployment->update(['status' => $isDestroy ? 'destroying' : 'applying']);
            Audit::record($isDestroy ? 'iac.destroy.started' : 'iac.apply.started', $applyRun, null, [
                'deployment_id' => $deployment->id,
                'plan_id' => $planRun->id,
                'plan_hash' => $planRun->plan_hash,
                'configuration_hash' => $planRun->configuration_hash,
            ]);
            $result = $isDestroy
                ? $this->worker->applyIacDestroy($deployment, $planRun, $applyRun)
                : $this->worker->applyIacPlan($deployment, $planRun, $applyRun);
            $ok = (bool) ($result['ok'] ?? false);
            if (! $ok) {
                return $this->failApply(
                    $applyRun,
                    $deployment,
                    $result['error_code'] ?? 'IAC_APPLY_FAILED',
                    $this->errorSummary($result),
                    false,
                    $result,
                );
            }

            $resources = $this->sanitizedResources($result['resources'] ?? [], $deployment);
            $outputs = $this->sanitizedOutputs($result['outputs'] ?? []);
            if ($isDestroy && $resources !== []) {
                return $this->failApply(
                    $applyRun,
                    $deployment,
                    'IAC_DESTROY_INCOMPLETE',
                    'OpenTofu reported resources remaining after destroy. Inventory was retained for investigation.',
                    false,
                    $result,
                );
            }
            $lastStep = collect($result['steps'] ?? [])->filter()->last();
            DB::transaction(function () use ($applyRun, $deployment, $result, $resources, $outputs, $lastStep, $isDestroy) {
                $applyRun->update([
                    'status' => 'succeeded',
                    'finished_at' => now(),
                    'exit_code' => is_array($lastStep) ? ($lastStep['exit_code'] ?? null) : null,
                    'opentofu_version' => $result['opentofu_version'] ?? null,
                    'result' => [
                        'ok' => true,
                        'steps' => $result['steps'] ?? [],
                        'outputs' => $outputs,
                        'resource_count' => count($resources),
                        'error_code' => null,
                    ],
                ]);
                if ($isDestroy) {
                    $deployment->resources()->delete();
                    $deployment->virtualMachine()->update([
                        'status' => 'deleted',
                        'drift_status' => 'unknown',
                        'observed_state' => null,
                        'private_ip' => null,
                        'public_ip' => null,
                        'last_synced_at' => now(),
                    ]);
                } else {
                    $this->syncResources($deployment, $applyRun, $resources);
                    $this->syncAwsLinuxVm($deployment, $outputs, $resources);
                    $this->syncAzureLinuxVm($deployment, $outputs, $resources);
                    $this->syncGcpLinuxVm($deployment, $outputs, $resources);
                }
                $stateReference = $result['state_reference'] ?? null;
                $deployment->update([
                    'status' => $isDestroy ? 'destroyed' : 'active',
                    'last_successful_run_id' => $applyRun->id,
                    'state_backend_reference' => $stateReference
                        ? $this->artifactReference($stateReference)
                        : $deployment->state_backend_reference,
                ]);
            });
            Audit::record($isDestroy ? 'iac.inventory.removed' : 'iac.inventory.synchronised', $applyRun, null, [
                'deployment_id' => $deployment->id,
                'resource_count' => count($resources),
            ]);
            Audit::record($isDestroy ? 'iac.destroy.completed' : 'iac.apply.completed', $applyRun, null, [
                'deployment_id' => $deployment->id,
                'plan_id' => $planRun->id,
                'plan_hash' => $planRun->plan_hash,
                'resource_count' => count($resources),
                'opentofu_version' => $applyRun->opentofu_version,
            ]);

            return ['run' => $applyRun->fresh(), 'ok' => true, 'conflict' => false, 'transport_error' => false];
        } catch (Throwable $exception) {
            return $this->failApply($applyRun, $deployment, 'IAC_WORKER_ERROR', Str::limit($exception->getMessage(), 1000, ''), true);
        } finally {
            $this->releaseLock($deployment, $applyRun);
        }
    }

    private function planConflict(
        IacDeployment $deployment,
        IacRun $planRun,
        string $requiredApprovalStatus,
        string $expectedOperation = 'plan',
    ): ?string {
        if ($planRun->iac_deployment_id !== $deployment->id
            || $planRun->operation !== $expectedOperation
            || $planRun->status !== 'succeeded'
            || $planRun->approval_status !== $requiredApprovalStatus) {
            return 'Plan is not available for this action. Generate a new plan.';
        }
        if (! $planRun->plan_expires_at || $planRun->plan_expires_at->isPast()) {
            return 'Plan has expired. Generate a new plan.';
        }
        if (! hash_equals($deployment->configuration_hash, (string) $planRun->configuration_hash)) {
            return 'Configuration changed after planning. Generate a new plan.';
        }
        if (! preg_match('/^[a-f0-9]{64}$/', (string) $planRun->plan_hash)
            || ! str_starts_with((string) $planRun->saved_plan_reference, 'iac-artifact://')) {
            return 'Saved plan integrity metadata is invalid. Generate a new plan.';
        }
        $latestPlanId = $deployment->runs()->where('operation', $expectedOperation)->where('status', 'succeeded')
            ->orderByDesc('created_at')->orderByDesc('id')->value('id');
        if ($latestPlanId !== $planRun->id) {
            return 'A newer successful plan supersedes this plan. Generate or review the latest plan.';
        }

        return null;
    }

    private function hasActiveLock(IacDeployment $deployment): bool
    {
        return IacLock::whereKey($deployment->id)->where('expires_at', '>', now())->exists();
    }

    private function sanitizedOutputs(array $outputs): array
    {
        $allowed = ['resource_id', 'resource_name', 'private_ip', 'public_ip', 'hostname', 'network_id'];

        return collect($outputs)->only($allowed)->map(function ($value) {
            if (is_scalar($value) || $value === null) {
                return is_string($value) ? Str::limit($value, 2000, '') : $value;
            }
            if (is_array($value) && count($value) <= 100) {
                return collect($value)->filter(fn ($item) => is_scalar($item) || $item === null)
                    ->map(fn ($item) => is_string($item) ? Str::limit($item, 2000, '') : $item)
                    ->values()->all();
            }

            return null;
        })->filter(fn ($value) => $value !== null)->all();
    }

    private function sanitizedResources(array $resources, IacDeployment $deployment): array
    {
        return collect($resources)->take(5000)->map(function ($resource) use ($deployment) {
            $attributes = collect($resource['sanitized_attributes'] ?? [])->only([
                'id', 'name', 'region', 'location', 'private_ip', 'public_ip', 'hostname', 'network_id',
                'ami', 'instance_type', 'subnet_id', 'vpc_security_group_ids', 'availability_zone',
                'size', 'resource_group_name', 'network_interface_ids',
                'machine_type', 'zone', 'project', 'self_link', 'network_ip',
            ])->map(fn ($value) => is_string($value) ? Str::limit($value, 2000, '') : $value)->all();

            return [
                'address' => Str::limit((string) ($resource['address'] ?? 'unknown'), 512, ''),
                'resource_type' => Str::limit((string) ($resource['resource_type'] ?? 'unknown'), 128, ''),
                'provider_name' => Str::limit((string) ($resource['provider_name'] ?? 'unknown'), 128, ''),
                'provider_resource_type' => Str::limit((string) ($resource['provider_resource_type'] ?? 'unknown'), 128, ''),
                'external_id' => isset($resource['external_id']) ? Str::limit((string) $resource['external_id'], 2000, '') : null,
                'display_name' => Str::limit((string) ($resource['display_name'] ?? ''), 255, ''),
                'cloud_provider' => $deployment->cloud_provider,
                'region' => isset($resource['region']) ? Str::limit((string) $resource['region'], 128, '') : null,
                'sanitized_attributes' => $attributes,
                'sensitive_attributes_removed' => (bool) ($resource['sensitive_attributes_removed'] ?? false),
            ];
        })->filter(fn ($resource) => $resource['address'] !== 'unknown')->values()->all();
    }

    private function syncResources(IacDeployment $deployment, IacRun $run, array $resources): void
    {
        $addresses = [];
        foreach ($resources as $resource) {
            $addresses[] = $resource['address'];
            $deployment->resources()->updateOrCreate(
                ['address' => $resource['address']],
                [...$resource, 'last_seen_run_id' => $run->id],
            );
        }
        $stale = $deployment->resources();
        if ($addresses) {
            $stale->whereNotIn('address', $addresses);
        }
        $stale->delete();
    }

    private function syncAwsLinuxVm(IacDeployment $deployment, array $outputs, array $resources): void
    {
        if ($deployment->module_key !== 'aws/linux_vm' || $deployment->cloud_provider !== 'aws') {
            return;
        }

        $externalId = $outputs['resource_id'] ?? null;
        $group = $deployment->workflowStep?->run?->job?->virtualMachine?->group
            ?? $deployment->cloudAccount->groups()->oldest('id')->first();
        if (! is_string($externalId) || ! preg_match('/^i-[a-f0-9]{8,17}$/', $externalId) || ! $group) {
            return;
        }

        $inputs = $deployment->inputs ?? [];
        $state = collect($resources)->firstWhere('resource_type', 'aws_instance');
        $attributes = $state['sanitized_attributes'] ?? [];
        $observed = [
            'status' => 'running',
            'size' => $attributes['instance_type'] ?? $inputs['instance_type'],
            'private_ip' => $outputs['private_ip'] ?? null,
            'public_ip' => $outputs['public_ip'] ?? null,
        ];

        $virtualMachine = $this->syncVirtualMachine(
            $deployment,
            $externalId,
            [
                'vm_group_id' => $group->id,
                'cloud_account_id' => $deployment->cloud_account_id,
                'blueprint_id' => $deployment->blueprint_id,
                'iac_deployment_id' => $deployment->id,
                'owner_user_id' => $deployment->created_by,
                'name' => $outputs['resource_name'] ?? $inputs['name'],
                'provider' => 'aws',
                'status' => 'running',
                'origin' => 'managed',
                'desired_state' => $observed,
                'observed_state' => $observed,
                'last_applied_state' => $observed,
                'drift_status' => 'in_sync',
                'region' => $inputs['region'],
                'resource_group_name' => $inputs['subnet_id'],
                'size' => $inputs['instance_type'],
                'image' => 'Canonical Ubuntu Server 24.04 LTS',
                'os_disk_gb' => $inputs['root_volume_gb'],
                'network' => [
                    'subnet_id' => $inputs['subnet_id'],
                    'security_group_ids' => [$inputs['security_group_id']],
                    'associate_public_ip' => $inputs['associate_public_ip'],
                ],
                'metadata' => ['managed_by' => 'IntelliconOps', 'iac_module' => 'aws/linux_vm'],
                'private_ip' => $outputs['private_ip'] ?? null,
                'public_ip' => $outputs['public_ip'] ?? null,
                'last_synced_at' => now(),
                'last_discovered_at' => now(),
            ],
        );
        if ($virtualMachine->trashed()) {
            $virtualMachine->restore();
        }
    }

    private function syncAzureLinuxVm(IacDeployment $deployment, array $outputs, array $resources): void
    {
        if ($deployment->module_key !== 'azure/linux_vm' || $deployment->cloud_provider !== 'azure') {
            return;
        }

        $externalId = $outputs['resource_id'] ?? null;
        $inputs = $deployment->inputs ?? [];
        $group = $deployment->workflowStep?->run?->job?->virtualMachine?->group
            ?? $deployment->cloudAccount->groups()
                ->where('resource_group_name', $inputs['resource_group_name'] ?? '')
                ->oldest('id')->first()
            ?? $deployment->cloudAccount->groups()->oldest('id')->first();
        if (! is_string($externalId)
            || ! preg_match('~^/subscriptions/[^/]+/resourceGroups/[^/]+/providers/Microsoft\.Compute/virtualMachines/[^/]+$~i', $externalId)
            || ! $group) {
            return;
        }

        $state = collect($resources)->firstWhere('resource_type', 'azurerm_linux_virtual_machine');
        $attributes = $state['sanitized_attributes'] ?? [];
        $observed = [
            'status' => 'running',
            'size' => $attributes['size'] ?? $inputs['size'],
            'private_ip' => $outputs['private_ip'] ?? null,
            'public_ip' => $outputs['public_ip'] ?? null,
        ];

        $virtualMachine = $this->syncVirtualMachine(
            $deployment,
            $externalId,
            [
                'vm_group_id' => $group->id,
                'cloud_account_id' => $deployment->cloud_account_id,
                'blueprint_id' => $deployment->blueprint_id,
                'iac_deployment_id' => $deployment->id,
                'owner_user_id' => $deployment->created_by,
                'name' => $outputs['resource_name'] ?? $inputs['name'],
                'provider' => 'azure',
                'status' => 'running',
                'origin' => 'managed',
                'desired_state' => $observed,
                'observed_state' => $observed,
                'last_applied_state' => $observed,
                'drift_status' => 'in_sync',
                'region' => $inputs['region'],
                'resource_group_name' => $inputs['resource_group_name'],
                'size' => $inputs['size'],
                'image' => 'Canonical:ubuntu-24_04-lts:server:latest',
                'os_disk_gb' => $inputs['root_volume_gb'],
                'network' => [
                    'subnet_id' => $inputs['subnet_id'],
                    'public_ip' => $inputs['associate_public_ip'],
                ],
                'metadata' => ['managed_by' => 'IntelliconOps', 'iac_module' => 'azure/linux_vm'],
                'private_ip' => $outputs['private_ip'] ?? null,
                'public_ip' => $outputs['public_ip'] ?? null,
                'last_synced_at' => now(),
                'last_discovered_at' => now(),
            ],
        );
        if ($virtualMachine->trashed()) {
            $virtualMachine->restore();
        }
    }

    private function syncGcpLinuxVm(IacDeployment $deployment, array $outputs, array $resources): void
    {
        if ($deployment->module_key !== 'gcp/linux_vm' || $deployment->cloud_provider !== 'gcp') {
            return;
        }

        $externalId = $outputs['resource_id'] ?? null;
        $inputs = $deployment->inputs ?? [];
        $group = $deployment->workflowStep?->run?->job?->virtualMachine?->group
            ?? $deployment->cloudAccount->groups()
                ->where('region', $inputs['region'] ?? '')
                ->oldest('id')->first()
            ?? $deployment->cloudAccount->groups()->oldest('id')->first();
        if (! is_string($externalId)
            || ! preg_match('~^(?:https://www\.googleapis\.com/compute/v1/)?projects/[^/]+/zones/[^/]+/instances/[^/]+$~', $externalId)
            || ! $group) {
            return;
        }

        $state = collect($resources)->firstWhere('resource_type', 'google_compute_instance');
        $attributes = $state['sanitized_attributes'] ?? [];
        $observed = [
            'status' => 'running',
            'size' => $attributes['machine_type'] ?? $inputs['machine_type'],
            'private_ip' => $outputs['private_ip'] ?? null,
            'public_ip' => $outputs['public_ip'] ?? null,
        ];

        $virtualMachine = $this->syncVirtualMachine(
            $deployment,
            $externalId,
            [
                'vm_group_id' => $group->id,
                'cloud_account_id' => $deployment->cloud_account_id,
                'blueprint_id' => $deployment->blueprint_id,
                'iac_deployment_id' => $deployment->id,
                'owner_user_id' => $deployment->created_by,
                'name' => $outputs['resource_name'] ?? $inputs['name'],
                'provider' => 'gcp',
                'status' => 'running',
                'origin' => 'managed',
                'desired_state' => $observed,
                'observed_state' => $observed,
                'last_applied_state' => $observed,
                'drift_status' => 'in_sync',
                'region' => $inputs['region'],
                'resource_group_name' => $inputs['project_id'],
                'size' => $inputs['machine_type'],
                'image' => 'ubuntu-os-cloud/ubuntu-2404-lts-amd64',
                'os_disk_gb' => $inputs['root_volume_gb'],
                'network' => [
                    'subnet_id' => $inputs['subnetwork'],
                    'zone' => $inputs['zone'],
                    'public_ip' => $inputs['associate_public_ip'],
                ],
                'metadata' => ['managed_by' => 'IntelliconOps', 'iac_module' => 'gcp/linux_vm'],
                'private_ip' => $outputs['private_ip'] ?? null,
                'public_ip' => $outputs['public_ip'] ?? null,
                'last_synced_at' => now(),
                'last_discovered_at' => now(),
            ],
        );
        if ($virtualMachine->trashed()) {
            $virtualMachine->restore();
        }
    }

    private function syncVirtualMachine(IacDeployment $deployment, string $externalId, array $attributes): VirtualMachine
    {
        // PostgreSQL inet columns reject empty strings; coerce to null.
        foreach (['private_ip', 'public_ip'] as $field) {
            if (isset($attributes[$field]) && is_string($attributes[$field]) && trim($attributes[$field]) === '') {
                $attributes[$field] = null;
            }
        }

        // Coerce nested observed/desired state IPs too, in case they drift.
        foreach (['observed_state', 'desired_state', 'last_applied_state'] as $stateField) {
            if (isset($attributes[$stateField]) && is_array($attributes[$stateField])) {
                foreach (['private_ip', 'public_ip'] as $ipField) {
                    if (isset($attributes[$stateField][$ipField]) && is_string($attributes[$stateField][$ipField]) && trim($attributes[$stateField][$ipField]) === '') {
                        $attributes[$stateField][$ipField] = null;
                    }
                }
            }
        }

        $virtualMachine = VirtualMachine::withTrashed()
            ->where('iac_deployment_id', $deployment->id)
            ->first()
            ?? VirtualMachine::withTrashed()->where('external_id', $externalId)->first();

        if ($virtualMachine) {
            $virtualMachine->fill([...$attributes, 'external_id' => $externalId])->save();

            return $virtualMachine;
        }

        return VirtualMachine::create([...$attributes, 'external_id' => $externalId]);
    }

    /** @return array{run: IacRun, ok: false, conflict: bool, transport_error: bool} */
    private function failApply(
        IacRun $run,
        ?IacDeployment $deployment,
        string $errorCode,
        string $message,
        bool $transportError,
        array $result = [],
    ): array {
        $diagnostics = $this->sanitizedDiagnostics($result['diagnostics'] ?? []);
        $lastStep = collect($result['steps'] ?? [])->filter()->last();
        $run->update([
            'status' => 'failed',
            'started_at' => $run->started_at ?? now(),
            'finished_at' => now(),
            'exit_code' => is_array($lastStep) ? ($lastStep['exit_code'] ?? null) : null,
            'opentofu_version' => $result['opentofu_version'] ?? null,
            'error_code' => $errorCode,
            'error_summary' => Str::limit($message, 1000, ''),
            'result' => [
                'ok' => false,
                'steps' => $result['steps'] ?? [],
                'diagnostics' => $diagnostics,
                'outputs' => [],
                'resource_count' => 0,
                'error_code' => $errorCode,
            ],
        ]);
        $deployment?->update(['status' => 'failed']);
        Audit::record($run->operation === 'destroy' ? 'iac.destroy.failed' : 'iac.apply.failed', $run, null, [
            'deployment_id' => $deployment?->id,
            'plan_id' => $run->source_plan_run_id,
            'error_code' => $errorCode,
        ]);

        return ['run' => $run->fresh(), 'ok' => false, 'conflict' => $errorCode === 'IAC_PLAN_STALE', 'transport_error' => $transportError];
    }

    private function deploymentAuditPayload(IacDeployment $deployment): array
    {
        return $deployment->only([
            'id', 'cloud_account_id', 'blueprint_id', 'name', 'execution_engine',
            'cloud_provider', 'module_key', 'module_version', 'state_backend_type',
            'status', 'configuration_hash', 'created_by',
        ]);
    }

    private function sanitizedResult(array $result): array
    {
        return [
            'ok' => (bool) ($result['ok'] ?? false),
            'opentofu_version' => $result['opentofu_version'] ?? null,
            'steps' => $result['steps'] ?? [],
            'diagnostics' => $this->sanitizedDiagnostics($result['diagnostics'] ?? []),
            'error_code' => $result['error_code'] ?? null,
        ];
    }

    private function errorSummary(array $result): string
    {
        $messages = collect($this->sanitizedDiagnostics($result['diagnostics'] ?? []))->map(function ($diagnostic) {
            return collect([$diagnostic['summary'] ?? null, $diagnostic['detail'] ?? null])
                ->filter()->implode(': ');
        })->filter()->implode('; ');

        return Str::limit($messages ?: ($result['error_code'] ?? 'OpenTofu operation failed.'), 1000, '');
    }

    private function sanitizedPlan(array $plan): array
    {
        $summary = $plan['summary'] ?? [];
        $risk = $plan['risk'] ?? [];
        $allowedActions = ['create', 'update', 'delete', 'replace', 'read', 'no-op', 'unknown'];
        $resources = collect($plan['resources'] ?? [])->take(5000)->map(function ($resource) use ($allowedActions) {
            $action = in_array($resource['action'] ?? null, $allowedActions, true) ? $resource['action'] : 'unknown';

            return [
                'address' => Str::limit((string) ($resource['address'] ?? 'unknown'), 512, ''),
                'type' => Str::limit((string) ($resource['type'] ?? 'unknown'), 128, ''),
                'action' => $action,
                'provider' => Str::limit((string) ($resource['provider'] ?? 'unknown'), 64, ''),
                'display_name' => Str::limit((string) ($resource['display_name'] ?? ''), 255, ''),
                'key_changes' => collect($resource['key_changes'] ?? [])->take(50)
                    ->map(fn ($key) => Str::limit((string) $key, 128, ''))->values()->all(),
            ];
        })->values()->all();
        $riskLevel = in_array($risk['level'] ?? null, ['low', 'medium', 'high', 'critical'], true)
            ? $risk['level'] : 'high';

        return [
            'summary' => [
                'add' => max(0, (int) ($summary['add'] ?? 0)),
                'change' => max(0, (int) ($summary['change'] ?? 0)),
                'destroy' => max(0, (int) ($summary['destroy'] ?? 0)),
                'replace' => max(0, (int) ($summary['replace'] ?? 0)),
            ],
            'resources' => $resources,
            'risk' => [
                'level' => $riskLevel,
                'reasons' => collect($risk['reasons'] ?? [])->take(100)
                    ->map(fn ($reason) => Str::limit((string) $reason, 500, ''))->values()->all(),
            ],
        ];
    }

    private function sanitizedPlanResult(array $result, array $plan): array
    {
        return [
            'ok' => (bool) ($result['ok'] ?? false),
            'opentofu_version' => $result['opentofu_version'] ?? null,
            'steps' => $result['steps'] ?? [],
            'diagnostics' => $this->sanitizedDiagnostics($result['diagnostics'] ?? []),
            'plan' => $plan,
            'error_code' => $result['error_code'] ?? null,
        ];
    }

    private function sanitizedDiagnostics(mixed $diagnostics): array
    {
        if (! is_array($diagnostics)) {
            return [];
        }

        return collect($diagnostics)->take(20)->filter(fn ($diagnostic) => is_array($diagnostic))
            ->map(function ($diagnostic) {
                $severity = in_array($diagnostic['severity'] ?? null, ['error', 'warning', 'info'], true)
                    ? $diagnostic['severity'] : 'error';

                return [
                    'severity' => $severity,
                    'summary' => $this->redactDiagnosticText($diagnostic['summary'] ?? 'OpenTofu diagnostic', 255),
                    'detail' => $this->redactDiagnosticText($diagnostic['detail'] ?? '', 4000),
                ];
            })->values()->all();
    }

    private function redactDiagnosticText(mixed $value, int $limit): string
    {
        $text = is_scalar($value) ? (string) $value : '';
        $text = preg_replace(
            '/\b(client_secret|password|access_token|refresh_token|private_key|secret)\b(\s*[:=]\s*)("[^"]*"|\'[^\']*\'|\S+)/i',
            '$1$2[REDACTED]',
            $text,
        ) ?? '';

        return Str::limit($text, $limit, '');
    }

    private function artifactReference(mixed $reference): string
    {
        if (! is_string($reference) || ! str_starts_with($reference, 'iac-artifact://')) {
            throw new \RuntimeException('Worker returned an invalid encrypted artifact reference.');
        }

        return Str::limit($reference, 2000, '');
    }

    private function acquireLock(
        IacDeployment $deployment,
        IacRun $run,
        User $user,
        string $operation,
        int $ttlSeconds,
    ): bool {
        try {
            return DB::transaction(function () use ($deployment, $run, $user, $operation, $ttlSeconds) {
                $existing = IacLock::whereKey($deployment->id)->lockForUpdate()->first();
                if ($existing && $existing->expires_at->isFuture()) {
                    return false;
                }
                $existing?->delete();
                IacLock::create([
                    'iac_deployment_id' => $deployment->id,
                    'iac_run_id' => $run->id,
                    'operation' => $operation,
                    'locked_by' => $user->id,
                    'acquired_at' => now(),
                    'expires_at' => now()->addSeconds($ttlSeconds),
                ]);

                return true;
            });
        } catch (QueryException) {
            return false;
        }
    }

    private function releaseLock(IacDeployment $deployment, IacRun $run): void
    {
        IacLock::whereKey($deployment->id)->where('iac_run_id', $run->id)->delete();
    }

    /** @return array{run: IacRun, ok: false, transport_error: false, conflict: true} */
    private function lockedOutcome(IacRun $run, IacDeployment $deployment, string $operation): array
    {
        $run->update([
            'status' => 'failed',
            'finished_at' => now(),
            'error_code' => 'IAC_DEPLOYMENT_LOCKED',
            'error_summary' => 'Deployment currently has another infrastructure operation in progress.',
        ]);
        Audit::record("iac.{$operation}.conflict", $run, null, [
            'deployment_id' => $deployment->id,
            'error_code' => 'IAC_DEPLOYMENT_LOCKED',
        ]);

        return ['run' => $run->fresh(), 'ok' => false, 'transport_error' => false, 'conflict' => true];
    }
}
