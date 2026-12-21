<?php

namespace App\Console\Commands;

use App\Enums\JobStatus;
use App\Jobs\ManageVirtualMachine;
use App\Models\VmSchedule;
use App\Services\IdempotencyService;
use Illuminate\Console\Command;

class EvaluateSchedules extends Command
{
    protected $signature = 'intelliconops:evaluate-schedules
                            {--dry-run : Show what would trigger without executing}';

    protected $description = 'Evaluate VM schedules and trigger start/stop actions';

    public function handle(IdempotencyService $idempotency): int
    {
        $schedules = VmSchedule::with('virtualMachine')->get();
        $triggered = 0;

        foreach ($schedules as $schedule) {
            if (! $schedule->shouldTrigger()) {
                continue;
            }

            $vm = $schedule->virtualMachine;
            if (! $vm || $vm->status === 'deleted') {
                continue;
            }

            $action = $schedule->action;

            // Skip if VM is already in the target state
            if ($action === 'stop' && $vm->status === 'stopped') {
                continue;
            }
            if ($action === 'start' && $vm->status === 'running') {
                continue;
            }

            if ($this->option('dry-run')) {
                $this->line("  <fg=cyan>⏰</> Would {$action} {$vm->name} ({$schedule->schedule_label})");

                continue;
            }

            // Create and dispatch the action job
            $requestFingerprint = [
                'external_id' => $vm->external_id,
                'action' => $action,
            ];

            [$job, $wasCreated] = $idempotency->firstOrCreate([
                'virtual_machine_id' => $vm->id,
                'requested_by' => 1, // system
                'approved_by' => 1,
                'approved_at' => now(),
                'action' => $action,
                'status' => JobStatus::Queued,
                'request' => ['external_id' => $vm->external_id],
            ], $requestFingerprint);

            if ($wasCreated) {
                $job->events()->create([
                    'phase' => 'schedule',
                    'message' => "Scheduled {$action} triggered by {$schedule->schedule_label}.",
                    'progress' => 5,
                    'created_at' => now(),
                ]);
                ManageVirtualMachine::dispatch($job->id);
                $triggered++;
                $this->line("  <fg=green>⏰</> {$action} {$vm->name} ({$schedule->schedule_label})");
            }

            $schedule->update(['last_triggered_at' => now()]);
        }

        if ($triggered === 0 && ! $this->option('dry-run')) {
            $this->info('No schedules triggered.');
        } elseif ($this->option('dry-run')) {
            $this->info('Dry run complete.');
        } else {
            $this->info("{$triggered} schedule(s) triggered.");
        }

        return self::SUCCESS;
    }
}
