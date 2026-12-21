<?php

namespace Tests\Unit;

use App\Services\IacModuleCatalog;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class IacModuleCatalogTest extends TestCase
{
    public function test_catalogue_exposes_bounded_metadata_for_each_approved_linux_vm_module(): void
    {
        $catalogue = app(IacModuleCatalog::class);
        $modules = $catalogue->all();

        $this->assertSame(['aws/linux_vm', 'azure/linux_vm', 'gcp/linux_vm'], $modules->pluck('module_key')->all());
        $this->assertSame(['azure/linux_vm'], $catalogue->retrieve('azure', 'linux')->pluck('module_key')->all());
        $this->assertSame('opentofu', $modules->first()['engine']);
        $this->assertContains('private_ip', $modules->firstWhere('module_key', 'azure/linux_vm')['outputs']);
        $this->assertNotEmpty($modules->firstWhere('module_key', 'azure/linux_vm')['inputs']);
        $gcpInputs = collect($modules->firstWhere('module_key', 'gcp/linux_vm')['inputs'])->keyBy('name');
        $this->assertSame('{{ platform.cloud_account.project_id }}', $gcpInputs['project_id']['binding']);
        $this->assertSame('{{ platform.cloud_account.disk_encryption_key }}', $gcpInputs['disk_encryption_key']['binding']);
        $awsInputs = collect($modules->firstWhere('module_key', 'aws/linux_vm')['inputs'])->keyBy('name');
        $this->assertSame('{{ platform.cloud_account.workload_security_group_id }}', $awsInputs['security_group_id']['binding']);
        $this->assertSame('{{ platform.cloud_account.key_name }}', $awsInputs['key_name']['binding']);
    }

    public function test_selection_must_match_an_indexed_version_provider_and_os(): void
    {
        $catalogue = app(IacModuleCatalog::class);
        $selected = $catalogue->validateSelection('azure/linux_vm', '1.0.0', 'azure', 'linux');
        $this->assertSame('azure', $selected['provider']);

        $this->expectException(ValidationException::class);
        $catalogue->validateSelection('gcp/linux_vm', '1.0.0', 'azure', 'linux');
    }

    public function test_provenance_reference_has_a_deterministic_metadata_checksum(): void
    {
        $catalogue = app(IacModuleCatalog::class);

        $first = $catalogue->references($catalogue->retrieve('azure', 'linux'));
        $second = $catalogue->references($catalogue->retrieve('azure', 'linux'));

        $this->assertSame($first, $second);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $first[0]['checksum']);
    }
}
