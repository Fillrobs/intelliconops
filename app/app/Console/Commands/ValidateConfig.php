<?php

namespace App\Console\Commands;

use App\Services\ConfigValidationService;
use Illuminate\Console\Command;

class ValidateConfig extends Command
{
    protected $signature = 'intelliconops:validate
                            {--strict : Treat warnings as failures (for CI/CD exit codes)}
                            {--json : Output results as JSON}
                            {--terse : Only output failures and warnings}';

    protected $description = 'Validate production configuration readiness for IntelliconOps deployment';

    public function handle(ConfigValidationService $validator): int
    {
        $strict = $this->option('strict');
        $asJson = $this->option('json');

        $result = $validator->validate($strict);

        if ($asJson) {
            $this->output->write(json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return $result['ok'] ? self::SUCCESS : self::FAILURE;
        }

        $this->displayResults($result);

        if (! $result['ok']) {
            $this->newLine();
            $this->error('Validation FAILED: '.$result['summary']['fail'].' failure(s) found.');

            return self::FAILURE;
        }

        if ($result['summary']['warning'] > 0) {
            $this->newLine();
            $this->warn('Validation passed with '.$result['summary']['warning'].' warning(s).');

            if ($strict) {
                return self::FAILURE;
            }
        }

        $this->newLine();
        $this->info('✓ All '.$result['summary']['total'].' checks passed. Configuration looks good.');

        return self::SUCCESS;
    }

    private function displayResults(array $result): void
    {
        $this->newLine();
        $this->info('IntelliconOps Configuration Validation');
        $this->line(str_repeat('─', 60));

        foreach ($result['checks'] as $check) {
            $icon = match ($check['status']) {
                'pass' => '<fg=green>✓</>',
                'warning' => '<fg=yellow>⚠</>',
                'fail' => '<fg=red>✗</>',
                default => '?',
            };

            if ($this->option('terse') && $check['status'] === 'pass') {
                continue;
            }

            $label = str_pad($check['label'], 22);
            $this->line("  {$icon} <fg=bright-white>{$label}</> {$check['message']}");
        }

        $this->line(str_repeat('─', 60));

        $summary = $result['summary'];
        $this->line(sprintf(
            '  <fg=green>%d passed</>  <fg=yellow>%d warnings</>  <fg=red>%d failed</>  of %d total',
            $summary['pass'],
            $summary['warning'],
            $summary['fail'],
            $summary['total']
        ));
    }
}
