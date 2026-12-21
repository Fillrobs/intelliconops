<?php

namespace App\Console\Commands;

use App\Services\Promotion\BlueprintPromotionArtifact;
use App\Services\Promotion\CanonicalJson;
use Illuminate\Console\Command;

class InspectPromotion extends Command
{
    protected $signature = 'promotion:inspect
                            {file : Promotion artifact path}
                            {--json : Emit a machine-readable report}';

    protected $description = 'Verify a promotion artifact without changing application data';

    public function handle(BlueprintPromotionArtifact $artifacts, CanonicalJson $json): int
    {
        try {
            $file = $this->argument('file');
            if (! is_string($file)) {
                throw new \RuntimeException('Promotion artifact path is invalid.');
            }
            $artifact = json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
            $report = $artifacts->inspect($artifact);
        } catch (\Throwable $exception) {
            $this->error('Promotion inspection failed: '.$exception->getMessage());

            return self::FAILURE;
        }

        $output = [
            'valid' => true,
            'manifest_checksum' => $json->checksum($report['artifact']),
            'payload_checksum' => $report['artifact']['payload_checksum'],
            'source_release_sha' => $report['artifact']['source']['release_sha'],
            'signed' => $report['signed'],
            'blueprints' => $report['blueprints'],
            'versions' => $report['versions'],
            'providers' => $report['providers'],
            'vault_references' => $report['vault_references'],
        ];
        if ($this->option('json')) {
            $this->line($json->pretty($output));

            return self::SUCCESS;
        }

        $this->info('Promotion artifact is valid.');
        $this->table(['Field', 'Value'], [
            ['Blueprints', $report['blueprints']],
            ['Published versions', $report['versions']],
            ['Providers', collect($report['providers'])->map(fn ($count, $provider) => "{$provider}:{$count}")->implode(', ')],
            ['Vault references', $report['vault_references'] === [] ? 'none' : implode(', ', $report['vault_references'])],
            ['Payload SHA-256', $report['artifact']['payload_checksum']],
            ['Manifest SHA-256', $output['manifest_checksum']],
            ['Signed', $report['signed'] ? 'yes' : 'no'],
        ]);

        return self::SUCCESS;
    }
}
