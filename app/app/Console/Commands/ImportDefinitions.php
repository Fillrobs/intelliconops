<?php

namespace App\Console\Commands;

use App\Models\Blueprint;
use App\Models\BlueprintVersion;
use App\Models\CloudAccount;
use App\Models\CommandTemplate;
use App\Services\BlueprintDefinitionValidator;
use App\Services\BlueprintSourceService;
use App\Services\BlueprintWorkflowValidator;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ImportDefinitions extends Command
{
    protected $signature = 'import:definitions
                            {file : Path to the JSON export file}
                            {--dry-run : Validate and show what would be imported without making changes}
                            {--force : Skip confirmation prompt}';

    protected $description = 'Import blueprints, cloud accounts, and configuration definitions from a portable JSON file';

    public function handle(): int
    {
        $path = $this->argument('file');

        if (! file_exists($path)) {
            $this->error("File not found: {$path}");

            return self::FAILURE;
        }

        $json = file_get_contents($path);
        $data = json_decode($json, true);

        if ($data === null) {
            $this->error('Invalid JSON: '.json_last_error_msg());

            return self::FAILURE;
        }

        $this->info("Importing definitions exported from: {$data['exported_at']}");
        $this->info("Source app: {$data['app_name']} ({$data['app_url']})");
        $this->newLine();

        $plan = [
            'blueprints' => count($data['data']['blueprints'] ?? []),
            'cloud_accounts' => count($data['data']['cloud_accounts'] ?? []),
            'command_templates' => count($data['data']['command_templates'] ?? []),
        ];

        $this->table(['Type', 'Count'], array_map(fn ($k, $v) => [$k, $v], array_keys($plan), $plan));

        if ($this->option('dry-run')) {
            $this->info('Dry run completed. No changes made.');

            return self::SUCCESS;
        }

        if (! $this->option('force') && ! $this->confirm('Proceed with import?')) {
            $this->info('Import cancelled.');

            return self::SUCCESS;
        }

        try {
            DB::transaction(function () use ($data) {
                $this->importBlueprints($data['data']['blueprints'] ?? []);
                $this->importCloudAccounts($data['data']['cloud_accounts'] ?? []);
                $this->importCommandTemplates($data['data']['command_templates'] ?? []);
            });
        } catch (\RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->newLine();
        $this->info('Import completed successfully.');

        return self::SUCCESS;
    }

    private function importBlueprints(array $blueprints): void
    {
        $bar = $this->output->createProgressBar(count($blueprints));
        $bar->start();

        $validator = app(BlueprintWorkflowValidator::class);
        $sources = app(BlueprintSourceService::class);
        $imported = 0;
        $retained = 0;

        foreach ($blueprints as $data) {
            $attributes = [
                'name' => $data['name'],
                'label' => $data['label'],
                'category' => $data['category'],
                'description' => $data['description'],
                'version' => $data['version'],
                'status' => $data['status'] ?? 'draft',
                'provider' => $data['provider'],
                'icon' => $data['icon'],
                'requires_approval' => $data['requires_approval'] ?? false,
                'schema' => $data['schema'],
                'output_schema' => $data['output_schema'] ?? app(BlueprintDefinitionValidator::class)->emptyOutputSchema(),
                'defaults' => $data['defaults'] ?? [],
                'ui_hints' => $data['ui_hints'] ?? [],
                'day2_actions' => $data['day2_actions'] ?? [],
                'workflow_definition' => $data['workflow_definition'] ?? null,
                'maintenance_actions' => $data['maintenance_actions'] ?? [],
                'sort_order' => $data['sort_order'] ?? 0,
            ];
            $existing = Blueprint::query()->where('name', $data['name'])->lockForUpdate()->first();
            if ($existing && $sources->checksum($sources->fromBlueprint($existing)) !== $sources->checksum($sources->fromBlueprint(new Blueprint($attributes)))) {
                throw new \RuntimeException("Blueprint '{$data['name']}' differs from the local definition. Use a reviewed draft or signed catalogue promotion.");
            }
            $bp = $existing ?? Blueprint::create([...$attributes, 'governance_required' => true, 'catalogue_review_required' => true]);

            foreach ($data['versions'] ?? [] as $versionData) {
                $workflow = $versionData['workflow_definition'] ?? null;
                $versionAttributes = [
                    'version' => $versionData['version'],
                    'status' => $versionData['status'] ?? 'draft',
                    'schema' => $versionData['schema'] ?? $bp->schema,
                    'output_schema' => $versionData['output_schema'] ?? $bp->output_schema ?? app(BlueprintDefinitionValidator::class)->emptyOutputSchema(),
                    'defaults' => $versionData['defaults'] ?? $bp->defaults,
                    'ui_hints' => $versionData['ui_hints'] ?? $bp->ui_hints,
                    'day2_actions' => $versionData['day2_actions'] ?? $bp->day2_actions,
                    'workflow_definition' => $workflow,
                    'maintenance_actions' => $versionData['maintenance_actions'] ?? [],
                    'workflow_checksum' => $validator->checksum($workflow),
                    'change_log' => $versionData['change_log'] ?? 'Imported from definitions export.',
                    'published_at' => $versionData['published_at'] ?? null,
                ];
                if ($existing) {
                    $local = $bp->versions()->where('version', $versionData['version'])->first();
                    $fields = ['schema', 'output_schema', 'defaults', 'ui_hints', 'day2_actions', 'workflow_definition', 'maintenance_actions'];
                    $candidate = new BlueprintVersion($versionAttributes);
                    $candidate->setRelation('blueprint', $bp);
                    if (! $local || $sources->checksum(array_intersect_key($sources->fromVersion($local)['spec'], array_flip($fields))) !== $sources->checksum(array_intersect_key($sources->fromVersion($candidate)['spec'], array_flip($fields)))) {
                        throw new \RuntimeException("Blueprint '{$data['name']}' version {$versionData['version']} differs from local history. Use a signed catalogue promotion or reviewed draft.");
                    }
                } else {
                    $bp->versions()->create($versionAttributes);
                }
            }
            if ($existing) {
                $retained++;
            } else {
                if ($bp->status === 'published' && ! $bp->versions()->where('version', $bp->version)->exists()) {
                    $bp->update(['status' => 'draft', 'base_version' => null]);
                }
                $imported++;
            }
            $bar->advance();
        }

        $bar->finish();
        $this->newLine();
        $this->info("Blueprints: {$imported} imported for review, {$retained} retained unchanged.");
    }

    private function importCloudAccounts(array $accounts): void
    {
        $bar = $this->output->createProgressBar(count($accounts));
        $bar->start();
        $imported = 0;
        $updated = 0;

        foreach ($accounts as $data) {
            $account = CloudAccount::updateOrCreate(
                ['provider' => $data['provider'], 'name' => $data['name']],
                [
                    'tenant_id' => $data['tenant_id'] ?? null,
                    'subscription_id' => $data['subscription_id'] ?? null,
                    'client_id' => $data['client_id'] ?? null,
                    'enabled' => $data['enabled'] ?? true,
                    'settings' => $data['settings'] ?? [],
                ]
            );

            if ($account->wasRecentlyCreated) {
                $imported++;
            } else {
                $updated++;
            }

            $bar->advance();
        }

        $bar->finish();
        $this->newLine();
        $this->info("Cloud Accounts: {$imported} imported, {$updated} updated.");
    }

    private function importCommandTemplates(array $templates): void
    {
        $bar = $this->output->createProgressBar(count($templates));
        $bar->start();
        $imported = 0;
        $updated = 0;

        foreach ($templates as $data) {
            $template = CommandTemplate::updateOrCreate(
                ['name' => $data['name']],
                [
                    'label' => $data['label'] ?? $data['name'],
                    'category' => $data['category'] ?? 'general',
                    'description' => $data['description'] ?? '',
                    'command' => $data['command'] ?? '',
                    'parameters' => $data['parameters'] ?? [],
                    'is_approved' => $data['is_approved'] ?? false,
                    'requires_confirmation' => $data['requires_confirmation'] ?? false,
                    'sort_order' => $data['sort_order'] ?? 0,
                ]
            );

            if ($template->wasRecentlyCreated) {
                $imported++;
            } else {
                $updated++;
            }

            $bar->advance();
        }

        $bar->finish();
        $this->newLine();
        $this->info("Command Templates: {$imported} imported, {$updated} updated.");
    }
}
