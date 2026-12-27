<?php

namespace App\Jobs;

use App\Enums\JobStatus;
use App\Jobs\Middleware\RestoreTraceContext;
use App\Models\User;
use App\Models\WorkflowStep;
use App\Services\BlueprintExecutionReleaseService;
use App\Services\IacBlueprintBindingContext;
use App\Services\IacDeploymentManager;
use App\Services\WorkflowTemplateResolver;
use App\Support\Audit;
use App\Support\TraceContext;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Str;
use Throwable;

class PrepareBlueprintIacPlan implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 960;

    public int $uniqueFor = 960;

    public array $traceContextPayload = [];

    public function __construct(public int $workflowStepId)
    {
        $this->traceContextPayload = app(TraceContext::class)->toArray();
    }

    public function uniqueId(): string
    {
        return "blueprint-iac-plan:{$this->workflowStepId}";
    }

    public function middleware(): array
    {
        return [new RestoreTraceContext];
    }

    public function handle(
        IacDeploymentManager $manager,
        WorkflowTemplateResolver $resolver,
        IacBlueprintBindingContext $bindingContext,
    ): void {
        $step = WorkflowStep::with(['run.job.requestSnapshot', 'run.job.virtualMachine.cloudAccount', 'iacDeployment'])
            ->findOrFail($this->workflowStepId);
        $job = $step->run->job;
        $vm = $job->virtualMachine;
        $user = User::findOrFail($job->requested_by);

        if ($step->status !== 'running' || $job->status === JobStatus::Cancelled) {
            return;
        }

        try {
            app(BlueprintExecutionReleaseService::class)->verifyReleased($job);
            $definition = $step->definition ?? [];
            $config = $definition['config'] ?? [];
            $requestInputs = $job->requestSnapshot?->request_params ?? [];
            // Flatten network.* keys so {{ inputs.subnet_id }} resolves.
            if (isset($requestInputs['network']) && is_array($requestInputs['network'])) {
                foreach ($requestInputs['network'] as $k => $v) {
                    $requestInputs[$k] = $v;
                }
            }
            // The VM request form uses provider-neutral field names while
            // approved modules use provider-native Blueprint input names.
            $requestInputs['instance_type'] ??= $requestInputs['size'] ?? null;
            $requestInputs['root_volume_gb'] ??= $requestInputs['os_disk_gb'] ?? null;
            $requestInputs['associate_public_ip'] ??= $requestInputs['public_ip'] ?? false;
            // Normalise image to the approved catalogue key.
            if (isset($requestInputs['image']) && is_string($requestInputs['image']) && str_contains($requestInputs['image'], ':')) {
                $requestInputs['image'] = 'ubuntu-24.04';
            }
            // Seed fixed platform values that are not user-supplied request inputs.
            $requestInputs['ssh_key_reference'] ??= 'platform-automation';
            $requestInputs['image'] ??= 'ubuntu-24.04';
            $context = [
                'inputs' => array_merge($requestInputs, $requestInputs['blueprint_inputs'] ?? []),
                'platform' => $bindingContext->for($vm->cloudAccount, $requestInputs),
                'steps' => [],
            ];
            $inputs = $resolver->resolve($config['inputs'] ?? [], $context);
            if (! is_array($inputs)) {
                throw new \RuntimeException('The OpenTofu Blueprint step did not resolve to an input object.');
            }
            // Drop empty optional collections; the worker expects objects, not [].
            foreach (['tags', 'labels'] as $collection) {
                if (isset($inputs[$collection]) && $inputs[$collection] === []) {
                    unset($inputs[$collection]);
                }
            }

            $deployment = $step->iacDeployment ?: $manager->create($user, [
                'cloud_account_id' => $vm->cloud_account_id,
                'blueprint_id' => $job->requestSnapshot?->blueprint_id,
                'workflow_step_id' => $step->id,
                'name' => Str::limit("{$vm->name}-workflow-{$step->id}", 128, ''),
                'description' => "Created by Blueprint workflow job {$job->id}, step {$step->step_key}.",
                'module_key' => $config['module_key'],
                'module_version' => $config['module_version'],
                'inputs' => $inputs,
            ]);
            if ($deployment->cloud_provider !== $vm->provider) {
                throw new \RuntimeException('The OpenTofu module provider does not match the Blueprint cloud account.');
            }
            $vm->update(['iac_deployment_id' => $deployment->id]);

            $validation = $manager->validate($deployment->fresh(), $user);
            if (! $validation['ok']) {
                throw new \RuntimeException($validation['run']->error_summary ?: 'OpenTofu validation failed.');
            }
            $plan = $manager->plan($deployment->fresh(), $user);
            if (! $plan['ok']) {
                throw new \RuntimeException($plan['run']->error_summary ?: 'OpenTofu plan generation failed.');
            }

            $planRun = $plan['run'];
            $step->waitForApproval([
                'deployment_id' => $deployment->id,
                'plan_id' => $planRun->id,
                'plan_hash' => $planRun->plan_hash,
                'summary' => [
                    'add' => $planRun->add_count,
                    'change' => $planRun->change_count,
                    'replace' => $planRun->replace_count,
                    'destroy' => $planRun->destroy_count,
                ],
                'risk_level' => $planRun->risk_level,
                'expires_at' => $planRun->plan_expires_at?->toIso8601String(),
            ]);
            $step->run->update(['status' => 'awaiting_approval']);
            $job->update(['status' => JobStatus::PendingApproval]);
            $vm->update(['status' => 'awaiting_approval']);
            $job->events()->create([
                'level' => 'warning',
                'phase' => 'iac_approval',
                'message' => "OpenTofu plan {$planRun->id} is ready for review and approval.",
                'progress' => 35,
                'context' => ['deployment_id' => $deployment->id, 'plan_id' => $planRun->id],
                'created_at' => now(),
            ]);
            Audit::record('blueprint.iac_plan_ready', $step, null, [
                'job_id' => $job->id,
                'deployment_id' => $deployment->id,
                'plan_id' => $planRun->id,
                'plan_hash' => $planRun->plan_hash,
            ]);
        } catch (Throwable $exception) {
            report($exception);
            $message = Str::limit($exception->getMessage() ?: 'OpenTofu Blueprint planning failed.', 2000, '');
            $step->fail($message);
            $step->run->finish('failed');
            $job->update(['status' => JobStatus::Failed, 'error' => $message, 'finished_at' => now()]);
            $vm->update(['status' => 'error']);
            $job->events()->create([
                'level' => 'error',
                'phase' => 'iac_plan',
                'message' => $message,
                'progress' => 100,
                'created_at' => now(),
            ]);
            app(\App\Services\BlueprintExecutionEvidenceService::class)->captureAfter($job, app(\App\Services\CloudWorker::class));
            app(\App\Services\AutomationWorkflowRunner::class)->advanceForJob($job->id);
        }
    }
}
