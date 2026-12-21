<?php

namespace App\Services;

use Illuminate\Support\Str;

/**
 * Versioned catalogue of the deterministic automation contracts enforced in
 * application code: workflow step types, AI Day-2 actions, and the validators
 * that guard them. Entries are read from the validators themselves so the
 * catalogue cannot drift from what is actually enforced; this class only adds
 * the version and human-readable descriptions.
 */
class AutomationContractCatalog
{
    /** Bump whenever a step type, Day-2 action, or validator below is added, removed, or changes meaning. */
    public const VERSION = '1.0.0';

    public const WORKFLOW_VALIDATOR = 'blueprint-workflow-validator';

    public const MODULE_VALIDATOR = 'iac-module-selection';

    private const VALIDATORS = [
        self::WORKFLOW_VALIDATOR => [
            'label' => 'Blueprint workflow validator',
            'description' => 'Validates workflow step types, ordering, step configuration, embedded playbook safety, and secret references before a workflow is published or executed.',
        ],
        self::MODULE_VALIDATOR => [
            'label' => 'Approved IaC module selection',
            'description' => 'Rejects OpenTofu steps that do not select an indexed, approved module version matching the requested provider and operating system.',
        ],
    ];

    private const STEP_TYPE_DESCRIPTIONS = [
        'opentofu' => 'Provisions infrastructure from an indexed, approved OpenTofu module as the first workflow step.',
        'guest_ready' => 'Waits until the guest is reachable before configuration continues.',
        'ansible' => 'Configures the guest with an embedded playbook that is checked for forbidden content and stored secrets.',
        'condition' => 'Skips later steps based on an allowlisted workflow context field.',
        'health_check' => 'Verifies an HTTP path on the guest returns the expected status.',
        'notification' => 'Records an operator-facing message as a workflow job event.',
        'compensation' => 'Declares the delete-VM compensation that runs only on an explicit failure path.',
    ];

    /** The catalogue identity recorded as provenance on every projected record. */
    public function originVersion(): string
    {
        return 'automation-contracts@'.self::VERSION;
    }

    /** @return array<string, array{label: string, description: string}> */
    public function validators(): array
    {
        return self::VALIDATORS;
    }

    /** @return array<string, array{label: string, description: ?string, validator: string}> */
    public function workflowStepTypes(): array
    {
        return collect(BlueprintWorkflowValidator::TYPES)
            ->mapWithKeys(fn (string $type) => [$type => [
                'label' => Str::headline($type).' step',
                'description' => self::STEP_TYPE_DESCRIPTIONS[$type] ?? null,
                'validator' => self::WORKFLOW_VALIDATOR,
            ]])
            ->all();
    }

    /** @return array<string, array{label: string, engine: string, os_family: string}> */
    public function day2Actions(): array
    {
        return collect(AiDay2PlanValidator::actionEngines())
            ->map(fn (string $engine, string $action) => [
                'label' => Str::headline($action),
                'engine' => $engine,
                // AI Day-2 plans are generated and executed for Linux guests only.
                'os_family' => 'linux',
            ])
            ->all();
    }
}
