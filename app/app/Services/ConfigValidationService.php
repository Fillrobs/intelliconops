<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Redis;

class ConfigValidationService
{
    /**
     * Run all production-readiness checks and return structured results.
     *
     * @return array{ok: bool, checks: array, summary: array}
     */
    public function validate(bool $strict = false): array
    {
        $checks = [
            $this->checkAppEnvironment($strict),
            $this->checkAppDebug(),
            $this->checkAppKey(),
            $this->checkAppUrl(),
            $this->checkPhpVersion(),
            $this->checkRequiredExtensions(),
            $this->checkDatabaseConnection(),
            $this->checkPendingMigrations(),
            $this->checkRedisConnection(),
            $this->checkQueueConfiguration(),
            $this->checkCacheConfiguration(),
            $this->checkSessionConfiguration(),
            $this->checkStorageWritable(),
            $this->checkWorkerConfiguration(),
            $this->checkWorkerHealth(),
        ];

        $failures = array_filter($checks, fn ($c) => $c['status'] === 'fail');
        $warnings = array_filter($checks, fn ($c) => $c['status'] === 'warning');
        $passes = array_filter($checks, fn ($c) => $c['status'] === 'pass');

        $ok = count($failures) === 0;

        return [
            'ok' => $ok,
            'checks' => $checks,
            'summary' => [
                'total' => count($checks),
                'pass' => count($passes),
                'warning' => count($warnings),
                'fail' => count($failures),
            ],
        ];
    }

    private function checkAppEnvironment(bool $strict): array
    {
        $env = config('app.env');

        if ($env === 'production') {
            return $this->pass('APP_ENV', 'Application environment is set to production.');
        }

        if ($strict) {
            return $this->fail('APP_ENV', "APP_ENV is '{$env}'. Set to 'production' for production deployments.");
        }

        return $this->warning('APP_ENV', "APP_ENV is '{$env}'. Should be 'production' for production deployments.");
    }

    private function checkAppDebug(): array
    {
        if (config('app.debug')) {
            return $this->fail('APP_DEBUG', 'APP_DEBUG is enabled. Debug mode must be disabled in production.');
        }

        return $this->pass('APP_DEBUG', 'Debug mode is disabled.');
    }

    private function checkAppKey(): array
    {
        $key = config('app.key');

        if (blank($key)) {
            return $this->fail('APP_KEY', 'APP_KEY is not set. Run `php artisan key:generate`.');
        }

        // Laravel keys are base64-encoded and prefixed with 'base64:'
        if (! str_starts_with($key, 'base64:')) {
            return $this->fail('APP_KEY', 'APP_KEY does not start with "base64:". Run `php artisan key:generate`.');
        }

        $decoded = base64_decode(substr($key, 7), true);
        if ($decoded === false || strlen($decoded) < 32) {
            return $this->fail('APP_KEY', 'APP_KEY is not a valid 256-bit key. Run `php artisan key:generate`.');
        }

        return $this->pass('APP_KEY', 'Encryption key is set and valid.');
    }

    private function checkAppUrl(): array
    {
        $url = config('app.url');

        if (blank($url) || $url === 'http://localhost') {
            return $this->warning('APP_URL', 'APP_URL is not set or is still the default (http://localhost).');
        }

        if (! str_starts_with($url, 'https://') && app()->environment('production')) {
            return $this->warning('APP_URL', "APP_URL ({$url}) should use HTTPS in production.");
        }

        return $this->pass('APP_URL', "APP_URL is set to {$url}.");
    }

    private function checkPhpVersion(): array
    {
        $version = phpversion();
        $required = '8.2';

        if (version_compare($version, $required, '<')) {
            return $this->fail('PHP Version', "PHP {$version} is below the minimum required version {$required}.");
        }

        return $this->pass('PHP Version', "PHP {$version} (minimum {$required}).");
    }

    private function checkRequiredExtensions(): array
    {
        $required = ['pdo', 'pdo_pgsql', 'json', 'mbstring', 'openssl', 'ctype', 'tokenizer', 'xml', 'bcmath', 'curl'];
        $missing = [];

        foreach ($required as $ext) {
            if (! extension_loaded($ext)) {
                $missing[] = $ext;
            }
        }

        if (count($missing) > 0) {
            return $this->fail('PHP Extensions', 'Missing required extensions: '.implode(', ', $missing).'.');
        }

        // Optional but recommended
        $optional = ['redis', 'fileinfo', 'intl'];
        $missingOptional = [];
        foreach ($optional as $ext) {
            if (! extension_loaded($ext)) {
                $missingOptional[] = $ext;
            }
        }

        if (count($missingOptional) > 0) {
            return $this->pass('PHP Extensions', 'All required extensions loaded. Optional missing: '.implode(', ', $missingOptional).'.');
        }

        return $this->pass('PHP Extensions', 'All required and recommended extensions are loaded.');
    }

    private function checkDatabaseConnection(): array
    {
        $connection = config('database.default');
        $config = config("database.connections.{$connection}");

        if (! $config) {
            return $this->fail('Database', "Database connection '{$connection}' is not configured.");
        }

        try {
            DB::connection()->getPdo();
        } catch (\Throwable $e) {
            return $this->fail('Database', "Cannot connect to database ({$connection}): ".$e->getMessage());
        }

        try {
            DB::connection()->select('SELECT 1');
        } catch (\Throwable $e) {
            return $this->fail('Database', "Database query failed ({$connection}): ".$e->getMessage());
        }

        $driver = DB::connection()->getDriverName();
        $dbName = DB::connection()->getDatabaseName();

        return $this->pass('Database', "Connected to {$driver} database '{$dbName}'.");
    }

    private function checkPendingMigrations(): array
    {
        try {
            $migrator = app('migrator');
            $files = $migrator->getMigrationFiles(database_path('migrations'));
            $ran = $migrator->getRepository()->getRan();

            $pending = array_diff(array_keys($files), $ran);

            if (count($pending) > 0) {
                return $this->warning('Migrations', count($pending).' pending migration(s). Run `php artisan migrate`.');
            }

            return $this->pass('Migrations', 'All migrations have been applied.');
        } catch (\Throwable $e) {
            return $this->warning('Migrations', 'Could not check migration status: '.$e->getMessage());
        }
    }

    private function checkRedisConnection(): array
    {
        if (! extension_loaded('redis')) {
            return $this->warning('Redis', 'PHP Redis extension is not loaded. Redis checks skipped.');
        }

        try {
            $redis = Redis::connection();
            $redis->ping();
        } catch (\Throwable $e) {
            return $this->warning('Redis', 'Cannot connect to Redis: '.$e->getMessage());
        }

        return $this->pass('Redis', 'Redis connection is healthy.');
    }

    private function checkQueueConfiguration(): array
    {
        $connection = config('queue.default');

        if ($connection === 'sync') {
            return $this->fail('Queue', 'QUEUE_CONNECTION is "sync". Use "redis" or "database" in production.');
        }

        return $this->pass('Queue', "Queue connection is '{$connection}'.");
    }

    private function checkCacheConfiguration(): array
    {
        $store = config('cache.default');

        if (in_array($store, ['array', 'null'])) {
            return $this->warning('Cache', "CACHE_STORE is '{$store}'. Use 'redis' or 'file' in production.");
        }

        return $this->pass('Cache', "Cache store is '{$store}'.");
    }

    private function checkSessionConfiguration(): array
    {
        $driver = config('session.driver');

        if ($driver === 'file' && app()->environment('production')) {
            return $this->warning('Session', "SESSION_DRIVER is 'file'. Consider 'database' or 'redis' for multi-host deployments.");
        }

        $lifetime = config('session.lifetime');

        return $this->pass('Session', "Session driver is '{$driver}', lifetime {$lifetime} minutes.");
    }

    private function checkStorageWritable(): array
    {
        $paths = [
            storage_path('app'),
            storage_path('framework'),
            storage_path('logs'),
            base_path('bootstrap/cache'),
        ];

        $unwritable = [];
        foreach ($paths as $path) {
            if (! is_dir($path)) {
                $unwritable[] = "{$path} (missing)";
            } elseif (! is_writable($path)) {
                $unwritable[] = "{$path} (not writable)";
            }
        }

        if (count($unwritable) > 0) {
            return $this->fail('Storage', 'Unwritable paths: '.implode(', ', $unwritable).'.');
        }

        return $this->pass('Storage', 'All required storage directories are writable.');
    }

    private function checkWorkerConfiguration(): array
    {
        $url = config('services.intelliconops_worker.url');
        $token = config('services.intelliconops_worker.token');

        if (blank($url)) {
            return $this->fail('Worker Config', 'INTELLICONOPS_WORKER_URL is not set.');
        }

        if (blank($token) || $token === 'local-worker-token-change-me') {
            return $this->fail('Worker Config', 'INTELLICONOPS_WORKER_TOKEN is not set or is using the default placeholder.');
        }

        return $this->pass('Worker Config', 'Worker URL and token are configured.');
    }

    private function checkWorkerHealth(): array
    {
        $url = config('services.intelliconops_worker.url');
        $token = config('services.intelliconops_worker.token');

        if (blank($url) || blank($token)) {
            return $this->warning('Worker Health', 'Worker configuration is incomplete — skipping health check.');
        }

        try {
            $response = Http::withToken($token)
                ->acceptJson()
                ->timeout(5)
                ->get(rtrim($url, '/').'/health');

            if ($response->successful() && ($response->json('status') === 'ok')) {
                return $this->pass('Worker Health', "Worker at {$url} is healthy.");
            }

            return $this->warning('Worker Health', "Worker at {$url} returned unexpected status: {$response->status()}.");
        } catch (\Throwable $e) {
            return $this->warning('Worker Health', "Worker at {$url} is unreachable: ".$e->getMessage());
        }
    }

    // -- helpers --

    private function pass(string $label, string $message): array
    {
        return ['label' => $label, 'status' => 'pass', 'message' => $message];
    }

    private function warning(string $label, string $message): array
    {
        return ['label' => $label, 'status' => 'warning', 'message' => $message];
    }

    private function fail(string $label, string $message): array
    {
        return ['label' => $label, 'status' => 'fail', 'message' => $message];
    }
}
