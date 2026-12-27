<?php

namespace Tests\Unit;

use App\Models\Blueprint;
use App\Services\BlueprintIacProjectionService;
use App\Services\BlueprintSourceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BlueprintIacProjectionServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_projection_handles_no_open_tofu_steps_and_multiple_open_tofu_steps(): void
    {
        $blueprint = Blueprint::create([
            'name' => 'projection-test',
            'label' => 'Projection test',
            'category' => 'Tests',
            'version' => '1.0.0',
            'status' => 'draft',
            'provider' => 'aws',
            'schema' => ['type' => 'object', 'properties' => [], 'required' => [], 'additionalProperties' => false],
            'defaults' => [],
            'workflow_definition' => ['version' => 1, 'steps' => [[
                'key' => 'notify', 'name' => 'Notify', 'type' => 'notification',
                'config' => ['event' => 'test'],
            ]]],
        ]);
        $source = app(BlueprintSourceService::class)->fromBlueprint($blueprint);
        $empty = app(BlueprintIacProjectionService::class)->forDraft($blueprint, $source);
        $this->assertSame([], $empty['steps']);
        $this->assertSame(1, count($empty['workflow_sequence']));
        $this->assertTrue($empty['all_sources_pinned']);

        $source['spec']['workflow_definition']['steps'] = [
            [
                'key' => 'create_one', 'name' => 'Create one', 'type' => 'opentofu',
                'config' => ['module_key' => 'aws/linux_vm', 'module_version' => '1.0.0',
                    'inputs' => ['name' => 'first'], 'module_source_checksum' => str_repeat('a', 64)],
                'outputs' => ['resource_id' => 'string'],
            ],
            [
                'key' => 'create_two', 'name' => 'Create two', 'type' => 'opentofu',
                'config' => ['module_key' => 'aws/linux_vm', 'module_version' => '1.0.0', 'inputs' => []],
            ],
        ];
        $source['spec']['maintenance_actions'] = [[
            'key' => 'resize',
            'label' => 'Resize',
            'workflow_definition' => ['version' => 1, 'steps' => [[
                'key' => 'resize_vm', 'name' => 'Resize VM', 'type' => 'opentofu',
                'config' => ['module_key' => 'aws/linux_vm', 'module_version' => '1.0.0', 'inputs' => []],
            ]]],
        ]];
        $projected = app(BlueprintIacProjectionService::class)->forDraft($blueprint, $source);
        $this->assertSame(3, $projected['step_count']);
        $this->assertSame([1, 2, 1], collect($projected['steps'])->pluck('position')->all());
        $this->assertSame('maintenance:resize', $projected['steps'][2]['context']);
        $this->assertTrue($projected['steps'][0]['source_pinned']);
        $this->assertFalse($projected['steps'][1]['source_pinned']);
        $this->assertFalse($projected['all_sources_pinned']);
        $this->assertStringContainsString('module_key=aws%2Flinux_vm', $projected['steps'][0]['source_url']);
    }
}
