<?php

namespace App\Services;

use Illuminate\Validation\ValidationException;

class BlueprintDefinitionValidator
{
    private const PROPERTY_TYPES = ['string', 'integer', 'number', 'boolean', 'object', 'array'];

    public function decodeSchema(string $json): array
    {
        return $this->validateSchema($this->decode($json, 'schema'));
    }

    public function decodeOutputSchema(?string $json): array
    {
        if (blank($json)) {
            return $this->emptyOutputSchema();
        }

        return $this->validateOutputSchema($this->decode($json, 'output_schema'));
    }

    public function decodeDefaults(?string $json, array $schema): array
    {
        if (blank($json)) {
            return [];
        }

        return $this->validateDefaults($this->decode($json, 'defaults'), $schema);
    }

    public function validateSchema(array $schema): array
    {
        return $this->validateObjectSchema($schema, 'schema', false);
    }

    public function validateOutputSchema(array $schema): array
    {
        return $this->validateObjectSchema($schema, 'output_schema', true);
    }

    public function emptyOutputSchema(): array
    {
        return ['type' => 'object', 'properties' => [], 'required' => [], 'additionalProperties' => false];
    }

    private function validateObjectSchema(array $schema, string $field, bool $closed): array
    {
        $errors = [];
        if (($schema['type'] ?? null) !== 'object') {
            $errors[] = 'Schema type must be object.';
        }
        $properties = $schema['properties'] ?? null;
        if (! is_array($properties)) {
            $errors[] = 'Schema properties must be an object.';
            $properties = [];
        } elseif (count($properties) > 50) {
            $errors[] = 'Schema cannot contain more than 50 properties.';
        }
        foreach ($properties as $key => $property) {
            if (! is_string($key) || preg_match('/^[a-z][a-z0-9_]{0,63}$/', $key) !== 1) {
                $errors[] = "Property '{$key}' has an invalid machine name.";
            }
            if (is_array($property) && $closed) {
                $property = $this->normaliseNullableOutputProperty($property);
                $properties[$key] = $property;
            }
            if (! is_array($property) || ! in_array($property['type'] ?? null, self::PROPERTY_TYPES, true)) {
                $errors[] = "Property '{$key}' must declare one supported JSON Schema type.";
            }
            if (is_array($property) && array_key_exists('nullable', $property) && ! is_bool($property['nullable'])) {
                $errors[] = "Property '{$key}' nullable flag must be boolean.";
            }
            if ($closed && preg_match('/password|passwd|token|secret|private.?key|credential|access.?key/i', (string) $key) === 1) {
                $errors[] = "Output property '{$key}' appears sensitive and cannot be exposed to downstream Workflow steps.";
            }
        }
        $required = $schema['required'] ?? [];
        if (! is_array($required) || array_filter($required, fn ($key) => ! is_string($key)) !== []) {
            $errors[] = 'Schema required must be an array of property names.';
        } elseif (array_diff($required, array_keys($properties)) !== []) {
            $errors[] = 'Every required field must exist in schema properties.';
        }
        if ($closed && (($schema['additionalProperties'] ?? false) !== false)) {
            $errors[] = 'Output schema additionalProperties must be false so downstream mappings remain deterministic.';
        }
        if ($errors !== []) {
            throw ValidationException::withMessages([$field => $errors]);
        }

        return [
            'type' => 'object',
            'properties' => $properties,
            'required' => array_values($required),
            ...($closed ? ['additionalProperties' => false] : []),
        ];
    }

    public function validateDefaults(array $defaults, array $schema): array
    {
        $unknown = array_diff(array_keys($defaults), array_keys($schema['properties'] ?? []));
        if ($unknown !== []) {
            throw ValidationException::withMessages(['defaults' => 'Defaults contain unknown fields: '.implode(', ', $unknown).'.']);
        }

        $errors = [];
        foreach ($defaults as $key => $value) {
            $type = $schema['properties'][$key]['type'];
            $matches = match ($type) {
                'string' => is_string($value),
                'integer' => is_int($value),
                'number' => is_int($value) || is_float($value),
                'boolean' => is_bool($value),
                'object' => is_array($value),
                'array' => is_array($value),
                default => false,
            };
            if (! $matches) {
                $errors[] = "Default '{$key}' must match its {$type} schema type.";
            }
        }
        if ($errors !== []) {
            throw ValidationException::withMessages(['defaults' => $errors]);
        }

        return $defaults;
    }

    /**
     * Canonicalise the JSON Schema union commonly emitted for optional cloud
     * outputs. Internally, output consumers use one deterministic base type
     * plus an explicit nullable flag.
     *
     * @param  array<string, mixed>  $property
     * @return array<string, mixed>
     */
    private function normaliseNullableOutputProperty(array $property): array
    {
        $declaredTypes = $property['type'] ?? null;
        if (! is_array($declaredTypes) || ! array_is_list($declaredTypes)) {
            return $property;
        }

        $declaredTypes = array_values(array_unique($declaredTypes));
        $nonNullTypes = array_values(array_filter($declaredTypes, fn (mixed $type): bool => $type !== 'null'));
        if (count($declaredTypes) !== 2
            || count($nonNullTypes) !== 1
            || ! in_array($nonNullTypes[0], self::PROPERTY_TYPES, true)) {
            return $property;
        }

        $property['type'] = $nonNullTypes[0];
        $property['nullable'] = true;

        return $property;
    }

    private function decode(string $json, string $field): array
    {
        $value = json_decode($json, true);
        if (! is_array($value) || array_is_list($value)) {
            throw ValidationException::withMessages([$field => ucfirst(str_replace('_', ' ', $field)).' must be a valid JSON object.']);
        }

        return $value;
    }
}
