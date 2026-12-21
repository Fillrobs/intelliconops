<?php

namespace App\Console\Commands;

use App\Services\BackupService;
use Illuminate\Console\Command;

class DatabaseBackup extends Command
{
    protected $signature = 'intelliconops:backup
                            {action : Action to perform (create, list, restore, verify, prune)}
                            {--file= : Backup filename (required for restore and verify)}
                            {--force : Skip confirmation prompts for destructive actions}
                            {--retention= : Days to retain backups (for prune, default from config)}';

    protected $description = 'Manage encrypted PostgreSQL backups with integrity verification';

    public function handle(BackupService $backup): int
    {
        return match ($this->argument('action')) {
            'create' => $this->create($backup),
            'list' => $this->listBackups($backup),
            'restore' => $this->restore($backup),
            'verify' => $this->verify($backup),
            'prune' => $this->prune($backup),
            default => $this->unknownAction(),
        };
    }

    private function create(BackupService $backup): int
    {
        $this->info('Creating encrypted PostgreSQL backup...');

        try {
            $meta = $backup->create();
        } catch (\Throwable $e) {
            $this->error('Backup failed: '.$e->getMessage());

            return self::FAILURE;
        }

        $this->info("✓ Backup created: {$meta['filename']}");
        $this->line("  Database: {$meta['database']} ({$meta['host']})");
        $this->line('  Plain size: '.$this->formatBytes($meta['plain_size']));
        $this->line('  Encrypted size: '.$this->formatBytes($meta['encrypted_size']));

        // Auto-verify
        if (config('backup.verify_after_create', true)) {
            $this->line('');
            $this->info('Verifying backup integrity...');
            $verify = $backup->verify($meta['filename']);

            if ($verify['ok']) {
                $this->info('✓ Backup verified — decryptable and structurally valid.');
            } else {
                $this->error('✗ Verification failed: '.($verify['error'] ?? 'Unknown error'));

                return self::FAILURE;
            }
        }

        return self::SUCCESS;
    }

    private function listBackups(BackupService $backup): int
    {
        $backups = $backup->listBackups();

        if (empty($backups)) {
            $this->info('No backups found.');

            return self::SUCCESS;
        }

        $this->info(count($backups).' backup(s) found.');
        $this->newLine();

        $rows = [];
        foreach ($backups as $b) {
            $rows[] = [
                $b['filename'],
                $this->formatBytes($b['size'] ?? 0),
                $b['database'] ?? '—',
                isset($b['last_modified']) ? date('Y-m-d H:i:s', $b['last_modified']) : '—',
            ];
        }

        $this->table(
            ['Filename', 'Size', 'Database', 'Created'],
            $rows
        );

        $total = $backup->totalSize();
        $this->info('Total storage: '.$this->formatBytes($total));

        return self::SUCCESS;
    }

    private function restore(BackupService $backup): int
    {
        $filename = $this->option('file');
        if (! $filename) {
            $this->error('The --file option is required for restore.');

            return self::FAILURE;
        }

        if (! $this->option('force')) {
            $this->warn('⚠ DANGER: Restoring a backup will OVERWRITE the current database.');
            $this->warn("  Backup: {$filename}");
            $this->warn('  This action cannot be undone.');

            if (! $this->confirm('Are you sure you want to restore this backup?')) {
                $this->info('Restore cancelled.');

                return self::SUCCESS;
            }

            if (! $this->confirm('Type "yes" to confirm you understand this is destructive:')) {
                $this->info('Restore cancelled.');

                return self::SUCCESS;
            }
        }

        $this->info("Restoring backup '{$filename}'...");

        try {
            $result = $backup->restore($filename);
        } catch (\Throwable $e) {
            $this->error('Restore failed: '.$e->getMessage());

            return self::FAILURE;
        }

        $this->info('✓ Restore completed successfully.');

        return self::SUCCESS;
    }

    private function verify(BackupService $backup): int
    {
        $filename = $this->option('file');
        if ($filename) {
            return $this->verifySingle($backup, $filename);
        }

        // Verify all backups
        $backups = $backup->listBackups();
        if (empty($backups)) {
            $this->info('No backups to verify.');

            return self::SUCCESS;
        }

        $this->info('Verifying '.count($backups).' backup(s)...');
        $this->newLine();

        $passed = 0;
        $failed = 0;

        foreach ($backups as $b) {
            $result = $backup->verify($b['filename']);
            $icon = $result['ok'] ? '<fg=green>✓</>' : '<fg=red>✗</>';
            $this->line("  {$icon} {$b['filename']}");
            if (! $result['ok']) {
                $this->line('    <fg=red>'.($result['error'] ?? 'Verification failed').'</>');
                $failed++;
            } else {
                $checks = $result['checks'] ?? [];
                $this->line('    <fg=gray>'.number_format($checks['size_bytes'] ?? 0).' bytes, '.($checks['line_count'] ?? 0).' lines</>');
                $passed++;
            }
        }

        $this->newLine();
        $this->info("✓ {$passed} passed, ✗ {$failed} failed");

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }

    private function verifySingle(BackupService $backup, string $filename): int
    {
        $this->info("Verifying '{$filename}'...");
        $result = $backup->verify($filename);

        if ($result['ok']) {
            $checks = $result['checks'] ?? [];
            $this->info('✓ Backup is valid and decryptable.');
            $this->line('  Size: '.number_format($checks['size_bytes'] ?? 0).' bytes');
            $this->line('  Lines: '.number_format($checks['line_count'] ?? 0));
            $this->line('  Has CREATE: '.($checks['has_create_statement'] ?? false ? 'yes' : 'no'));
            $this->line('  Has INSERT/COPY: '.($checks['has_insert_statement'] ?? false ? 'yes' : 'no'));
            $this->line('  pg_dump format: '.($checks['starts_with_pg_dump'] ?? false ? 'yes' : 'no'));

            return self::SUCCESS;
        }

        $this->error('✗ Verification failed: '.($result['error'] ?? 'Unknown error'));

        return self::FAILURE;
    }

    private function prune(BackupService $backup): int
    {
        $retention = (int) ($this->option('retention') ?: config('backup.retention_days', 7));

        if ($retention < 1) {
            $this->info('Retention is set to 0 — pruning is disabled.');

            return self::SUCCESS;
        }

        $this->info("Pruning backups older than {$retention} days...");
        $result = $backup->prune($retention);

        if ($result['deleted'] === 0) {
            $this->info('No backups to prune.');

            return self::SUCCESS;
        }

        $this->info("✓ Pruned {$result['deleted']} backup(s):");
        foreach ($result['files'] as $file) {
            $this->line("  - {$file}");
        }

        return self::SUCCESS;
    }

    private function unknownAction(): int
    {
        $this->error("Unknown action '{$this->argument('action')}'. Valid actions: create, list, restore, verify, prune.");

        return self::FAILURE;
    }

    private function formatBytes(int $bytes): string
    {
        if ($bytes >= 1_073_741_824) {
            return number_format($bytes / 1_073_741_824, 2).' GB';
        }
        if ($bytes >= 1_048_576) {
            return number_format($bytes / 1_048_576, 2).' MB';
        }
        if ($bytes >= 1_024) {
            return number_format($bytes / 1_024, 2).' KB';
        }

        return $bytes.' B';
    }
}
