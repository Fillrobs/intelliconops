<?php

namespace App\Console\Commands;

use App\Enums\JobStatus;
use App\Models\VirtualMachine;
use App\Services\NotificationService;
use App\Services\WebhookService;
use Illuminate\Console\Command;

class CheckLeases extends Command
{
    protected $signature = 'intelliconops:check-leases
                            {--dry-run : Report expiring leases without updating notification timestamps}
                            {--days= : Days ahead to check (default: 7, 3, 1)}';

    protected $description = 'Check for VMs with expiring leases and notify owners';

    public function handle(NotificationService $notifier, WebhookService $webhook): int
    {
        $windows = array_map('intval', explode(',', $this->option('days') ?: '7,3,1'));
        $now = now();
        $totalNotified = 0;

        foreach ($windows as $days) {
            $cutoff = $now->copy()->addDays($days);
            $startWindow = $now->copy()->addDays($days)->subHours(2);

            $vms = VirtualMachine::with('owner')
                ->whereNotNull('lease_expires_at')
                ->where('lease_expires_at', '>', $startWindow)
                ->where('lease_expires_at', '<=', $cutoff)
                ->where(function ($q) use ($days) {
                    // Only notify once per window
                    $q->whereNull('lease_notified_at')
                        ->orWhere('lease_notified_at', '<', now()->subDays($days + 1));
                })
                ->get();

            foreach ($vms as $vm) {
                $daysLeft = (int) round($now->diffInHours($vm->lease_expires_at, false) / 24, 0);

                if ($this->option('dry-run')) {
                    $this->line("  <fg=yellow>⏳</> {$vm->name} — expires in {$daysLeft} day(s) ({$vm->lease_expires_at->format('Y-m-d')}) — owner: {$vm->owner->name}");

                    continue;
                }

                // Create a job event for the audit trail
                $vm->jobs()->create([
                    'virtual_machine_id' => $vm->id,
                    'requested_by' => 1,
                    'action' => 'lease_warning',
                    'status' => JobStatus::Succeeded,
                    'result' => [
                        'days_remaining' => $daysLeft,
                        'expires_at' => $vm->lease_expires_at->toIso8601String(),
                    ],
                    'started_at' => now(),
                    'finished_at' => now(),
                ]);

                $vm->update(['lease_notified_at' => now()]);
                $totalNotified++;

                // Send in-app + email notification
                $actionUrl = route('virtual-machines.show', $vm);
                $context = [
                    'vm_name' => $vm->name,
                    'vm_id' => $vm->id,
                    'days_remaining' => $daysLeft,
                    'expires_at' => $vm->lease_expires_at->format('Y-m-d'),
                ];
                $subject = $daysLeft <= 1
                    ? "URGENT: '{$vm->name}' lease expires tomorrow!"
                    : "'{$vm->name}' lease expires in {$daysLeft} days";

                $notifier->dispatch(
                    'lease.expiring',
                    [$vm->owner],
                    $subject,
                    "The lease for '{$vm->name}' expires on {$vm->lease_expires_at->format('d M Y')}. Extend the lease or the VM may be stopped.",
                    $context,
                    $actionUrl
                );

                // Fire webhook
                $webhook->dispatch('lease.expiring', $context);

                $this->line("  <fg=yellow>⏳</> Notified {$vm->owner->name}: {$vm->name} expires in {$daysLeft} day(s)");
            }
        }

        if ($totalNotified === 0 && ! $this->option('dry-run')) {
            $this->info('No leases require notification.');
        } elseif ($this->option('dry-run')) {
            $this->info('Dry run complete. Run without --dry-run to send notifications.');
        } else {
            $this->info("{$totalNotified} lease notification(s) created.");
        }

        return self::SUCCESS;
    }
}
