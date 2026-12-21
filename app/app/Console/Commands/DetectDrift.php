<?php

namespace App\Console\Commands;

use App\Models\VirtualMachine;
use App\Services\DriftService;
use Illuminate\Console\Command;

class DetectDrift extends Command
{
    protected $signature = 'intelliconops:detect-drift
                            {vm? : The ID of a specific VM to check}
                            {--all : Check drift for all managed VMs}
                            {--origin= : Filter by origin (managed, imported)}
                            {--show-drifted : Only show VMs with detected drift}';

    protected $description = 'Detect configuration drift between desired state and provider-observed state';

    public function handle(DriftService $driftService): int
    {
        $vmId = $this->argument('vm');

        if ($vmId) {
            return $this->checkSingleVm((int) $vmId, $driftService);
        }

        if ($this->option('all')) {
            return $this->checkAllVms($driftService);
        }

        $this->info('Usage:');
        $this->line('  php artisan intelliconops:detect-drift <vm_id>    Check a specific VM');
        $this->line('  php artisan intelliconops:detect-drift --all       Check all managed VMs');
        $this->line('  php artisan intelliconops:detect-drift --all --show-drifted  Only show drifted VMs');
        $this->line('  php artisan intelliconops:detect-drift --all --origin=imported  Check imported VMs');

        $this->newLine();
        $this->info('Current drift summary:');

        $stats = VirtualMachine::selectRaw("coalesce(drift_status, 'unknown') as ds, count(*) as cnt")
            ->whereNotNull('external_id')
            ->groupBy('ds')
            ->pluck('cnt', 'ds');

        foreach (['in_sync', 'drifted', 'unknown'] as $status) {
            $count = $stats[$status] ?? 0;
            $icon = match ($status) {
                'in_sync' => '✓',
                'drifted' => '⚠',
                default => '?',
            };
            $this->line("  {$icon} {$status}: {$count}");
        }

        return self::SUCCESS;
    }

    private function checkSingleVm(int $vmId, DriftService $driftService): int
    {
        $vm = VirtualMachine::with('cloudAccount')->find($vmId);

        if (! $vm) {
            $this->error("VM with ID {$vmId} not found.");

            return self::FAILURE;
        }

        $this->info("Checking drift for {$vm->name} ({$vm->provider})...");

        $result = $driftService->detectForVm($vm);

        $this->displayResult($vm->name, $result);

        return $result['drift_status'] !== 'unknown' ? self::SUCCESS : self::FAILURE;
    }

    private function checkAllVms(DriftService $driftService): int
    {
        $origin = $this->option('origin');
        $showOnlyDrifted = $this->option('show-drifted');

        $query = VirtualMachine::with('cloudAccount')
            ->whereNotNull('external_id');

        if ($origin) {
            $query->where('origin', $origin);
        } else {
            $query->where('origin', 'managed');
        }

        $vms = $query->get();

        if ($vms->isEmpty()) {
            $this->warn('No VMs found to check.');

            return self::SUCCESS;
        }

        $this->info("Checking drift for {$vms->count()} VMs...");
        $bar = $this->output->createProgressBar($vms->count());
        $bar->start();

        $results = [];
        foreach ($vms as $vm) {
            $result = $driftService->detectForVm($vm);
            $results[] = ['vm' => $vm, 'result' => $result];
            $bar->advance();
        }

        $bar->finish();
        $this->newLine(2);

        // Summary
        $inSync = count(array_filter($results, fn ($r) => $r['result']['drift_status'] === 'in_sync'));
        $driftedCount = count(array_filter($results, fn ($r) => $r['result']['drift_status'] === 'drifted'));
        $unknownCount = count(array_filter($results, fn ($r) => $r['result']['drift_status'] === 'unknown'));

        $this->info("✓ In sync: {$inSync}   ⚠ Drifted: {$driftedCount}   ? Unknown: {$unknownCount}");

        // Show drifted VMs
        foreach ($results as $entry) {
            $result = $entry['result'];
            if ($showOnlyDrifted && $result['drift_status'] !== 'drifted') {
                continue;
            }
            $this->displayResult($entry['vm']->name, $result);
        }

        return $driftedCount > 0 ? self::FAILURE : self::SUCCESS;
    }

    private function displayResult(string $name, array $result): void
    {
        $status = $result['drift_status'];
        $icon = match ($status) {
            'in_sync' => '✓',
            'drifted' => '⚠',
            default => '?',
        };

        $this->line("  {$icon} {$name}: <fg=".match ($status) {
            'in_sync' => 'green',
            'drifted' => 'yellow',
            default => 'gray',
        }.">{$status}</>");

        if (! empty($result['error'])) {
            $this->line("    <fg=gray>Error: {$result['error']}</>");
        }

        if (! empty($result['drifted_fields'])) {
            foreach ($result['drifted_fields'] as $field) {
                if ($field['drifted']) {
                    $d = is_scalar($field['desired']) ? $field['desired'] : json_encode($field['desired']);
                    $o = is_scalar($field['observed']) ? $field['observed'] : json_encode($field['observed']);
                    $this->line("    <fg=yellow>  {$field['label']}: desired={$d}, observed={$o}</>");
                }
            }
        }
    }
}
