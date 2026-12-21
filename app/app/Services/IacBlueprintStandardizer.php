<?php

namespace App\Services;

use Illuminate\Validation\ValidationException;

class IacBlueprintStandardizer
{
    public function __construct(private IacModuleCatalog $moduleCatalog) {}

    /**
     * Apply catalogue-owned defaults and bindings to an AI-authored draft.
     *
     * RAG explains the organisation's intent to the model. This service is the
     * deterministic boundary that makes the important parts of that intent true.
     *
     * @return array{draft: array, standards: array<int, array<string, string>>}
     */
    public function apply(array $draft, string $provider, string $osFamily): array
    {
        $standards = [];
        $steps = is_array(data_get($draft, 'workflow_definition.steps'))
            ? data_get($draft, 'workflow_definition.steps')
            : [];

        foreach ($steps as $index => $step) {
            if (($step['type'] ?? null) !== 'opentofu') {
                continue;
            }

            $moduleKey = (string) data_get($step, 'config.module_key', '');
            $moduleVersion = (string) data_get($step, 'config.module_version', '');
            $module = $this->moduleCatalog->find($moduleKey, $moduleVersion);
            if ($module === null && ($moduleKey === '' || str_starts_with($moduleKey, $provider.'/'))) {
                $providerModules = $this->moduleCatalog->retrieve($provider, $osFamily);
                $module = $moduleKey === ''
                    ? ($providerModules->count() === 1 ? $providerModules->first() : null)
                    : $providerModules->firstWhere('module_key', $moduleKey);
                if ($module !== null) {
                    $steps[$index]['config']['module_key'] = $module['module_key'];
                    $steps[$index]['config']['module_version'] = $module['module_version'];
                }
            }
            if ($module === null || $module['provider'] !== $provider || $module['os_family'] !== $osFamily) {
                continue;
            }

            $steps[$index]['config']['inputs'] = $this->normaliseInputs(
                is_array(data_get($step, 'config.inputs')) ? data_get($step, 'config.inputs') : [],
                $module,
            );

            $policy = $module['standards'] ?? null;
            if (! is_array($policy)) {
                continue;
            }

            $draft = $this->applySchemaPolicy($draft, $policy);
            $draft['requires_approval'] = true;

            foreach ($policy['input_bindings'] ?? [] as $name => $value) {
                $steps[$index]['config']['inputs'][$name] = $value;
            }
            $existingTags = $steps[$index]['config']['inputs']['tags'] ?? [];
            $steps[$index]['config']['inputs']['tags'] = array_merge(
                is_array($existingTags) ? $existingTags : [],
                $policy['managed_tags'] ?? [],
            );

            $standards = $this->summary($module, $policy);
        }

        if (is_array($draft['workflow_definition'] ?? null)) {
            $draft['workflow_definition']['steps'] = array_values($steps);
        }

        return ['draft' => $draft, 'standards' => $standards];
    }

    /**
     * Reject a manually edited draft that no longer meets its catalogue policy.
     */
    public function validate(array $draft, string $provider, string $osFamily = 'linux'): void
    {
        $errors = [];
        foreach (data_get($draft, 'workflow_definition.steps', []) as $index => $step) {
            if (($step['type'] ?? null) !== 'opentofu') {
                continue;
            }
            $module = $this->moduleCatalog->find(
                (string) data_get($step, 'config.module_key', ''),
                (string) data_get($step, 'config.module_version', ''),
            );
            $policy = $module['standards'] ?? null;
            if (! is_array($policy) || $module['provider'] !== $provider || $module['os_family'] !== $osFamily) {
                continue;
            }

            $path = 'Step '.($index + 1);
            if (($draft['requires_approval'] ?? false) !== true) {
                $errors[] = "{$path} uses a golden-path module and must require approval.";
            }
            foreach ($policy['defaults'] ?? [] as $name => $expected) {
                if (data_get($draft, 'defaults.'.$name) !== $expected) {
                    $errors[] = "{$path} must use the catalogue default for '{$name}'.";
                }
            }
            $required = data_get($draft, 'schema.required', []);
            foreach ($policy['required_metadata'] ?? [] as $name) {
                if (! in_array($name, is_array($required) ? $required : [], true)) {
                    $errors[] = "{$path} request schema must require '{$name}' metadata.";
                }
            }
            if (data_get($draft, 'schema.properties.name.pattern') !== ($policy['naming_pattern'] ?? null)) {
                $errors[] = "{$path} request schema must enforce the catalogue naming convention.";
            }
            foreach ($policy['input_bindings'] ?? [] as $name => $expected) {
                if (data_get($step, 'config.inputs.'.$name) !== $expected) {
                    $errors[] = "{$path} OpenTofu input '{$name}' must use its catalogue binding.";
                }
            }
            foreach ($policy['managed_tags'] ?? [] as $name => $expected) {
                if (data_get($step, 'config.inputs.tags.'.$name) !== $expected) {
                    $errors[] = "{$path} OpenTofu tags must include the governed '{$name}' value.";
                }
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages(['workflow_definition' => $errors]);
        }
    }

    private function normaliseInputs(array $existing, array $module): array
    {
        $definitions = collect($module['inputs'])->keyBy('name');
        $inputs = collect($existing)
            ->filter(fn (mixed $value, mixed $name): bool => is_string($name) && $definitions->has($name))
            ->all();

        foreach ($definitions->where('required', true) as $definition) {
            $name = $definition['name'];
            $inputs[$name] = $definition['binding']
                ?? $inputs[$name]
                ?? ('{{ inputs.'.$this->requestInputReference($name).' }}');
        }

        return $inputs;
    }

    private function applySchemaPolicy(array $draft, array $policy): array
    {
        $schema = is_array($draft['schema'] ?? null) ? $draft['schema'] : [];
        $schema['type'] = 'object';
        $properties = is_array($schema['properties'] ?? null) ? $schema['properties'] : [];

        foreach ($policy['schema_properties'] ?? [] as $name => $definition) {
            $properties[$name] = array_merge(is_array($properties[$name] ?? null) ? $properties[$name] : [], $definition);
        }
        if (isset($properties['name'], $policy['naming_pattern'])) {
            $properties['name']['pattern'] = $policy['naming_pattern'];
        }

        $schema['properties'] = $properties;
        $schema['required'] = array_values(array_unique(array_merge(
            is_array($schema['required'] ?? null) ? $schema['required'] : [],
            $policy['required_metadata'] ?? [],
        )));
        $draft['schema'] = $schema;
        $draft['defaults'] = array_merge(
            is_array($draft['defaults'] ?? null) ? $draft['defaults'] : [],
            $policy['defaults'] ?? [],
        );

        return $draft;
    }

    private function summary(array $module, array $policy): array
    {
        return [
            ['key' => 'approved_module', 'standard' => 'Approved module', 'result' => $module['module_key'].'@'.$module['module_version'], 'enforcement' => 'Module catalogue'],
            ['key' => 'approved_image', 'standard' => 'Approved image', 'result' => (string) data_get($policy, 'defaults.image'), 'enforcement' => 'Catalogue binding'],
            ['key' => 'private_by_default', 'standard' => 'Public exposure', 'result' => 'Disabled by default', 'enforcement' => 'Draft policy'],
            ['key' => 'mandatory_tags', 'standard' => 'Mandatory tags', 'result' => count($policy['managed_tags'] ?? []).' applied', 'enforcement' => 'Draft policy'],
            ['key' => 'naming', 'standard' => 'Naming convention', 'result' => '<environment>-<service>-<instance>', 'enforcement' => 'Request schema'],
            ['key' => 'approval', 'standard' => 'Apply approval', 'result' => 'Required', 'enforcement' => 'Workflow control'],
        ];
    }

    private function requestInputReference(string $moduleInput): string
    {
        return match ($moduleInput) {
            'instance_type', 'machine_type', 'size' => 'size',
            'subnetwork', 'subnet_id' => 'network.subnet_id',
            default => $moduleInput,
        };
    }
}
