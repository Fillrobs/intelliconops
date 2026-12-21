<?php

namespace App\Console\Commands;

use App\Models\AutomationKnowledgeSource;
use App\Models\CloudAccount;
use App\Models\User;
use App\Models\VirtualMachine;
use App\Models\VmGroup;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use JsonException;

class ImportDemoSnapshot extends Command
{
    protected $signature = 'demo-snapshot:import
                            {file : Path to a demo snapshot JSON file}
                            {--owner-email=admin@intelliconops.test : Existing administrator who will own imported records}
                            {--account-prefix= : Prefix used for disabled display-only cloud accounts and groups}
                            {--dry-run : Verify and report without changing data}
                            {--force : Skip the confirmation prompt}';

    protected $description = 'Import a sanitised demo snapshot as disabled display-only inventory';

    public function handle(): int
    {
        try {
            $snapshot = json_decode((string) file_get_contents($this->argument('file')), true, 512, JSON_THROW_ON_ERROR);
        } catch (\Throwable $exception) {
            $this->error('Snapshot could not be read: '.$exception->getMessage());

            return self::FAILURE;
        }
        if (($snapshot['format'] ?? null) !== 'intelliconops-demo-snapshot' || ($snapshot['version'] ?? null) !== 1) {
            $this->error('Unsupported demo snapshot format or version.');

            return self::FAILURE;
        }
        $data = $snapshot['data'] ?? null;
        if (! is_array($data) || ! hash_equals((string) ($snapshot['data_checksum'] ?? ''), $this->checksum($data))) {
            $this->error('Demo snapshot checksum verification failed.');

            return self::FAILURE;
        }
        $owner = User::query()->where('email', $this->option('owner-email'))->where('active', true)->first();
        if (! $owner || ! $owner->hasPermission('*')) {
            $this->error('The selected owner must be an existing active administrator.');

            return self::FAILURE;
        }
        if (! $this->referencesAreValid($data)) {
            return self::FAILURE;
        }

        $this->line('Verified sanitised snapshot from '.data_get($snapshot, 'source.app_url', 'unknown source').'.');
        $this->table(['Data type', 'Count'], [
            ['Disabled display-only accounts', count($data['cloud_accounts'] ?? [])],
            ['VM groups', count($data['vm_groups'] ?? [])],
            ['Virtual machines', count($data['virtual_machines'] ?? [])],
            ['Automation Knowledge', count($data['automation_knowledge'] ?? [])],
        ]);
        if ($this->option('dry-run')) {
            $this->info('Dry run passed. No data was changed.');

            return self::SUCCESS;
        }
        if (! $this->option('force') && ! $this->confirm('Import this display-only dataset?')) {
            return self::SUCCESS;
        }

        DB::transaction(fn () => $this->import($snapshot, $owner));
        $this->info('Demo snapshot imported. Cloud accounts are disabled and contain no credentials or connectivity configuration.');

        return self::SUCCESS;
    }

    private function import(array $snapshot, User $owner): void
    {
        $data = $snapshot['data'];
        $prefix = trim((string) ($this->option('account-prefix') ?: 'Demo snapshot -')).' ';
        $accounts = [];
        foreach ($data['cloud_accounts'] ?? [] as $item) {
            $account = CloudAccount::updateOrCreate(
                ['provider' => $item['provider'], 'name' => Str::limit($prefix.$item['name'], 255, '')],
                [
                    'tenant_id' => null,
                    'subscription_id' => null,
                    'client_id' => null,
                    'credentials' => null,
                    'settings' => ['demo_snapshot' => true, 'source' => data_get($snapshot, 'source.app_url')],
                    'enabled' => false,
                    'created_by' => $owner->id,
                ],
            );
            $accounts[$item['key']] = $account;
        }

        $groups = [];
        foreach ($data['vm_groups'] ?? [] as $item) {
            $account = $accounts[$item['account_key']];
            $group = VmGroup::withTrashed()->updateOrCreate(
                ['slug' => Str::limit('demo-'.Str::slug($item['slug']), 255, '')],
                [
                    'name' => Str::limit($prefix.$item['name'], 255, ''),
                    'description' => $item['description'],
                    'owner_user_id' => $owner->id,
                    'cloud_account_id' => $account->id,
                    'region' => $item['region'],
                    'resource_group_name' => $item['resource_group_name'],
                    'monthly_budget' => $item['monthly_budget'],
                    'deleted_at' => null,
                ],
            );
            $group->members()->syncWithoutDetaching([$owner->id => ['role' => 'vm_owner']]);
            $groups[$item['key']] = $group;
        }

        foreach ($data['virtual_machines'] ?? [] as $item) {
            $account = $accounts[$item['account_key']];
            VirtualMachine::withTrashed()->updateOrCreate(
                ['cloud_account_id' => $account->id, 'name' => $item['name']],
                [
                    'vm_group_id' => $groups[$item['group_key']]->id,
                    'owner_user_id' => $owner->id,
                    'blueprint_id' => null,
                    'iac_deployment_id' => null,
                    'external_id' => null,
                    'provider' => $item['provider'],
                    'status' => $item['status'],
                    'origin' => $item['origin'],
                    'region' => $item['region'],
                    'resource_group_name' => $item['resource_group_name'],
                    'size' => $item['size'],
                    'image' => $item['image'],
                    'os_disk_gb' => $item['os_disk_gb'],
                    'network' => $item['network'],
                    'metadata' => ['demo_snapshot' => true, 'source' => data_get($snapshot, 'source.app_url')],
                    'private_ip' => $item['private_ip'],
                    'public_ip' => $item['public_ip'],
                    'last_synced_at' => $item['last_synced_at'],
                    'deleted_at' => $item['deleted_at'],
                ],
            );
        }

        foreach ($data['automation_knowledge'] ?? [] as $item) {
            if (! hash_equals(hash('sha256', $item['content']), $item['checksum'])) {
                throw new \RuntimeException("Automation Knowledge checksum failed for {$item['slug']}.");
            }
            $existing = AutomationKnowledgeSource::withTrashed()->where('slug', $item['slug'])->first();
            // Preserve approval provenance for unchanged content so re-imports
            // do not rewrite approved_at or trigger revision churn.
            $approvedAt = ($existing && $existing->checksum === $item['checksum'] && $existing->approved_at)
                ? $existing->approved_at
                : ($item['approved_at'] ?? CarbonImmutable::now());
            AutomationKnowledgeSource::updateOrCreate(['slug' => $item['slug']], [
                'title' => $item['title'],
                'category' => $item['category'],
                'source_type' => array_key_exists($item['source_type'] ?? '', config('automation-knowledge.source_types', []))
                    ? $item['source_type']
                    : 'manual_standard',
                'owner_user_id' => $owner->id,
                'rbac_group_id' => null,
                'valid_from' => $item['valid_from'] ?? null,
                'valid_until' => $item['valid_until'] ?? null,
                'provider' => $item['provider'],
                'os_family' => $item['os_family'],
                'tags' => $item['tags'],
                'content' => $item['content'],
                'checksum' => $item['checksum'],
                'is_approved' => (bool) $item['is_approved'],
                'created_by' => $owner->id,
                'approved_by' => $item['is_approved'] ? $owner->id : null,
                'approved_at' => $item['is_approved'] ? $approvedAt : null,
            ]);
        }
    }

    private function referencesAreValid(array $data): bool
    {
        $accountKeys = collect($data['cloud_accounts'] ?? [])->pluck('key');
        $groupKeys = collect($data['vm_groups'] ?? [])->pluck('key');
        $missingAccounts = collect($data['vm_groups'] ?? [])->pluck('account_key')
            ->merge(collect($data['virtual_machines'] ?? [])->pluck('account_key'))->diff($accountKeys);
        $missingGroups = collect($data['virtual_machines'] ?? [])->pluck('group_key')->diff($groupKeys);
        if ($accountKeys->duplicates()->isNotEmpty() || $groupKeys->duplicates()->isNotEmpty() || $missingAccounts->isNotEmpty() || $missingGroups->isNotEmpty()) {
            $this->error('Snapshot contains duplicate keys or unresolved account/group references.');

            return false;
        }

        return true;
    }

    private function checksum(array $data): string
    {
        try {
            return hash('sha256', json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        } catch (JsonException $exception) {
            throw new \RuntimeException('Snapshot checksum could not be calculated.', previous: $exception);
        }
    }
}
