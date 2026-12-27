<?php

namespace App\Services;

use App\Enums\GroupRole;
use App\Enums\JobStatus;
use App\Exceptions\ProviderException;
use App\Jobs\PrepareBlueprintIacPlan;
use App\Models\CloudAccount;
use App\Models\IacDeployment;
use App\Models\IacRun;
use App\Models\ProvisioningJob;
use App\Models\WorkflowRun;
use App\Models\WorkflowStep;
use App\Support\TraceContext;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

class CloudWorker
{
    public function __construct(
        private WorkflowSecretResolver $secretResolver,
        private WorkflowTemplateResolver $templateResolver,
        private BlueprintOutputService $blueprintOutputs,
    ) {}

    /**
     * Return a pending HTTP request with worker auth and trace headers.
     */
    private function http(): PendingRequest
    {
        $ctx = app(TraceContext::class);

        return Http::withToken(config('services.intelliconops_worker.token'))
            ->acceptJson()
            ->withHeaders($ctx->propagationHeaders());
    }

    /** Build the credentials array for a worker API request based on provider. */
    private function credentialsPayload(CloudAccount $account): array
    {
        return match ($account->provider) {
            'aws' => [
                'aws_role_arn' => $account->settings['aws_role_arn'] ?? null,
                'aws_trust_anchor_arn' => $account->settings['aws_trust_anchor_arn'] ?? null,
                'aws_profile_arn' => $account->settings['aws_profile_arn'] ?? null,
            ],
            'gcp' => [
                'gcp_project_id' => $account->settings['gcp_project_id'] ?? null,
                'gcp_service_account_key' => $account->credentials['gcp_service_account_key'] ?? null,
            ],
            default => [
                'tenant_id' => $account->tenant_id,
                'subscription_id' => $account->subscription_id,
                'client_id' => $account->client_id,
                'client_secret' => $account->credentials['client_secret'] ?? null,
            ],
        };
    }

    /** Validate a catalog-backed OpenTofu deployment without accepting HCL or commands. */
    public function validateIacDeployment(IacDeployment $deployment): array
    {
        $account = $deployment->cloudAccount;
        $response = $this->http()
            ->timeout(min(360, config('services.intelliconops_worker.timeout')))
            ->post(config('services.intelliconops_worker.url').'/v1/iac/validate', [
                'tenant_id' => 'platform',
                'deployment_id' => $deployment->working_directory_key,
                'module_key' => $deployment->module_key,
                'module_version' => $deployment->module_version,
                ...$this->moduleSourceBinding($deployment),
                'provider' => $deployment->cloud_provider,
                'credentials' => $this->credentialsPayload($account),
                'inputs' => $deployment->inputs ?? [],
            ]);

        if ($response->failed()) {
            $detail = $response->json('detail');
            $code = is_array($detail) ? ($detail['code'] ?? null) : null;
            $message = is_array($detail) ? ($detail['message'] ?? null) : $detail;
            $summary = collect([$code, $message])->filter()->implode(': ');
            throw new RuntimeException($summary ?: "Cloud worker returned HTTP {$response->status()}.");
        }

        return $response->json();
    }

    public function planIacDeployment(IacDeployment $deployment, IacRun $run): array
    {
        return $this->iacPlanRequest($deployment, $run, '/v1/iac/plan');
    }

    /** Refresh and parse drift without creating an artifact that can be applied. */
    public function driftIacDeployment(IacDeployment $deployment, IacRun $run): array
    {
        $account = $deployment->cloudAccount;
        $response = $this->http()
            ->timeout(min(720, config('services.intelliconops_worker.timeout')))
            ->post(config('services.intelliconops_worker.url').'/v1/iac/drift', [
                'tenant_id' => 'platform',
                'deployment_id' => $deployment->working_directory_key,
                'run_id' => $run->id,
                'module_key' => $deployment->module_key,
                'module_version' => $deployment->module_version,
                ...$this->moduleSourceBinding($deployment),
                'provider' => $deployment->cloud_provider,
                'credentials' => $this->credentialsPayload($account),
                'inputs' => $deployment->inputs ?? [],
            ]);

        if ($response->failed()) {
            $detail = $response->json('detail');
            $code = is_array($detail) ? ($detail['code'] ?? null) : null;
            $message = is_array($detail) ? ($detail['message'] ?? null) : $detail;
            $summary = collect([$code, $message])->filter()->implode(': ');
            throw new RuntimeException($summary ?: "Cloud worker returned HTTP {$response->status()}.");
        }

        return $response->json();
    }

    public function planIacDestroy(IacDeployment $deployment, IacRun $run): array
    {
        return $this->iacPlanRequest($deployment, $run, '/v1/iac/destroy-plan');
    }

    public function applyIacDestroy(IacDeployment $deployment, IacRun $planRun, IacRun $destroyRun): array
    {
        return $this->iacApplyRequest($deployment, $planRun, $destroyRun, '/v1/iac/destroy');
    }

    public function applyIacPlan(IacDeployment $deployment, IacRun $planRun, IacRun $applyRun): array
    {
        return $this->iacApplyRequest($deployment, $planRun, $applyRun, '/v1/iac/apply');
    }

    private function iacPlanRequest(IacDeployment $deployment, IacRun $run, string $endpoint): array
    {
        $account = $deployment->cloudAccount;
        $response = app(WorkerExecutionGrantService::class)->post(
            $this->http()->timeout(min(720, config('services.intelliconops_worker.timeout'))), $endpoint, [
                'tenant_id' => 'platform',
                'deployment_id' => $deployment->working_directory_key,
                'run_id' => $run->id,
                'module_key' => $deployment->module_key,
                'module_version' => $deployment->module_version,
                ...$this->moduleSourceBinding($deployment),
                'provider' => $deployment->cloud_provider,
                'credentials' => $this->credentialsPayload($account),
                'inputs' => $deployment->inputs ?? [],
            ], iacRun: $run);

        if ($response->failed()) {
            $detail = $response->json('detail');
            $code = is_array($detail) ? ($detail['code'] ?? null) : null;
            $message = is_array($detail) ? ($detail['message'] ?? null) : $detail;
            $summary = collect([$code, $message])->filter()->implode(': ');
            throw new RuntimeException($summary ?: "Cloud worker returned HTTP {$response->status()}.");
        }

        return $response->json();
    }

    private function iacApplyRequest(IacDeployment $deployment, IacRun $planRun, IacRun $executionRun, string $endpoint): array
    {
        $account = $deployment->cloudAccount;
        $response = app(WorkerExecutionGrantService::class)->post(
            $this->http()->timeout(min(960, config('services.intelliconops_worker.timeout'))), $endpoint, [
                'tenant_id' => 'platform',
                'deployment_id' => $deployment->working_directory_key,
                'plan_run_id' => $planRun->id,
                'apply_run_id' => $executionRun->id,
                'module_key' => $deployment->module_key,
                'module_version' => $deployment->module_version,
                ...$this->moduleSourceBinding($deployment),
                'provider' => $deployment->cloud_provider,
                'credentials' => $this->credentialsPayload($account),
                'inputs' => $deployment->inputs ?? [],
                'expected_plan_hash' => $planRun->plan_hash,
                'saved_plan_reference' => $planRun->saved_plan_reference,
            ], iacRun: $executionRun);

        if ($response->failed()) {
            $detail = $response->json('detail');
            $code = is_array($detail) ? ($detail['code'] ?? null) : null;
            $message = is_array($detail) ? ($detail['message'] ?? null) : $detail;
            $summary = collect([$code, $message])->filter()->implode(': ');
            throw new RuntimeException($summary ?: "Cloud worker returned HTTP {$response->status()}.");
        }

        return $response->json();
    }

    private function moduleSourceBinding(IacDeployment $deployment): array
    {
        $checksum = data_get($deployment->workflowStep?->definition, 'config.module_source_checksum');

        return $checksum === null ? [] : ['module_source_checksum' => $checksum];
    }

    public function iacDiagnostics(): array
    {
        $response = $this->http()
            ->timeout(10)
            ->get(config('services.intelliconops_worker.url').'/v1/diagnostics/iac');

        if ($response->failed()) {
            throw new RuntimeException("Cloud worker returned HTTP {$response->status()}.");
        }

        return $response->json();
    }

    public function preflight(CloudAccount $account, array $parameters): array
    {
        $response = $this->http()
            ->timeout(min(120, config('services.intelliconops_worker.timeout')))
            ->post(config('services.intelliconops_worker.url').'/v1/capabilities/preflight', [
                'provider' => $account->provider,
                'credentials' => $this->credentialsPayload($account),
                ...$parameters,
            ]);

        if ($response->failed()) {
            $detail = $response->json('detail');
            $code = is_array($detail) ? ($detail['code'] ?? null) : null;
            $message = is_array($detail) ? ($detail['message'] ?? null) : $detail;
            $summary = collect([$code, $message])->filter()->implode(': ');

            throw new RuntimeException($summary ?: "Cloud worker returned HTTP {$response->status()}.");
        }

        return $response->json();
    }

    public function vmSizes(CloudAccount $account, string $location, ?string $zone = null): array
    {
        $response = $this->http()
            ->timeout(min(60, config('services.intelliconops_worker.timeout')))
            ->post(config('services.intelliconops_worker.url').'/v1/capabilities/vm-sizes', [
                'provider' => $account->provider,
                'credentials' => $this->credentialsPayload($account),
                'location' => strtolower($location),
                'zone' => $zone,
            ]);

        if ($response->failed()) {
            $detail = $response->json('detail');
            $code = is_array($detail) ? ($detail['code'] ?? null) : null;
            $message = is_array($detail) ? ($detail['message'] ?? null) : $detail;
            $summary = collect([$code, $message])->filter()->implode(': ');

            throw new RuntimeException($summary ?: "Cloud worker returned HTTP {$response->status()}.");
        }

        return $response->json('sizes', []);
    }

    public function discover(CloudAccount $account): array
    {
        $response = $this->http()
            ->timeout(min(180, config('services.intelliconops_worker.timeout')))
            ->post(config('services.intelliconops_worker.url').'/v1/capabilities/discover', [
                'provider' => $account->provider,
                'credentials' => $this->credentialsPayload($account),
                'region' => $account->settings['aws_default_region']
                    ?? $account->settings['gcp_default_region']
                    ?? null,
            ]);

        if ($response->failed()) {
            $detail = $response->json('detail');
            $code = is_array($detail) ? ($detail['code'] ?? null) : null;
            $message = is_array($detail) ? ($detail['message'] ?? null) : $detail;
            $summary = collect([$code, $message])->filter()->implode(': ');

            throw new RuntimeException($summary ?: "Cloud worker returned HTTP {$response->status()}.");
        }

        return $response->json();
    }

    public function detectDrift(CloudAccount $account, array $vmData, ?array $desiredState = null, ?int $timeoutSeconds = null): array
    {
        $response = $this->http()
            ->timeout(min($timeoutSeconds ?? 120, config('services.intelliconops_worker.timeout')))
            ->post(config('services.intelliconops_worker.url').'/v1/capabilities/detect-drift', [
                'provider' => $account->provider,
                'credentials' => [
                    'tenant_id' => $account->tenant_id,
                    'subscription_id' => $account->subscription_id,
                    'client_id' => $account->client_id,
                    'client_secret' => $account->credentials['client_secret'] ?? null,
                ],
                'external_id' => $vmData['external_id'],
                'resource_group' => $vmData['resource_group_name'],
                'vm_name' => $vmData['name'],
                'desired_state' => $desiredState,
            ]);

        if ($response->failed()) {
            $detail = $response->json('detail');
            $code = is_array($detail) ? ($detail['code'] ?? null) : null;
            $message = is_array($detail) ? ($detail['message'] ?? null) : $detail;
            $summary = collect([$code, $message])->filter()->implode(': ');

            throw new RuntimeException($summary ?: "Cloud worker returned HTTP {$response->status()}.");
        }

        return $response->json();
    }

    public function detectOrphans(CloudAccount $account): array
    {
        $response = $this->http()
            ->timeout(min(300, config('services.intelliconops_worker.timeout')))
            ->post(config('services.intelliconops_worker.url').'/v1/capabilities/detect-orphans', [
                'provider' => $account->provider,
                'credentials' => [
                    'tenant_id' => $account->tenant_id,
                    'subscription_id' => $account->subscription_id,
                    'client_id' => $account->client_id,
                    'client_secret' => $account->credentials['client_secret'] ?? null,
                ],
            ]);

        if ($response->failed()) {
            $detail = $response->json('detail');
            $code = is_array($detail) ? ($detail['code'] ?? null) : null;
            $message = is_array($detail) ? ($detail['message'] ?? null) : $detail;
            $summary = collect([$code, $message])->filter()->implode(': ');

            throw new RuntimeException($summary ?: "Cloud worker returned HTTP {$response->status()}.");
        }

        return $response->json();
    }

    public function cleanupOrphan(CloudAccount $account, array $orphanData): array
    {
        $response = app(WorkerExecutionGrantService::class)->post(
            $this->http()->timeout(min(120, config('services.intelliconops_worker.timeout'))),
            '/v1/capabilities/cleanup-orphan', [
                'provider' => $account->provider,
                'credentials' => [
                    'tenant_id' => $account->tenant_id,
                    'subscription_id' => $account->subscription_id,
                    'client_id' => $account->client_id,
                    'client_secret' => $account->credentials['client_secret'] ?? null,
                ],
                'resource_type' => $orphanData['resource_type'],
                'resource_id' => $orphanData['resource_id'],
                'resource_group' => $orphanData['resource_group'],
                'name' => $orphanData['name'],
            ],
        );

        if ($response->failed()) {
            $detail = $response->json('detail');
            $code = is_array($detail) ? ($detail['code'] ?? null) : null;
            $message = is_array($detail) ? ($detail['message'] ?? null) : $detail;
            $summary = collect([$code, $message])->filter()->implode(': ');

            throw new RuntimeException($summary ?: "Cloud worker returned HTTP {$response->status()}.");
        }

        return $response->json();
    }

    /**
     * Verify cloud account credentials by making a lightweight cloud API call.
     *
     * @return array{ok: bool, provider: string, message: string, details: array}
     */
    public function verifyCredentials(CloudAccount $account): array
    {
        $response = $this->http()
            ->timeout(30)
            ->post(config('services.intelliconops_worker.url').'/v1/capabilities/discover', [
                'provider' => $account->provider,
                'credentials' => $this->credentialsPayload($account),
            ]);

        // Handle HTTP-level failures (4xx, 5xx)
        if ($response->failed()) {
            $detail = $response->json('detail');

            // Pydantic validation errors come as an array of {loc, msg, type}
            if (is_array($detail) && isset($detail[0]['msg'])) {
                $errors = collect($detail)->pluck('msg')->implode('; ');

                return [
                    'ok' => false,
                    'provider' => $account->provider,
                    'message' => "Validation error: {$errors}",
                    'details' => $detail,
                ];
            }

            $message = is_array($detail)
                ? ($detail['message'] ?? $detail['code'] ?? json_encode($detail))
                : (is_string($detail) ? $detail : "HTTP {$response->status()}");

            return [
                'ok' => false,
                'provider' => $account->provider,
                'message' => $message,
                'details' => $response->json() ?: [],
            ];
        }

        // Handle application-level failures (200 OK with ok: false)
        $body = $response->json();
        if (! ($body['ok'] ?? true)) {
            $rawError = $body['error'] ?? $body['message'] ?? 'Credential verification failed';
            // Trim verbose multi-line CLI output to the first meaningful ERROR line
            $firstLine = collect(explode("\n", $rawError))
                ->map(fn ($l) => trim($l))
                ->filter(fn ($l) => str_starts_with($l, 'ERROR:') || str_starts_with($l, 'PERMISSION_DENIED') || (strlen($l) > 0 && ! str_starts_with($l, '-') && ! str_starts_with($l, 'Would')))
                ->first() ?? $rawError;

            return [
                'ok' => false,
                'provider' => $account->provider,
                'message' => mb_substr($firstLine, 0, 300),
                'details' => $body,
            ];
        }

        $resources = $response->json('resources', []);
        $count = count($resources);

        return [
            'ok' => true,
            'provider' => $account->provider,
            'message' => "Credentials verified — {$count} resource(s) discovered.",
            'details' => ['resource_count' => $count],
        ];
    }

    public function listSubnets(CloudAccount $account, ?string $region = null): array
    {
        $payload = [
            'provider' => $account->provider,
            'credentials' => $this->credentialsPayload($account),
        ];
        if ($region !== null) {
            $payload['region'] = strtolower($region);
        }

        $response = $this->http()
            ->timeout(min(120, config('services.intelliconops_worker.timeout')))
            ->post(config('services.intelliconops_worker.url').'/v1/capabilities/subnets', $payload);

        if ($response->failed()) {
            $detail = $response->json('detail');
            $code = is_array($detail) ? ($detail['code'] ?? null) : null;
            $message = is_array($detail) ? ($detail['message'] ?? null) : $detail;
            $summary = collect([$code, $message])->filter()->implode(': ');

            throw new RuntimeException($summary ?: "Cloud worker returned HTTP {$response->status()}.");
        }

        if ($response->json('ok') === false) {
            throw new RuntimeException($response->json('error') ?: 'Cloud subnet lookup failed.');
        }

        return collect($response->json('subnets', []))
            ->reject(fn ($subnet) => $account->provider === 'azure'
                && strcasecmp((string) ($subnet['name'] ?? ''), 'GatewaySubnet') === 0)
            ->values()
            ->all();
    }

    public function listSecurityGroups(CloudAccount $account, ?string $region = null): array
    {
        $payload = [
            'provider' => $account->provider,
            'credentials' => $this->credentialsPayload($account),
        ];
        if ($region !== null) {
            $payload['region'] = strtolower($region);
        }

        $response = $this->http()
            ->timeout(min(120, config('services.intelliconops_worker.timeout')))
            ->post(config('services.intelliconops_worker.url').'/v1/capabilities/security-groups', $payload);

        if ($response->failed()) {
            $detail = $response->json('detail');
            $code = is_array($detail) ? ($detail['code'] ?? null) : null;
            $message = is_array($detail) ? ($detail['message'] ?? null) : $detail;
            $summary = collect([$code, $message])->filter()->implode(': ');

            throw new RuntimeException($summary ?: "Cloud worker returned HTTP {$response->status()}.");
        }

        if ($response->json('ok') === false) {
            throw new RuntimeException($response->json('error') ?: 'Cloud security group lookup failed.');
        }

        return collect($response->json('security_groups', []))->values()->all();
    }

    /** @return array{configured: bool, fingerprint: ?string, message: string} */
    public function automationSshKeyStatus(): array
    {
        return $this->automationSshKeyRequest('get');
    }

    /** @return array{configured: bool, fingerprint: ?string, message: string} */
    public function provisionAutomationSshKey(): array
    {
        return $this->automationSshKeyRequest('post');
    }

    /** @return array{configured: bool, fingerprint: ?string, message: string} */
    private function automationSshKeyRequest(string $method): array
    {
        $http = $this->http()->timeout(45);
        $response = $method === 'post'
            ? app(WorkerExecutionGrantService::class)->post($http, '/v1/automation/ssh-key', [])
            : $http->send($method, config('services.intelliconops_worker.url').'/v1/automation/ssh-key');

        if ($response->failed()) {
            $detail = $response->json('detail');
            throw new RuntimeException(is_string($detail) ? $detail : "Automation worker returned HTTP {$response->status()}.");
        }

        return [
            'configured' => (bool) $response->json('configured', false),
            'fingerprint' => $response->json('fingerprint'),
            'message' => (string) $response->json('message', ''),
        ];
    }

    public function validateWorkflow(array $definition): array
    {
        $steps = collect($definition['steps'] ?? []);
        $remoteSteps = $steps
            ->whereIn('type', ['guest_ready', 'ansible', 'health_check'])
            ->map(fn (array $step) => [
                'key' => $step['key'],
                'name' => $step['name'],
                'type' => $step['type'],
                'timeout_seconds' => $step['timeout_seconds'] ?? 600,
                'config' => $step['config'] ?? [],
            ])->values()->all();

        $remoteChecks = collect();
        if ($remoteSteps !== []) {
            $response = $this->http()
                ->timeout(60)
                ->post(config('services.intelliconops_worker.url').'/v1/automation/validate', ['steps' => $remoteSteps]);

            if ($response->failed()) {
                throw new RuntimeException($response->json('detail.message') ?? "Automation validation returned HTTP {$response->status()}.");
            }
            $remoteChecks = collect($response->json('checks', []))->keyBy('key');
        }

        $checks = $steps->map(function (array $step) use ($remoteChecks) {
            $check = $remoteChecks->get($step['key']);
            $requiresWorkerCheck = in_array($step['type'], ['guest_ready', 'ansible', 'health_check'], true);

            return [
                'key' => $step['key'],
                'name' => $step['name'],
                'type' => $step['type'],
                'status' => $check['status'] ?? ($requiresWorkerCheck ? 'fail' : 'pass'),
                'message' => $check['message'] ?? ($requiresWorkerCheck ? 'The automation worker returned no validation result for this step.' : match ($step['type']) {
                    'opentofu' => 'OpenTofu step uses an approved versioned module and will pause for saved-plan approval.',
                    'condition' => 'Condition uses an approved workflow context field.',
                    'notification' => 'Notification configuration is valid.',
                    'compensation' => 'Compensation declaration is valid and requires explicit execution.',
                    default => 'Configuration is valid.',
                }),
            ];
        })->values()->all();

        return ['ok' => collect($checks)->every(fn (array $check) => $check['status'] === 'pass'), 'checks' => $checks];
    }

    public function execute(ProvisioningJob $job): void
    {
        $job->loadMissing(['virtualMachine.cloudAccount', 'requestSnapshot']);
        if (in_array($job->status, [JobStatus::Succeeded, JobStatus::Failed, JobStatus::Rejected, JobStatus::Cancelled], true)) {
            return;
        }
        $release = app(BlueprintExecutionReleaseService::class);
        $governed = $release->governed($job);
        if ($governed || $job->status === JobStatus::Queued) {
            if ($job->status !== JobStatus::Queued) {
                return;
            }
            try {
                $release->verifyReleased($job);
            } catch (HttpException $exception) {
                if (ProvisioningJob::query()->whereKey($job->id)->where('status', JobStatus::Queued)->update(['status' => JobStatus::Failed, 'error' => $exception->getMessage(), 'finished_at' => now()])) {
                    $this->event($job, 'execution_release', $exception->getMessage(), 100, 'error');
                }
                app(BlueprintExecutionEvidenceService::class)->captureAfter($job, $this);

                return;
            }
        }
        if ($governed) {
            if (! ProvisioningJob::query()->whereKey($job->id)->where('status', JobStatus::Queued)->update(['status' => JobStatus::Running])) {
                return;
            }
            try {
                app(BlueprintExecutionEvidenceService::class)->captureBefore($job->fresh(), $this);
            } catch (Throwable $exception) {
                report($exception);
                $job->update(['status' => JobStatus::Failed, 'error' => 'The required pre-execution evidence could not be retained.', 'finished_at' => now()]);

                return;
            }
        }
        $vm = $job->virtualMachine;
        $account = $vm->cloudAccount;

        $job->update([
            'status' => JobStatus::Running,
            'started_at' => now(),
            'attempts' => $job->attempts + 1,
            'provider_error_code' => null,
            'provider_request_id' => null,
            'provider_correlation_id' => null,
            'provider_error' => null,
        ]);
        $vm->update(['status' => $job->action === 'create' ? 'provisioning' : "{$job->action}_pending"]);
        $this->event($job, 'worker', 'Cloud worker accepted the job.', 20);

        // Use existing workflow run (retry) or create a new one
        $run = $job->workflowRun;
        if ($run && $run->status === 'failed') {
            $resumedStep = $run->resume();
            if ($resumedStep) {
                $this->event($job, 'worker', "Resuming workflow from step '{$resumedStep->name}'.", 15);
                if ($resumedStep->step_type === 'opentofu') {
                    $run->update(['status' => 'planning']);
                    $this->event($job, 'iac_plan', "Preparing the OpenTofu plan for '{$resumedStep->name}'.", 25);
                    PrepareBlueprintIacPlan::dispatch($resumedStep->id);

                    return;
                }
            }
        } elseif (! $run) {
            $run = WorkflowRun::create([
                'provisioning_job_id' => $job->id,
                'virtual_machine_id' => $vm->id,
                'action' => $job->action,
                'status' => 'running',
                'started_at' => now(),
            ]);

            // Only build steps for a new workflow run, not on resume.
            $seq = 0;
            if ($job->action === 'create') {
                $preflightStep = $run->addStep('Preflight checks', 'preflight', $seq++, ['action' => 'create'], [
                    'step_key' => 'preflight', 'step_type' => 'preflight',
                ]);
                $preflightStep->start();
                $preflightStep->succeed(['validated_before_queue' => true]);
                $workflowDefinitions = $job->requestSnapshot?->workflow_definition['steps'] ?? [];
                $usesOpenTofu = collect($workflowDefinitions)->contains(
                    fn (array $definition) => ($definition['type'] ?? null) === 'opentofu'
                );
                if (! $usesOpenTofu) {
                    $run->addStep('Provision resources', 'provision', $seq++, ['provider' => $account->provider], [
                        'step_key' => 'provision', 'step_type' => 'provider',
                    ]);
                }
                foreach ($workflowDefinitions as $definition) {
                    $run->addStep($definition['name'], $definition['type'] === 'opentofu' ? 'provision' : 'post_provision', $seq++, null, [
                        'step_key' => $definition['key'],
                        'step_type' => $definition['type'],
                        'definition' => $definition,
                        'max_attempts' => ($definition['retries'] ?? 0) + 1,
                        'timeout_seconds' => $definition['timeout_seconds'] ?? 600,
                        'failure_behavior' => $definition['on_failure'] ?? 'fail',
                    ]);
                }
            } elseif ($job->action === 'compensate') {
                $run->addStep('Cleanup partial resources', 'compensate', $seq++, $job->request, [
                    'step_key' => 'compensate', 'step_type' => 'provider',
                ]);
            } elseif (str_starts_with($job->action, 'blueprint.')) {
                // Blueprint maintenance actions run their snapshotted workflow
                // steps directly; they must not trigger a provider lifecycle.
                foreach ($job->requestSnapshot?->workflow_definition['steps'] ?? [] as $definition) {
                    $run->addStep($definition['name'], 'post_provision', $seq++, null, [
                        'step_key' => $definition['key'],
                        'step_type' => $definition['type'],
                        'definition' => $definition,
                        'max_attempts' => ($definition['retries'] ?? 0) + 1,
                        'timeout_seconds' => $definition['timeout_seconds'] ?? 600,
                        'failure_behavior' => $definition['on_failure'] ?? 'fail',
                    ]);
                }
            } else {
                $run->addStep(ucfirst($job->action).' VM', 'provision', $seq++, ['action' => $job->action], [
                    'step_key' => $job->action, 'step_type' => 'provider',
                ]);
            }
        }

        $iacStep = $run->steps()->where('step_type', 'opentofu')->first();
        if ($iacStep && $iacStep->status === 'pending') {
            $iacStep->start();
            $run->update(['status' => 'planning']);
            $this->event($job, 'iac_plan', "Preparing the OpenTofu plan for '{$iacStep->name}'.", 25);
            PrepareBlueprintIacPlan::dispatch($iacStep->id);

            return;
        }
        if ($iacStep && in_array($iacStep->status, ['running', 'waiting_approval'], true)) {
            return;
        }

        try {
            $isBlueprintMaintenance = str_starts_with($job->action, 'blueprint.');
            $providerStep = $run->steps()->where('step_type', 'provider')->first();
            $providerAlreadySucceeded = $providerStep?->status === 'succeeded' || $iacStep?->status === 'succeeded';
            if ($providerStep && ! $providerAlreadySucceeded && $providerStep->status !== 'running') {
                $providerStep->start();
            }
            $payload = [
                'job_id' => $job->id,
                'idempotency_key' => $job->idempotency_key,
                'action' => $job->action,
                'provider' => $account->provider,
                'credentials' => $this->credentialsPayload($account),
                'vm' => [
                    'name' => $vm->name,
                    'external_id' => $vm->external_id,
                    'region' => $vm->region,
                    'resource_group' => $vm->resource_group_name,
                    'size' => $vm->size,
                    'image' => $vm->image,
                    'os_disk_gb' => $vm->os_disk_gb,
                    'network' => $vm->network,
                    'run_ansible' => $job->requestSnapshot?->workflow_definition === null
                        && (bool) ($vm->metadata['run_ansible'] ?? false),
                ],
            ];

            if ($job->action === 'compensate') {
                $payload['compensate_resources'] = $job->request['compensate_resources'] ?? [];
            }

            if ($iacStep?->status === 'succeeded') {
                $iacOutputs = $iacStep->outputs ?? [];
                $response = ['result' => [
                    'external_id' => $iacOutputs['resource_id'] ?? $vm->external_id,
                    'status' => 'running',
                    'private_ip' => $iacOutputs['private_ip'] ?? $vm->private_ip,
                    'public_ip' => $iacOutputs['public_ip'] ?? $vm->public_ip,
                    'hostname' => $iacOutputs['hostname'] ?? null,
                ], 'resources' => []];
                $this->event($job, 'workflow', 'The approved OpenTofu apply is complete; resuming the Blueprint workflow.', 55);
            } elseif ($isBlueprintMaintenance) {
                // Maintenance actions run against the existing VM; no provider
                // lifecycle call is made.
                $response = ['result' => [
                    'external_id' => $vm->external_id,
                    'status' => $vm->status,
                    'private_ip' => $vm->private_ip,
                    'public_ip' => $vm->public_ip,
                    'hostname' => $vm->hostname ?? null,
                ], 'resources' => []];
            } elseif ($providerAlreadySucceeded) {
                $response = ['result' => $job->result ?? [], 'resources' => []];
                $this->event($job, 'workflow', 'Provider provisioning is already complete; resuming guest workflow only.', 55);
            } else {
                $workerResponse = app(WorkerExecutionGrantService::class)->post(
                    $this->http()->timeout(config('services.intelliconops_worker.timeout')), '/v1/jobs/execute', $payload, $job,
                );

                if ($workerResponse->failed()) {
                    throw new ProviderException($this->providerDiagnostics($workerResponse->json('detail'), $workerResponse->status(), $account->provider));
                }
                $response = $workerResponse->json();
            }

            $job->refresh();
            if ($job->status === JobStatus::Cancelled) {
                $run->steps()->where('status', 'running')->get()->each(
                    fn (WorkflowStep $step) => $step->cancel('Cancelled by an operator.')
                );
                $run->steps()->where('status', 'pending')->get()->each(
                    fn (WorkflowStep $step) => $step->skip('Job was cancelled before this step ran.')
                );
                $run->finish('cancelled');

                return;
            }
            if ($this->isWorkflowStepTimeout($job)) {
                $this->finishExternallyFailedWorkflow($job, $run);

                return;
            }

            $result = $response['result'] ?? [];
            $resources = is_array($response['resources'] ?? null) ? $response['resources'] : [];
            $this->syncResources($job, $resources);
            $job->update(['result' => $result]);

            if ($providerStep && ! $providerAlreadySucceeded) {
                $providerStep->succeed(['result' => $result]);
            }

            if ($job->action === 'compensate') {
                $vm->update(['status' => 'compensated', 'last_synced_at' => now()]);
            } else {
                $vm->update([
                    'external_id' => $result['external_id'] ?? $vm->external_id,
                    'status' => $job->action === 'create' && $job->requestSnapshot?->workflow_definition
                        ? 'provider_ready'
                        : ($result['status'] ?? ($job->action === 'delete' ? 'deleted' : 'running')),
                    'private_ip' => $result['private_ip'] ?? $vm->private_ip,
                    'public_ip' => $result['public_ip'] ?? $vm->public_ip,
                    'last_synced_at' => now(),
                    'last_applied_state' => $job->action === 'create' ? $result : $vm->last_applied_state,
                    'drift_status' => 'in_sync',
                ]);
            }

            if (($job->action === 'create' && $job->requestSnapshot?->workflow_definition) || $isBlueprintMaintenance) {
                $this->executeBlueprintWorkflow($job, $run, $result);
                $job->refresh();
                if ($job->status === JobStatus::Cancelled) {
                    if ($run->status !== 'cancelled') {
                        $run->finish('cancelled');
                    }

                    return;
                }
                if ($this->isWorkflowStepTimeout($job)) {
                    $this->finishExternallyFailedWorkflow($job, $run);

                    return;
                }
                $vm->update(['status' => 'running']);
                if ($job->action === 'create') {
                    $result['workflow_checksum'] = $job->requestSnapshot->workflow_checksum;
                }
            }
            if (in_array($job->action, ['create', BlueprintExecutionService::ACTION], true)
                && is_array($job->requestSnapshot?->output_schema)) {
                try {
                    $outputs = $this->blueprintOutputs->collect($run, $result, $job->requestSnapshot->output_schema);
                } catch (ValidationException $exception) {
                    $run->update(['context' => [
                        ...($run->context ?? []),
                        'output_validation' => [
                            'status' => 'failed',
                            'schema_checksum' => hash('sha256', json_encode($job->requestSnapshot->output_schema, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)),
                            'errors' => $exception->errors()['blueprint_outputs'] ?? [$exception->getMessage()],
                            'validated_at' => now()->toIso8601String(),
                        ],
                    ]]);
                    throw $exception;
                }
                $result['blueprint_outputs'] = $outputs;
                $run->update(['context' => [
                    ...($run->context ?? []),
                    'blueprint_outputs' => $outputs,
                    'output_validation' => [
                        'status' => 'passed',
                        'schema_checksum' => hash('sha256', json_encode($job->requestSnapshot->output_schema, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)),
                        'validated_at' => now()->toIso8601String(),
                    ],
                ]]);
                if ($outputs !== []) {
                    $this->event($job, 'outputs', count($outputs).' declared Blueprint output(s) validated.', 96);
                }
            }
            $job->refresh();
            if ($job->status === JobStatus::Cancelled) {
                if ($run->status !== 'cancelled') {
                    $run->finish('cancelled');
                }

                return;
            }
            if ($this->isWorkflowStepTimeout($job)) {
                $this->finishExternallyFailedWorkflow($job, $run);

                return;
            }
            $job->update([
                'status' => JobStatus::Succeeded,
                'result' => $result,
                'finished_at' => now(),
                'error' => null,
                'provider_error_code' => null,
                'provider_request_id' => null,
                'provider_correlation_id' => null,
                'provider_error' => null,
            ]);
            if ($resources !== []) {
                $this->event($job, 'resources', count($resources).' provider resources recorded.', 90);
            }
            $this->event($job, 'complete', 'Cloud operation completed successfully.', 100);

            $run->finish($run->steps()->where('status', 'failed')->exists() ? 'succeeded_with_warnings' : 'succeeded');

            // Notify requester and group owners
            $this->notifySuccess($job, $result);
        } catch (Throwable $exception) {
            $job->refresh();
            if ($job->status === JobStatus::Cancelled) {
                $run->steps()->where('status', 'running')->get()->each(
                    fn (WorkflowStep $step) => $step->cancel('Cancelled by an operator.')
                );
                if ($run->status !== 'cancelled') {
                    $run->finish('cancelled');
                }

                return;
            }
            if ($this->isWorkflowStepTimeout($job)) {
                $this->finishExternallyFailedWorkflow($job, $run);

                return;
            }
            report($exception);
            $diagnostics = $exception instanceof ProviderException
                ? $exception->diagnostics
                : [
                    'provider' => $account->provider,
                    'code' => class_basename($exception),
                    'message' => $exception->getMessage() ?: 'Cloud worker request failed.',
                    'http_status' => null,
                    'request_id' => null,
                    'correlation_id' => null,
                    'client_request_id' => null,
                    'target' => null,
                    'details' => [],
                    'resources' => [],
                ];
            $message = str($diagnostics['message'])->limit(2000)->toString();
            $this->syncResources(
                $job,
                is_array($diagnostics['resources'] ?? null) ? $diagnostics['resources'] : [],
            );
            $job->update([
                'status' => JobStatus::Failed,
                'error' => $message,
                'provider_error_code' => str($diagnostics['code'] ?? 'Unknown')->limit(255)->toString(),
                'provider_request_id' => filled($diagnostics['request_id'] ?? null)
                    ? str($diagnostics['request_id'])->limit(255)->toString()
                    : null,
                'provider_correlation_id' => filled($diagnostics['correlation_id'] ?? null)
                    ? str($diagnostics['correlation_id'])->limit(255)->toString()
                    : null,
                'provider_error' => $diagnostics,
                'finished_at' => now(),
            ]);
            $failedStep = $run->steps()->whereIn('status', ['running', 'failed'])->orderByDesc('sequence')->first();
            $vmWasDeleted = ($diagnostics['code'] ?? null) === 'AzureVmMissing';
            $vm->update($vmWasDeleted ? [
                'status' => 'deleted',
                'private_ip' => null,
                'public_ip' => null,
                'observed_state' => ['status' => 'deleted', 'reason' => 'Deleted outside IntelliconOps'],
                'drift_status' => 'drifted',
                'last_synced_at' => now(),
            ] : [
                'status' => $failedStep?->phase === 'post_provision' ? 'configuration_failed' : 'error',
            ]);
            $this->event($job, 'failed', $message, 100, 'error', $diagnostics);

            // Mark the running step as failed
            $runningStep = $run->steps()->where('status', 'running')->first();
            if ($runningStep) {
                $runningStep->fail($message);
            }
            $run->finish('failed');

            // Notify requester and group owners
            $this->notifyFailure($job, $message);
        } finally {
            app(BlueprintExecutionEvidenceService::class)->captureAfter($job, $this);
        }
    }

    private function executeBlueprintWorkflow(ProvisioningJob $job, WorkflowRun $run, array $providerResult): void
    {
        $host = $providerResult['public_ip'] ?? $providerResult['private_ip'] ?? $job->virtualMachine->public_ip ?? $job->virtualMachine->private_ip;
        if (! $host) {
            throw new RuntimeException('The provider returned no reachable VM address for guest workflow execution.');
        }

        $steps = $run->steps()->where('phase', 'post_provision')->whereIn('status', ['pending', 'running'])->orderBy('sequence')->get();
        foreach ($steps as $step) {
            $job->refresh();
            if ($job->status === JobStatus::Cancelled) {
                return;
            }
            if ($this->isWorkflowStepTimeout($job)) {
                throw new RuntimeException($job->error ?: 'Workflow step timed out.');
            }
            $step->refresh();
            if ($step->status === 'skipped') {
                continue;
            }
            $definition = $step->definition ?? [];
            $failedDependencies = $run->steps()->whereIn('step_key', $definition['depends_on'] ?? [])->where('status', '!=', 'succeeded')->pluck('step_key');
            if ($failedDependencies->isNotEmpty()) {
                $step->skip('Dependency not successful: '.$failedDependencies->implode(', '));

                continue;
            }
            if ($step->step_type === 'compensation') {
                $step->skip('Compensation steps run only after a declared failure path.');

                continue;
            }

            do {
                $job->refresh();
                if ($job->status === JobStatus::Cancelled) {
                    $step->cancel('Cancelled by an operator.');

                    return;
                }
                if ($this->isWorkflowStepTimeout($job)) {
                    throw new RuntimeException($job->error ?: 'Workflow step timed out.');
                }
                app(BlueprintExecutionReleaseService::class)->verifyReleased($job);
                if ($step->status !== 'running') {
                    $step->start();
                }
                try {
                    if ($step->step_type === 'notification') {
                        $message = $definition['config']['message'] ?? $step->name;
                        $this->event($job, 'workflow', $message, min(95, 60 + ($step->sequence * 5)));
                        $output = ['message' => $message];
                    } elseif ($step->step_type === 'condition') {
                        $config = $definition['config'] ?? [];
                        $context = ['vm' => $job->virtualMachine->toArray()];
                        $actual = data_get($context, $config['field']);
                        $matched = $actual === ($config['equals'] ?? null);
                        if (! $matched) {
                            $run->steps()->whereIn('step_key', $config['skip_steps_when_false'] ?? [])->where('status', 'pending')
                                ->each(fn (WorkflowStep $conditionalStep) => $conditionalStep->skip("Condition '{$step->step_key}' evaluated false."));
                        }
                        $output = ['matched' => $matched, 'actual' => $actual, 'expected' => $config['equals'] ?? null];
                    } else {
                        $output = $this->executeAutomationStep($job, $step, $host);
                    }
                    $job->refresh();
                    if ($this->isWorkflowStepTimeout($job)) {
                        throw new RuntimeException($job->error ?: 'Workflow step timed out.');
                    }
                    $step->succeed($output);
                    $this->event($job, 'workflow', "Workflow step '{$step->name}' completed.", min(95, 60 + ($step->sequence * 5)));
                    break;
                } catch (Throwable $exception) {
                    $step->fail(str($exception->getMessage())->limit(2000)->toString());
                    $job->refresh();
                    if ($exception instanceof HttpException || $this->isWorkflowStepTimeout($job)) {
                        throw $exception;
                    }
                    if ($step->attempts < $step->max_attempts) {
                        $this->event($job, 'workflow', "Retrying workflow step '{$step->name}'.", min(95, 60 + ($step->sequence * 5)), 'warning');

                        continue;
                    }
                    if ($step->failure_behavior === 'continue') {
                        $this->event($job, 'workflow', "Workflow step '{$step->name}' failed but is configured to continue.", min(95, 60 + ($step->sequence * 5)), 'warning');
                        break;
                    }
                    throw $exception;
                }
            } while ($step->attempts < $step->max_attempts);
        }
    }

    private function isWorkflowStepTimeout(ProvisioningJob $job): bool
    {
        return $job->status === JobStatus::Failed
            && $job->provider_error_code === 'WorkflowStepTimeout';
    }

    private function finishExternallyFailedWorkflow(ProvisioningJob $job, WorkflowRun $run): void
    {
        $message = $job->error ?: 'Workflow step timed out.';
        $run->steps()->where('status', 'running')->get()->each(
            fn (WorkflowStep $step) => $step->fail($message),
        );
        $run->steps()->where('status', 'pending')->get()->each(
            fn (WorkflowStep $step) => $step->skip('The Blueprint job stopped after its Workflow timeout.'),
        );
        if ($run->status !== 'failed') {
            $run->finish('failed');
        }
    }

    private function executeAutomationStep(ProvisioningJob $job, WorkflowStep $step, string $host): array
    {
        $definition = $step->definition ?? [];
        $stepOutputs = $step->run->steps()->where('status', 'succeeded')->get()
            ->mapWithKeys(fn (WorkflowStep $completed) => [
                $completed->step_key => ['outputs' => $completed->outputs ?? []],
            ])->all();
        $requestInputs = $job->requestSnapshot?->request_params ?? [];
        $config = $this->templateResolver->resolve($definition['config'] ?? [], [
            'inputs' => array_merge($requestInputs, $requestInputs['blueprint_inputs'] ?? []),
            'steps' => $stepOutputs,
        ]);
        foreach ($config['secret_references'] ?? [] as $name => $reference) {
            $config['variables'][$name] = $this->secretResolver->resolve($reference);
        }
        unset($config['secret_references']);
        $payload = [
            'job_id' => $job->id,
            'provider' => $job->virtualMachine->provider,
            'host' => $host,
            'remote_user' => $this->automationRemoteUser($job->virtualMachine->provider),
            'resource_group' => $job->virtualMachine->resource_group_name,
            'vm_name' => $job->virtualMachine->name,
            'requires_ssh_key' => collect($job->requestSnapshot?->workflow_definition['steps'] ?? [])
                ->contains(fn (array $definition) => ($definition['type'] ?? null) === 'ansible'),
            'step' => [
                'key' => $step->step_key,
                'name' => $step->name,
                'type' => $step->step_type,
                'timeout_seconds' => $step->timeout_seconds,
                'config' => $config,
            ],
        ];

        // Only send Azure credentials for Azure VMs; AWS automation steps
        // (guest_ready, health_check) don't need cloud-provider credentials.
        if ($job->virtualMachine->provider === 'azure') {
            $payload['credentials'] = [
                'tenant_id' => $job->virtualMachine->cloudAccount->tenant_id,
                'subscription_id' => $job->virtualMachine->cloudAccount->subscription_id,
                'client_id' => $job->virtualMachine->cloudAccount->client_id,
                'client_secret' => $job->virtualMachine->cloudAccount->credentials['client_secret'] ?? null,
            ];
        }

        $response = app(WorkerExecutionGrantService::class)->post(
            $this->http()->timeout($step->timeout_seconds + 15), '/v1/automation/execute', $payload, $job, $step,
        );

        if ($response->failed()) {
            $detail = $response->json('detail');
            $message = is_array($detail) ? ($detail['message'] ?? json_encode($detail)) : $detail;
            throw new ProviderException([
                'provider' => $job->virtualMachine->provider,
                'code' => is_array($detail) ? ($detail['code'] ?? 'AutomationStepFailed') : 'AutomationStepFailed',
                'message' => $message ?: "Automation worker returned HTTP {$response->status()}.",
                'http_status' => $response->status(),
                'request_id' => null,
                'correlation_id' => null,
                'client_request_id' => null,
                'target' => $host,
                'details' => [],
                'resources' => [],
            ]);
        }

        return $response->json();
    }

    private function automationRemoteUser(string $provider): string
    {
        return $provider === 'aws'
            ? 'ubuntu'
            : config('services.intelliconops_worker.remote_user', 'intelliconops');
    }

    /**
     * Execute an automation step with a raw payload (no ProvisioningJob required).
     * Used by AI Day-2 operations.
     */
    public function executeAutomationStepRaw(array $payload): array
    {
        if (! isset($payload['step']['timeout_seconds'])) {
            $payload['step']['timeout_seconds'] = 600;
        }
        $timeout = ($payload['step']['timeout_seconds'] ?? 600) + 15;
        $response = app(WorkerExecutionGrantService::class)->post(
            $this->http()->timeout($timeout), '/v1/automation/execute', $payload,
        );
        if ($response->failed()) {
            $detail = $response->json('detail');

            return ['ok' => false, 'output' => is_array($detail) ? ($detail['message'] ?? json_encode($detail)) : (string) $detail, 'details' => ['error' => is_array($detail) ? ($detail['message'] ?? '') : (string) $detail]];
        }

        return $response->json();
    }

    public function cancelAutomation(int $jobId): bool
    {
        try {
            $response = app(WorkerExecutionGrantService::class)->post(
                $this->http()->timeout(10),
                "/v1/automation/jobs/{$jobId}/cancel",
                [],
            );

            return $response->successful() && (bool) $response->json('cancelled');
        } catch (Throwable) {
            return false;
        }
    }

    private function providerDiagnostics(mixed $detail, int $workerStatus, string $provider): array
    {
        if (! is_array($detail)) {
            return [
                'provider' => $provider,
                'code' => 'WorkerHttpError',
                'message' => is_string($detail) && $detail !== ''
                    ? $detail
                    : "Cloud worker returned HTTP {$workerStatus}.",
                'http_status' => $workerStatus,
                'request_id' => null,
                'correlation_id' => null,
                'client_request_id' => null,
                'target' => null,
                'details' => [],
                'resources' => [],
            ];
        }

        return [
            'provider' => (string) ($detail['provider'] ?? $provider),
            'code' => (string) ($detail['code'] ?? 'Unknown'),
            'message' => (string) ($detail['message'] ?? "Cloud worker returned HTTP {$workerStatus}."),
            'http_status' => $detail['http_status'] ?? $workerStatus,
            'request_id' => $detail['request_id'] ?? null,
            'correlation_id' => $detail['correlation_id'] ?? null,
            'client_request_id' => $detail['client_request_id'] ?? null,
            'target' => $detail['target'] ?? null,
            'details' => is_array($detail['details'] ?? null) ? $detail['details'] : [],
            'resources' => is_array($detail['resources'] ?? null) ? $detail['resources'] : [],
        ];
    }

    private function syncResources(ProvisioningJob $job, array $resources): void
    {
        foreach (array_slice($resources, 0, 100) as $resource) {
            if (! is_array($resource) || blank($resource['resource_type'] ?? null) || blank($resource['name'] ?? null)) {
                continue;
            }

            $provider = str($resource['provider'] ?? $job->virtualMachine->provider)->limit(50)->toString();
            $type = str($resource['resource_type'])->limit(100)->toString();
            $name = str($resource['name'])->limit(255)->toString();
            $resourceId = filled($resource['resource_id'] ?? null)
                ? str($resource['resource_id'])->limit(4000)->toString()
                : null;
            $key = hash('sha256', strtolower("{$provider}|{$type}|".($resourceId ?: $name)));
            $model = $job->resources()->firstOrNew(['resource_key' => $key]);
            $model->fill([
                'virtual_machine_id' => $job->virtual_machine_id,
                'provider' => $provider,
                'resource_type' => $type,
                'name' => $name,
                'resource_id' => $resourceId,
                'phase' => str($resource['phase'] ?? 'unknown')->limit(100)->toString(),
                'status' => str($resource['status'] ?? 'unknown')->limit(50)->toString(),
                'created_by_job' => $model->created_by_job || (bool) ($resource['created_by_job'] ?? false),
                'metadata' => $this->resourceMetadata($resource['metadata'] ?? null),
            ]);
            $model->save();
        }
    }

    private function resourceMetadata(mixed $metadata): array
    {
        if (! is_array($metadata)) {
            return [];
        }

        $encoded = json_encode($metadata);

        return $encoded !== false && strlen($encoded) <= 16384
            ? $metadata
            : ['truncated' => true];
    }

    private function event(
        ProvisioningJob $job,
        string $phase,
        string $message,
        int $progress,
        string $level = 'info',
        ?array $context = null,
    ): void {
        $job->events()->create(compact('phase', 'message', 'progress', 'level', 'context') + ['created_at' => now()]);
    }

    /**
     * Collect notification recipients: requester + group owners.
     */
    private function recipients(ProvisioningJob $job): array
    {
        $job->loadMissing('virtualMachine.group.members', 'requester');
        $owners = $job->virtualMachine->group->members()
            ->wherePivot('role', GroupRole::Owner->value)
            ->get();

        // Merge requester + owners, deduplicate by ID
        $recipients = collect([$job->requester])->merge($owners)->unique('id');

        return $recipients->all();
    }

    /**
     * Build standard notification context from a job.
     */
    private function jobContext(ProvisioningJob $job, ?array $result = []): array
    {
        return [
            'job_id' => $job->id,
            'vm_name' => $job->virtualMachine->name ?? 'unknown',
            'vm_id' => $job->virtualMachine->id,
            'action' => $job->action,
            'group' => $job->virtualMachine->group->name ?? null,
        ];
    }

    private function notifySuccess(ProvisioningJob $job, array $result): void
    {
        $notifier = app(NotificationService::class);
        $webhook = app(WebhookService::class);
        $context = array_merge($this->jobContext($job, $result), [
            'private_ip' => $result['private_ip'] ?? null,
            'public_ip' => $result['public_ip'] ?? null,
        ]);
        $actionUrl = route('jobs.show', $job);
        $subject = "Job #{$job->id}: {$job->action} completed for '{$context['vm_name']}'";

        $notifier->dispatch('job.completed', $this->recipients($job), $subject,
            "The {$job->action} job for {$context['vm_name']} completed successfully.", $context, $actionUrl);

        $webhook->dispatch('job.completed', $context);
    }

    private function notifyFailure(ProvisioningJob $job, string $errorMessage): void
    {
        $notifier = app(NotificationService::class);
        $webhook = app(WebhookService::class);
        $context = array_merge($this->jobContext($job), [
            'error' => $errorMessage,
        ]);
        $actionUrl = route('jobs.show', $job);
        $subject = "Job #{$job->id}: {$job->action} failed for '{$context['vm_name']}'";

        $notifier->dispatch('job.failed', $this->recipients($job), $subject,
            "The {$job->action} job for {$context['vm_name']} failed: {$errorMessage}", $context, $actionUrl);

        $webhook->dispatch('job.failed', $context);
    }

    // ─── Workload NAT (router as NAT gateway for workload VMs) ──────────

    /**
     * Enable or disable outbound internet access for workload VMs by using
     * the WireGuard router as a NAT gateway.  This is cheaper than a cloud
     * NAT Gateway (~$32/mo) and uses the existing router VM.
     *
     * @param  array{router_tunnel_ip: string, router_ssh_user: string, workload_subnet: string, cloud_config: array<string, string>}  $params
     * @return array{success: bool, enabled: bool|null, message: string, details: array}
     */
    public function toggleWorkloadNat(CloudAccount $account, bool $enable, array $params): array
    {
        $body = [
            'enabled' => $enable,
            'provider' => $account->provider,
            'credentials' => $this->credentialsPayload($account),
            'router_tunnel_ip' => $params['router_tunnel_ip'],
            'router_ssh_user' => $params['router_ssh_user'] ?? 'intelliconops',
            'workload_subnet' => $params['workload_subnet'],
            'cloud_config' => $params['cloud_config'] ?? [],
        ];
        if (! empty($params['ssh_key_path'])) {
            $body['ssh_key_path'] = $params['ssh_key_path'];
        }

        $response = app(WorkerExecutionGrantService::class)->post(
            $this->http()->timeout(120),
            '/v1/connectivity/workload-nat',
            $body,
        );

        if ($response->failed()) {
            $detail = $response->json('detail');
            $message = is_array($detail) ? ($detail['message'] ?? json_encode($detail)) : ($detail ?? "HTTP {$response->status()}");

            return ['success' => false, 'enabled' => null, 'message' => $message, 'details' => []];
        }

        return $response->json();
    }

    /**
     * Check whether workload NAT is currently active on the router.
     *
     * @return array{success: bool, enabled: bool|null, message: string, details: array}
     */
    public function workloadNatStatus(string $routerTunnelIp, string $workloadSubnet, string $sshUser = 'intelliconops', ?string $sshKeyPath = null): array
    {
        $query = [
            'router_tunnel_ip' => $routerTunnelIp,
            'ssh_user' => $sshUser,
            'workload_subnet' => $workloadSubnet,
        ];
        if ($sshKeyPath !== null) {
            $query['ssh_key_path'] = $sshKeyPath;
        }

        $response = $this->http()
            ->timeout(30)
            ->get(config('services.intelliconops_worker.url').'/v1/connectivity/workload-nat/status', $query);

        if ($response->failed()) {
            return ['success' => false, 'enabled' => null, 'message' => 'Could not reach worker.', 'details' => []];
        }

        return $response->json();
    }
}
