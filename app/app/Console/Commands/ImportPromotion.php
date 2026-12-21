<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\Promotion\BlueprintPromotionImporter;
use App\Services\Promotion\CanonicalJson;
use Illuminate\Console\Command;

class ImportPromotion extends Command
{
    protected $signature = 'promotion:import
                            {file : Promotion artifact path}
                            {--owner= : Active destination actor email; required for --apply and verified when given to --dry-run}
                            {--expect-manifest= : Refuse unless the artifact has this reviewed manifest SHA-256}
                            {--json : Emit a sanitized machine-readable report instead of tables}
                            {--dry-run : Validate and display the complete import plan without writing}
                            {--apply : Apply the previously reviewed artifact}';

    protected $description = 'Plan or transactionally apply a reviewed product-definition promotion artifact';

    public function handle(BlueprintPromotionImporter $importer, CanonicalJson $json): int
    {
        if ((bool) $this->option('dry-run') === (bool) $this->option('apply')) {
            $this->error('Select exactly one of --dry-run or --apply.');

            return self::INVALID;
        }
        $mode = $this->option('apply') ? 'apply' : 'dry-run';

        $expectedOption = $this->option('expect-manifest');
        $expected = is_string($expectedOption) && trim($expectedOption) !== '' ? strtolower(trim($expectedOption)) : null;
        if ($expected !== null && preg_match('/^[a-f0-9]{64}$/', $expected) !== 1) {
            $this->error('The --expect-manifest option must be a 64-character SHA-256.');

            return self::INVALID;
        }

        $owner = $this->option('owner');
        $email = is_string($owner) ? trim($owner) : '';
        if ($mode === 'apply' && $email === '') {
            $this->error('The --owner option is required for --apply.');

            return self::INVALID;
        }

        try {
            $file = $this->argument('file');
            if (! is_string($file)) {
                throw new \RuntimeException('Promotion artifact path is invalid.');
            }
            $artifact = json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
            $plan = $importer->plan($artifact);
        } catch (\Throwable $exception) {
            return $this->refuse($json, $mode, 'Promotion validation failed: '.$exception->getMessage());
        }

        $blockers = $importer->blockers($plan, $expected);
        $actor = null;
        if ($email !== '') {
            $actor = User::query()->where('email', $email)->where('active', true)->first();
            if (! $actor) {
                $blockers[] = 'The promotion actor does not exist or is inactive.';
            } elseif (! $actor->hasPermission('catalogue.promote')) {
                $blockers[] = 'The promotion actor lacks the catalogue.promote permission.';
            }
        }

        if ($mode === 'dry-run' || $blockers !== [] || ! $actor) {
            $result = $blockers === [] ? 'ready' : 'blocked';
            $this->render($json, $this->report($mode, $result, $artifact, $plan, $blockers));
            if (! $this->option('json') && $mode === 'dry-run') {
                $this->info('Dry run complete; no application data or audit records were written.');
            }

            return $blockers === [] ? self::SUCCESS : self::FAILURE;
        }

        try {
            $applied = $importer->apply($artifact, $actor, $expected);
        } catch (\Throwable $exception) {
            return $this->refuse($json, $mode, 'Promotion apply failed: '.$exception->getMessage());
        }

        $this->render($json, $this->report($mode, 'applied', $artifact, $applied['plan'], [], $applied['batch']->uuid));
        if (! $this->option('json')) {
            $this->info("Promotion applied as batch {$applied['batch']->uuid}.");
        }

        return self::SUCCESS;
    }

    /**
     * Checksums, natural keys, counts, and results only: never artifact payload.
     *
     * @param  array<string, mixed>  $artifact
     * @param  array<string, mixed>  $plan
     * @param  array<int, string>  $blockers
     * @return array<string, mixed>
     */
    private function report(string $mode, string $result, array $artifact, array $plan, array $blockers, ?string $batch = null): array
    {
        return [
            'report' => 'intelliconops-promotion-import',
            'mode' => $mode,
            'result' => $result,
            'generated_at' => now('UTC')->toIso8601String(),
            'destination' => [
                'environment' => app()->environment(),
                'release_sha' => (string) config('app.release_sha'),
            ],
            'source' => [
                'environment' => $artifact['source']['environment'],
                'release_sha' => $artifact['source']['release_sha'],
            ],
            'manifest_checksum' => $plan['manifest_checksum'],
            'payload_checksum' => $plan['payload_checksum'],
            'signed' => $plan['signed'],
            'counts' => $plan['counts'],
            'actions' => $plan['actions'],
            'vault_references' => $plan['vault_references'],
            'missing_vault_references' => $plan['missing_vault_references'],
            'expected_catalogue_projection' => $plan['expected_catalogue_projection'],
            'blockers' => $blockers,
            'batch_uuid' => $batch,
        ];
    }

    /** @param array<string, mixed> $report */
    private function render(CanonicalJson $json, array $report): void
    {
        if ($this->option('json')) {
            $this->line($json->pretty($report));

            return;
        }

        $this->table(['Action', 'Count'], [
            ['Blueprints to create', $report['counts']['create']],
            ['Blueprints to update', $report['counts']['update']],
            ['Blueprints unchanged', $report['counts']['unchanged']],
            ['Conflicts', $report['counts']['conflict']],
            ['Version snapshots to create', $report['counts']['versions_create']],
            ['Expected graph concepts', $report['expected_catalogue_projection']['concepts_created']],
            ['Expected graph assertions', $report['expected_catalogue_projection']['assertions_created']],
        ]);
        $this->table(['Blueprint', 'Action', 'New versions', 'Notes'], array_map(
            fn (array $action): array => [
                $action['natural_key'],
                $action['action'],
                $action['versions_create'],
                implode('; ', $action['conflicts']),
            ],
            $report['actions'],
        ));
        $this->line('Manifest SHA-256: '.$report['manifest_checksum']);
        $this->line('Signature verified: '.($report['signed'] ? 'yes' : 'not present (allowed only by current configuration)'));
        foreach ($report['blockers'] as $blocker) {
            $this->error($blocker);
        }
    }

    private function refuse(CanonicalJson $json, string $mode, string $message): int
    {
        if ($this->option('json')) {
            $this->line($json->pretty([
                'report' => 'intelliconops-promotion-import',
                'mode' => $mode,
                'result' => 'failed',
                'error' => $message,
            ]));
        } else {
            $this->error($message);
        }

        return self::FAILURE;
    }
}
