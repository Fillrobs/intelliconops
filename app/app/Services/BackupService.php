<?php

namespace App\Services;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class BackupService
{
    /**
     * Create an encrypted PostgreSQL backup and store it on the configured disk.
     *
     * Returns the backup file path (relative to the backup disk) or throws.
     */
    public function create(): array
    {
        $this->ensurePgDump();

        $timestamp = now()->format('Y-m-d_His');
        $filename = "intelliconops-{$timestamp}.sql.enc";
        $tmpPlain = storage_path("app/backup-{$timestamp}.sql");
        $tmpEncrypted = storage_path("app/{$filename}");

        try {
            // 1. Dump the database
            $this->runPgDump($tmpPlain);

            $plainSize = filesize($tmpPlain);

            // 2. Encrypt the dump
            $plaintext = file_get_contents($tmpPlain);
            $encrypted = Crypt::encryptString($plaintext);
            file_put_contents($tmpEncrypted, $encrypted);
            unlink($tmpPlain);

            $encryptedSize = filesize($tmpEncrypted);

            // 3. Store on the backups disk
            $disk = $this->disk();
            $stream = fopen($tmpEncrypted, 'r');
            $disk->put($filename, $stream);
            fclose($stream);
            unlink($tmpEncrypted);

            // 4. Record metadata
            $metaFilename = "{$filename}.meta.json";
            $meta = [
                'filename' => $filename,
                'created_at' => now()->toIso8601String(),
                'database' => config('database.connections.'.config('database.default').'.database'),
                'host' => config('database.connections.'.config('database.default').'.host'),
                'plain_size' => $plainSize,
                'encrypted_size' => $encryptedSize,
                'compression_ratio' => $plainSize > 0 ? round(($plainSize - $encryptedSize) / $plainSize * 100, 1) : 0,
            ];
            $disk->put($metaFilename, json_encode($meta, JSON_PRETTY_PRINT));

            return $meta;

        } catch (\Throwable $e) {
            // Clean up temp files
            @unlink($tmpPlain);
            @unlink($tmpEncrypted);

            throw $e;
        }
    }

    /**
     * List available backups on the disk, newest first.
     */
    public function listBackups(): array
    {
        $disk = $this->disk();
        $files = $disk->files();

        $backups = [];
        foreach ($files as $file) {
            if (! str_ends_with($file, '.sql.enc')) {
                continue;
            }
            $metaFile = "{$file}.meta.json";
            $meta = [];
            if ($disk->exists($metaFile)) {
                $meta = json_decode($disk->get($metaFile), true) ?? [];
            }
            $backups[] = array_merge([
                'filename' => $file,
                'size' => $disk->size($file),
                'last_modified' => $disk->lastModified($file),
            ], $meta);
        }

        usort($backups, fn ($a, $b) => ($b['last_modified'] ?? 0) <=> ($a['last_modified'] ?? 0));

        return $backups;
    }

    /**
     * Restore a backup to the database.
     *
     * WARNING: This DESTROYS existing data. Requires confirmation.
     */
    public function restore(string $filename): array
    {
        $this->ensurePgDump();

        $disk = $this->disk();
        if (! $disk->exists($filename)) {
            throw new \RuntimeException("Backup file '{$filename}' not found.");
        }

        $tmpEncrypted = storage_path('app/restore-'.Str::random(12).'.sql.enc');
        $tmpPlain = storage_path('app/restore-'.Str::random(12).'.sql');

        try {
            // 1. Download and decrypt
            $encrypted = $disk->get($filename);
            file_put_contents($tmpEncrypted, $encrypted);

            $plaintext = Crypt::decryptString($encrypted);
            file_put_contents($tmpPlain, $plaintext);
            unlink($tmpEncrypted);

            // 2. Restore via psql
            $dbConfig = config('database.connections.'.config('database.default'));
            $command = sprintf(
                'PGPASSWORD=%s psql -h %s -p %s -U %s -d %s -f %s 2>&1',
                escapeshellarg($dbConfig['password'] ?? ''),
                escapeshellarg($dbConfig['host'] ?? 'localhost'),
                escapeshellarg((string) ($dbConfig['port'] ?? '5432')),
                escapeshellarg($dbConfig['username'] ?? ''),
                escapeshellarg($dbConfig['database'] ?? ''),
                escapeshellarg($tmpPlain)
            );

            $output = [];
            $exitCode = 0;
            exec($command, $output, $exitCode);
            unlink($tmpPlain);

            if ($exitCode !== 0) {
                throw new \RuntimeException('psql restore failed (exit '.$exitCode.'): '.implode("\n", $output));
            }

            return [
                'ok' => true,
                'filename' => $filename,
                'output' => implode("\n", $output),
            ];

        } catch (\Throwable $e) {
            @unlink($tmpEncrypted);
            @unlink($tmpPlain);
            throw $e;
        }
    }

    /**
     * Verify a backup can be decrypted and has valid SQL structure.
     *
     * Does NOT connect to the database — only checks file integrity.
     */
    public function verify(string $filename): array
    {
        $disk = $this->disk();
        if (! $disk->exists($filename)) {
            return ['ok' => false, 'filename' => $filename, 'error' => 'Backup file not found.'];
        }

        try {
            $encrypted = $disk->get($filename);
            $plaintext = Crypt::decryptString($encrypted);

            // Quick structural checks: starts with SQL and contains expected keywords
            $lines = explode("\n", $plaintext);
            $header = implode("\n", array_slice($lines, 0, 5));

            $checks = [
                'file_exists' => true,
                'decryptable' => true,
                'size_bytes' => strlen($plaintext),
                'line_count' => count($lines),
                'has_create_statement' => $this->containsSql($plaintext, 'CREATE'),
                'has_insert_statement' => $this->containsSql($plaintext, 'INSERT INTO') || $this->containsSql($plaintext, 'COPY'),
                'starts_with_pg_dump' => str_contains($header, 'PostgreSQL database dump'),
            ];

            // An empty database (e.g. first deploy, before migrations) contains
            // no CREATE/INSERT statements, so require only decryptability and a
            // recognisable pg_dump header rather than the presence of CREATE.
            $allPassed = $checks['decryptable'] && $checks['starts_with_pg_dump'];

            return [
                'ok' => $allPassed,
                'filename' => $filename,
                'checks' => $checks,
                'error' => $allPassed ? null : 'Structural check failed: decryptable='.
                    ($checks['decryptable'] ? 'yes' : 'no').
                    ', pg_dump_header='.($checks['starts_with_pg_dump'] ? 'yes' : 'no'),
            ];

        } catch (\Throwable $e) {
            return [
                'ok' => false,
                'filename' => $filename,
                'error' => 'Decryption failed: '.$e->getMessage(),
                'checks' => ['decryptable' => false],
            ];
        }
    }

    /**
     * Clean up backups older than the retention period (default 7 days).
     */
    public function prune(int $retainDays = 7): array
    {
        $disk = $this->disk();
        $cutoff = now()->subDays($retainDays)->timestamp;
        $deleted = [];

        foreach ($this->listBackups() as $backup) {
            $modified = $backup['last_modified'] ?? 0;
            if ($modified < $cutoff) {
                $disk->delete($backup['filename']);
                $disk->delete("{$backup['filename']}.meta.json");
                $deleted[] = $backup['filename'];
            }
        }

        return ['deleted' => count($deleted), 'files' => $deleted];
    }

    /**
     * Get the storage disk used for backups.
     */
    public function disk(): Filesystem
    {
        $diskName = config('backup.disk', 'local');

        return Storage::disk($diskName);
    }

    /**
     * Total size of all backups on the disk, in bytes.
     */
    public function totalSize(): int
    {
        $total = 0;
        foreach ($this->listBackups() as $backup) {
            $total += $backup['size'] ?? 0;
        }

        return $total;
    }

    // -- private helpers --

    private function ensurePgDump(): void
    {
        exec('which pg_dump 2>&1', $_, $exitCode);
        if ($exitCode !== 0) {
            throw new \RuntimeException(
                'pg_dump is not installed. Install postgresql-client in the PHP container: '.
                'apk add postgresql17-client'
            );
        }
    }

    private function runPgDump(string $outputPath): void
    {
        $dbConfig = config('database.connections.'.config('database.default'));

        // Use pg_dump with --clean and --if-exists for a safe, idempotent restore
        $command = sprintf(
            'PGPASSWORD=%s pg_dump -h %s -p %s -U %s -d %s --clean --if-exists --no-owner --no-acl -f %s 2>&1',
            escapeshellarg($dbConfig['password'] ?? ''),
            escapeshellarg($dbConfig['host'] ?? 'localhost'),
            escapeshellarg((string) ($dbConfig['port'] ?? '5432')),
            escapeshellarg($dbConfig['username'] ?? ''),
            escapeshellarg($dbConfig['database'] ?? ''),
            escapeshellarg($outputPath)
        );

        $output = [];
        $exitCode = 0;
        exec($command, $output, $exitCode);

        if ($exitCode !== 0) {
            throw new \RuntimeException('pg_dump failed (exit '.$exitCode.'): '.implode("\n", $output));
        }

        if (! file_exists($outputPath) || filesize($outputPath) === 0) {
            throw new \RuntimeException('pg_dump produced an empty file.');
        }
    }

    private function containsSql(string $sql, string $keyword): bool
    {
        // Case-insensitive search for SQL keywords, ignoring commented lines
        foreach (explode("\n", $sql) as $line) {
            $trimmed = trim($line);
            if ($trimmed === '' || str_starts_with($trimmed, '--')) {
                continue;
            }
            if (stripos($trimmed, $keyword) !== false) {
                return true;
            }
        }

        return false;
    }
}
