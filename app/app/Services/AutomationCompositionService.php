<?php

namespace App\Services;

use App\Models\AutomationCompositionPlan;
use App\Models\AutomationCompositionPlanStep;
use App\Models\AutomationWorkflow;
use App\Models\AutomationWorkflowVersion;
use App\Models\Blueprint;
use App\Models\BlueprintAiGeneration;
use App\Models\User;
use App\Support\Audit;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Executes an approved Automation Composition Plan: it verifies reused Blueprints,
 * authors any missing ones to the plan's exact declared contract, then assembles
 * and publishes an immutable product Workflow. Every published artifact goes
 * through the existing governed Blueprint and Workflow publication services, so
 * the Composer never bypasses validation, immutability, or audit.
 */
class AutomationCompositionService
{
    public function __construct(
        private readonly BlueprintCapabilityIndex $capabilities,
        private readonly BlueprintDraftAssistant $assistant,
        private readonly AutomationWorkflowPublicationService $publication,
    ) {}

    public function approve(AutomationCompositionPlan $plan, User $user): AutomationCompositionPlan
    {
        $this->authorize($user);
        if ($plan->status !== AutomationCompositionPlan::PLAN_READY) {
            $this->fail('Only a ready composition plan can be approved.');
        }
        $plan->update([
            'status' => AutomationCompositionPlan::APPROVED,
            'approved_by' => $user->id,
            'approved_at' => now(),
        ]);
        Audit::record('automation_composition.plan_approved', $plan, null, [
            'plan_checksum' => $plan->plan_checksum,
        ]);

        return $plan->fresh();
    }

    public function execute(AutomationCompositionPlan $plan, User $user): AutomationCompositionPlan
    {
        $this->authorize($user);
        if ($plan->status === AutomationCompositionPlan::PUBLISHED) {
            return $plan;
        }
        if (! in_array($plan->status, [AutomationCompositionPlan::APPROVED, AutomationCompositionPlan::EXECUTING], true)) {
            $this->fail('Only an approved composition plan can be built.');
        }

        $plan->update(['status' => AutomationCompositionPlan::EXECUTING, 'error' => null]);
        $plan->load('steps');

        try {
            // 1. Resolve or author each step's immutable Blueprint version. This
            // runs outside the assembly transaction because authoring may call an
            // external model; each resolved version is persisted so a retry is
            // idempotent and never re-authors a completed step.
            foreach ($plan->steps as $step) {
                if (in_array($step->status, [
                    AutomationCompositionPlanStep::RESOLVED,
                    AutomationCompositionPlanStep::PUBLISHED,
                ], true)) {
                    continue;
                }
                $step->resolution === AutomationCompositionPlanStep::REUSE
                    ? $this->resolveReuse($plan, $step)
                    : $this->authorStep($plan, $step, $user);
            }

            // A high-risk authored Blueprint pauses the build for explicit human
            // review before it is published and pinned into the Workflow.
            if ($plan->steps()->where('status', AutomationCompositionPlanStep::AWAITING_REVIEW)->exists()) {
                $plan->update(['status' => AutomationCompositionPlan::AWAITING_REVIEW, 'error' => null]);
                Audit::record('automation_composition.review_required', $plan->fresh(), null, [
                    'plan_checksum' => $plan->plan_checksum,
                ]);

                return $plan->fresh();
            }

            // 2. Assemble and publish the Workflow in one transaction so a
            // publication failure leaves no partial draft behind.
            $published = DB::transaction(function () use ($plan, $user) {
                $version = $this->assemble($plan, $user);

                return $this->publication->publish(
                    $version,
                    $user,
                    'Composed by the AI Workflow Composer from plan #'.$plan->id.'.',
                );
            });
        } catch (ValidationException $exception) {
            $this->failPlan($plan, implode(' ', collect($exception->errors())->flatten()->all()));

            return $plan->fresh();
        } catch (Throwable $exception) {
            $this->failPlan($plan, $exception->getMessage());

            return $plan->fresh();
        }

        $plan->update([
            'status' => AutomationCompositionPlan::PUBLISHED,
            'automation_workflow_id' => $published->automation_workflow_id,
            'automation_workflow_version_id' => $published->id,
            'error' => null,
        ]);
        Audit::record('automation_composition.workflow_published', $plan->fresh(), null, [
            'automation_workflow_id' => $published->automation_workflow_id,
            'automation_workflow_version_id' => $published->id,
            'plan_checksum' => $plan->plan_checksum,
        ]);

        return $plan->fresh();
    }

    private function resolveReuse(AutomationCompositionPlan $plan, AutomationCompositionPlanStep $step): void
    {
        $step_json = $step->step_json;
        $versionId = (int) ($step_json['blueprint']['blueprint_version_id'] ?? 0);
        $resolved = $this->capabilities->resolve($versionId, $plan->provider);
        if (! $resolved) {
            $this->fail("Step '{$step->step_key}' reuses Blueprint version #{$versionId}, which is not a reusable published {$plan->provider} Blueprint.");
        }
        foreach ($step_json['produces'] ?? [] as $field) {
            if (! array_key_exists($field, $resolved['outputs'])) {
                $this->fail("Step '{$step->step_key}' expects output '{$field}', which the reused Blueprint does not declare.");
            }
        }
        $step->update([
            'blueprint_id' => $resolved['blueprint_id'],
            'blueprint_version_id' => $resolved['blueprint_version_id'],
            'status' => AutomationCompositionPlanStep::RESOLVED,
            'error' => null,
        ]);
    }

    private function authorStep(AutomationCompositionPlan $plan, AutomationCompositionPlanStep $step, User $user): void
    {
        $spec = $step->step_json['blueprint_spec'] ?? [];
        $inputSchema = $this->closedSchema($spec['input_schema_fields'] ?? []);
        $outputSchema = $this->closedSchema(
            $spec['output_schema_fields'] ?? [],
            array_keys($spec['output_schema_fields'] ?? []),
        );
        $subPrompt = $this->authoringPrompt($spec);

        $step->update(['status' => AutomationCompositionPlanStep::AUTHORING, 'error' => null]);
        $configuration = $this->assistant->configuration();
        $generation = BlueprintAiGeneration::create([
            'user_id' => $user->id,
            'generator' => match ($configuration['driver']) {
                'deepseek' => 'deepseek_api',
                'gateway' => 'configured_llm_service',
                default => 'safe_local_assistant',
            },
            'model' => $configuration['model'],
            'prompt_sha256' => hash('sha256', $subPrompt),
            'status' => 'running',
        ]);

        try {
            $result = $this->assistant->generate(
                $subPrompt,
                $plan->provider,
                $plan->os_family,
                $user,
                requestRecorder: function (array $snapshot, string $checksum) use ($generation): void {
                    $generation->update([
                        'llm_request_snapshot' => $snapshot,
                        'llm_request_checksum' => $checksum,
                    ]);
                },
            );
        } catch (Throwable $exception) {
            $generation->update(['status' => 'failed', 'validation_errors' => ['generation' => [$exception->getMessage()]]]);
            $step->update(['status' => AutomationCompositionPlanStep::FAILED, 'error' => $exception->getMessage()]);
            $this->fail("Step '{$step->step_key}' Blueprint could not be authored: ".$exception->getMessage());
        }

        $draft = $result['draft'];
        $name = $spec['name'];
        $highRisk = (bool) ($step->step_json['approval_required'] ?? false);
        $blueprint = Blueprint::where('name', $name)->first();
        $version = $blueprint?->requestableVersion();
        if (! $blueprint) {
            $blueprint = new Blueprint(['name' => $name]);
            $blueprint->fill([
                'label' => $spec['label'],
                'category' => 'Composed Workflows',
                'description' => Str::limit($spec['sub_prompt'] ?? $spec['label'], 2000, ''),
                'version' => '1.0.0',
                'status' => 'draft',
                'provider' => $plan->provider,
                'icon' => 'bi-magic',
                'requires_approval' => $highRisk,
                'schema' => $inputSchema,
                'output_schema' => $outputSchema,
                'defaults' => [],
                'ui_hints' => ['order' => array_keys($inputSchema['properties'])],
                'day2_actions' => [],
                'workflow_definition' => $draft['workflow_definition'],
                'governance_required' => true,
                'catalogue_review_required' => true,
                'draft_contributors' => [$user->id],
                'last_edited_by' => $user->id,
            ]);
            $blueprint->save();
        } elseif ($blueprint->provider !== $plan->provider || $blueprint->status === 'retired'
            || ($version?->schema ?? $blueprint->schema) != $inputSchema
            || ($version?->output_schema ?? $blueprint->output_schema) != $outputSchema) {
            $this->fail("Blueprint '{$name}' already exists with a different contract or lifecycle state.");
        }

        if (! $version || $version->approved_review_id === null) {
            $this->recordGeneration($generation, $result, $blueprint->id);
            $step->update([
                'blueprint_id' => $blueprint->id,
                'blueprint_ai_generation_id' => $generation->id,
                'status' => AutomationCompositionPlanStep::AWAITING_REVIEW,
                'error' => null,
            ]);

            return;
        }

        $this->recordGeneration($generation, $result, $version->blueprint_id);
        $step->update([
            'blueprint_id' => $version->blueprint_id,
            'blueprint_version_id' => $version->id,
            'blueprint_ai_generation_id' => $generation->id,
            'status' => AutomationCompositionPlanStep::PUBLISHED,
            'error' => null,
        ]);
    }

    /**
     * Attach an independently approved Blueprint to the composition, releasing the
     * step and returning the plan to the approved state once every held step has
     * been reviewed so the build can be resumed.
     */
    public function reviewAndPublish(
        AutomationCompositionPlan $plan,
        AutomationCompositionPlanStep $step,
        User $user,
    ): AutomationCompositionPlan {
        $this->authorize($user);
        if ($plan->status !== AutomationCompositionPlan::AWAITING_REVIEW) {
            $this->fail('Only a plan awaiting review has Blueprints to publish.');
        }
        if ($step->status !== AutomationCompositionPlanStep::AWAITING_REVIEW || ! $step->blueprint_id) {
            $this->fail('That step is not awaiting Blueprint review.');
        }
        $blueprint = Blueprint::findOrFail($step->blueprint_id);
        $version = $blueprint->requestableVersion();
        if (! $version || $version->approvedReview?->status !== 'approved') {
            $this->fail('Validate and submit the Blueprint in Studio or Catalogue Adoption. An independent reviewer must approve it before the composition can continue.');
        }
        $spec = $step->step_json['blueprint_spec'] ?? [];
        if ($version->schema != $this->closedSchema($spec['input_schema_fields'] ?? [])
            || $version->output_schema != $this->closedSchema($spec['output_schema_fields'] ?? [], array_keys($spec['output_schema_fields'] ?? []))) {
            $this->fail('The approved Blueprint contract changed. Regenerate the composition plan.');
        }
        $step->update([
            'blueprint_version_id' => $version->id,
            'status' => AutomationCompositionPlanStep::PUBLISHED,
            'error' => null,
        ]);
        Audit::record('automation_composition.blueprint_reviewed', $step->fresh(), null, [
            'automation_composition_plan_id' => $plan->id,
            'blueprint_id' => $blueprint->id,
            'blueprint_version_id' => $version->id,
        ]);

        if (! $plan->steps()->where('status', AutomationCompositionPlanStep::AWAITING_REVIEW)->exists()) {
            $plan->update(['status' => AutomationCompositionPlan::APPROVED]);
        }

        return $plan->fresh();
    }

    private function recordGeneration(BlueprintAiGeneration $generation, array $result, ?int $blueprintId): void
    {
        $generation->update([
            'blueprint_id' => $blueprintId,
            'generator' => $result['generator'],
            'model' => $result['model'],
            'knowledge_source_ids' => collect($result['knowledge_sources'] ?? [])->pluck('id')->all(),
            'iac_module_refs' => $result['iac_modules'] ?? [],
            'output_checksum' => $result['output_checksum'] ?? null,
            'llm_request_snapshot' => $result['llm_request_snapshot'] ?? null,
            'llm_request_checksum' => $result['llm_request_checksum'] ?? null,
            'status' => 'succeeded',
        ]);
    }

    private function assemble(AutomationCompositionPlan $plan, User $user): AutomationWorkflowVersion
    {
        $definition = $plan->plan_json;
        $workflow = AutomationWorkflow::firstOrCreate(
            ['name' => $definition['workflow']['name']],
            [
                'label' => $definition['workflow']['label'],
                'description' => $plan->goal,
                'version' => 1,
                'status' => 'draft',
                'created_by' => $user->id,
                'updated_by' => $user->id,
            ],
        );

        $version = $workflow->versions()->create([
            'version' => (int) $workflow->versions()->max('version') + 1,
            'status' => AutomationWorkflowVersion::DRAFT,
            'input_schema' => $definition['workflow']['input_schema'],
            'target_roles' => $definition['target_roles'] ?? null,
            'definition_checksum' => str_repeat('0', 64),
            'created_by' => $user->id,
        ]);

        foreach ($plan->steps()->orderBy('sequence')->get() as $step) {
            $step_json = $step->step_json;
            $version->steps()->create([
                'blueprint_version_id' => $step->blueprint_version_id,
                'step_key' => $step_json['step_key'],
                'name' => $step_json['name'],
                'sequence' => $step_json['sequence'],
                'input_mapping' => $step_json['input_mapping'] ?? [],
                'condition' => $step_json['condition'] ?? null,
                'retry_policy' => $step_json['retry_policy'] ?? null,
                'timeout_seconds' => $step_json['timeout_seconds'] ?? null,
                'approval_required' => (bool) ($step_json['approval_required'] ?? false),
                'execution_target' => ($step_json['target_role'] ?? null) ?: 'selected_vm',
                'target_role' => $step_json['target_role'] ?? null,
                'fan_out' => (bool) ($step_json['fan_out'] ?? false),
                'aggregate_inputs' => $step_json['aggregate_inputs'] ?? null,
                'join_on' => $step_json['join_on'] ?? null,
            ]);
        }

        return $version;
    }

    private function authoringPrompt(array $spec): string
    {
        $outputs = collect($spec['output_schema_fields'] ?? [])
            ->map(fn (string $type, string $field) => "{$field} ({$type})")
            ->values()
            ->implode(', ');
        $prompt = (string) ($spec['sub_prompt'] ?? '');
        $prompt .= "\n\nThis Blueprint runs against an existing VM; do not provision or destroy infrastructure.";
        if ($outputs !== '') {
            $prompt .= " It must publish intellicon_outputs containing exactly these fields: {$outputs}.";
        }

        return $prompt;
    }

    /**
     * @param  array<string, string>  $fields  field => type
     * @param  array<int, string>  $required
     * @return array<string, mixed>
     */
    private function closedSchema(array $fields, array $required = []): array
    {
        $properties = [];
        foreach ($fields as $field => $type) {
            $properties[$field] = ['type' => $type];
        }

        return [
            'type' => 'object',
            'properties' => $properties,
            'required' => array_values($required),
            'additionalProperties' => false,
        ];
    }

    private function authorize(User $user): void
    {
        if (! $user->hasPermission('*')) {
            throw new AuthorizationException('Only administrators can build composed Workflows.');
        }
    }

    private function failPlan(AutomationCompositionPlan $plan, string $message): void
    {
        $plan->update(['status' => AutomationCompositionPlan::FAILED, 'error' => $message]);
        Audit::record('automation_composition.build_failed', $plan->fresh(), null, ['error' => $message]);
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['automation_composition' => $message]);
    }
}
