<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;

class SyncVerify extends Command
{
    protected $signature = 'sync:verify';

    protected $description = 'Verify all required project files exist per .syncmanifest.yml';

    public function handle(): int
    {
        $manifestPath = base_path('.syncmanifest.yml');

        if (! file_exists($manifestPath)) {
            $this->error('.syncmanifest.yml not found.');

            return self::FAILURE;
        }

        // Parse simple YAML by extracting directory/file mappings
        $lines = file($manifestPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        $directories = [];
        $currentDir = null;

        foreach ($lines as $line) {
            // Match directory header: "  app/Controllers:"
            if (preg_match('/^  ([a-zA-Z0-9_\/.-]+):$/', $line, $m)) {
                $currentDir = $m[1];
                $directories[$currentDir] = [];
            }
            // Match file entry: "    - FileName.php"
            elseif ($currentDir && preg_match('/^    - (.+\.php)$/', $line, $m)) {
                $directories[$currentDir][] = $m[1];
            }
        }

        if (empty($directories)) {
            $this->error('No directory definitions found in manifest.');

            return self::FAILURE;
        }

        $missing = [];
        $found = 0;

        foreach ($directories as $dir => $files) {
            $fullDir = base_path($dir);

            if (! is_dir($fullDir)) {
                $missing[] = "MISSING DIRECTORY: {$dir}";

                continue;
            }

            foreach ($files as $file) {
                $path = "{$fullDir}/{$file}";
                if (file_exists($path)) {
                    $found++;
                } else {
                    $missing[] = "MISSING: {$dir}/{$file}";
                }
            }
        }

        if (empty($missing)) {
            $this->info("✅ All {$found} files present. Project structure is intact.");

            return self::SUCCESS;
        }

        $this->error(count($missing).' file(s) missing:');
        foreach ($missing as $m) {
            $this->line("  ❌ {$m}");
        }

        return self::FAILURE;
    }
}
