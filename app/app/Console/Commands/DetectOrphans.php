<?php

namespace App\Console\Commands;

use App\Models\OrphanedResource;
use App\Services\OrphanService;
use Illuminate\Console\Command;

class DetectOrphans extends Command
{
    protected $signature = 'intelliconops:detect-orphans
                            {--cleanup-auto : Automatically clean up all detected orphans (DANGER)}
                            {--type= : Filter by resource type (managed_disk, network_interface, public_ip_address)}';

    protected $description = 'Detect orphaned Azure resources (unattached disks, NICs, public IPs) and optionally clean them up';

    public function handle(OrphanService $orphanService): int
    {
        $this->info('Scanning for orphaned Azure resources across all enabled accounts...');

        $result = $orphanService->detectAll();

        $errors = $result['errors'] ?? [];
        $total = $result['totalOrphaned'] ?? 0;
        $rgs = $result['rgsScanned'] ?? 0;
        $byType = $result['byType'] ?? [];

        $this->newLine();
        $this->info("Scanned {$rgs} resource groups.");

        if ($total === 0) {
            $this->info('No orphaned resources found. ✓');

            return self::SUCCESS;
        }

        $this->table(
            ['Resource Type', 'Count', 'Est. Monthly Waste'],
            [
                ['Managed Disks', $byType['managed_disk'] ?? 0, $this->formatWasteForType('managed_disk')],
                ['Network Interfaces', $byType['network_interface'] ?? 0, $this->formatWasteForType('network_interface')],
                ['Public IP Addresses', $byType['public_ip_address'] ?? 0, $this->formatWasteForType('public_ip_address')],
                ['TOTAL', $total, '$'.number_format($orphanService->totalMonthlyWaste(), 2)],
            ]
        );

        if (! empty($errors)) {
            $this->newLine();
            $this->warn('Errors during scan:');
            foreach ($errors as $error) {
                $this->line("  • {$error}");
            }
        }

        if ($this->option('cleanup-auto')) {
            if (! $this->confirm("About to delete {$total} orphaned resources. This cannot be undone. Continue?")) {
                $this->info('Cleanup cancelled.');

                return self::SUCCESS;
            }

            $this->info('Starting automated cleanup...');
            $cleaned = 0;
            $failed = 0;
            $bar = $this->output->createProgressBar($total);
            $bar->start();

            $query = OrphanedResource::uncleaned();
            if ($type = $this->option('type')) {
                $query->where('resource_type', $type);
            }

            foreach ($query->cursor() as $orphan) {
                $response = $orphanService->cleanup($orphan, 1); // system user
                if ($response['ok']) {
                    $cleaned++;
                } else {
                    $failed++;
                }
                $bar->advance();
            }

            $bar->finish();
            $this->newLine(2);
            $this->info("Cleaned up: {$cleaned}, Failed: {$failed}");
        } else {
            $this->newLine();
            $this->warn("{$total} orphaned resources were found.");
            $this->info('Estimated monthly waste: $'.number_format($orphanService->totalMonthlyWaste(), 2));
            $this->line('Review in the web UI: '.config('app.url').'/orphans');
            $this->line('Or run with --cleanup-auto to delete all orphaned resources.');
        }

        return self::SUCCESS;
    }

    private function formatWasteForType(string $type): string
    {
        $total = (float) OrphanedResource::uncleaned()
            ->where('resource_type', $type)
            ->sum('monthly_cost_estimate');

        return '$'.number_format($total, 2);
    }
}
