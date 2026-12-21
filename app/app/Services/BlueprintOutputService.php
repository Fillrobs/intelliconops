<?php

namespace App\Services;

use App\Models\WorkflowRun;
use Illuminate\Validation\ValidationException;

class BlueprintOutputService
{
    private const MAX_ENCODED_BYTES = 65536;

    public function collect(WorkflowRun $run, array $providerResult, array $schema): array
    {
        $properties = $schema['properties'] ?? [];
        if ($properties === []) {
            return $this->validate([], $schema);
        }

        $outputs = [];
        $this->mergeDeclared($outputs, $providerResult, $properties, 'provider result');

        foreach ($run->steps()->where('status', 'succeeded')->orderBy('sequence')->get() as $step) {
            $result = $step->outputs ?? [];
            if (! is_array($result)) {
                continue;
            }

            $this->mergeDeclared($outputs, $result, $properties, "step '{$step->step_key}'");
            $this->mergeDeclared(
                $outputs,
                is_array($result['declared_outputs'] ?? null) ? $result['declared_outputs'] : [],
                $properties,
                "step '{$step->step_key}' declared outputs",
            );

            if ($step->step_type !== 'ansible') {
                $this->mergeDeclared(
                    $outputs,
                    is_array($result['details'] ?? null) ? $result['details'] : [],
                    $properties,
                    "step '{$step->step_key}' details",
                );
            }
        }

        return $this->validate($outputs, $schema);
    }

    public function validate(array $outputs, array $schema): array
    {
        return $this->validatePayload($outputs, $schema, 'blueprint_outputs', 'Blueprint outputs', 'Output');
    }

    public function validateInputs(array $inputs, array $schema): array
    {
        return $this->validatePayload($inputs, $schema, 'blueprint_inputs', 'Blueprint inputs', 'Input');
    }

    private function validatePayload(array $outputs, array $schema, string $errorKey, string $subject, string $itemLabel): array
    {
        $encoded = json_encode($outputs, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        if (strlen($encoded) > self::MAX_ENCODED_BYTES) {
            $this->fail("{$subject} cannot exceed 64 KiB.", $errorKey);
        }

        $properties = $schema['properties'] ?? [];
        $unknown = array_diff(array_keys($outputs), array_keys($properties));
        if ($unknown !== []) {
            $this->fail("{$subject} contain undeclared fields: ".implode(', ', $unknown).'.', $errorKey);
        }

        $missing = array_diff($schema['required'] ?? [], array_keys($outputs));
        if ($missing !== []) {
            $this->fail("{$subject} are missing required fields: ".implode(', ', $missing).'.', $errorKey);
        }

        $errors = [];
        foreach ($outputs as $key => $value) {
            $this->validateValue($value, $properties[$key] ?? [], $key, $errors, 0, $itemLabel);
        }
        if ($errors !== []) {
            throw ValidationException::withMessages([$errorKey => $errors]);
        }

        return $outputs;
    }

    private function mergeDeclared(array &$outputs, array $candidate, array $properties, string $source): void
    {
        foreach (array_intersect_key($candidate, $properties) as $key => $value) {
            if (array_key_exists($key, $outputs) && $outputs[$key] !== $value) {
                $this->fail("Blueprint output '{$key}' was produced with conflicting values by {$source}.");
            }
            $outputs[$key] = $value;
        }
    }

    private function validateValue(mixed $value, array $definition, string $path, array &$errors, int $depth, string $itemLabel): void
    {
        if ($depth > 8) {
            $errors[] = "{$itemLabel} '{$path}' exceeds the maximum nesting depth.";

            return;
        }

        if ($value === null && ($definition['nullable'] ?? false) === true) {
            return;
        }

        $type = $definition['type'] ?? null;
        $matches = match ($type) {
            'string' => is_string($value),
            'integer' => is_int($value),
            'number' => is_int($value) || is_float($value),
            'boolean' => is_bool($value),
            'object' => is_array($value) && ($value === [] || ! array_is_list($value)),
            'array' => is_array($value) && array_is_list($value),
            default => false,
        };
        if (! $matches) {
            $errors[] = "{$itemLabel} '{$path}' must match its declared {$type} type.";

            return;
        }

        if (isset($definition['enum']) && is_array($definition['enum']) && ! in_array($value, $definition['enum'], true)) {
            $errors[] = "{$itemLabel} '{$path}' is not one of its allowed values.";
        }
        if (is_string($value)) {
            if (isset($definition['minLength']) && mb_strlen($value) < (int) $definition['minLength']) {
                $errors[] = "{$itemLabel} '{$path}' is shorter than minLength.";
            }
            if (isset($definition['maxLength']) && mb_strlen($value) > (int) $definition['maxLength']) {
                $errors[] = "{$itemLabel} '{$path}' is longer than maxLength.";
            }
            if (isset($definition['pattern']) && @preg_match('~'.str_replace('~', '\\~', (string) $definition['pattern']).'~u', $value) !== 1) {
                $errors[] = "{$itemLabel} '{$path}' does not match its declared pattern.";
            }
        }
        if ((is_int($value) || is_float($value)) && isset($definition['minimum']) && $value < $definition['minimum']) {
            $errors[] = "{$itemLabel} '{$path}' is less than its declared minimum.";
        }
        if ((is_int($value) || is_float($value)) && isset($definition['maximum']) && $value > $definition['maximum']) {
            $errors[] = "{$itemLabel} '{$path}' is greater than its declared maximum.";
        }
        if ($type === 'array' && is_array($definition['items'] ?? null)) {
            foreach ($value as $index => $item) {
                $this->validateValue($item, $definition['items'], $path.'.'.$index, $errors, $depth + 1, $itemLabel);
            }
        }
        if ($type === 'object') {
            $childProperties = is_array($definition['properties'] ?? null) ? $definition['properties'] : [];
            $childRequired = is_array($definition['required'] ?? null) ? $definition['required'] : [];
            foreach (array_diff($childRequired, array_keys($value)) as $missing) {
                $errors[] = "{$itemLabel} '{$path}.{$missing}' is required.";
            }
            if (($definition['additionalProperties'] ?? true) === false) {
                foreach (array_diff(array_keys($value), array_keys($childProperties)) as $unknown) {
                    $errors[] = "{$itemLabel} '{$path}.{$unknown}' is undeclared.";
                }
            }
            foreach (array_intersect_key($value, $childProperties) as $key => $child) {
                $this->validateValue($child, $childProperties[$key], $path.'.'.$key, $errors, $depth + 1, $itemLabel);
            }
        }
    }

    private function fail(string $message, string $errorKey = 'blueprint_outputs'): never
    {
        throw ValidationException::withMessages([$errorKey => $message]);
    }
}
