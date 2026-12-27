<?php

namespace App\Services;

use App\Models\BlueprintVersion;
use App\Models\CloudAccount;
use Illuminate\Validation\ValidationException;

/**
 * Deterministically validates an Automation Composition Plan before any Blueprint
 * is authored or any Workflow is published. The LLM is never trusted to be
 * correct: this validator is the fail-closed trust boundary. It enforces the same
 * exact, backward-only mapping grammar and type compatibility that
 * AutomationWorkflowDefinitionValidator enforces at Workflow publication, so a
 * plan that passes here can be assembled into a Workflow that also validates.
 */
class AutomationCompositionPlanValidator
{
    public const ERROR_KEY = 'automation_composition_plan';

    public const PROVIDERS = ['azure', 'aws', 'gcp', 'mock', 'hyperv'];

    private const OS_FAMILIES = ['linux', 'windows'];

    private const SCALAR_TYPES = ['string', 'integer', 'number', 'boolean'];

    private const CONTAINER_TYPES = ['array', 'object'];

    private const OPERATORS = ['equals', 'not_equals', 'in', 'not_in'];

    private const WORKFLOW_INPUT_PATTERN = '/^\{\{\s*workflow\.inputs\.([a-z][a-z0-9_]{0,63})\s*\}\}$/';

    private const STEP_OUTPUT_PATTERN = '/^\{\{\s*steps\.([a-z][a-z0-9_]{1,63})\.outputs\.([a-z][a-z0-9_]{0,63})\s*\}\}$/';

    private const AGGREGATE_PATTERN = '/^\{\{\s*steps\.([a-z][a-z0-9_]{1,63})\.outputs\[\*\]\.([a-z][a-z0-9_]{0,63})\s*\}\}$/';

    private const SENSITIVE_NAME = '/(password|secret|token|api[_-]?key|private[_-]?key|credential)/i';

    public function __construct(
        private readonly IacModuleCatalog $moduleCatalog,
    ) {}

    /**
     * @return array{plan: array, checksum: string}
     */
    public function validate(array $plan): array
    {
        $errors = [];

        $goal = $plan['goal'] ?? null;
        if (! is_string($goal) || trim($goal) === '' || mb_strlen($goal) > 2000) {
            $errors[] = 'The plan requires a goal of 1 to 2000 characters.';
            $goal = is_string($goal) ? $goal : '';
        }

        $provider = $plan['provider'] ?? null;
        if (! in_array($provider, self::PROVIDERS, true)) {
            $errors[] = 'The plan provider must be one of: '.implode(', ', self::PROVIDERS).'.';
        }

        $osFamily = $plan['os_family'] ?? null;
        if (! in_array($osFamily, self::OS_FAMILIES, true)) {
            $errors[] = 'The plan os_family must be one of: '.implode(', ', self::OS_FAMILIES).'.';
        }

        $riskLevel = $plan['risk_level'] ?? 'medium';
        if (! in_array($riskLevel, ['low', 'medium', 'high'], true)) {
            $errors[] = 'The plan risk_level must be low, medium, or high.';
            $riskLevel = 'medium';
        }

        $workflow = is_array($plan['workflow'] ?? null) ? $plan['workflow'] : [];
        $workflowName = $workflow['name'] ?? null;
        if (! is_string($workflowName) || preg_match('/^[a-z][a-z0-9-]{2,63}$/', $workflowName) !== 1) {
            $errors[] = 'The workflow name must use 3 to 64 lowercase letters, digits, or hyphens.';
        }
        $workflowLabel = $workflow['label'] ?? null;
        if (! is_string($workflowLabel) || trim($workflowLabel) === '' || mb_strlen($workflowLabel) > 128) {
            $errors[] = 'The workflow requires a label of at most 128 characters.';
        }
        $inputSchema = $this->validateClosedSchema($workflow['input_schema'] ?? null, 'workflow input_schema', $errors);
        $targetRoles = $this->validateTargetRoles($plan['target_roles'] ?? null, $provider, $errors);

        $steps = $plan['steps'] ?? null;
        if (! is_array($steps) || $steps === []) {
            $errors[] = 'The plan must contain at least one step.';
            $steps = [];
        } elseif (count($steps) > 20) {
            $errors[] = 'The plan cannot contain more than 20 steps.';
        }

        $composed = $this->validateSteps(
            array_values($steps),
            $inputSchema,
            $targetRoles,
            $errors,
        );

        if ($errors !== []) {
            throw ValidationException::withMessages([self::ERROR_KEY => array_values(array_unique($errors))]);
        }

        $canonical = $this->canonicalize([
            'goal' => trim($goal),
            'provider' => $provider,
            'os_family' => $osFamily,
            'risk_level' => $riskLevel,
            'workflow' => [
                'name' => $workflowName,
                'label' => trim($workflowLabel),
                'input_schema' => $inputSchema,
            ],
            'target_roles' => $targetRoles,
            'data_contract' => $composed['data_contract'],
            'steps' => $composed['steps'],
        ]);

        return [
            'plan' => $canonical,
            'checksum' => hash('sha256', json_encode(
                $canonical,
                JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
            )),
        ];
    }

    /**
     * @param  array<int, mixed>  $steps
     * @param  array<string, mixed>  $inputSchema
     * @param  array<int, string>  $errors
     * @return array{steps: array<int, array<string, mixed>>, data_contract: array<string, string>}
     */
    private function validateSteps(array $steps, array $inputSchema, array $targetRoles, array &$errors): array
    {
        $keys = [];
        $sequences = [];
        foreach ($steps as $index => $step) {
            $key = is_array($step) ? ($step['step_key'] ?? '') : '';
            if (! is_string($key) || preg_match('/^[a-z][a-z0-9_]{1,63}$/', $key) !== 1) {
                $errors[] = 'Step '.($index + 1).' key must use 2 to 64 lowercase letters, digits, or underscores.';
            } elseif (in_array($key, $keys, true)) {
                $errors[] = "Step key '{$key}' is duplicated.";
            }
            $keys[] = $key;
            $sequence = is_array($step) ? ($step['sequence'] ?? null) : null;
            if (! is_int($sequence) || $sequence < 0) {
                $errors[] = "Step '{$key}' sequence must be a non-negative integer.";
            } elseif (in_array($sequence, $sequences, true)) {
                $errors[] = "Step sequence {$sequence} is duplicated.";
            }
            $sequences[] = $sequence;
        }
        $validSequences = array_values(array_filter($sequences, 'is_int'));
        sort($validSequences);
        if ($validSequences !== range(0, max(count($steps) - 1, 0))) {
            $errors[] = 'Step sequences must be contiguous and start at zero.';
        }

        $ordered = collect($steps)
            ->filter(fn (mixed $step) => is_array($step))
            ->sortBy('sequence')
            ->values();

        $earlierOutputs = [];
        $fanOutSteps = [];
        $dataContract = [];
        $canonicalSteps = [];
        foreach ($ordered as $index => $step) {
            $key = is_string($step['step_key'] ?? null) ? $step['step_key'] : 'step_'.($index + 1);
            $canonical = $this->validateStep(
                $step,
                $key,
                $inputSchema,
                $targetRoles,
                $keys,
                $earlierOutputs,
                $fanOutSteps,
                $dataContract,
                $errors,
            );
            $fanOutSteps[$key] = $canonical['fan_out'] ?? false;
            $canonicalSteps[] = $canonical;
        }

        ksort($dataContract, SORT_STRING);

        return ['steps' => $canonicalSteps, 'data_contract' => $dataContract];
    }

    /**
     * @param  array<string, mixed>  $step
     * @param  array<string, mixed>  $inputSchema
     * @param  array<string, array<string, string>>  $earlierOutputs  step_key => (field => type)
     * @param  array<string, string>  $dataContract  accumulated "step_key.field" => type
     * @param  array<int, string>  $errors
     * @return array<string, mixed>
     */
    private function validateStep(
        array $step,
        string $key,
        array $inputSchema,
        array $targetRoles,
        array $allStepKeys,
        array &$earlierOutputs,
        array &$fanOutSteps,
        array &$dataContract,
        array &$errors,
    ): array {
        $name = $step['name'] ?? null;
        if (! is_string($name) || trim($name) === '' || mb_strlen($name) > 128) {
            $errors[] = "Step '{$key}' requires a name of at most 128 characters.";
            $name = $key;
        }

        $resolution = $step['resolution'] ?? null;
        if (! in_array($resolution, ['reuse', 'author'], true)) {
            $errors[] = "Step '{$key}' resolution must be reuse or author.";
            $resolution = 'author';
        }

        $approvalRequired = $step['approval_required'] ?? false;
        if (! is_bool($approvalRequired)) {
            $errors[] = "Step '{$key}' approval_required must be boolean.";
            $approvalRequired = false;
        }

        $targetRole = $this->validateTargetRole($step['target_role'] ?? null, $targetRoles, $key, $errors);
        $fanOut = $step['fan_out'] ?? false;
        if (! is_bool($fanOut)) {
            $errors[] = "Step '{$key}' fan_out must be boolean.";
            $fanOut = false;
        }
        if ($fanOut && $targetRole === null) {
            $errors[] = "Step '{$key}' fan_out requires a target_role.";
        }

        $produces = $this->validateProduces($step['produces'] ?? [], $key, $errors);

        $canonical = [
            'step_key' => $key,
            'name' => trim($name),
            'sequence' => $step['sequence'] ?? 0,
            'resolution' => $resolution,
            'approval_required' => $approvalRequired,
            'produces' => $produces,
        ];
        if ($targetRole !== null) {
            $canonical['target_role'] = $targetRole;
        }
        if ($fanOut) {
            $canonical['fan_out'] = true;
        }

        // Determine this step's declared input and output field types. Output
        // types are derived from the step's own declaration (author steps from
        // blueprint_spec.output_schema_fields; reuse steps from output_types the
        // planner resolves from the real Blueprint), so the data contract is
        // computed rather than hand-maintained.
        $targetInputs = [];
        $outputTypes = [];
        if ($resolution === 'author') {
            $spec = $this->validateBlueprintSpec($step['blueprint_spec'] ?? null, $key, $produces, $errors);
            $targetInputs = $spec['input_schema_fields'] ?? [];
            $outputTypes = $spec['output_schema_fields'] ?? [];
            $canonical['blueprint_spec'] = $spec;
        } else {
            $blueprint = is_array($step['blueprint'] ?? null) ? $step['blueprint'] : [];
            $blueprintVersionId = $blueprint['blueprint_version_id'] ?? null;
            if (! is_int($blueprintVersionId) || $blueprintVersionId < 1) {
                $errors[] = "Step '{$key}' reuse must reference an integer blueprint_version_id.";
                $blueprintVersionId = 0;
            }
            $canonical['blueprint'] = ['blueprint_version_id' => $blueprintVersionId];
            $outputTypes = is_array($step['output_types'] ?? null) ? $step['output_types'] : [];
            // Reuse target-input types are verified against the real Blueprint at
            // execution time; here we only enforce reference grammar and ordering.
        }

        $producedTypes = [];
        foreach ($produces as $field) {
            $type = is_string($outputTypes[$field] ?? null) ? $outputTypes[$field] : 'string';
            $producedTypes[$field] = $type;
            $dataContract[$key.'.'.$field] = $type;
        }

        $canonical['input_mapping'] = $this->validateInputMapping(
            $step['input_mapping'] ?? [],
            $key,
            $inputSchema,
            $earlierOutputs,
            $targetInputs,
            $resolution,
            $errors,
        );

        $condition = $this->validateCondition(
            $step['condition'] ?? null,
            $key,
            $inputSchema,
            $earlierOutputs,
            $errors,
        );
        if ($condition !== null) {
            $canonical['condition'] = $condition;
        }

        $retryPolicy = $this->validateRetryPolicy($step['retry_policy'] ?? null, $key, $errors);
        if ($retryPolicy !== null) {
            $canonical['retry_policy'] = $retryPolicy;
        }
        $timeout = $step['timeout_seconds'] ?? null;
        if ($timeout !== null) {
            if (! is_int($timeout) || $timeout < 30 || $timeout > 86400) {
                $errors[] = "Step '{$key}' timeout_seconds must be an integer between 30 and 86400.";
            } else {
                $canonical['timeout_seconds'] = $timeout;
            }
        }

        $aggregateInputs = $this->validateAggregateInputs(
            $step['aggregate_inputs'] ?? null,
            $key,
            $targetInputs,
            $resolution,
            $earlierOutputs,
            $fanOutSteps,
            $allStepKeys,
            $errors,
        );
        if ($aggregateInputs !== null) {
            $canonical['aggregate_inputs'] = $aggregateInputs;
        }

        $joinOn = $this->validateJoinOn(
            $step['join_on'] ?? null,
            $key,
            $earlierOutputs,
            $fanOutSteps,
            $allStepKeys,
            $errors,
        );
        if ($joinOn !== null) {
            $canonical['join_on'] = $joinOn;
        }

        // Register this step's outputs for later steps once fully validated.
        $earlierOutputs[$key] = $producedTypes;

        return $canonical;
    }

    /**
     * @param  array<int, string>  $errors
     * @return array<string, array{count: int, hint?: string, provision?: array}>
     */
    private function validateTargetRoles(mixed $targetRoles, ?string $provider, array &$errors): array
    {
        if ($targetRoles === null || $targetRoles === []) {
            return [];
        }
        if (! is_array($targetRoles) || array_is_list($targetRoles)) {
            $errors[] = 'The plan target_roles must be an object of role => {count, hint, provision?}.';

            return [];
        }
        $canonical = [];
        foreach ($targetRoles as $role => $spec) {
            if (! is_string($role) || preg_match('/^[a-z][a-z0-9_]{0,63}$/', $role) !== 1) {
                $errors[] = "The plan target_roles has an invalid role name '{$role}'.";

                continue;
            }
            if (! is_array($spec) || array_is_list($spec)) {
                $errors[] = "Target role '{$role}' must be an object.";

                continue;
            }
            $unknown = array_diff(array_keys($spec), ['count', 'hint', 'provision']);
            if ($unknown !== []) {
                $errors[] = "Target role '{$role}' contains unsupported fields: ".implode(', ', $unknown).'.';
            }
            $count = $spec['count'] ?? null;
            if (! is_int($count) || $count < 1 || $count > 50) {
                $errors[] = "Target role '{$role}' count must be an integer between 1 and 50.";
                $count = 1;
            }
            $hint = $spec['hint'] ?? null;
            if ($hint !== null && (! is_string($hint) || mb_strlen(trim($hint)) > 200)) {
                $errors[] = "Target role '{$role}' hint must be at most 200 characters.";
                $hint = null;
            }
            $provision = $this->validateProvisionSpec($role, $spec['provision'] ?? null, $provider, $errors);
            $entry = ['count' => $count];
            if (is_string($hint) && trim($hint) !== '') {
                $entry['hint'] = trim($hint);
            }
            if ($provision !== null) {
                $entry['provision'] = $provision;
            }
            $canonical[$role] = $entry;
        }

        return $canonical;
    }

    /**
     * Validate and canonicalise an optional provisioning spec on a target role.
     *
     * @param  array<int, string>  $errors
     * @return array{module_key: string, module_version: string, cloud_account_id: int, inputs: array<string, mixed>}|null
     */
    private function validateProvisionSpec(string $role, mixed $provision, ?string $provider, array &$errors): ?array
    {
        if ($provision === null || $provision === []) {
            return null;
        }
        if (! is_array($provision) || array_is_list($provision)) {
            $errors[] = "Target role '{$role}' provision must be an object.";

            return null;
        }
        $unknown = array_diff(array_keys($provision), [
            'module_key', 'module_version', 'cloud_account_id', 'vm_group_id',
            'blueprint_version_id', 'inputs',
        ]);
        if ($unknown !== []) {
            $errors[] = "Target role '{$role}' provision contains unsupported fields: ".implode(', ', $unknown).'.';
        }

        $moduleKey = $provision['module_key'] ?? null;
        $moduleVersion = $provision['module_version'] ?? null;
        if (! is_string($moduleKey) || ! is_string($moduleVersion)) {
            $errors[] = "Target role '{$role}' provision requires a module_key and module_version.";

            return null;
        }
        $module = $this->moduleCatalog->find($moduleKey, $moduleVersion);
        if ($module === null) {
            $errors[] = "Target role '{$role}' provision references an unindexed module '{$moduleKey}'.";

            return null;
        }
        if ($provider !== null && $module['provider'] !== $provider) {
            $errors[] = "Target role '{$role}' provision module '{$moduleKey}' does not match the plan provider '{$provider}'.";
        }

        $accountId = $provision['cloud_account_id'] ?? null;
        if (! is_int($accountId)) {
            $errors[] = "Target role '{$role}' provision requires an integer cloud_account_id.";

            return null;
        }
        $account = CloudAccount::query()->find($accountId);
        if (! $account || ! $account->enabled) {
            $errors[] = "Target role '{$role}' provision references a missing or disabled cloud account.";

            return null;
        }
        if ($account->provider !== $module['provider']) {
            $errors[] = "Target role '{$role}' provision module '{$moduleKey}' does not match the account provider '{$account->provider}'.";
        }

        $blueprintVersionId = $provision['blueprint_version_id'] ?? null;
        $blueprintSchemaInputs = collect();
        if (is_int($blueprintVersionId) && $blueprintVersionId > 0) {
            $schema = BlueprintVersion::find($blueprintVersionId)?->schema ?? [];
            $blueprintSchemaInputs = collect($schema['properties'] ?? []);
        }
        $inputs = $provision['inputs'] ?? [];
        if (! is_array($inputs) || array_is_list($inputs)) {
            $errors[] = "Target role '{$role}' provision inputs must be an object.";

            return null;
        }
        $moduleInputs = collect($module['inputs'])->keyBy('name');
        foreach ($moduleInputs as $name => $definition) {
            if (($definition['required'] ?? false)
                && $blueprintVersionId === null
                && ! isset($definition['binding'])
                && $name !== 'name'
                && ! array_key_exists($name, $inputs)) {
                $errors[] = "Target role '{$role}' provision is missing the required module input '{$name}'.";
            }
        }
        foreach (array_keys($inputs) as $name) {
            if (! $moduleInputs->has($name) && ! $blueprintSchemaInputs->has($name)) {
                $errors[] = "Target role '{$role}' provision input '{$name}' is not declared by module '{$moduleKey}'.";
            }
        }

        $groupId = $provision['vm_group_id'] ?? null;
        if ($blueprintVersionId !== null && (! is_int($blueprintVersionId) || $blueprintVersionId < 1)) {
            $errors[] = "Target role '{$role}' provision blueprint_version_id must be a positive integer.";
            $blueprintVersionId = null;
        }
        if ($groupId !== null && (! is_int($groupId) || $groupId < 1)) {
            $errors[] = "Target role '{$role}' provision vm_group_id must be a positive integer.";
            $groupId = null;
        }

        $validated = [
            'module_key' => $moduleKey,
            'module_version' => $moduleVersion,
            'cloud_account_id' => $accountId,
            'inputs' => $this->canonicalize($inputs),
        ];
        if ($blueprintVersionId !== null) {
            $validated['blueprint_version_id'] = $blueprintVersionId;
        }
        if ($groupId !== null) {
            $validated['vm_group_id'] = $groupId;
        }

        return $validated;
    }

    /**
     * @param  array<string, array{count: int, hint?: string}>  $targetRoles
     * @param  array<int, string>  $errors
     */
    private function validateTargetRole(mixed $role, array $targetRoles, string $key, array &$errors): ?string
    {
        if ($role === null || $role === '') {
            return null;
        }
        if (! is_string($role) || preg_match('/^[a-z][a-z0-9_]{0,63}$/', $role) !== 1) {
            $errors[] = "Step '{$key}' target_role must be a 1-64 character lowercase role name.";

            return null;
        }
        if (! array_key_exists($role, $targetRoles)) {
            $errors[] = "Step '{$key}' target_role '{$role}' is not declared in the plan target_roles.";

            return null;
        }

        return $role;
    }

    /**
     * @param  array<string, string>  $targetInputs
     * @param  array<string, array<string, string>>  $earlierOutputs
     * @param  array<string, bool>  $fanOutSteps
     * @param  array<int, string>  $errors
     */
    private function validateAggregateInputs(
        mixed $aggregateInputs,
        string $key,
        array $targetInputs,
        string $resolution,
        array $earlierOutputs,
        array $fanOutSteps,
        array $allStepKeys,
        array &$errors,
    ): ?array {
        if ($aggregateInputs === null || $aggregateInputs === []) {
            return null;
        }
        if (! is_array($aggregateInputs) || array_is_list($aggregateInputs)) {
            $errors[] = "Step '{$key}' aggregate_inputs must be an object.";

            return null;
        }
        $canonical = [];
        foreach ($aggregateInputs as $target => $spec) {
            if (! is_string($target) || preg_match('/^[a-z][a-z0-9_]{0,63}$/', $target) !== 1) {
                $errors[] = "Step '{$key}' aggregate_inputs has an invalid target field.";

                continue;
            }
            if ($resolution === 'author') {
                $targetType = $targetInputs[$target] ?? null;
                if ($targetType === null) {
                    $errors[] = "Step '{$key}' aggregate_inputs maps undeclared Blueprint input '{$target}'.";

                    continue;
                }
                if ($targetType !== 'array') {
                    $errors[] = "Step '{$key}' aggregate_inputs target '{$target}' must be an array input, not {$targetType}.";

                    continue;
                }
            }
            if (! is_array($spec) || array_is_list($spec) || ! array_key_exists('source', $spec)) {
                $errors[] = "Step '{$key}' aggregate_inputs '{$target}' must be an object with a 'source' key.";

                continue;
            }
            $unknown = array_diff(array_keys($spec), ['source']);
            if ($unknown !== []) {
                $errors[] = "Step '{$key}' aggregate_inputs '{$target}' contains unsupported fields: ".implode(', ', $unknown).'.';
            }
            $source = $spec['source'] ?? null;
            if (! is_string($source) || preg_match(self::AGGREGATE_PATTERN, $source, $m, PREG_UNMATCHED_AS_NULL) !== 1) {
                $errors[] = "Step '{$key}' aggregate_inputs '{$target}' source must be one exact fan-out reference: {{ steps.<key>.outputs[*].<field> }}.";

                continue;
            }
            $sourceStep = $m[1];
            $sourceOutput = $m[2];
            if (! array_key_exists($sourceStep, $earlierOutputs)) {
                $reason = in_array($sourceStep, $allStepKeys, true) ? 'a non-earlier step' : 'an unknown step';
                $errors[] = "Step '{$key}' aggregate_inputs '{$target}' references {$reason} '{$sourceStep}'.";

                continue;
            }
            if (empty($fanOutSteps[$sourceStep])) {
                $errors[] = "Step '{$key}' aggregate_inputs '{$target}' references '{$sourceStep}', which is not a fan-out step.";

                continue;
            }
            if (! array_key_exists($sourceOutput, $earlierOutputs[$sourceStep])) {
                $errors[] = "Step '{$key}' aggregate_inputs '{$target}' references undeclared fan-out output '{$sourceStep}.{$sourceOutput}'.";

                continue;
            }
            $canonical[$target] = $this->canonicalize(['source' => $source]);
        }

        return $canonical === [] ? null : $canonical;
    }

    /**
     * @param  array<string, array<string, string>>  $earlierOutputs
     * @param  array<string, bool>  $fanOutSteps
     * @param  array<int, string>  $errors
     */
    private function validateJoinOn(
        mixed $joinOn,
        string $key,
        array $earlierOutputs,
        array $fanOutSteps,
        array $allStepKeys,
        array &$errors,
    ): ?array {
        if ($joinOn === null || $joinOn === []) {
            return null;
        }
        if (! is_array($joinOn) || ! array_is_list($joinOn)) {
            $errors[] = "Step '{$key}' join_on must be a list of step keys.";

            return null;
        }
        $joined = [];
        $seen = [];
        foreach ($joinOn as $index => $joinedKey) {
            if (! is_string($joinedKey) || preg_match('/^[a-z][a-z0-9_]{1,63}$/', $joinedKey) !== 1) {
                $errors[] = "Step '{$key}' join_on entry ".($index + 1).' must be a valid step key.';

                continue;
            }
            if (in_array($joinedKey, $seen, true)) {
                $errors[] = "Step '{$key}' join_on references '{$joinedKey}' more than once.";

                continue;
            }
            $seen[] = $joinedKey;
            if (! array_key_exists($joinedKey, $earlierOutputs)) {
                $reason = in_array($joinedKey, $allStepKeys, true) ? 'a non-earlier step' : 'an unknown step';
                $errors[] = "Step '{$key}' join_on references {$reason} '{$joinedKey}'.";

                continue;
            }
            if (empty($fanOutSteps[$joinedKey])) {
                $errors[] = "Step '{$key}' join_on references '{$joinedKey}', which is not a fan-out step.";

                continue;
            }
            $joined[] = $joinedKey;
        }
        sort($joined, SORT_STRING);

        return $joined === [] ? null : $joined;
    }

    /**
     * @param  array<int, string>  $errors
     * @return array<string, int>|null
     */
    private function validateRetryPolicy(mixed $policy, string $key, array &$errors): ?array
    {
        if ($policy === null) {
            return null;
        }
        if (! is_array($policy) || array_is_list($policy)) {
            $errors[] = "Step '{$key}' retry_policy must be an object.";

            return null;
        }
        $unsupported = array_diff(array_keys($policy), ['max_attempts', 'backoff_seconds']);
        if ($unsupported !== []) {
            $errors[] = "Step '{$key}' retry_policy contains unsupported fields: ".implode(', ', $unsupported).'.';
        }
        $maxAttempts = $policy['max_attempts'] ?? null;
        if (! is_int($maxAttempts) || $maxAttempts < 1 || $maxAttempts > 5) {
            $errors[] = "Step '{$key}' retry_policy.max_attempts must be an integer between 1 and 5.";
            $maxAttempts = null;
        }
        $backoff = $policy['backoff_seconds'] ?? null;
        if (! is_int($backoff) || $backoff < 0 || $backoff > 3600) {
            $errors[] = "Step '{$key}' retry_policy.backoff_seconds must be an integer between 0 and 3600.";
            $backoff = null;
        }
        if ($maxAttempts === null || $backoff === null) {
            return null;
        }

        return ['backoff_seconds' => $backoff, 'max_attempts' => $maxAttempts];
    }

    /**
     * @param  array<int, string>  $errors
     * @return array<int, string>
     */
    private function validateProduces(mixed $produces, string $key, array &$errors): array
    {
        if (! is_array($produces) || (array_is_list($produces) === false && $produces !== [])) {
            $errors[] = "Step '{$key}' produces must be a list of output field names.";

            return [];
        }
        $fields = [];
        foreach ($produces as $field) {
            if (! is_string($field) || preg_match('/^[a-z][a-z0-9_]{0,63}$/', $field) !== 1) {
                $errors[] = "Step '{$key}' produces an invalid field name.";

                continue;
            }
            $fields[] = $field;
        }

        return array_values(array_unique($fields));
    }

    /**
     * @param  array<int, string>  $produces
     * @param  array<int, string>  $errors
     * @return array<string, mixed>
     */
    private function validateBlueprintSpec(mixed $spec, string $key, array $produces, array &$errors): array
    {
        if (! is_array($spec)) {
            $errors[] = "Step '{$key}' author steps require a blueprint_spec object.";
            $spec = [];
        }
        $name = $spec['name'] ?? null;
        if (! is_string($name) || preg_match('/^[a-z][a-z0-9-]{2,63}$/', $name) !== 1) {
            $errors[] = "Step '{$key}' blueprint_spec.name must use 3 to 64 lowercase letters, digits, or hyphens.";
            $name = '';
        }
        $label = $spec['label'] ?? null;
        if (! is_string($label) || trim($label) === '' || mb_strlen($label) > 128) {
            $errors[] = "Step '{$key}' blueprint_spec.label is required and must be at most 128 characters.";
            $label = $key;
        }
        $subPrompt = $spec['sub_prompt'] ?? null;
        if (! is_string($subPrompt) || mb_strlen(trim($subPrompt)) < 20 || mb_strlen($subPrompt) > 4000) {
            $errors[] = "Step '{$key}' blueprint_spec.sub_prompt must be 20 to 4000 characters.";
            $subPrompt = '';
        }
        $inputFields = $this->validateFieldTypeMap($spec['input_schema_fields'] ?? [], $key, 'input_schema_fields', $errors);
        $outputFields = $this->validateFieldTypeMap($spec['output_schema_fields'] ?? [], $key, 'output_schema_fields', $errors);

        foreach ($produces as $field) {
            if (! array_key_exists($field, $outputFields)) {
                $errors[] = "Step '{$key}' produces '{$field}', which must be declared in blueprint_spec.output_schema_fields.";
            }
        }

        return [
            'name' => $name,
            'label' => trim($label),
            'sub_prompt' => trim($subPrompt),
            'input_schema_fields' => $inputFields,
            'output_schema_fields' => $outputFields,
        ];
    }

    /**
     * @param  array<string, mixed>  $inputSchema
     * @param  array<string, array<string, string>>  $earlierOutputs
     * @param  array<string, string>  $targetInputs
     * @param  array<int, string>  $errors
     * @return array<string, mixed>
     */
    private function validateInputMapping(
        mixed $mapping,
        string $key,
        array $inputSchema,
        array $earlierOutputs,
        array $targetInputs,
        string $resolution,
        array &$errors,
    ): array {
        if (! is_array($mapping) || (array_is_list($mapping) && $mapping !== [])) {
            $errors[] = "Step '{$key}' input_mapping must be an object.";

            return [];
        }
        $canonical = [];
        foreach ($mapping as $target => $value) {
            if (! is_string($target) || preg_match('/^[a-z][a-z0-9_]{0,63}$/', $target) !== 1) {
                $errors[] = "Step '{$key}' input_mapping has an invalid target field.";

                continue;
            }
            if ($resolution === 'author' && $targetInputs !== [] && ! array_key_exists($target, $targetInputs)) {
                $errors[] = "Step '{$key}' maps undeclared Blueprint input '{$target}'.";
            }
            $targetType = $targetInputs[$target] ?? null;

            if (is_string($value) && preg_match('/\{\{/', $value) === 1) {
                $sourceType = $this->referenceType($value, $key, $inputSchema, $earlierOutputs, $errors);
                if ($sourceType !== null && $targetType !== null && ! $this->typesCompatible($sourceType, $targetType)) {
                    $errors[] = "Step '{$key}' input '{$target}' expects {$targetType}, but its mapping provides {$sourceType}.";
                }
                $canonical[$target] = $value;
            } elseif (is_scalar($value) || $value === null) {
                // A literal constant value is permitted.
                $canonical[$target] = $value;
            } else {
                $errors[] = "Step '{$key}' input '{$target}' must be a literal scalar or a single exact reference.";
            }
        }

        return $canonical;
    }

    /**
     * @param  array<string, mixed>  $inputSchema
     * @param  array<string, array<string, string>>  $earlierOutputs
     * @param  array<int, string>  $errors
     */
    private function referenceType(
        string $value,
        string $key,
        array $inputSchema,
        array $earlierOutputs,
        array &$errors,
    ): ?string {
        if (preg_match(self::WORKFLOW_INPUT_PATTERN, $value, $m) === 1) {
            $field = $m[1];
            $type = $inputSchema['properties'][$field]['type'] ?? null;
            if (! is_string($type)) {
                $errors[] = "Step '{$key}' references unknown workflow input '{$field}'.";

                return null;
            }

            return $type;
        }
        if (preg_match(self::STEP_OUTPUT_PATTERN, $value, $m) === 1) {
            [$sourceKey, $field] = [$m[1], $m[2]];
            if ($sourceKey === $key) {
                $errors[] = "Step '{$key}' cannot reference its own outputs.";

                return null;
            }
            if (! array_key_exists($sourceKey, $earlierOutputs)) {
                $errors[] = "Step '{$key}' references a non-earlier or unknown step '{$sourceKey}'.";

                return null;
            }
            $type = $earlierOutputs[$sourceKey][$field] ?? null;
            if (! is_string($type)) {
                $errors[] = "Step '{$key}' references undeclared output '{$sourceKey}.outputs.{$field}'.";

                return null;
            }

            return $type;
        }
        $errors[] = "Step '{$key}' must use one exact workflow.inputs or steps.<key>.outputs reference, without interpolation.";

        return null;
    }

    /**
     * @param  array<string, mixed>  $inputSchema
     * @param  array<string, array<string, string>>  $earlierOutputs
     * @param  array<int, string>  $errors
     * @return array<string, mixed>|null
     */
    private function validateCondition(
        mixed $condition,
        string $key,
        array $inputSchema,
        array $earlierOutputs,
        array &$errors,
    ): ?array {
        if ($condition === null) {
            return null;
        }
        if (! is_array($condition)) {
            $errors[] = "Step '{$key}' condition must be an object.";

            return null;
        }
        $allowed = ['source', 'operator', 'value'];
        $unsupported = array_diff(array_keys($condition), $allowed);
        if ($unsupported !== []) {
            $errors[] = "Step '{$key}' condition contains unsupported fields: ".implode(', ', $unsupported).'.';
        }
        $operator = $condition['operator'] ?? null;
        if (! in_array($operator, self::OPERATORS, true)) {
            $errors[] = "Step '{$key}' condition operator must be equals, not_equals, in, or not_in.";
        }
        $source = $condition['source'] ?? null;
        $sourceType = null;
        if (is_string($source)) {
            $sourceType = $this->referenceType($source, $key, $inputSchema, $earlierOutputs, $errors);
        } else {
            $errors[] = "Step '{$key}' condition source must be one exact Workflow reference.";
        }
        $value = $condition['value'] ?? null;
        $encoded = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($encoded === false || strlen($encoded) > 4096) {
            $errors[] = "Step '{$key}' condition comparison cannot exceed 4 KiB.";
        }
        if (in_array($operator, ['in', 'not_in'], true) && ! (is_array($value) && array_is_list($value))) {
            $errors[] = "Step '{$key}' condition value must be a list for in/not_in.";
        }
        if (in_array($operator, ['equals', 'not_equals'], true) && ! (is_scalar($value) || $value === null)) {
            $errors[] = "Step '{$key}' condition value must be a scalar for equals/not_equals.";
        }

        return [
            'source' => is_string($source) ? $source : '',
            'operator' => is_string($operator) ? $operator : 'equals',
            'value' => $value,
        ];
    }

    /**
     * @param  array<int, string>  $errors
     * @return array<string, string> field => type
     */
    private function validateFieldTypeMap(mixed $map, string $key, string $label, array &$errors): array
    {
        if (! is_array($map) || array_is_list($map)) {
            if ($map !== []) {
                $errors[] = "Step '{$key}' {$label} must be an object of field => type.";
            }

            return [];
        }
        $result = [];
        foreach ($map as $field => $type) {
            if (! is_string($field) || preg_match('/^[a-z][a-z0-9_]{0,63}$/', $field) !== 1) {
                $errors[] = "Step '{$key}' {$label} has an invalid field name.";

                continue;
            }
            if (preg_match(self::SENSITIVE_NAME, $field) === 1) {
                $errors[] = "Step '{$key}' {$label} field '{$field}' appears sensitive and cannot be part of a contract.";

                continue;
            }
            if (! is_string($type) || ! in_array($type, [...self::SCALAR_TYPES, ...self::CONTAINER_TYPES], true)) {
                $errors[] = "Step '{$key}' {$label} field '{$field}' must declare a supported type.";

                continue;
            }
            $result[$field] = $type;
        }

        return $result;
    }

    /**
     * @param  array<int, string>  $errors
     * @return array<string, mixed> a closed JSON Schema object
     */
    private function validateClosedSchema(mixed $schema, string $label, array &$errors): array
    {
        if (! is_array($schema)) {
            $errors[] = "The {$label} must be a closed JSON Schema object.";

            return ['type' => 'object', 'properties' => [], 'required' => [], 'additionalProperties' => false];
        }
        if (array_key_exists('type', $schema) && $schema['type'] !== 'object') {
            $errors[] = "The {$label} must declare type object.";
        }
        if (array_key_exists('additionalProperties', $schema) && $schema['additionalProperties'] !== false) {
            $errors[] = "The {$label} must set additionalProperties to false.";
        }
        $properties = $schema['properties'] ?? [];
        if (! is_array($properties) || (array_is_list($properties) && $properties !== [])) {
            $errors[] = "The {$label} properties must be an object.";
            $properties = [];
        }
        $cleanProperties = [];
        foreach ($properties as $field => $definition) {
            if (! is_string($field) || preg_match('/^[a-z][a-z0-9_]{0,63}$/', $field) !== 1) {
                $errors[] = "The {$label} has an invalid property name.";

                continue;
            }
            if (preg_match(self::SENSITIVE_NAME, $field) === 1) {
                $errors[] = "The {$label} property '{$field}' appears sensitive and cannot be a workflow input.";

                continue;
            }
            $type = is_array($definition) ? ($definition['type'] ?? null) : null;
            if (! is_string($type) || ! in_array($type, [...self::SCALAR_TYPES, ...self::CONTAINER_TYPES], true)) {
                $errors[] = "The {$label} property '{$field}' must declare a supported type.";

                continue;
            }
            $clean = ['type' => $type];
            if (is_string($definition['title'] ?? null)) {
                $clean['title'] = $definition['title'];
            }
            $cleanProperties[$field] = $clean;
        }
        $required = $schema['required'] ?? [];
        if (! is_array($required) || ! array_is_list($required)) {
            $required = [];
        }
        $required = array_values(array_filter(
            $required,
            fn (mixed $field) => is_string($field) && array_key_exists($field, $cleanProperties),
        ));

        return [
            'type' => 'object',
            'properties' => $cleanProperties,
            'required' => $required,
            'additionalProperties' => false,
        ];
    }

    private function typesCompatible(string $source, string $target): bool
    {
        if ($source === $target) {
            return true;
        }

        return $target === 'number' && $source === 'integer';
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
