<?php

namespace App\Console\Commands;

use App\Enums\JobStatus;
use App\Models\Blueprint;
use App\Models\ProvisioningJob;
use App\Services\BlueprintCatalogueAdoption;
use Illuminate\Console\Command;

class BlueprintAdoptionInventory extends Command
{
    protected $signature = 'intelliconops:blueprint-adoption {--json : Output the read-only inventory as JSON} {--check-ready : Exit unsuccessfully while current or pinned versions lack approval}';

    protected $description = 'List independent approval coverage and affected workflow references for the Blueprint catalogue';

    public function handle(BlueprintCatalogueAdoption $adoption): int
    {
        $inventory = $adoption->inventory();
        if ($this->option('check-ready')) {
            $blockers = collect($inventory)->filter(fn ($row) => ($row['status'] !== 'approved' || ! $row['execution_eligible']) && ($row['current_catalogue_version'] || $row['workflow_references'] > 0))->values()->all();
            $missing = Blueprint::where(fn ($query) => $query->whereIn('status', ['published', 'deprecated'])->orWhere(fn ($query) => $query->where('status', 'draft')->whereNotNull('base_version')))
                ->get()->filter(fn ($blueprint) => ! $blueprint->versions()->where('version', $blueprint->status === 'draft' ? $blueprint->base_version : $blueprint->version)->exists())->pluck('name')->values()->all();
            $active = ProvisioningJob::whereIn('status', [JobStatus::PendingApproval, JobStatus::PendingRelease, JobStatus::Queued, JobStatus::Running])->count();
            $ready = $blockers === [] && $missing === [] && $active === 0;
            if ($this->option('json')) {
                $this->line(json_encode(['ready' => $ready, 'blockers' => $blockers, 'missing_current_snapshots' => $missing, 'active_jobs' => $active], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
            } elseif (! $ready) {
                $this->warn(count($blockers).' current or workflow-pinned versions lack approval or execution eligibility; '.count($missing).' current snapshots are missing; '.$active.' jobs are outstanding.');
            } else {
                $this->info('Current and workflow-pinned catalogue versions have independent approval.');
            }

            return $ready ? self::SUCCESS : self::FAILURE;
        }
        if ($this->option('json')) {
            $this->line(json_encode($inventory, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
        } else {
            $this->table(['Blueprint', 'Version', 'Review', 'Execution eligible', 'Workflow references', 'Source digest'], array_map(fn ($row) => [
                $row['name'], $row['version'], $row['status'], $row['execution_eligible'] ? 'Yes' : 'No',
                $row['workflow_references'], $row['bundle_checksum'],
            ], $inventory));
        }

        return self::SUCCESS;
    }
}
