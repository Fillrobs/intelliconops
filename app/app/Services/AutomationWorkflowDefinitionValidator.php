<?php

namespace App\Services;

use App\Models\AutomationWorkflowVersion;
use App\Models\BlueprintVersion;
use Illuminate\Validation\ValidationException;

class AutomationWorkflowDefinitionValidator
{
    private const ERROR_KEY = 'automation_workflow_definition';

    private const EXPRESSION_PATTERN = '/^\{\{\s*(workflow\.inputs\.([a-z][a-z0-9_]{0,63})|steps\.([a-z][a-z0-9_]{1,63})\.outputs\.([a-z][a-z0-9_]{0,63}))\s*\}\}$/';

    private const AGGREGATE_PATTERN = '/^\{\{\s*steps\.([a-z][a-z0-9_]{1,63})\.outputs\[\*\]\.([a-z][a-z0-9_]{0,63})\s*\}\}$/';

    public function __construct(private readonly BlueprintDefinitionValidator $schemas) {}

    /** @return array{definition: array, checksum: string} */
    public function validateVersion(AutomationWorkflowVersion $version): array
    {
        $version->loadMissing('steps');

        return $this->validate(
            $version->input_schema ?? [],
            $version->steps->map(fn ($step) => [
                'step_key' => $step->step_key,
                'name' => $step->name,
                'sequence' => $step->sequence,
                'blueprint_version_id' => $step->blueprint_version_id,
                'input_mapping' => $step->input_mapping ?? [],
                'condition' => $step->condition,
                'retry_policy' => $step->retry_policy,
                'timeout_seconds' => $step->timeout_seconds,
                'approval_required' => $step->approval_required,
                'execution_target' => $step->execution_target,
                'target_role' => $step->target_role,
                'fan_out' => $step->fan_out,
                'aggregate_inputs' => $step->aggregate_inputs,
                'join_on' => $step->join_on,
            ])->all(),
        );
    }

    /** @return array{definition: array, checksum: string} */
    public function validate(array $inputSchema, array $steps): array
    {
        $errors = [];
        $canonicalSchema = $this->validateWorkflowInputSchema($inputSchema, $errors);
        if ($steps === []) {
            $errors[] = 'Workflow must contain at least one Blueprint step.';
        } elseif (count($steps) > 50) {
            $errors[] = 'Workflow cannot contain more than 50 Blueprint steps.';
        }

        $keys = [];
        $sequences = [];
        $blueprintVersionIds = [];
        foreach ($steps as $index => $step) {
            if (! is_array($step)) {
                $errors[] = 'Step '.($index + 1).' must be an object.';

                continue;
            }
            $key = $step['step_key'] ?? '';
            if (! is_string($key) || preg_match('/^[a-z][a-z0-9_]{1,63}$/', $key) !== 1) {
                $errors[] = 'Step '.($index + 1).' key must use 2-64 lowercase letters, digits, or underscores.';
            } elseif (in_array($key, $keys, true)) {
                $errors[] = "Step key '{$key}' is duplicated.";
            }
            $keys[] = $key;

            $sequence = $step['sequence'] ?? null;
            if (! is_int($sequence) || $sequence < 0) {
                $errors[] = "Step '{$key}' sequence must be a non-negative integer.";
            } elseif (in_array($sequence, $sequences, true)) {
                $errors[] = "Step sequence {$sequence} is duplicated.";
            }
            $sequences[] = $sequence;

            $blueprintVersionId = $step['blueprint_version_id'] ?? null;
            if (! is_int($blueprintVersionId) || $blueprintVersionId < 1) {
                $errors[] = "Step '{$key}' must reference a Blueprint version ID.";
            } else {
                $blueprintVersionIds[] = $blueprintVersionId;
            }
        }
        $validSequences = array_values(array_filter($sequences, 'is_int'));
        sort($validSequences);
        if ($validSequences !== range(0, max(count($steps) - 1, 0))) {
            $errors[] = 'Workflow step sequences must be contiguous and start at zero.';
        }

        $blueprintVersions = BlueprintVersion::query()
            ->with('blueprint')
            ->whereIn('id', array_unique($blueprintVersionIds))
            ->get()
            ->keyBy('id');
        $orderedSteps = collect($steps)->filter(fn (mixed $step) => is_array($step))->sortBy('sequence')->values();
        $canonicalSteps = [];
        $earlierSteps = [];
        $conditionalSteps = [];
        $fanOutSteps = [];
        $providers = [];
        foreach ($orderedSteps as $index => $step) {
            $key = is_string($step['step_key'] ?? null) ? $step['step_key'] : 'step_'.($index + 1);
            $name = $step['name'] ?? null;
            if (! is_string($name) || trim($name) === '' || mb_strlen($name) > 128) {
                $errors[] = "Step '{$key}' requires a name of at most 128 characters.";
                $name = $key;
            }
            $executionTarget = $step['execution_target'] ?? 'selected_vm';
            $targetRole = $this->validateTargetRole($step['target_role'] ?? null, $key, $errors);
            if ($targetRole !== null) {
                if ($executionTarget !== 'selected_vm' && $executionTarget !== $targetRole) {
                    $errors[] = "Step '{$key}' execution_target must be '{$targetRole}' when it binds to target_role '{$targetRole}'.";
                }
            } elseif ($executionTarget !== 'selected_vm') {
                $errors[] = "Step '{$key}' must use the selected_vm execution target unless it binds a target_role.";
            }
            $fanOut = $this->validateFanOut($step['fan_out'] ?? false, $key, $errors);
            if ($fanOut && $targetRole === null) {
                $errors[] = "Step '{$key}' fan_out requires a target_role.";
            }
            $approvalRequired = $step['approval_required'] ?? false;
            if (! is_bool($approvalRequired)) {
                $errors[] = "Step '{$key}' approval_required must be boolean.";
                $approvalRequired = false;
            }
            $mapping = $step['input_mapping'] ?? [];
            if (! is_array($mapping) || array_is_list($mapping) && $mapping !== []) {
                $errors[] = "Step '{$key}' input_mapping must be an object.";
                $mapping = [];
            }

            $blueprintVersion = $blueprintVersions->get($step['blueprint_version_id'] ?? null);
            if (! $blueprintVersion) {
                $errors[] = "Step '{$key}' references an unavailable Blueprint version.";

                continue;
            }
            if ($blueprintVersion->status !== 'published' || ! $blueprintVersion->published_at) {
                $errors[] = "Step '{$key}' must reference a published Blueprint version.";
            }
            if (! $blueprintVersion->blueprint || $blueprintVersion->blueprint->status === 'retired') {
                $errors[] = "Step '{$key}' references a retired or unavailable Blueprint.";
            } else {
                $providers[] = $blueprintVersion->blueprint->provider;
            }
            if (collect($blueprintVersion->workflow_definition['steps'] ?? [])
                ->contains(fn (array $definition) => ($definition['type'] ?? null) === 'opentofu')) {
                $errors[] = "Step '{$key}' cannot use an OpenTofu provisioning Blueprint against an existing VM.";
            }

            $targetSchema = $this->validatedBlueprintSchema($blueprintVersion->schema ?? [], $key, 'input', $errors);
            $outputSchema = $this->validatedBlueprintSchema($blueprintVersion->output_schema ?? [], $key, 'output', $errors);
            $condition = $this->validateCondition(
                $step['condition'] ?? null,
                $canonicalSchema,
                $earlierSteps,
                $conditionalSteps,
                $fanOutSteps,
                $keys,
                $key,
                $errors,
            );
            $retryPolicy = $this->validateRetryPolicy($step['retry_policy'] ?? null, $key, $errors);
            $timeoutSeconds = $step['timeout_seconds'] ?? null;
            if ($timeoutSeconds !== null
                && (! is_int($timeoutSeconds) || $timeoutSeconds < 30 || $timeoutSeconds > 86400)) {
                $errors[] = "Step '{$key}' timeout_seconds must be an integer between 30 and 86400.";
                $timeoutSeconds = null;
            }
            $targetProperties = $targetSchema['properties'] ?? [];
            $aggregateInputs = $this->validateAggregateInputs(
                $step['aggregate_inputs'] ?? null,
                $earlierSteps,
                $fanOutSteps,
                $targetProperties,
                $keys,
                $key,
                $errors,
            );
            $joinOn = $this->validateJoinOn(
                $step['join_on'] ?? null,
                $earlierSteps,
                $fanOutSteps,
                $keys,
                $key,
                $errors,
            );
            $unknownTargets = array_diff(array_keys($mapping), array_keys($targetProperties));
            if ($unknownTargets !== []) {
                $errors[] = "Step '{$key}' maps undeclared Blueprint inputs: ".implode(', ', $unknownTargets).'.';
            }
            $overlap = array_intersect(array_keys($mapping), array_keys($aggregateInputs ?? []));
            if ($overlap !== []) {
                $errors[] = "Step '{$key}' inputs ".implode(', ', $overlap).' are declared in both input_mapping and aggregate_inputs.';
            }
            $missingTargets = array_diff(
                $targetSchema['required'] ?? [],
                array_keys($mapping),
                array_keys($aggregateInputs ?? []),
                array_keys($blueprintVersion->defaults ?? []),
            );
            if ($missingTargets !== []) {
                $errors[] = "Step '{$key}' is missing required Blueprint inputs: ".implode(', ', $missingTargets).'.';
            }

            foreach (array_intersect_key($mapping, $targetProperties) as $target => $value) {
                $targetType = $targetProperties[$target]['type'] ?? null;
                $sourceType = $this->sourceType(
                    $value,
                    $canonicalSchema,
                    $earlierSteps,
                    $conditionalSteps,
                    $fanOutSteps,
                    $keys,
                    $key,
                    $target,
                    $errors,
                );
                if ($sourceType !== null && ! $this->typesAreCompatible($sourceType, $targetType)) {
                    $errors[] = "Step '{$key}' input '{$target}' expects {$targetType}, but its mapping provides {$sourceType}.";
                }
            }

            $canonicalStep = [
                'step_key' => $key,
                'name' => trim($name),
                'sequence' => $step['sequence'] ?? $index,
                'blueprint_version_id' => $blueprintVersion->id,
                'blueprint_id' => $blueprintVersion->blueprint_id,
                'blueprint_version' => $blueprintVersion->version,
                'input_mapping' => $this->canonicalize($mapping),
                'approval_required' => $approvalRequired,
                'execution_target' => $targetRole ?? 'selected_vm',
            ];
            if ($targetRole !== null) {
                $canonicalStep['target_role'] = $targetRole;
            }
            if ($fanOut) {
                $canonicalStep['fan_out'] = true;
            }
            if ($aggregateInputs !== null) {
                $canonicalStep['aggregate_inputs'] = $aggregateInputs;
            }
            if ($joinOn !== null) {
                $canonicalStep['join_on'] = $joinOn;
            }
            if ($condition !== null) {
                $canonicalStep['condition'] = $condition;
                $conditionalSteps[$key] = true;
            }
            if ($retryPolicy !== null) {
                $canonicalStep['retry_policy'] = $retryPolicy;
            }
            if ($timeoutSeconds !== null) {
                $canonicalStep['timeout_seconds'] = $timeoutSeconds;
            }
            $canonicalSteps[] = $canonicalStep;
            $earlierSteps[$key] = $outputSchema;
            $fanOutSteps[$key] = $fanOut;
        }
        if (count(array_unique($providers)) > 1) {
            $errors[] = 'All Automation Workflow steps must use Blueprint versions for the same provider.';
        }

        if ($errors !== []) {
            throw ValidationException::withMessages([self::ERROR_KEY => $errors]);
        }

        $definition = $this->canonicalize([
            'version' => 1,
            'input_schema' => $canonicalSchema,
            'steps' => $canonicalSteps,
        ]);

        return [
            'definition' => $definition,
            'checksum' => hash('sha256', json_encode(
                $definition,
                JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
            )),
        ];
    }

    private function validateWorkflowInputSchema(array $schema, array &$errors): array
    {
        try {
            $canonical = $this->schemas->validateSchema($schema);
        } catch (ValidationException $exception) {
            array_push($errors, ...($exception->errors()['schema'] ?? [$exception->getMessage()]));
            $canonical = ['type' => 'object', 'properties' => [], 'required' => []];
        }
        if (($schema['additionalProperties'] ?? null) !== false) {
            $errors[] = 'Workflow input schema additionalProperties must be false.';
        }
        foreach (array_keys($canonical['properties'] ?? []) as $key) {
            if ($this->appearsSensitive($key)) {
                $errors[] = "Workflow input '{$key}' appears sensitive; use a vault reference inside the Blueprint instead.";
            }
        }

        return [...$canonical, 'additionalProperties' => false];
    }

    private function validatedBlueprintSchema(array $schema, string $stepKey, string $kind, array &$errors): array
    {
        try {
            return $kind === 'output'
                ? $this->schemas->validateOutputSchema($schema)
                : $this->schemas->validateSchema($schema);
        } catch (ValidationException $exception) {
            $errors[] = "Step '{$stepKey}' has an invalid published Blueprint {$kind} contract.";

            return ['type' => 'object', 'properties' => [], 'required' => []];
        }
    }

    private function sourceType(
        mixed $value,
        array $workflowSchema,
        array $earlierSteps,
        array $conditionalSteps,
        array $fanOutSteps,
        array $allStepKeys,
        string $stepKey,
        string $target,
        array &$errors,
    ): ?string {
        if (is_string($value) && preg_match(self::EXPRESSION_PATTERN, $value, $match, PREG_UNMATCHED_AS_NULL) === 1) {
            if (($match[2] ?? null) !== null) {
                $property = $workflowSchema['properties'][$match[2]] ?? null;
                if (! is_array($property)) {
                    $errors[] = "Step '{$stepKey}' input '{$target}' references undeclared Workflow input '{$match[2]}'.";

                    return null;
                }

                return $property['type'] ?? null;
            }

            $sourceStep = $match[3];
            $output = $match[4];
            if (! isset($earlierSteps[$sourceStep])) {
                $reason = in_array($sourceStep, $allStepKeys, true) ? 'a non-earlier step' : 'an unknown step';
                $errors[] = "Step '{$stepKey}' input '{$target}' references {$reason} '{$sourceStep}'.";

                return null;
            }
            if (! empty($fanOutSteps[$sourceStep])) {
                $errors[] = "Step '{$stepKey}' input '{$target}' cannot reference outputs from fan-out step '{$sourceStep}' until fan-in aggregation is available.";

                return null;
            }
            if (isset($conditionalSteps[$sourceStep])) {
                $errors[] = "Step '{$stepKey}' input '{$target}' cannot reference outputs from conditional step '{$sourceStep}' in the linear MVP.";

                return null;
            }
            $property = $earlierSteps[$sourceStep]['properties'][$output] ?? null;
            if (! is_array($property)) {
                $errors[] = "Step '{$stepKey}' input '{$target}' references undeclared output '{$sourceStep}.{$output}'.";

                return null;
            }
            if ($this->appearsSensitive($output)) {
                $errors[] = "Step '{$stepKey}' input '{$target}' references a sensitive-looking output name.";
            }

            return $property['type'] ?? null;
        }
        if (is_string($value) && str_contains($value, '{{')) {
            $errors[] = "Step '{$stepKey}' input '{$target}' must use one exact Workflow reference, without interpolation.";

            return null;
        }
        if ($this->containsTemplate($value)) {
            $errors[] = "Step '{$stepKey}' input '{$target}' cannot contain nested Workflow expressions.";

            return null;
        }

        $type = $this->valueType($value);
        if ($type === null) {
            $errors[] = "Step '{$stepKey}' input '{$target}' must be a supported JSON value or exact Workflow reference.";
        }

        return $type;
    }

    private function validateCondition(
        mixed $condition,
        array $workflowSchema,
        array $earlierSteps,
        array $conditionalSteps,
        array $fanOutSteps,
        array $allStepKeys,
        string $stepKey,
        array &$errors,
    ): ?array {
        if ($condition === null) {
            return null;
        }
        if (! is_array($condition) || array_is_list($condition)) {
            $errors[] = "Step '{$stepKey}' condition must be an object.";

            return null;
        }
        $unknown = array_diff(array_keys($condition), ['source', 'operator', 'value']);
        if ($unknown !== []) {
            $errors[] = "Step '{$stepKey}' condition contains unsupported fields: ".implode(', ', $unknown).'.';
        }
        foreach (['source', 'operator', 'value'] as $required) {
            if (! array_key_exists($required, $condition)) {
                $errors[] = "Step '{$stepKey}' condition requires '{$required}'.";
            }
        }

        $source = $condition['source'] ?? null;
        $sourceType = null;
        if (! is_string($source)
            || preg_match(self::EXPRESSION_PATTERN, $source, $match, PREG_UNMATCHED_AS_NULL) !== 1) {
            $errors[] = "Step '{$stepKey}' condition source must be one exact Workflow reference, without interpolation.";
        } elseif (($match[2] ?? null) !== null) {
            $property = $workflowSchema['properties'][$match[2]] ?? null;
            if (! is_array($property)) {
                $errors[] = "Step '{$stepKey}' condition references undeclared Workflow input '{$match[2]}'.";
            } else {
                $sourceType = $property['type'] ?? null;
            }
        } else {
            $sourceStep = $match[3];
            $output = $match[4];
            if (! isset($earlierSteps[$sourceStep])) {
                $reason = in_array($sourceStep, $allStepKeys, true) ? 'a non-earlier step' : 'an unknown step';
                $errors[] = "Step '{$stepKey}' condition references {$reason} '{$sourceStep}'.";
            } elseif (! empty($fanOutSteps[$sourceStep])) {
                $errors[] = "Step '{$stepKey}' condition cannot reference outputs from fan-out step '{$sourceStep}' until fan-in aggregation is available.";
            } elseif (isset($conditionalSteps[$sourceStep])) {
                $errors[] = "Step '{$stepKey}' condition cannot reference outputs from conditional step '{$sourceStep}' in the linear MVP.";
            } else {
                $property = $earlierSteps[$sourceStep]['properties'][$output] ?? null;
                if (! is_array($property)) {
                    $errors[] = "Step '{$stepKey}' condition references undeclared output '{$sourceStep}.{$output}'.";
                } else {
                    $sourceType = $property['type'] ?? null;
                }
                if ($this->appearsSensitive($output)) {
                    $errors[] = "Step '{$stepKey}' condition references a sensitive-looking output name.";
                }
            }
        }
        if (! in_array($sourceType, ['string', 'integer', 'number', 'boolean'], true) && $sourceType !== null) {
            $errors[] = "Step '{$stepKey}' condition source must resolve to a scalar value.";
        }

        $operator = $condition['operator'] ?? null;
        if (! is_string($operator) || ! in_array($operator, ['equals', 'not_equals', 'in', 'not_in'], true)) {
            $errors[] = "Step '{$stepKey}' condition operator must be equals, not_equals, in, or not_in.";
        }
        $comparison = $condition['value'] ?? null;
        if ($this->containsTemplate($comparison)) {
            $errors[] = "Step '{$stepKey}' condition comparison must be a literal JSON value.";
        }
        if (in_array($operator, ['in', 'not_in'], true)) {
            if (! is_array($comparison) || ! array_is_list($comparison) || $comparison === [] || count($comparison) > 50) {
                $errors[] = "Step '{$stepKey}' condition '{$operator}' value must be a non-empty list of at most 50 literals.";
            } else {
                foreach ($comparison as $item) {
                    $this->validateComparisonType($sourceType, $item, $stepKey, $errors);
                }
            }
        } else {
            $this->validateComparisonType($sourceType, $comparison, $stepKey, $errors);
        }
        try {
            if (strlen(json_encode($comparison, JSON_THROW_ON_ERROR)) > 4096) {
                $errors[] = "Step '{$stepKey}' condition comparison cannot exceed 4 KiB.";
            }
        } catch (\JsonException) {
            $errors[] = "Step '{$stepKey}' condition comparison must be valid JSON.";
        }

        return $this->canonicalize([
            'source' => $source,
            'operator' => $operator,
            'value' => $comparison,
        ]);
    }

    private function validateComparisonType(
        ?string $sourceType,
        mixed $comparison,
        string $stepKey,
        array &$errors,
    ): void {
        $comparisonType = $this->valueType($comparison);
        if (! in_array($comparisonType, ['string', 'integer', 'number', 'boolean'], true)) {
            $errors[] = "Step '{$stepKey}' condition comparison values must be scalar JSON values.";

            return;
        }
        if ($sourceType !== null && ! $this->typesAreCompatible($comparisonType, $sourceType)) {
            $errors[] = "Step '{$stepKey}' condition source is {$sourceType}, but its comparison value is {$comparisonType}.";
        }
    }

    private function validateRetryPolicy(mixed $policy, string $stepKey, array &$errors): ?array
    {
        if ($policy === null) {
            return null;
        }
        if (! is_array($policy) || array_is_list($policy)) {
            $errors[] = "Step '{$stepKey}' retry_policy must be an object.";

            return null;
        }
        $unknown = array_diff(array_keys($policy), ['max_attempts', 'backoff_seconds']);
        if ($unknown !== []) {
            $errors[] = "Step '{$stepKey}' retry_policy contains unsupported fields: ".implode(', ', $unknown).'.';
        }
        $maxAttempts = $policy['max_attempts'] ?? null;
        if (! is_int($maxAttempts) || $maxAttempts < 1 || $maxAttempts > 5) {
            $errors[] = "Step '{$stepKey}' retry_policy max_attempts must be an integer between 1 and 5.";
            $maxAttempts = 1;
        }
        $backoffSeconds = $policy['backoff_seconds'] ?? 0;
        if (! is_int($backoffSeconds) || $backoffSeconds < 0 || $backoffSeconds > 3600) {
            $errors[] = "Step '{$stepKey}' retry_policy backoff_seconds must be an integer between 0 and 3600.";
            $backoffSeconds = 0;
        }

        return $this->canonicalize([
            'max_attempts' => $maxAttempts,
            'backoff_seconds' => $backoffSeconds,
        ]);
    }

    private function validateTargetRole(mixed $role, string $stepKey, array &$errors): ?string
    {
        if ($role === null || $role === '') {
            return null;
        }
        if (! is_string($role) || preg_match('/^[a-z][a-z0-9_]{0,63}$/', $role) !== 1) {
            $errors[] = "Step '{$stepKey}' target_role must be a 1-64 character lowercase role name.";

            return null;
        }

        return $role;
    }

    private function validateFanOut(mixed $fanOut, string $stepKey, array &$errors): bool
    {
        if (! is_bool($fanOut)) {
            $errors[] = "Step '{$stepKey}' fan_out must be boolean.";

            return false;
        }

        return $fanOut;
    }

    private function validateAggregateInputs(
        mixed $aggregateInputs,
        array $earlierSteps,
        array $fanOutSteps,
        array $targetProperties,
        array $allStepKeys,
        string $stepKey,
        array &$errors,
    ): ?array {
        if ($aggregateInputs === null || $aggregateInputs === []) {
            return null;
        }
        if (! is_array($aggregateInputs) || array_is_list($aggregateInputs)) {
            $errors[] = "Step '{$stepKey}' aggregate_inputs must be an object.";

            return null;
        }

        $canonical = [];
        foreach ($aggregateInputs as $target => $spec) {
            if (! is_string($target) || ! array_key_exists($target, $targetProperties)) {
                $errors[] = "Step '{$stepKey}' aggregate_inputs maps undeclared Blueprint input '{$target}'.";

                continue;
            }
            $targetType = $targetProperties[$target]['type'] ?? null;
            if ($targetType !== 'array') {
                $errors[] = "Step '{$stepKey}' aggregate_inputs target '{$target}' must be an array input, not {$targetType}.";

                continue;
            }
            if (! is_array($spec) || array_is_list($spec) || ! array_key_exists('source', $spec)) {
                $errors[] = "Step '{$stepKey}' aggregate_inputs '{$target}' must be an object with a 'source' key.";

                continue;
            }
            $unknown = array_diff(array_keys($spec), ['source']);
            if ($unknown !== []) {
                $errors[] = "Step '{$stepKey}' aggregate_inputs '{$target}' contains unsupported fields: ".implode(', ', $unknown).'.';
            }
            $source = $spec['source'] ?? null;
            if (! is_string($source) || preg_match(self::AGGREGATE_PATTERN, $source, $match, PREG_UNMATCHED_AS_NULL) !== 1) {
                $errors[] = "Step '{$stepKey}' aggregate_inputs '{$target}' source must be one exact fan-out reference: {{ steps.<key>.outputs[*].<field> }}.";

                continue;
            }
            $sourceStep = $match[1];
            $sourceOutput = $match[2];
            if (! isset($earlierSteps[$sourceStep])) {
                $reason = in_array($sourceStep, $allStepKeys, true) ? 'a non-earlier step' : 'an unknown step';
                $errors[] = "Step '{$stepKey}' aggregate_inputs '{$target}' references {$reason} '{$sourceStep}'.";

                continue;
            }
            if (empty($fanOutSteps[$sourceStep])) {
                $errors[] = "Step '{$stepKey}' aggregate_inputs '{$target}' references '{$sourceStep}', which is not a fan-out step.";

                continue;
            }
            if (! isset($earlierSteps[$sourceStep]['properties'][$sourceOutput])) {
                $errors[] = "Step '{$stepKey}' aggregate_inputs '{$target}' references undeclared fan-out output '{$sourceStep}.{$sourceOutput}'.";

                continue;
            }
            if ($this->appearsSensitive($sourceOutput)) {
                $errors[] = "Step '{$stepKey}' aggregate_inputs '{$target}' references a sensitive-looking output name.";
            }
            $canonical[$target] = $this->canonicalize(['source' => $source]);
        }

        return $canonical === [] ? null : $canonical;
    }

    private function validateJoinOn(
        mixed $joinOn,
        array $earlierSteps,
        array $fanOutSteps,
        array $allStepKeys,
        string $stepKey,
        array &$errors,
    ): ?array {
        if ($joinOn === null || $joinOn === []) {
            return null;
        }
        if (! is_array($joinOn) || ! array_is_list($joinOn)) {
            $errors[] = "Step '{$stepKey}' join_on must be a list of step keys.";

            return null;
        }

        $joined = [];
        $seen = [];
        foreach ($joinOn as $index => $joinedKey) {
            if (! is_string($joinedKey) || preg_match('/^[a-z][a-z0-9_]{1,63}$/', $joinedKey) !== 1) {
                $errors[] = "Step '{$stepKey}' join_on entry ".($index + 1).' must be a valid step key.';

                continue;
            }
            if (in_array($joinedKey, $seen, true)) {
                $errors[] = "Step '{$stepKey}' join_on references '{$joinedKey}' more than once.";

                continue;
            }
            $seen[] = $joinedKey;
            if (! isset($earlierSteps[$joinedKey])) {
                $reason = in_array($joinedKey, $allStepKeys, true) ? 'a non-earlier step' : 'an unknown step';
                $errors[] = "Step '{$stepKey}' join_on references {$reason} '{$joinedKey}'.";

                continue;
            }
            if (empty($fanOutSteps[$joinedKey])) {
                $errors[] = "Step '{$stepKey}' join_on references '{$joinedKey}', which is not a fan-out step.";

                continue;
            }
            $joined[] = $joinedKey;
        }
        sort($joined, SORT_STRING);

        return $joined === [] ? null : $joined;
    }

    private function typesAreCompatible(?string $source, ?string $target): bool
    {
        return $source === $target || ($source === 'integer' && $target === 'number');
    }

    private function valueType(mixed $value): ?string
    {
        return match (true) {
            is_string($value) => 'string',
            is_int($value) => 'integer',
            is_float($value) => 'number',
            is_bool($value) => 'boolean',
            is_array($value) && ($value === [] || ! array_is_list($value)) => 'object',
            is_array($value) => 'array',
            default => null,
        };
    }

    private function containsTemplate(mixed $value): bool
    {
        if (is_string($value)) {
            return str_contains($value, '{{');
        }
        if (! is_array($value)) {
            return false;
        }

        return collect($value)->contains(fn (mixed $item) => $this->containsTemplate($item));
    }

    private function appearsSensitive(string $key): bool
    {
        return preg_match('/password|passwd|token|secret|private.?key|credential|access.?key/i', $key) === 1;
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
}
