<?php

namespace App\Services;

use App\Enums\JobStatus;
use App\Models\OrphanedResource;
use App\Models\ProvisioningJob;
use App\Models\VirtualMachine;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

class HealthService
{
    /**
     * Gather all platform health metrics into a single array.
     */
    public function gather(): array
    {
        return [
            'platform' => $this->platformChecks(),
            'queue' => $this->queueMetrics(),
            'worker' => $this->workerMetrics(),
            'database' => $this->databaseMetrics(),
            'jobs' => $this->jobStatistics(),
            'resources' => $this->resourceCounts(),
            'timestamp' => now()->toIso8601String(),
        ];
    }

    private function platformChecks(): array
    {
        $validator = app(ConfigValidationService::class);
        $result = $validator->validate(strict: false);

        return [
            'healthy' => $result['ok'],
            'summary' => $result['summary'],
            'checks' => collect($result['checks'])->map(fn ($c) => [
                'label' => $c['label'],
                'status' => $c['status'],
                'message' => $c['message'],
            ])->values()->toArray(),
        ];
    }

    private function queueMetrics(): array
    {
        $connection = config('queue.default');
        $pending = ProvisioningJob::whereIn('status', [
            JobStatus::Queued->value, JobStatus::PendingApproval->value, JobStatus::PendingRelease->value,
        ])->count();

        $running = ProvisioningJob::where('status', JobStatus::Running->value)->count();
        $failed = ProvisioningJob::where('status', JobStatus::Failed->value)->count();

        // Check for stuck jobs (running longer than 30 minutes)
        $stuckCount = ProvisioningJob::where('status', JobStatus::Running->value)
            ->where('started_at', '<', now()->subMinutes(30))
            ->count();

        // Queue size from DB queue driver
        $queueSize = 0;
        try {
            $queueSize = DB::table(config('queue.connections.database.table', 'jobs'))->count();
        } catch (\Throwable) {
        }

        return [
            'connection' => $connection,
            'pending' => $pending,
            'running' => $running,
            'failed' => $failed,
            'stuck' => $stuckCount,
            'queue_size' => $queueSize,
            'healthy' => $stuckCount === 0 && $queueSize < 500,
        ];
    }

    private function workerMetrics(): array
    {
        $url = config('services.intelliconops_worker.url');
        $token = config('services.intelliconops_worker.token');
        $healthy = false;
        $version = null;
        $openTofuVersion = null;
        $openTofuAvailable = false;
        $error = null;

        if ($url && $token) {
            try {
                $resp = Http::withToken($token)
                    ->acceptJson()
                    ->timeout(5)
                    ->get(rtrim($url, '/').'/health');

                $healthy = $resp->successful() && ($resp->json('status') === 'ok');
                $version = $resp->json('version') ?? null;
                $openTofuVersion = $resp->json('opentofu.version');
                $openTofuAvailable = (bool) $resp->json('opentofu.available', false);
            } catch (\Throwable $e) {
                $error = $e->getMessage();
            }
        }

        return [
            'url' => $url,
            'healthy' => $healthy,
            'version' => $version,
            'opentofu_version' => $openTofuVersion,
            'opentofu_available' => $openTofuAvailable,
            'error' => $error,
        ];
    }

    private function databaseMetrics(): array
    {
        $healthy = false;
        $driver = null;
        $dbName = null;
        $pendingMigrations = 0;
        $backupCount = 0;
        $lastBackup = null;

        try {
            DB::connection()->select('SELECT 1');
            $healthy = true;
            $driver = DB::connection()->getDriverName();
            $dbName = DB::connection()->getDatabaseName();
        } catch (\Throwable) {
        }

        try {
            $migrator = app('migrator');
            $files = $migrator->getMigrationFiles(database_path('migrations'));
            $ran = $migrator->getRepository()->getRan();
            $pendingMigrations = count(array_diff(array_keys($files), $ran));
        } catch (\Throwable) {
        }

        // Backup stats
        try {
            $backupSvc = app(BackupService::class);
            $backups = $backupSvc->listBackups();
            $backupCount = count($backups);
            $lastBackup = $backups[0]['filename'] ?? null;
        } catch (\Throwable) {
        }

        return [
            'healthy' => $healthy,
            'driver' => $driver,
            'database' => $dbName,
            'pending_migrations' => $pendingMigrations,
            'backup_count' => $backupCount,
            'last_backup' => $lastBackup,
        ];
    }

    private function jobStatistics(): array
    {
        $now = now();

        // Last 24 hours
        $last24h = ProvisioningJob::where('created_at', '>=', $now->copy()->subDay());

        $total24h = (clone $last24h)->count();
        $succeeded24h = (clone $last24h)->where('status', JobStatus::Succeeded->value)->count();
        $failed24h = (clone $last24h)->where('status', JobStatus::Failed->value)->count();

        // Oldest pending job
        $oldestPending = ProvisioningJob::whereIn('status', [
            JobStatus::Queued->value, JobStatus::PendingApproval->value, JobStatus::PendingRelease->value,
        ])->oldest()->first();

        return [
            'total_24h' => $total24h,
            'succeeded_24h' => $succeeded24h,
            'failed_24h' => $failed24h,
            'oldest_pending' => $oldestPending ? [
                'id' => $oldestPending->id,
                'action' => $oldestPending->action,
                'created_at' => $oldestPending->created_at->diffForHumans(),
            ] : null,
        ];
    }

    private function resourceCounts(): array
    {
        return [
            'total_vms' => VirtualMachine::count(),
            'managed_vms' => VirtualMachine::where('origin', 'managed')->count(),
            'imported_vms' => VirtualMachine::where('origin', 'imported')->count(),
            'running_vms' => VirtualMachine::where('status', 'running')->count(),
            'orphaned_resources' => OrphanedResource::uncleaned()->count(),
            'orphaned_monthly_waste' => round((float) OrphanedResource::uncleaned()->sum('monthly_cost_estimate'), 2),
        ];
    }
}
