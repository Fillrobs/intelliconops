<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Redis;

class Doctor extends Command
{
    protected $signature = 'intelliconops:doctor
                            {--json : Output results as JSON instead of a table}';

    protected $description = 'Run a comprehensive platform health and diagnostics check';

    private array $results = [];

    private int $pass = 0;

    private int $warn = 0;

    private int $fail = 0;

    public function handle(): int
    {
        $this->checkPhpExtensions();
        $this->checkEnvironment();
        $this->checkDatabase();
        $this->checkRedis();
        $this->checkWorker();
        $this->checkDiskSpace();
        $this->checkMigrations();
        $this->checkQueueHealth();
        $this->checkBackups();

        if ($this->option('json')) {
            $this->line(json_encode([
                'timestamp' => now()->toIso8601String(),
                'pass' => $this->pass,
                'warn' => $this->warn,
                'fail' => $this->fail,
                'healthy' => $this->fail === 0,
                'checks' => $this->results,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return $this->fail === 0 ? self::SUCCESS : self::FAILURE;
        }

        $this->newLine();
        $this->table(['Check', 'Status', 'Detail'], $this->results);

        $this->newLine();
        $this->line("<fg=green>  ✓ Pass: {$this->pass}</>  <fg=yellow>⚠ Warn: {$this->warn}</>  <fg=red>✗ Fail: {$this->fail}</>");

        if ($this->fail > 0) {
            $this->newLine();
            $this->error('Some checks failed. Review the output above and address issues before running in production.');

            return self::FAILURE;
        }

        $this->newLine();
        $this->info('All checks passed. The platform appears healthy.');

        return self::SUCCESS;
    }

    // ─── Individual checks ────────────────────────────────────────────────

    private function checkPhpExtensions(): void
    {
        $required = ['pdo_pgsql', 'bcmath', 'json', 'mbstring', 'openssl', 'tokenizer', 'xml', 'ctype', 'fileinfo'];
        $optional = ['intl', 'redis'];

        $missing = [];
        foreach ($required as $ext) {
            if (! extension_loaded($ext)) {
                $missing[] = $ext;
            }
        }

        $optMissing = [];
        foreach ($optional as $ext) {
            if (! extension_loaded($ext)) {
                $optMissing[] = $ext;
            }
        }

        if (empty($missing) && empty($optMissing)) {
            $this->addPass('PHP extensions', 'All required and optional extensions loaded.');
        } elseif (empty($missing)) {
            $this->addWarn('PHP extensions', 'Optional missing: '.implode(', ', $optMissing));
        } else {
            $this->addFail('PHP extensions', 'Missing required: '.implode(', ', $missing).(empty($optMissing) ? '' : '; optional: '.implode(', ', $optMissing)));
        }
    }

    private function checkEnvironment(): void
    {
        $checks = [];

        if (app()->environment('production')) {
            if (config('app.debug')) {
                $checks[] = 'APP_DEBUG=true in production';
            }
            if (config('app.key') === 'base64:...' || str_contains(config('app.key'), 'SomeRandomString')) {
                $checks[] = 'APP_KEY appears to be a default value';
            }
        }

        $required = ['DB_HOST', 'REDIS_HOST', 'INTELLICONOPS_WORKER_TOKEN'];
        foreach ($required as $key) {
            if (blank(config('services.intelliconops_worker.token')) && $key === 'INTELLICONOPS_WORKER_TOKEN') {
                $checks[] = "{$key} is empty or default";
            }
        }

        if (! empty($checks)) {
            $this->addWarn('Environment', implode('; ', $checks));
        } else {
            $this->addPass('Environment', 'Configuration looks reasonable.');
        }
    }

    private function checkDatabase(): void
    {
        try {
            DB::connection()->getPdo();
            $dbName = DB::connection()->getDatabaseName();
            $this->addPass('Database', "Connected to {$dbName}.");
        } catch (\Throwable $e) {
            $this->addFail('Database', 'Connection failed: '.$e->getMessage());
        }
    }

    private function checkRedis(): void
    {
        try {
            $key = 'intelliconops:doctor:ping:'.now()->timestamp;
            Redis::setex($key, 10, 'pong');
            $value = Redis::get($key);
            Redis::del($key);

            if ($value === 'pong') {
                $this->addPass('Redis', 'Connected and responding (read/write OK).');
            } else {
                $this->addWarn('Redis', 'Connected but read/write verification failed.');
            }
        } catch (\Throwable $e) {
            $this->addFail('Redis', 'Connection failed: '.$e->getMessage());
        }
    }

    private function checkWorker(): void
    {
        try {
            $response = Http::withToken(config('services.intelliconops_worker.token'))
                ->acceptJson()
                ->timeout(5)
                ->get(config('services.intelliconops_worker.url').'/health');

            if ($response->successful() && ($response->json('status') ?? '') === 'ok') {
                $this->addPass('Worker', 'Python worker is healthy.');
            } else {
                $this->addWarn('Worker', "HTTP {$response->status()}: ".($response->body() ?: 'unexpected response'));
            }
        } catch (\Throwable $e) {
            $this->addWarn('Worker', 'Unreachable: '.$e->getMessage());
        }
    }

    private function checkDiskSpace(): void
    {
        $paths = [
            'Backup storage' => storage_path('app/backups'),
            'Logs' => storage_path('logs'),
            'Framework' => storage_path('framework'),
        ];

        $warnings = [];
        foreach ($paths as $label => $path) {
            $probePath = is_dir($path) ? $path : dirname($path);
            while ($probePath !== '/' && ! is_dir($probePath)) {
                $probePath = dirname($probePath);
            }
            if (! is_dir($probePath)) {
                $warnings[] = "{$label}: no readable filesystem path found";

                continue;
            }

            $free = @disk_free_space($probePath);
            if ($free === false) {
                $warnings[] = "{$label}: disk space unavailable";

                continue;
            }
            $freeGb = round($free / 1024 / 1024 / 1024, 1);
            if ($freeGb < 1.0) {
                $warnings[] = "{$label}: {$freeGb} GB free (critical)";
            } elseif ($freeGb < 5.0 && $label === 'Backup storage') {
                $warnings[] = "{$label}: {$freeGb} GB free (low)";
            }
        }

        if (empty($warnings)) {
            $this->addPass('Disk space', 'Sufficient space available.');
        } else {
            $this->addWarn('Disk space', implode('; ', $warnings));
        }
    }

    private function checkMigrations(): void
    {
        try {
            Artisan::call('migrate:status', ['--pending' => true]);
            $output = Artisan::output();
            $pending = substr_count($output, 'Pending');

            if ($pending > 0) {
                $this->addWarn('Migrations', "{$pending} pending migration(s). Run `php artisan migrate`.");
            } else {
                $this->addPass('Migrations', 'All migrations applied.');
            }
        } catch (\Throwable $e) {
            $this->addWarn('Migrations', 'Could not check: '.$e->getMessage());
        }
    }

    private function checkQueueHealth(): void
    {
        try {
            $size = DB::table('jobs')->count();
            $failedCount = DB::table('failed_jobs')->count();

            if ($failedCount > 0) {
                $this->addWarn('Queue', "{$size} pending, {$failedCount} failed jobs.");
            } elseif ($size > 100) {
                $this->addWarn('Queue', "{$size} pending jobs — queue may be backlogged.");
            } else {
                $this->addPass('Queue', "{$size} pending, {$failedCount} failed jobs.");
            }
        } catch (\Throwable $e) {
            $this->addWarn('Queue', 'Could not check: '.$e->getMessage());
        }
    }

    private function checkBackups(): void
    {
        $backupPath = storage_path('app/backups');
        if (! is_dir($backupPath)) {
            $this->addWarn('Backups', 'Backup directory does not exist. Run `intelliconops:backup create`.');

            return;
        }

        $files = glob($backupPath.'/*.sql.enc');
        $recent = 0;
        $now = now();

        foreach ($files as $file) {
            $mtime = filemtime($file);
            if ($mtime && $now->diffInHours(date('Y-m-d H:i:s', $mtime)) < 25) {
                $recent++;
            }
        }

        if ($recent === 0 && count($files) > 0) {
            $this->addWarn('Backups', count($files).' backups exist, but none in the last 24 hours.');
        } elseif (count($files) === 0) {
            $this->addWarn('Backups', 'No backups found. Run `intelliconops:backup create`.');
        } else {
            $this->addPass('Backups', count($files).' backup(s) on disk, '.$recent.' in the last 24 hours.');
        }
    }

    // ─── Helpers ───────────────────────────────────────────────────────────

    private function addPass(string $check, string $detail): void
    {
        $this->results[] = ["<fg=green>✓</> {$check}", '<fg=green>PASS</>', $detail];
        $this->pass++;
    }

    private function addWarn(string $check, string $detail): void
    {
        $this->results[] = ["<fg=yellow>⚠</> {$check}", '<fg=yellow>WARN</>', $detail];
        $this->warn++;
    }

    private function addFail(string $check, string $detail): void
    {
        $this->results[] = ["<fg=red>✗</> {$check}", '<fg=red>FAIL</>', $detail];
        $this->fail++;
    }
}
