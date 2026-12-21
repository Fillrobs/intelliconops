<?php

namespace Tests\Unit;

use App\Services\BlueprintDefinitionValidator;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class BlueprintOutputContractTest extends TestCase
{
    public function test_it_accepts_a_closed_structured_output_contract(): void
    {
        $contract = app(BlueprintDefinitionValidator::class)->validateOutputSchema([
            'type' => 'object',
            'properties' => [
                'primary_ip' => ['type' => 'string'],
                'instance_id' => ['type' => 'string'],
                'changed' => ['type' => 'boolean'],
            ],
            'required' => ['primary_ip', 'instance_id'],
            'additionalProperties' => false,
        ]);

        $this->assertFalse($contract['additionalProperties']);
        $this->assertSame(['primary_ip', 'instance_id'], $contract['required']);
    }

    public function test_it_rejects_open_or_undeclared_output_contracts(): void
    {
        try {
            app(BlueprintDefinitionValidator::class)->validateOutputSchema([
                'type' => 'object',
                'properties' => ['primary_ip' => ['type' => 'string']],
                'required' => ['missing_value'],
                'additionalProperties' => true,
            ]);
            $this->fail('Expected output contract validation to fail.');
        } catch (ValidationException $exception) {
            $messages = $exception->errors()['output_schema'];
            $this->assertContains('Every required field must exist in schema properties.', $messages);
            $this->assertContains('Output schema additionalProperties must be false so downstream mappings remain deterministic.', $messages);
        }
    }

    public function test_empty_output_contract_is_explicitly_closed(): void
    {
        $this->assertSame([
            'type' => 'object',
            'properties' => [],
            'required' => [],
            'additionalProperties' => false,
        ], app(BlueprintDefinitionValidator::class)->decodeOutputSchema(null));
    }

    public function test_nullable_output_type_union_is_canonicalized(): void
    {
        $contract = app(BlueprintDefinitionValidator::class)->validateOutputSchema([
            'type' => 'object',
            'properties' => [
                'public_ip' => ['type' => ['string', 'null'], 'description' => 'Present only when public addressing is enabled.'],
            ],
            'required' => ['public_ip'],
            'additionalProperties' => false,
        ]);

        $this->assertSame('string', $contract['properties']['public_ip']['type']);
        $this->assertTrue($contract['properties']['public_ip']['nullable']);
        $this->assertSame('Present only when public addressing is enabled.', $contract['properties']['public_ip']['description']);
    }

    public function test_sensitive_output_names_are_rejected(): void
    {
        $this->expectException(ValidationException::class);

        app(BlueprintDefinitionValidator::class)->validateOutputSchema([
            'type' => 'object',
            'properties' => ['api_token' => ['type' => 'string']],
            'required' => [],
            'additionalProperties' => false,
        ]);
    }
}
