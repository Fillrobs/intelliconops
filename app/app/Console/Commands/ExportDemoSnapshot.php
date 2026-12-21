<?php

namespace App\Console\Commands;

use App\Models\AutomationKnowledgeSource;
use App\Models\CloudAccount;
use App\Models\VirtualMachine;
use App\Models\VmGroup;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use JsonException;

class ExportDemoSnapshot extends Command
{
    protected $signature = 'demo-snapshot:export
                            {--file= : Output path (default: storage/app/demo-snapshot.json)}
                            {--pretty : Pretty-print the JSON output}
                            {--include-deleted : Include soft-deleted VM records}';

    protected $description = 'Export a sanitised, portable demonstration inventory and Automation Knowledge snapshot';

    public function handle(): int
    {
        $path = (string) ($this->option('file') ?: storage_path('app/demo-snapshot.json'));
        $vms = $this->option('include-deleted') ? VirtualMachine::withTrashed()->get() : VirtualMachine::query()->get();
        $data = [
            'cloud_accounts' => CloudAccount::query()->orderBy('provider')->orderBy('name')->get()->map(fn (CloudAccount $account): array => [
                'key' => $this->accountKey($account->provider, $account->name),
                'provider' => $account->provider,
                'name' => $account->name,
            ])->all(),
            'vm_groups' => VmGroup::query()->orderBy('name')->get()->map(fn (VmGroup $group): array => [
                'key' => $this->groupKey($group->cloudAccount->provider, $group->cloudAccount->name, $group->slug),
                'account_key' => $this->accountKey($group->cloudAccount->provider, $group->cloudAccount->name),
                'name' => $group->name,
                'slug' => $group->slug,
                'description' => $group->description,
                'region' => $group->region,
                'resource_group_name' => $group->resource_group_name,
                'monthly_budget' => $group->monthly_budget !== null ? (float) $group->monthly_budget : null,
            ])->all(),
            'virtual_machines' => $vms->sortBy(fn (VirtualMachine $vm): string => $vm->provider.'|'.$vm->name)->values()->map(fn (VirtualMachine $vm): array => [
                'account_key' => $this->accountKey($vm->cloudAccount->provider, $vm->cloudAccount->name),
                'group_key' => $this->groupKey($vm->cloudAccount->provider, $vm->cloudAccount->name, $vm->group->slug),
                'name' => $vm->name,
                'provider' => $vm->provider,
                'status' => $vm->status,
                'origin' => $vm->origin,
                'region' => $vm->region,
                'resource_group_name' => $vm->resource_group_name,
                'size' => $vm->size,
                'image' => $vm->image,
                'os_disk_gb' => $vm->os_disk_gb,
                'private_ip' => $vm->private_ip,
                'public_ip' => $vm->public_ip,
                'network' => array_intersect_key($vm->network ?? [], array_flip(['subnet_id', 'public_ip'])),
                'last_synced_at' => $vm->last_synced_at?->toIso8601String(),
                'deleted_at' => $vm->deleted_at?->toIso8601String(),
            ])->all(),
            'automation_knowledge' => AutomationKnowledgeSource::query()->whereNull('rbac_group_id')->orderBy('slug')->get()->map(fn (AutomationKnowledgeSource $source): array => [
                'slug' => $source->slug,
                'title' => $source->title,
                'category' => $source->category,
                'source_type' => $source->source_type,
                'provider' => $source->provider,
                'os_family' => $source->os_family,
                'valid_from' => $source->valid_from?->toIso8601String(),
                'valid_until' => $source->valid_until?->toIso8601String(),
                'tags' => $source->tags ?? [],
                'content' => $source->content,
                'checksum' => $source->checksum,
                'is_approved' => $source->is_approved,
                'approved_at' => $source->approved_at?->toIso8601String(),
            ])->all(),
        ];
        $this->assertNoSecretMaterial($data);
        $snapshot = [
            'format' => 'intelliconops-demo-snapshot',
            'version' => 1,
            'exported_at' => now()->toIso8601String(),
            'source' => ['app_url' => config('app.url'), 'environment' => app()->environment()],
            'data_checksum' => $this->checksum($data),
            'data' => $data,
        ];

        try {
            $flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR;
            if ($this->option('pretty')) {
                $flags |= JSON_PRETTY_PRINT;
            }
            $json = json_encode($snapshot, $flags);
        } catch (JsonException $exception) {
            $this->error('Snapshot encoding failed: '.$exception->getMessage());

            return self::FAILURE;
        }

        File::ensureDirectoryExists(dirname($path), 0700);
        File::put($path, $json."\n");
        chmod($path, 0600);
        $this->info("Sanitised demo snapshot written to {$path}");
        $this->table(['Data type', 'Count'], [
            ['Display-only cloud accounts', count($data['cloud_accounts'])],
            ['VM groups', count($data['vm_groups'])],
            ['Virtual machines', count($data['virtual_machines'])],
            ['Automation Knowledge', count($data['automation_knowledge'])],
        ]);

        return self::SUCCESS;
    }

    private function assertNoSecretMaterial(array $data): void
    {
        $json = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        if (preg_match('/BEGIN (?:RSA |OPENSSH |EC )?PRIVATE KEY|\bAKIA[0-9A-Z]{16}\b|\b(?:password|client_secret|access_token|refresh_token)\s*[:=]\s*["\']?[^\s,"\']+/i', $json) === 1) {
            throw new \RuntimeException('The snapshot contains text resembling secret material; export was refused.');
        }
    }

    private function checksum(array $data): string
    {
        return hash('sha256', json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    private function accountKey(string $provider, string $name): string
    {
        return $provider.'|'.$name;
    }

    private function groupKey(string $provider, string $account, string $slug): string
    {
        return $this->accountKey($provider, $account).'|'.$slug;
    }
}
