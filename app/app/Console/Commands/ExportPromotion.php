<?php

namespace App\Console\Commands;

use App\Services\Promotion\BlueprintPromotionArtifact;
use App\Services\Promotion\CanonicalJson;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

class ExportPromotion extends Command
{
    protected $signature = 'promotion:export
                            {--type=* : Definition type to export; version 1 supports blueprints only}
                            {--name=* : Published Blueprint stable name; omit to export all}
                            {--file= : Required output artifact path}
                            {--actor=cli : Exporter identity or automation run ID}
                            {--destination-release= : Exact 40-character release SHA production will run}';

    protected $description = 'Export a validated, secret-scanned product-definition promotion artifact';

    public function handle(BlueprintPromotionArtifact $artifacts, CanonicalJson $json): int
    {
        $fileOption = $this->option('file');
        $file = is_string($fileOption) ? trim($fileOption) : '';
        if ($file === '') {
            $this->error('The --file option is required.');

            return self::INVALID;
        }
        $types = $this->option('type') ?: ['blueprints'];
        if ($types !== ['blueprints']) {
            $this->error('Promotion format version 1 supports exactly --type=blueprints.');

            return self::INVALID;
        }

        try {
            $names = $this->option('name');
            $actor = $this->option('actor');
            $destinationRelease = $this->option('destination-release');
            $artifact = $artifacts->export(
                is_array($names) ? array_values(array_unique(array_filter($names, 'is_string'))) : [],
                is_string($actor) ? $actor : 'cli',
                is_string($destinationRelease) && $destinationRelease !== '' ? $destinationRelease : null,
            );
            File::ensureDirectoryExists(dirname($file), 0700);
            File::put($file, $json->pretty($artifact));
            chmod($file, 0600);
        } catch (\Throwable $exception) {
            $this->error('Promotion export refused: '.$exception->getMessage());

            return self::FAILURE;
        }

        $this->info("Promotion artifact written to {$file}");
        $this->table(['Field', 'Value'], [
            ['Blueprints', $artifact['summary']['blueprints']],
            ['Published versions', $artifact['summary']['versions']],
            ['Payload SHA-256', $artifact['payload_checksum']],
            ['Signed', isset($artifact['signature']) ? 'yes' : 'no'],
            ['Mode', '0600'],
        ]);

        return self::SUCCESS;
    }
}
