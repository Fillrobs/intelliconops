<?php

namespace App\Services;

use App\Models\Blueprint;
use App\Models\BlueprintVersion;
use Illuminate\Validation\ValidationException;

class BlueprintSourceService
{
    public function __construct(
        private readonly BlueprintDefinitionValidator $definitionValidator,
        private readonly BlueprintWorkflowValidator $workflowValidator,
    ) {}

    public function fromBlueprint(Blueprint $blueprint): array
    {
        return $this->source([
            'name' => $blueprint->name,
            'label' => $blueprint->label,
            'category' => $blueprint->category,
            'description' => $blueprint->description,
            'icon' => $blueprint->icon,
            'provider' => $blueprint->provider,
            'version' => $blueprint->version,
            'requires_approval' => $blueprint->requires_approval,
            'schema' => $blueprint->schema,
            'output_schema' => $blueprint->output_schema,
            'defaults' => $blueprint->defaults,
            'ui_hints' => $blueprint->ui_hints,
            'day2_actions' => $blueprint->day2_actions,
            'workflow_definition' => $blueprint->workflow_definition,
            'maintenance_actions' => $blueprint->maintenance_actions,
        ]);
    }

    public function fromVersion(BlueprintVersion $version): array
    {
        if ($version->source_bundle !== null) {
            return $version->source_bundle;
        }

        $blueprint = $version->blueprint;

        return $this->source([
            'name' => $blueprint->name,
            'label' => $blueprint->label,
            'category' => $blueprint->category,
            'description' => $blueprint->description,
            'icon' => $blueprint->icon,
            'provider' => $blueprint->provider,
            'version' => $version->version,
            'requires_approval' => $blueprint->requires_approval,
            'schema' => $version->schema,
            'output_schema' => $version->output_schema,
            'defaults' => $version->defaults,
            'ui_hints' => $version->ui_hints,
            'day2_actions' => $version->day2_actions,
            'workflow_definition' => $version->workflow_definition,
            'maintenance_actions' => $version->maintenance_actions,
        ]);
    }

    public function validateEditable(array $input): array
    {
        $schema = $this->decodeObject($input['schema'] ?? '', 'schema');
        $schema = $this->definitionValidator->validateSchema($schema);
        $outputSchema = $this->definitionValidator->decodeOutputSchema($input['output_schema'] ?? null);
        $defaults = $this->decodeObject($input['defaults'] ?? '{}', 'defaults');
        $defaults = $this->definitionValidator->validateDefaults($defaults, $schema);
        $uiHints = $this->decodeObject($input['ui_hints'] ?? '{}', 'ui_hints');
        $workflow = blank($input['workflow_definition'] ?? null)
            ? null
            : $this->workflowValidator->decode($input['workflow_definition']);
        $maintenance = $this->validateMaintenanceActions(
            $this->decodeList($input['maintenance_actions'] ?? '[]', 'maintenance_actions')
        );

        return compact('schema', 'outputSchema', 'defaults', 'uiHints', 'workflow', 'maintenance');
    }

    /** Validate a canonical, portable Blueprint source document. */
    public function validateSource(array $source): array
    {
        $this->assertKeys($source, ['apiVersion', 'kind', 'metadata', 'spec'], 'Blueprint source');
        if (($source['apiVersion'] ?? null) !== 'intelliconops.io/v1' || ($source['kind'] ?? null) !== 'Blueprint') {
            throw ValidationException::withMessages(['source' => 'Blueprint source must use intelliconops.io/v1 and kind Blueprint.']);
        }

        $metadata = $source['metadata'] ?? null;
        $spec = $source['spec'] ?? null;
        if (! is_array($metadata) || array_is_list($metadata) || ! is_array($spec) || array_is_list($spec)) {
            throw ValidationException::withMessages(['source' => 'Blueprint metadata and spec must be JSON objects.']);
        }
        $this->assertKeys($metadata, ['name', 'label', 'category', 'description', 'icon', 'version'], 'Blueprint metadata');
        $this->assertKeys($spec, [
            'provider', 'requires_approval', 'schema', 'output_schema', 'defaults', 'ui_hints',
            'day2_actions', 'workflow_definition', 'maintenance_actions',
        ], 'Blueprint spec');

        $rules = [
            preg_match('/^[a-z][a-z0-9-]{2,63}$/', (string) ($metadata['name'] ?? '')) === 1,
            is_string($metadata['label'] ?? null) && trim($metadata['label']) !== '' && mb_strlen($metadata['label']) <= 128,
            is_string($metadata['category'] ?? null) && trim($metadata['category']) !== '' && mb_strlen($metadata['category']) <= 64,
            ($metadata['description'] ?? null) === null || (is_string($metadata['description']) && mb_strlen($metadata['description']) <= 2000),
            ($metadata['icon'] ?? null) === null || (is_string($metadata['icon']) && mb_strlen($metadata['icon']) <= 50),
            preg_match('/^[0-9]+\.[0-9]+\.[0-9]+$/', (string) ($metadata['version'] ?? '')) === 1,
        ];
        if (in_array(false, $rules, true)) {
            throw ValidationException::withMessages(['source' => 'Blueprint metadata does not satisfy the controlled name, version, or length rules.']);
        }

        $providers = array_keys((array) data_get(json_decode((string) file_get_contents(config_path('cloud-providers.json')), true), 'providers', []));
        if (! in_array($spec['provider'] ?? null, $providers, true) || ! is_bool($spec['requires_approval'] ?? null)) {
            throw ValidationException::withMessages(['source' => 'Blueprint provider or approval policy is invalid.']);
        }
        foreach (['schema', 'output_schema', 'defaults', 'ui_hints'] as $field) {
            if (! is_array($spec[$field] ?? null)
                || (array_is_list($spec[$field]) && $spec[$field] !== [])) {
                throw ValidationException::withMessages(['source' => "Blueprint {$field} must be a JSON object."]);
            }
        }

        $schema = $this->definitionValidator->validateSchema($spec['schema']);
        $this->definitionValidator->validateOutputSchema($spec['output_schema']);
        $this->definitionValidator->validateDefaults($spec['defaults'], $schema);

        $allowedActions = ['start', 'stop', 'restart', 'delete', 'sync', 'console'];
        if (! is_array($spec['day2_actions'] ?? null)
            || ! array_is_list($spec['day2_actions'])
            || array_diff($spec['day2_actions'], $allowedActions) !== []) {
            throw ValidationException::withMessages(['source' => 'Blueprint Day-2 actions contain an unsupported value.']);
        }
        if (($spec['workflow_definition'] ?? null) !== null) {
            if (! is_array($spec['workflow_definition']) || array_is_list($spec['workflow_definition'])) {
                throw ValidationException::withMessages(['source' => 'Blueprint workflow_definition must be an object or null.']);
            }
            $this->workflowValidator->validate($spec['workflow_definition']);
        }
        if (! is_array($spec['maintenance_actions'] ?? null) || ! array_is_list($spec['maintenance_actions'])) {
            throw ValidationException::withMessages(['source' => 'Blueprint maintenance_actions must be an array.']);
        }
        $this->validateMaintenanceActions($spec['maintenance_actions']);

        return $source;
    }

    public function validateMaintenanceActions(array $actions): array
    {
        $seen = [];
        foreach ($actions as $index => &$action) {
            if (! is_array($action)) {
                throw ValidationException::withMessages(['maintenance_actions' => 'Every maintenance action must be an object.']);
            }
            $key = $action['key'] ?? '';
            if (! is_string($key) || preg_match('/^[a-z][a-z0-9_]{1,63}$/', $key) !== 1 || in_array($key, $seen, true)) {
                throw ValidationException::withMessages(['maintenance_actions' => 'Maintenance action '.($index + 1).' has an invalid or duplicate key.']);
            }
            if (! is_string($action['label'] ?? null) || blank($action['label']) || mb_strlen($action['label']) > 128) {
                throw ValidationException::withMessages(['maintenance_actions' => "Maintenance action '{$key}' requires a label of at most 128 characters."]);
            }
            $workflow = $this->workflowValidator->validate($action['workflow_definition'] ?? []);
            $action['workflow_definition'] = $workflow;
            $action['workflow_checksum'] = $this->workflowValidator->checksum($workflow);
            $seen[] = $key;
        }
        unset($action);

        return array_values($actions);
    }

    public function checksum(array $source): string
    {
        return hash('sha256', json_encode($this->normalize($source), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    public function pretty(array $value): string
    {
        return json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    public function prettyObject(?array $value): string
    {
        if (empty($value)) {
            return '{}';
        }

        return $this->pretty($value);
    }

    public function changes(array $base, array $draft): array
    {
        $changes = [];
        foreach (array_unique([...array_keys($base), ...array_keys($draft)]) as $section) {
            if (($base[$section] ?? null) !== ($draft[$section] ?? null)) {
                $changes[] = [
                    'section' => $section,
                    'before_checksum' => isset($base[$section]) ? $this->checksum(['value' => $base[$section]]) : null,
                    'after_checksum' => isset($draft[$section]) ? $this->checksum(['value' => $draft[$section]]) : null,
                ];
            }
        }

        return $changes;
    }

    private function source(array $values): array
    {
        return [
            'apiVersion' => 'intelliconops.io/v1',
            'kind' => 'Blueprint',
            'metadata' => array_intersect_key($values, array_flip(['name', 'label', 'category', 'description', 'icon', 'version'])),
            'spec' => [
                'provider' => $values['provider'],
                'requires_approval' => (bool) $values['requires_approval'],
                'schema' => $values['schema'] ?? [],
                'output_schema' => $values['output_schema'] ?? $this->definitionValidator->emptyOutputSchema(),
                'defaults' => $values['defaults'] ?? [],
                'ui_hints' => $values['ui_hints'] ?? [],
                'day2_actions' => $values['day2_actions'] ?? [],
                'workflow_definition' => $values['workflow_definition'],
                'maintenance_actions' => $values['maintenance_actions'] ?? [],
            ],
        ];
    }

    private function decodeObject(string $json, string $field): array
    {
        $value = json_decode($json, true);
        if (! is_array($value) || (array_is_list($value) && trim($json) !== '{}')) {
            throw ValidationException::withMessages([$field => ucfirst(str_replace('_', ' ', $field)).' must be a JSON object.']);
        }

        return $value;
    }

    private function decodeList(string $json, string $field): array
    {
        $value = json_decode($json, true);
        if (! is_array($value) || ! array_is_list($value)) {
            throw ValidationException::withMessages([$field => ucfirst(str_replace('_', ' ', $field)).' must be a JSON array.']);
        }

        return $value;
    }

    private function normalize(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        if (array_is_list($value)) {
            return array_map(fn ($item) => $this->normalize($item), $value);
        }
        ksort($value);

        return array_map(fn ($item) => $this->normalize($item), $value);
    }

    /** @param array<int, string> $allowed */
    private function assertKeys(array $value, array $allowed, string $label): void
    {
        $unexpected = array_diff(array_keys($value), $allowed);
        $missing = array_diff($allowed, array_keys($value));
        if ($unexpected !== [] || $missing !== []) {
            throw ValidationException::withMessages([
                'source' => "{$label} has missing or unexpected properties.",
            ]);
        }
    }
}
