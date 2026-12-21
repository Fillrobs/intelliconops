<?php

namespace Tests\Feature;

use App\Models\Blueprint;
use App\Services\BlueprintSourceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BlueprintOutputContractPersistenceTest extends TestCase
{
    use RefreshDatabase;

    public function test_output_contract_is_published_and_exported_as_immutable_blueprint_source(): void
    {
        $contract = [
            'type' => 'object',
            'properties' => [
                'primary_ip' => ['type' => 'string'],
                'instance_id' => ['type' => 'string'],
            ],
            'required' => ['primary_ip', 'instance_id'],
            'additionalProperties' => false,
        ];
        $blueprint = Blueprint::create([
            'name' => 'output-contract-test',
            'label' => 'Output contract test',
            'category' => 'Automation',
            'version' => '1.0.0',
            'status' => 'draft',
            'provider' => 'mock',
            'schema' => ['type' => 'object', 'properties' => [], 'required' => []],
            'output_schema' => $contract,
        ]);

        $version = $blueprint->publishVersion('Publish output contract.');

        $this->assertSame($contract, $version->output_schema);
        $version->setRelation('blueprint', $blueprint->fresh());
        $this->assertSame($contract, data_get(app(BlueprintSourceService::class)->fromVersion($version), 'spec.output_schema'));
    }
}
