<?php

namespace Tests\Unit;

use App\Services\IacBlueprintStandardizer;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class IacBlueprintStandardizerTest extends TestCase
{
    public function test_azure_golden_path_preserves_safe_optional_inputs_and_enforces_catalogue_standards(): void
    {
        $draft = [
            'provider' => 'azure',
            'requires_approval' => false,
            'schema' => [
                'type' => 'object',
                'properties' => ['name' => ['type' => 'string'], 'public_ip' => ['type' => 'boolean']],
                'required' => ['name'],
            ],
            'defaults' => ['public_ip' => true, 'image' => 'newest', 'os_disk_gb' => 128],
            'workflow_definition' => [
                'version' => 1,
                'steps' => [[
                    'key' => 'create_vm',
                    'type' => 'opentofu',
                    'config' => [
                        'module_key' => 'azure/linux_vm',
                        'module_version' => 'latest',
                        'inputs' => [
                            'name' => '{{ inputs.name }}',
                            'associate_public_ip' => true,
                            'root_volume_gb' => 128,
                            'tags' => ['application' => 'payments-api', 'managed-by' => 'somebody-else'],
                            'not_in_the_catalogue' => 'discard me',
                        ],
                    ],
                ]],
            ],
        ];

        $result = app(IacBlueprintStandardizer::class)->apply($draft, 'azure', 'linux');
        $standardized = $result['draft'];
        $inputs = $standardized['workflow_definition']['steps'][0]['config']['inputs'];

        $this->assertTrue($standardized['requires_approval']);
        $this->assertSame('1.0.0', $standardized['workflow_definition']['steps'][0]['config']['module_version']);
        $this->assertSame('ubuntu-24.04', $standardized['defaults']['image']);
        $this->assertSame(32, $standardized['defaults']['os_disk_gb']);
        $this->assertFalse($standardized['defaults']['public_ip']);
        $this->assertSame('{{ inputs.public_ip }}', $inputs['associate_public_ip']);
        $this->assertSame('{{ inputs.os_disk_gb }}', $inputs['root_volume_gb']);
        $this->assertSame('platform-automation', $inputs['ssh_key_reference']);
        $this->assertSame('payments-api', $inputs['tags']['application']);
        $this->assertSame('intelliconops', $inputs['tags']['managed-by']);
        $this->assertSame('{{ inputs.cost_centre }}', $inputs['tags']['cost-centre']);
        $this->assertArrayNotHasKey('not_in_the_catalogue', $inputs);
        $this->assertSame(
            ['environment', 'service', 'owner', 'cost_centre'],
            array_values(array_intersect($standardized['schema']['required'], ['environment', 'service', 'owner', 'cost_centre'])),
        );
        $this->assertSame(
            '^(dev|test|stage|prod)-[a-z0-9]+(?:-[a-z0-9]+)*-[0-9]{2}$',
            $standardized['schema']['properties']['name']['pattern'],
        );
        $this->assertSame('Approved module', $result['standards'][0]['standard']);
        $this->assertSame('azure/linux_vm@1.0.0', $result['standards'][0]['result']);
        app(IacBlueprintStandardizer::class)->validate($standardized, 'azure');
    }

    public function test_validation_rejects_manual_removal_of_a_golden_path_control(): void
    {
        $draft = $this->standardAzureDraft();
        unset($draft['workflow_definition']['steps'][0]['config']['inputs']['tags']['owner']);

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage("OpenTofu tags must include the governed 'owner' value.");

        app(IacBlueprintStandardizer::class)->validate($draft, 'azure');
    }

    public function test_optional_catalogue_inputs_are_preserved_for_modules_without_a_golden_path_policy(): void
    {
        $draft = [
            'workflow_definition' => [
                'version' => 1,
                'steps' => [[
                    'type' => 'opentofu',
                    'config' => [
                        'module_key' => 'aws/linux_vm',
                        'module_version' => '1.0.0',
                        'inputs' => [
                            'associate_public_ip' => '{{ inputs.public_ip }}',
                            'root_volume_gb' => '{{ inputs.os_disk_gb }}',
                            'tags' => ['application' => 'catalogue-demo'],
                        ],
                    ],
                ]],
            ],
        ];

        $result = app(IacBlueprintStandardizer::class)->apply($draft, 'aws', 'linux');
        $inputs = $result['draft']['workflow_definition']['steps'][0]['config']['inputs'];

        $this->assertSame('{{ inputs.public_ip }}', $inputs['associate_public_ip']);
        $this->assertSame('{{ inputs.os_disk_gb }}', $inputs['root_volume_gb']);
        $this->assertSame(['application' => 'catalogue-demo'], $inputs['tags']);
        $this->assertSame([], $result['standards']);
    }

    private function standardAzureDraft(): array
    {
        return app(IacBlueprintStandardizer::class)->apply([
            'requires_approval' => false,
            'schema' => ['type' => 'object', 'properties' => ['name' => ['type' => 'string']], 'required' => ['name']],
            'defaults' => [],
            'workflow_definition' => [
                'version' => 1,
                'steps' => [[
                    'type' => 'opentofu',
                    'config' => [
                        'module_key' => 'azure/linux_vm',
                        'module_version' => '1.0.0',
                        'inputs' => [],
                    ],
                ]],
            ],
        ], 'azure', 'linux')['draft'];
    }
}
