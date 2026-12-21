<?php

namespace App\Console\Commands;

use App\Models\CloudAccount;
use App\Services\CostExportService;
use Illuminate\Console\Command;

class ImportCosts extends Command
{
    protected $signature = 'intelliconops:import-costs
                            {--account= : Cloud account ID (default: all active Azure accounts)}
                            {--days=30 : Number of days to import}';

    protected $description = 'Import actual cost data from Azure Cost Management';

    public function handle(CostExportService $service): int
    {
        $days = (int) $this->option('days');
        $accountId = $this->option('account');

        $accounts = $accountId
            ? CloudAccount::where('id', $accountId)->get()
            : CloudAccount::where('provider', 'azure')->where('enabled', true)->get();

        if ($accounts->isEmpty()) {
            $this->warn('No active Azure cloud accounts found.');

            return self::SUCCESS;
        }

        foreach ($accounts as $account) {
            $this->info("Importing costs for '{$account->name}' (last {$days} days)...");
            $result = $service->import($account, $days);

            if ($result['error']) {
                $this->error("  Failed: {$result['error']}");
            } else {
                $this->line("  ✓ Imported {$result['imported']} line items · Total: \${$result['total_cost']} {$result['currency']}");
            }
        }

        return self::SUCCESS;
    }
}
