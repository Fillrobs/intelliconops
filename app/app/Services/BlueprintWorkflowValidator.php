<?php

namespace App\Services;

use Illuminate\Validation\ValidationException;

class BlueprintWorkflowValidator
{
    public const TYPES = ['opentofu', 'guest_ready', 'ansible', 'condition', 'health_check', 'notification', 'compensation'];

    public function __construct(private IacModuleCatalog $moduleCatalog) {}

    public function decode(string $json): array
    {
        $definition = json_decode($json, true);
        if (! is_array($definition)) {
            throw ValidationException::withMessages(['workflow_definition' => 'Workflow definition must be valid JSON.']);
        }

        return $this->validate($definition);
    }

    public function validate(array $definition): array
    {
        $errors = [];
        if (($definition['version'] ?? null) !== 1) {
            $errors[] = 'Workflow version must be 1.';
        }

        $steps = $definition['steps'] ?? null;
        if (! is_array($steps) || $steps === []) {
            $errors[] = 'Workflow must contain at least one step.';
            $steps = [];
        } elseif (count($steps) > 20) {
            $errors[] = 'Workflow cannot contain more than 20 steps.';
        }

        $keys = [];
        $opentofuSteps = 0;
        foreach ($steps as $index => $step) {
            $path = 'Step '.($index + 1);
            $previousKeys = $keys;
            if (! is_array($step)) {
                $errors[] = "{$path} must be an object.";

                continue;
            }

            $key = $step['key'] ?? '';
            if (! is_string($key) || preg_match('/^[a-z][a-z0-9_]{1,63}$/', $key) !== 1) {
                $errors[] = "{$path} key must use 2-64 lowercase letters, digits, or underscores.";
            } elseif (in_array($key, $keys, true)) {
                $errors[] = "{$path} key '{$key}' is duplicated.";
            }
            $keys[] = $key;

            if (! is_string($step['name'] ?? null) || trim($step['name']) === '' || mb_strlen($step['name']) > 128) {
                $errors[] = "{$path} requires a name of at most 128 characters.";
            }

            $type = $step['type'] ?? null;
            if (! in_array($type, self::TYPES, true)) {
                $errors[] = "{$path} has unsupported type '{$type}'.";

                continue;
            }
            if ($type === 'opentofu') {
                $opentofuSteps++;
                if ($index !== 0) {
                    $errors[] = "{$path} OpenTofu must be the first workflow step.";
                }
            }

            $timeout = $step['timeout_seconds'] ?? 600;
            if (! is_int($timeout) || $timeout < 10 || $timeout > 900) {
                $errors[] = "{$path} timeout_seconds must be between 10 and 900.";
            }
            $retries = $step['retries'] ?? 0;
            if (! is_int($retries) || $retries < 0 || $retries > 3) {
                $errors[] = "{$path} retries must be between 0 and 3.";
            }
            if (! in_array($step['on_failure'] ?? 'fail', ['fail', 'continue'], true)) {
                $errors[] = "{$path} on_failure must be fail or continue.";
            }
            $dependencies = $step['depends_on'] ?? [];
            if (! is_array($dependencies) || array_filter($dependencies, fn ($dependency) => ! is_string($dependency)) !== []) {
                $errors[] = "{$path} depends_on must be an array of earlier step keys.";
            } elseif (array_diff($dependencies, $previousKeys) !== []) {
                $errors[] = "{$path} depends_on may reference only earlier steps.";
            }
            foreach (['inputs', 'outputs'] as $contract) {
                if (isset($step[$contract]) && ! is_array($step[$contract])) {
                    $errors[] = "{$path} {$contract} contract must be an object.";
                }
            }

            $config = $step['config'] ?? [];
            if (! is_array($config)) {
                $errors[] = "{$path} config must be an object.";

                continue;
            }
            $this->validateConfig($path, $type, $config, $errors);
            if ($type === 'opentofu' && array_key_exists('input_notes', $step)) {
                $notes = $step['input_notes'];
                $module = is_string($config['module_key'] ?? null) && is_string($config['module_version'] ?? null)
                    ? $this->moduleCatalog->find($config['module_key'], $config['module_version'])
                    : null;
                $allowed = array_column($module['inputs'] ?? [], 'name');
                if (! is_array($notes) || ($notes !== [] && array_is_list($notes))) {
                    $errors[] = "{$path} OpenTofu input notes must be an object keyed by module input name.";
                } else {
                    foreach ($notes as $name => $note) {
                        if (! in_array($name, $allowed, true) || ! is_string($note) || mb_strlen($note) > 1000) {
                            $errors[] = "{$path} OpenTofu input notes must reference a declared module input and contain at most 1,000 characters.";
                        }
                    }
                }
            }
        }

        if ($opentofuSteps > 1) {
            $errors[] = 'Workflow may contain only one OpenTofu provisioning step.';
        }

        if ($errors !== []) {
            throw ValidationException::withMessages(['workflow_definition' => $errors]);
        }

        return [
            'version' => 1,
            'steps' => array_values($steps),
        ];
    }

    public function checksum(?array $definition): ?string
    {
        if ($definition === null) {
            return null;
        }

        return hash('sha256', json_encode(
            $this->canonicalize($definition),
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
        ));
    }

    private function canonicalize(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        if (array_is_list($value)) {
            return array_map(fn (mixed $item) => $this->canonicalize($item), $value);
        }

        ksort($value, SORT_STRING);

        return array_map(fn (mixed $item) => $this->canonicalize($item), $value);
    }

    private function validateConfig(string $path, string $type, array $config, array &$errors): void
    {
        if ($type === 'opentofu') {
            if (array_key_exists('module_source_checksum', $config) && ! IacModuleSourceService::validChecksum($config['module_source_checksum'])) {
                $errors[] = "{$path} OpenTofu module source checksum must be a SHA-256 digest.";
            }
            $module = null;
            if (! is_string($config['module_key'] ?? null)
                || ! is_string($config['module_version'] ?? null)
                || ! ($module = $this->moduleCatalog->find($config['module_key'], $config['module_version']))) {
                $errors[] = "{$path} OpenTofu module and version must select an indexed, approved Linux VM module.";
            }
            if (! is_array($config['inputs'] ?? null) || ($config['inputs'] ?? []) === []) {
                $errors[] = "{$path} OpenTofu inputs must be a non-empty object.";
            }
            if (isset($config['inputs']) && is_array($config['inputs'])) {
                if ($module) {
                    $allowedInputs = collect($module['inputs'])->pluck('name')->all();
                    $requiredInputs = collect($module['inputs'])->where('required', true)->pluck('name')->all();
                    $unexpectedInputs = array_diff(array_keys($config['inputs']), $allowedInputs);
                    $missingInputs = array_diff($requiredInputs, array_keys($config['inputs']));
                    if ($unexpectedInputs !== []) {
                        $errors[] = "{$path} OpenTofu inputs contain values not declared by the indexed module: ".implode(', ', $unexpectedInputs).'.';
                    }
                    if ($missingInputs !== []) {
                        $errors[] = "{$path} OpenTofu inputs are missing required indexed module values: ".implode(', ', $missingInputs).'.';
                    }
                    foreach (collect($module['inputs'])->whereNotNull('binding') as $input) {
                        $name = $input['name'];
                        if (array_key_exists($name, $config['inputs']) && $config['inputs'][$name] !== $input['binding']) {
                            $errors[] = "{$path} OpenTofu input '{$name}' must use the indexed platform binding {$input['binding']}.";
                        }
                    }
                }
                foreach ($config['inputs'] as $name => $value) {
                    if (! is_string($name) || preg_match('/^[a-z][a-z0-9_]{1,63}$/', $name) !== 1) {
                        $errors[] = "{$path} OpenTofu input names must use 2-64 lowercase letters, digits, or underscores.";
                    }
                    if (preg_match('/password|passwd|token|secret|private.?key|credential|access.?key/i', (string) $name) === 1) {
                        $errors[] = "{$path} OpenTofu input '{$name}' appears sensitive; Blueprint steps may use only controlled non-secret module inputs.";
                    }
                    if (! is_scalar($value) && $value !== null && ! is_array($value)) {
                        $errors[] = "{$path} OpenTofu input '{$name}' has an unsupported value.";
                    }
                }
            }
        }

        if ($type === 'ansible') {
            $playbook = $config['playbook'] ?? null;
            if (! is_string($playbook) || mb_strlen($playbook) < 20 || mb_strlen($playbook) > 50000) {
                $errors[] = "{$path} requires an Ansible playbook between 20 and 50,000 characters.";

                return;
            }
            foreach (['connection: local', 'delegate_to: localhost', 'BEGIN PRIVATE KEY', 'ansible_password:', 'ansible_ssh_pass:'] as $forbidden) {
                if (str_contains(strtolower($playbook), strtolower($forbidden))) {
                    $errors[] = "{$path} playbook contains forbidden content: {$forbidden}.";
                }
            }
            if (! str_contains($playbook, 'hosts:')) {
                $errors[] = "{$path} playbook must declare hosts.";
            }
            if (isset($config['variables']) && ! is_array($config['variables'])) {
                $errors[] = "{$path} variables must be an object.";
            }
            foreach ($config['variables'] ?? [] as $name => $value) {
                if (preg_match('/password|passwd|token|secret|private.?key/i', (string) $name) === 1) {
                    $errors[] = "{$path} variable '{$name}' appears sensitive; use secret_references instead of a stored value.";
                }
                if (! is_scalar($value) && $value !== null) {
                    $errors[] = "{$path} variable '{$name}' must be scalar.";
                }
            }
            if (isset($config['secret_references']) && ! is_array($config['secret_references'])) {
                $errors[] = "{$path} secret_references must be an object.";
            }
            foreach (is_array($config['secret_references'] ?? null) ? $config['secret_references'] : [] as $name => $reference) {
                if (! is_string($name) || ! is_string($reference) || preg_match('/^(?:vault:\/\/[A-Z][A-Z0-9_]{1,127}|env:\/\/WORKFLOW_SECRET_[A-Z0-9_]+)$/', $reference) !== 1) {
                    $errors[] = "{$path} secret references must use vault://SECRET_NAME or the legacy env://WORKFLOW_SECRET_NAME format.";
                }
            }
            if (isset($config['artifact_requests']) && (! is_array($config['artifact_requests']) || count($config['artifact_requests']) > 5)) {
                $errors[] = "{$path} artifact_requests must be an array of at most five controlled items.";
            }
            foreach (is_array($config['artifact_requests'] ?? null) ? $config['artifact_requests'] : [] as $request) {
                if (! is_array($request) || ($request['kind'] ?? null) !== 'vm_facts') {
                    $errors[] = "{$path} contains an unsupported artifact request.";

                    continue;
                }
                if (! is_string($request['display_name'] ?? null)
                    || preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_-]{0,119}\.json$/', $request['display_name']) !== 1) {
                    $errors[] = "{$path} VM facts artifact filenames must be safe JSON basenames.";
                }
            }
        }

        if ($type === 'health_check') {
            $pathValue = $config['path'] ?? '/';
            $isInputReference = is_string($pathValue)
                && preg_match('/^\{\{\s*inputs\.[a-z][a-z0-9_]{0,63}\s*\}\}$/', $pathValue) === 1;
            if (! is_string($pathValue)
                || (! $isInputReference && (! str_starts_with($pathValue, '/') || str_contains($pathValue, '://') || mb_strlen($pathValue) > 512))) {
                $errors[] = "{$path} health-check path must be a relative HTTP path beginning with /.";
            }
            $status = $config['expected_status'] ?? 200;
            if (! is_int($status) || $status < 100 || $status > 599) {
                $errors[] = "{$path} expected_status must be a valid HTTP status code.";
            }
        }

        if ($type === 'condition') {
            if (! in_array($config['field'] ?? null, ['vm.provider', 'vm.network.public_ip', 'vm.region'], true)) {
                $errors[] = "{$path} condition field is not in the supported workflow context allowlist.";
            }
            if (! array_key_exists('equals', $config) || ! is_scalar($config['equals'])) {
                $errors[] = "{$path} condition requires a scalar equals value.";
            }
            if (isset($config['skip_steps_when_false']) && (! is_array($config['skip_steps_when_false']) || array_filter($config['skip_steps_when_false'], fn ($key) => ! is_string($key)) !== [])) {
                $errors[] = "{$path} skip_steps_when_false must be an array of step keys.";
            }
        }

        if ($type === 'notification' && (! is_string($config['message'] ?? null) || trim($config['message']) === '')) {
            $errors[] = "{$path} notification requires a message.";
        }

        if ($type === 'compensation' && ! in_array($config['action'] ?? null, ['delete_vm'], true)) {
            $errors[] = "{$path} compensation action must be delete_vm.";
        }
    }
}
