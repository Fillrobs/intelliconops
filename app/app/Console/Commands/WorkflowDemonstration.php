<?php

namespace App\Console\Commands;

use App\Models\AutomationRun;
use App\Models\User;
use App\Models\VirtualMachine;
use App\Services\AutomationWorkflowRunner;
use App\Services\WorkflowDemonstrationService;
use Illuminate\Console\Command;
use Throwable;

class WorkflowDemonstration extends Command
{
    protected $signature = 'intelliconops:workflow-demo
                            {action : install, start, or status}
                            {--provider=azure : Provider to install}
                            {--vm= : Existing VM ID or exact name}
                            {--user= : Requesting user ID or email}
                            {--run= : Automation Run ID}';

    protected $description = 'Install, start, or inspect the governed Apache Hello World demonstration Workflow';

    public function handle(
        WorkflowDemonstrationService $demonstration,
        AutomationWorkflowRunner $runner,
    ): int {
        try {
            return match ($this->argument('action')) {
                'install' => $this->install($demonstration),
                'start' => $this->start($demonstration, $runner),
                'status' => $this->status(),
                default => $this->invalidAction(),
            };
        } catch (Throwable $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }
    }

    private function install(WorkflowDemonstrationService $demonstration): int
    {
        $administrator = $this->user($this->option('user'))
            ?? User::query()->whereHas('role', fn ($query) => $query->where('name', 'administrator'))->first();
        if (! $administrator) {
            $this->error('An administrator is required; provide --user with an administrator ID or email.');

            return self::FAILURE;
        }
        $provider = (string) $this->option('provider');
        $version = $demonstration->install($provider, $administrator);

        $this->info("Installed '{$version->workflow->label}' v{$version->version}.");
        $this->line("Workflow version ID: {$version->id}");
        $this->line('Blueprint steps: '.$version->steps->pluck('name')->implode(' -> '));
        if (! $version->is_published) {
            $this->warn('The demonstration is a draft. Independently approve its component Blueprints in Catalogue Adoption, assign eligible VM groups, then run install again.');
        }

        return self::SUCCESS;
    }

    private function start(
        WorkflowDemonstrationService $demonstration,
        AutomationWorkflowRunner $runner,
    ): int {
        $vm = $this->virtualMachine($this->option('vm'));
        $user = $this->user($this->option('user'));
        if (! $vm || ! $user) {
            $this->error('Start requires an existing --vm ID/name and a --user ID/email.');

            return self::FAILURE;
        }
        $version = $demonstration->published($vm->provider);
        if (! $version) {
            $this->error("Install the {$vm->provider} demonstration before starting it.");

            return self::FAILURE;
        }

        $run = $runner->start($version, $vm, [], $user);
        $this->info("Automation Run #{$run->id} started with status: {$run->status}.");
        $this->line("Inspect it with: php artisan intelliconops:workflow-demo status --run={$run->id}");

        return self::SUCCESS;
    }

    private function status(): int
    {
        $runId = filter_var($this->option('run'), FILTER_VALIDATE_INT);
        $run = $runId
            ? AutomationRun::query()->with('stepRuns.versionStep')->find($runId)
            : null;
        if (! $run) {
            $this->error('Status requires a valid --run Automation Run ID.');

            return self::FAILURE;
        }

        $this->info("Automation Run #{$run->id}: {$run->status}");
        $this->table(
            ['Step', 'Status', 'Blueprint version', 'Outputs'],
            $run->stepRuns->map(fn ($step) => [
                $step->versionStep->name,
                $step->status,
                $step->versionStep->blueprintVersion?->version ?? 'unavailable',
                $step->outputs === null ? '-' : json_encode($step->outputs, JSON_UNESCAPED_SLASHES),
            ])->all(),
        );

        $verification = $run->stepRuns
            ->first(fn ($step) => $step->versionStep->step_key === 'verify_website')
            ?->outputs;
        if (is_array($verification)) {
            $this->newLine();
            $this->line('HTTP '.($verification['http_status'] ?? 'unknown'));
            $this->line(($verification['content_confirmed'] ?? false)
                ? 'Hello World confirmed'
                : 'Hello World not confirmed');
        }

        return self::SUCCESS;
    }

    private function user(mixed $identifier): ?User
    {
        if (! is_string($identifier) || trim($identifier) === '') {
            return null;
        }

        return User::query()
            ->where(fn ($query) => $query->where('email', $identifier)
                ->when(ctype_digit($identifier), fn ($query) => $query->orWhere('id', (int) $identifier)))
            ->first();
    }

    private function virtualMachine(mixed $identifier): ?VirtualMachine
    {
        if (! is_string($identifier) || trim($identifier) === '') {
            return null;
        }

        return VirtualMachine::query()
            ->where(fn ($query) => $query->where('name', $identifier)
                ->when(ctype_digit($identifier), fn ($query) => $query->orWhere('id', (int) $identifier)))
            ->first();
    }

    private function invalidAction(): int
    {
        $this->error('Action must be install, start, or status.');

        return self::FAILURE;
    }
}
