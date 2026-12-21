<?php

namespace App\Http\Controllers;

use App\Models\Blueprint;
use App\Models\BlueprintAiGeneration;
use App\Models\ProvisioningJob;
use App\Services\BlueprintCatalogueAccess;
use App\Services\BlueprintDefinitionValidator;
use App\Services\BlueprintDraftAssistant;
use App\Services\BlueprintSourceRedactor;
use App\Services\BlueprintSourceService;
use App\Services\BlueprintStudioValidationService;
use App\Support\Audit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class BlueprintStudioController extends Controller
{
    public function show(Request $request, Blueprint $blueprint, BlueprintSourceService $sources, BlueprintDraftAssistant $assistant, BlueprintCatalogueAccess $catalogueAccess)
    {
        $blueprint->load(['versions.creator', 'validationRuns.requester']);
        $source = $sources->fromBlueprint($blueprint);
        $baseSource = $this->baseSource($blueprint, $sources);
        $canInspectAiRequests = $this->can($request, 'blueprints.author');
        $aiGenerations = collect();
        if ($canInspectAiRequests) {
            $aiGenerations = $blueprint->aiGenerations()->with('user')->get();
            $visibleGenerationIds = $aiGenerations
                ->filter(fn (BlueprintAiGeneration $generation): bool => $generation->llm_request_snapshot !== null)
                ->pluck('id')
                ->values()
                ->all();
            if ($visibleGenerationIds !== []) {
                Audit::record('blueprint.ai_generation_requests_viewed', $blueprint, null, [
                    'generation_ids' => $visibleGenerationIds,
                    'surface' => 'blueprint_studio',
                ]);
            }
        }

        return view('blueprints.studio', [
            'blueprint' => $blueprint,
            'source' => $source,
            'sourceJson' => $sources->pretty($source),
            'schemaJson' => $sources->pretty($blueprint->schema ?? []),
            'outputSchemaJson' => $sources->pretty($blueprint->output_schema ?? app(BlueprintDefinitionValidator::class)->emptyOutputSchema()),
            'defaultsJson' => $sources->prettyObject($blueprint->defaults),
            'uiHintsJson' => $sources->prettyObject($blueprint->ui_hints),
            'workflowJson' => $sources->pretty($blueprint->workflow_definition ?? ['version' => 1, 'steps' => []]),
            'maintenanceJson' => $sources->pretty($blueprint->maintenance_actions ?? []),
            'changes' => $baseSource ? $sources->changes($baseSource, $source) : [],
            'canManage' => $this->can($request, 'blueprints.author'),
            'canPublish' => $this->can($request, 'blueprints.publish'),
            'eligibleCatalogueGroups' => $catalogueAccess->eligibleGroups($blueprint, $request->user()),
            'authoring' => $assistant->configuration(),
            'canInspectAiRequests' => $canInspectAiRequests,
            'aiGenerations' => $aiGenerations,
        ]);
    }

    public function update(Request $request, Blueprint $blueprint, BlueprintSourceService $sources)
    {
        abort_unless($this->can($request, 'blueprints.author'), 403);
        abort_unless($blueprint->status === 'draft', 409, 'Published source is immutable. Create a new draft before editing.');
        $data = $request->validate([
            'revision' => ['required', 'integer', 'min:1'],
            'label' => ['required', 'string', 'max:128'],
            'category' => ['required', 'string', 'max:64'],
            'description' => ['nullable', 'string', 'max:2000'],
            'icon' => ['nullable', 'string', 'max:50'],
            'requires_approval' => ['nullable', 'boolean'],
            'day2_actions' => ['nullable', 'array'],
            'day2_actions.*' => [Rule::in(['start', 'stop', 'restart', 'delete', 'sync', 'console'])],
            'schema' => ['required', 'string', 'max:100000'],
            'output_schema' => ['nullable', 'string', 'max:100000'],
            'defaults' => ['required', 'string', 'max:50000'],
            'ui_hints' => ['required', 'string', 'max:50000'],
            'workflow_definition' => ['nullable', 'string', 'max:100000'],
            'maintenance_actions' => ['nullable', 'string', 'max:200000'],
        ]);
        $data['output_schema'] ??= $sources->pretty(
            $blueprint->output_schema ?? app(BlueprintDefinitionValidator::class)->emptyOutputSchema()
        );
        $validated = $sources->validateEditable($data);

        DB::transaction(function () use ($blueprint, $data, $validated, $request, $sources) {
            $locked = Blueprint::query()->lockForUpdate()->findOrFail($blueprint->id);
            if ((int) $locked->revision !== (int) $data['revision']) {
                throw ValidationException::withMessages([
                    'revision' => 'This draft was changed by another editor. Reload Studio before applying your changes.',
                ]);
            }
            $beforeChecksum = $sources->checksum($sources->fromBlueprint($locked));
            $locked->fill([
                'label' => $data['label'],
                'category' => $data['category'],
                'description' => $data['description'] ?? null,
                'icon' => $data['icon'] ?? 'bi-box',
                'requires_approval' => $request->boolean('requires_approval'),
                'day2_actions' => array_values($data['day2_actions'] ?? []),
                'schema' => $validated['schema'],
                'output_schema' => $validated['outputSchema'],
                'defaults' => $validated['defaults'],
                'ui_hints' => $validated['uiHints'],
                'workflow_definition' => $validated['workflow'],
                'maintenance_actions' => $validated['maintenance'],
                'revision' => $locked->revision + 1,
                'validation_status' => 'stale',
                'validated_at' => null,
                'validated_by' => null,
                'last_edited_by' => $request->user()->id,
            ]);
            $afterSource = $sources->fromBlueprint($locked);
            $locked->bundle_checksum = $sources->checksum($afterSource);
            $locked->save();
            Audit::record('blueprint.studio_source_updated', $locked, null, [
                'revision' => $locked->revision,
                'before_checksum' => $beforeChecksum,
                'after_checksum' => $locked->bundle_checksum,
                'sections' => ['metadata', 'schema', 'output_schema', 'defaults', 'ui_hints', 'workflow_definition', 'maintenance_actions'],
            ]);
        });

        return redirect()->route('blueprints.studio', $blueprint)->with('success', 'Draft source saved. Validation is now stale until the updated revision is checked.');
    }

    public function validateDraft(Request $request, Blueprint $blueprint, BlueprintStudioValidationService $validator)
    {
        abort_unless($this->can($request, 'blueprints.validate'), 403);
        abort_unless($blueprint->status === 'draft', 409, 'Only an editable draft can receive a publication validation run.');
        $run = $validator->run($blueprint, $request->user());
        Audit::record('blueprint.studio_validated', $blueprint, null, [
            'validation_run_id' => $run->id,
            'revision' => $run->blueprint_revision,
            'bundle_checksum' => $run->bundle_checksum,
            'status' => $run->status,
        ]);

        return redirect()->route('blueprints.studio', $blueprint)->with(
            $run->status === 'passed' ? 'success' : 'error',
            $run->status === 'passed' ? 'All provisioning and maintenance workflows passed validation.' : 'Validation failed. Review the checks in Studio.'
        );
    }

    public function aiProposal(Request $request, Blueprint $blueprint, BlueprintDraftAssistant $assistant, BlueprintSourceService $sources)
    {
        abort_unless($this->can($request, 'blueprints.author'), 403);
        abort_unless($blueprint->status === 'draft', 409, 'AI proposals can only be applied to an editable draft.');
        $data = $request->validate(['prompt' => ['required', 'string', 'min:20', 'max:4000']]);
        if (preg_match('/BEGIN (?:RSA |OPENSSH )?PRIVATE KEY|\bpassword\s*[:=]\s*\S+/i', $data['prompt']) === 1) {
            throw ValidationException::withMessages(['prompt' => 'Do not include passwords or private keys. Refer to a vault secret by name instead.']);
        }
        $configuration = $assistant->configuration();
        $generation = BlueprintAiGeneration::create([
            'blueprint_id' => $blueprint->id,
            'user_id' => $request->user()->id,
            'generator' => $configuration['driver'] === 'deepseek' ? 'deepseek_api' : ($configuration['driver'] === 'gateway' ? 'configured_llm_service' : 'safe_local_assistant'),
            'model' => $configuration['model'],
            'prompt_sha256' => hash('sha256', $data['prompt']),
            'status' => 'running',
        ]);

        try {
            $result = $assistant->revise(
                $data['prompt'],
                $sources->fromBlueprint($blueprint),
                $blueprint->provider,
                'linux',
                $request->user(),
                [
                    'type' => 'blueprint_revision',
                    'id' => (string) $blueprint->id,
                    'label' => $blueprint->label.' Blueprint revision',
                ],
                function (array $snapshot, string $checksum) use ($generation): void {
                    $generation->update([
                        'llm_request_snapshot' => $snapshot,
                        'llm_request_checksum' => $checksum,
                    ]);
                },
            );
            $generation->update([
                'generator' => $result['generator'],
                'model' => $result['model'],
                'knowledge_source_ids' => collect($result['knowledge_sources'])->pluck('id')->all(),
                'iac_module_refs' => $result['iac_modules'],
                'output_checksum' => $result['output_checksum'],
                'llm_request_snapshot' => $result['llm_request_snapshot'],
                'llm_request_checksum' => $result['llm_request_checksum'],
                'status' => 'succeeded',
            ]);
        } catch (ValidationException $exception) {
            $generation->update(['status' => 'failed', 'validation_errors' => ['generation' => [$exception->getMessage()]]]);

            return response()->json([
                'message' => 'The AI revision proposal did not pass Blueprint validation.',
                'errors' => $exception->errors(),
            ], 422);
        } catch (\Throwable $exception) {
            report($exception);
            $generation->update(['status' => 'failed', 'validation_errors' => ['generation' => ['The configured AI service could not create a proposal.']]]);

            return response()->json([
                'message' => 'The configured AI service could not create a proposal. Please retry shortly.',
                'errors' => ['prompt' => ['Proposal generation failed before a valid draft was returned.']],
            ], 502);
        }

        $draft = $result['draft'];
        $proposal = [
            'label' => $draft['label'] ?? $blueprint->label,
            'category' => $draft['category'] ?? $blueprint->category,
            'description' => $draft['description'] ?? $blueprint->description,
            'icon' => $draft['icon'] ?? $blueprint->icon,
            'requires_approval' => (bool) ($draft['requires_approval'] ?? $blueprint->requires_approval),
            'schema' => $draft['schema'] ?? $blueprint->schema,
            'output_schema' => $draft['output_schema'] ?? $blueprint->output_schema ?? app(BlueprintDefinitionValidator::class)->emptyOutputSchema(),
            'defaults' => $draft['defaults'] ?? $blueprint->defaults,
            'ui_hints' => $draft['ui_hints'] ?? $blueprint->ui_hints,
            'day2_actions' => $draft['day2_actions'] ?? $blueprint->day2_actions,
            'workflow_definition' => $draft['workflow_definition'] ?? $blueprint->workflow_definition,
            'maintenance_actions' => $draft['maintenance_actions'] ?? $blueprint->maintenance_actions,
        ];
        $changedSections = collect($proposal)
            ->filter(fn (mixed $value, string $field): bool => $sources->checksum(['value' => $value]) !== $sources->checksum(['value' => $blueprint->{$field}]))
            ->keys()
            ->values()
            ->all();

        if ($changedSections === [] || $changedSections !== $result['changed_sections']) {
            $generation->update([
                'status' => 'failed',
                'validation_errors' => ['proposal' => ['The generated proposal change manifest did not match the Blueprint source diff.']],
            ]);

            return response()->json([
                'message' => 'The AI revision could not be reconciled with the current Blueprint source.',
                'errors' => ['prompt' => ['No exact, reviewable Blueprint source change was returned.']],
            ], 422);
        }
        $proposalChanges = collect($changedSections)->map(fn (string $section): array => [
            'section' => $section,
            'before' => $blueprint->{$section},
            'after' => $proposal[$section],
        ])->all();

        Audit::record('blueprint.studio_ai_proposal_generated', $blueprint, null, [
            'generation_id' => $generation->id,
            'generator' => $result['generator'],
            'model' => $result['model'],
            'prompt_sha256' => $generation->prompt_sha256,
            'output_checksum' => $result['output_checksum'],
            'iac_module_refs' => $generation->iac_module_refs,
        ]);

        return response()->json([
            'proposal' => $proposal,
            'changed_sections' => $changedSections,
            'proposal_changes' => $proposalChanges,
            'change_summary' => $result['change_summary'],
            'generator' => $result['generator'],
            'model' => $result['model'],
            'advisories' => $result['advisories'],
            'iac_modules' => $result['iac_modules'],
            'standards_applied' => $result['standards_applied'],
            'retrieval_event_url' => isset($result['retrieval_event_id'])
                ? route('automation-knowledge.retrievals.show', $result['retrieval_event_id'])
                : null,
            'notice' => 'This is an unsaved proposal. Review the changed source, then explicitly save and validate it.',
        ]);
    }

    public function versionSource(Request $request, Blueprint $blueprint, string $version, BlueprintSourceService $sources)
    {
        $snapshot = $blueprint->versions()->where('version', $version)->firstOrFail();
        $snapshot->setRelation('blueprint', $blueprint);

        return view('blueprints.version-source', [
            'blueprint' => $blueprint,
            'version' => $snapshot,
            'sourceJson' => $sources->pretty($sources->fromVersion($snapshot)),
        ]);
    }

    public function jobSource(Request $request, ProvisioningJob $job, BlueprintSourceRedactor $redactor)
    {
        $job->load(['virtualMachine.group.members', 'requestSnapshot.blueprint']);
        $this->authorize('view', $job->virtualMachine);
        abort_unless($job->requestSnapshot, 404, 'This job has no immutable request snapshot.');
        $snapshot = $job->requestSnapshot;
        $source = $redactor->redact([
            'blueprint' => ['id' => $snapshot->blueprint_id, 'version' => $snapshot->blueprint_version],
            'workflow_checksum' => $snapshot->workflow_checksum,
            'request_params' => $snapshot->request_params,
            'output_schema' => $snapshot->output_schema,
            'workflow_definition' => $snapshot->workflow_definition,
            'effective_policy' => $snapshot->effective_policy,
            'approval_required' => $snapshot->approval_required,
        ]);

        Audit::record('job.source_viewed', $job, null, ['request_snapshot_id' => $snapshot->id, 'workflow_checksum' => $snapshot->workflow_checksum]);

        return view('jobs.source', compact('job', 'snapshot', 'source'));
    }

    private function baseSource(Blueprint $blueprint, BlueprintSourceService $sources): ?array
    {
        if (! $blueprint->base_version) {
            return null;
        }
        $version = $blueprint->versions->firstWhere('version', $blueprint->base_version);
        if (! $version) {
            return null;
        }
        $version->setRelation('blueprint', $blueprint);

        return $sources->fromVersion($version);
    }

    private function can(Request $request, string $permission): bool
    {
        return $request->user()->hasPermission($permission);
    }
}
