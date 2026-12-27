<?php

namespace App\Console\Commands;

use App\Models\Blueprint;
use App\Models\CloudAccount;
use App\Models\CommandTemplate;
use Illuminate\Console\Command;

class ExportDefinitions extends Command
{
    protected $signature = 'export:definitions
                            {--file= : Output file path (default: storage/app/definitions-export.json)}
                            {--pretty : Pretty-print the JSON output}';

    protected $description = 'Export blueprints, cloud accounts, and configuration definitions as a portable JSON file';

    public function handle(): int
    {
        $path = $this->option('file') ?? storage_path('app/definitions-export.json');

        $export = [
            'exported_at' => now()->toIso8601String(),
            'app_name' => config('app.name'),
            'app_url' => config('app.url'),
            'data' => [
                'blueprints' => $this->exportBlueprints(),
                'cloud_accounts' => $this->exportCloudAccounts(),
                'command_templates' => $this->exportCommandTemplates(),
            ],
        ];

        $flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;
        if ($this->option('pretty')) {
            $flags |= JSON_PRETTY_PRINT;
        }

        $json = json_encode($export, $flags);

        if ($json === false) {
            $this->error('Failed to encode export: '.json_last_error_msg());

            return self::FAILURE;
        }

        file_put_contents($path, $json);

        $size = strlen($json);
        $this->info("Exported definitions to: {$path}");
        $this->info("Size: {$size} bytes");
        $this->newLine();
        $this->table(
            ['Type', 'Count'],
            [
                ['Blueprints', count($export['data']['blueprints'])],
                ['Cloud Accounts', count($export['data']['cloud_accounts'])],
                ['Command Templates', count($export['data']['command_templates'])],
            ]
        );

        return self::SUCCESS;
    }

    private function exportBlueprints(): array
    {
        return Blueprint::with('versions')->get()->map(function (Blueprint $bp) {
            return [
                'name' => $bp->name,
                'label' => $bp->label,
                'category' => $bp->category,
                'description' => $bp->description,
                'version' => $bp->version,
                'status' => $bp->status,
                'provider' => $bp->provider,
                'icon' => $bp->icon,
                'requires_approval' => $bp->requires_approval,
                'schema' => $bp->schema,
                'output_schema' => $bp->output_schema,
                'defaults' => $bp->defaults,
                'ui_hints' => $bp->ui_hints,
                'day2_actions' => $bp->day2_actions,
                'workflow_definition' => $bp->workflow_definition,
                'maintenance_actions' => $bp->maintenance_actions,
                'sort_order' => $bp->sort_order,
                'versions' => $bp->versions->map(fn ($v) => [
                    'version' => $v->version,
                    'status' => $v->status,
                    'schema' => $v->schema,
                    'output_schema' => $v->output_schema,
                    'defaults' => $v->defaults,
                    'ui_hints' => $v->ui_hints,
                    'day2_actions' => $v->day2_actions,
                    'workflow_definition' => $v->workflow_definition,
                    'maintenance_actions' => $v->maintenance_actions,
                    'workflow_checksum' => $v->workflow_checksum,
                    'change_log' => $v->change_log,
                    'published_at' => $v->published_at?->toIso8601String(),
                ])->toArray(),
            ];
        })->toArray();
    }

    private function exportCloudAccounts(): array
    {
        return CloudAccount::all()->map(fn (CloudAccount $a) => [
            'provider' => $a->provider,
            'name' => $a->name,
            'tenant_id' => $a->tenant_id,
            'subscription_id' => $a->subscription_id,
            'client_id' => $a->client_id,
            'enabled' => $a->enabled,
            'settings' => $a->settings,
        ])->toArray();
    }

    private function exportCommandTemplates(): array
    {
        return CommandTemplate::all()->map(fn (CommandTemplate $t) => [
            'name' => $t->name,
            'label' => $t->label,
            'category' => $t->category,
            'description' => $t->description,
            'command' => $t->command,
            'parameters' => $t->parameters,
            'is_approved' => $t->is_approved,
            'requires_confirmation' => $t->requires_confirmation,
            'sort_order' => $t->sort_order,
        ])->toArray();
    }
}
