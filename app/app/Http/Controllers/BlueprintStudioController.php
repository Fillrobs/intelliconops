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
use App\Services\BlueprintIacProjectionService;
use App\Services\BlueprintStudioValidationService;
use App\Services\IacModuleCatalog;
use App\Services\IacModuleSourceService;
use App\Support\Audit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class BlueprintStudioController extends Controller
{
    public function moduleSource(Request $request, Blueprint $blueprint, BlueprintSourceService $sources, IacModuleSourceService $modules)
    {
        $this->requireProjectionPermission($request);
        $data = $request->validate(['module_key' => ['required', 'string', 'max:128'], 'module_version' => ['required', 'string', 'max:32']]);
        $version = $blueprint->status === 'draft' ? null : $blueprint->currentVersion;
        $spec = ($version?->source_bundle !== null ? $sources->fromVersion($version) : $sources->fromBlueprint($blueprint))['spec'];
        app(IacModuleCatalog::class)->validateSelection($data['module_key'], $data['module_version'], $spec['provider']);
        $editable = $blueprint->status === 'draft' && $this->can($request, 'blueprints.author') && ! $blueprint->hasPendingReview();
        $expected = null;
        if (! $editable) {
            $step = collect(IacModuleSourceService::moduleSteps($spec))->first(fn ($step) => $step['config']['module_key'] === $data['module_key'] && $step['config']['module_version'] === $data['module_version']);
            $expected = $step['config']['module_source_checksum'] ?? null;
            abort_unless(IacModuleSourceService::validChecksum($expected), 409, 'Historical module bytes were not pinned for this version.');
        }
        try {
            return response()->json($modules->read($data['module_key'], $data['module_version'], $expected))->header('Cache-Control', 'no-store');
        } catch (\RuntimeException $exception) {
            abort(409, $exception->getMessage());
        }
    }

    public function show(Request $request, Blueprint $blueprint, BlueprintSourceService $sources, BlueprintDraftAssistant $assistant, BlueprintCatalogueAccess $catalogueAccess, BlueprintIacProjectionService $iacProjection)
    {
        $blueprint->load(['versions.creator', 'validationRuns.requester']);
        $version = $blueprint->status === 'draft' ? null : $blueprint->currentVersion;
        $source = $version?->source_bundle !== null ? $sources->fromVersion($version) : $sources->fromBlueprint($blueprint);
        $spec = $source['spec'];
        $openTofuProjection = $version
            ? $iacProjection->forVersion($version, $source)
            : $iacProjection->forDraft($blueprint, $source);
        $baseSource = $this->baseSource($blueprint, $sources);
        $pendingReview = $blueprint->changeReviews()->where('status', 'pending')->first();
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
            'schemaJson' => $sources->pretty($spec['schema']),
            'outputSchemaJson' => $sources->pretty($spec['output_schema']),
            'defaultsJson' => $sources->prettyObject($spec['defaults']),
            'uiHintsJson' => $sources->prettyObject($spec['ui_hints']),
            'workflowJson' => $sources->pretty($spec['workflow_definition'] ?? ['version' => 1, 'steps' => []]),
            'maintenanceJson' => $sources->pretty($spec['maintenance_actions']),
            'changes' => $baseSource ? $sources->changes($baseSource, $source) : [],
            'canManage' => $this->can($request, 'blueprints.author') && ! $pendingReview,
            'canSubmit' => $this->can($request, 'blueprints.author') && $this->can($request, 'blueprints.submit') && ! $pendingReview,
            'canValidate' => $this->can($request, 'blueprints.validate') && ! $pendingReview,
            'pendingReview' => $pendingReview,
            'latestReview' => $blueprint->changeReviews()->first(),
            'sourceChecksum' => $sources->checksum($source),
            'iacModules' => app(IacModuleCatalog::class)->retrieve($blueprint->provider)->values(),
            'canPublish' => $this->can($request, 'blueprints.publish'),
            'eligibleCatalogueGroups' => $catalogueAccess->eligibleGroups($blueprint, $request->user()),
            'authoring' => $assistant->configuration(),
            'canInspectAiRequests' => $canInspectAiRequests,
            'aiGenerations' => $aiGenerations,
            'openTofuProjection' => $openTofuProjection,
            'latestValidation' => $blueprint->validationRuns->first(),
        ]);
    }

    public function versionModuleSource(Request $request, Blueprint $blueprint, string $version, BlueprintSourceService $sources, IacModuleSourceService $modules)
    {
        $this->requireProjectionPermission($request);
        $snapshot = $blueprint->versions()->where('version', $version)->firstOrFail();
        $snapshot->setRelation('blueprint', $blueprint);
        $spec = $sources->fromVersion($snapshot)['spec'];
        $data = $request->validate([
            'module_key' => ['required', 'string', 'max:128'],
            'module_version' => ['required', 'string', 'max:32'],
        ]);
        app(IacModuleCatalog::class)->validateSelection($data['module_key'], $data['module_version'], $spec['provider']);
        $step = collect(IacModuleSourceService::moduleSteps($spec))->first(fn ($step) =>
            $step['config']['module_key'] === $data['module_key']
            && $step['config']['module_version'] === $data['module_version']);
        $expected = $step['config']['module_source_checksum'] ?? null;
        abort_unless(IacModuleSourceService::validChecksum($expected), 409, 'Historical module bytes were not pinned for this version.');
        try {
            return response()->json($modules->read($data['module_key'], $data['module_version'], $expected))
                ->header('Cache-Control', 'no-store');
        } catch (\RuntimeException $exception) {
            abort(409, $exception->getMessage());
        }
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
            abort_unless($locked->status === 'draft' && ! $locked->hasPendingReview(), 409, 'Withdraw the pending review before editing.');
            if ((int) $locked->revision !== (int) $data['revision']) {
                throw ValidationException::withMessages([
                    'revision' => 'This draft was changed by another editor. Reload Studio before applying your changes.',
                ]);
            }
            $beforeChecksum = $sources->checksum($sources->fromBlueprint($locked));
            $locked->recordDraftContributor($request->user()->id);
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
        abort_if($blueprint->hasPendingReview(), 409, 'Withdraw the pending review before validating again.');
        $run = $validator->run($blueprint, $request->user());
        Audit::record('blueprint.studio_validated', $blueprint, null, [
            'validation_run_id' => $run->id,
            'revision' => $run->blueprint_revision,
            'bundle_checksum' => $run->bundle_checksum,
            'status' => $run->status,
        ]);

        return redirect()->to(route('blueprints.studio', $blueprint).'#studio-validation')->with(
            $run->status === 'passed' ? 'success' : 'error',
            $run->status === 'passed'
                ? 'All provisioning and maintenance workflows passed validation.'
                : 'Validation failed. The failed checks are shown below and in the Validation tab.'
        );
    }

    public function aiProposal(Request $request, Blueprint $blueprint, BlueprintDraftAssistant $assistant, BlueprintSourceService $sources)
    {
        abort_unless($this->can($request, 'blueprints.author'), 403);
        abort_unless($blueprint->status === 'draft', 409, 'AI proposals can only be applied to an editable draft.');
        abort_if($blueprint->hasPendingReview(), 409, 'Withdraw the pending review before making an AI proposal.');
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

    public function versionSource(Request $request, Blueprint $blueprint, string $version, BlueprintSourceService $sources, BlueprintIacProjectionService $iacProjection)
    {
        $snapshot = $blueprint->versions()->where('version', $version)->firstOrFail();
        $snapshot->setRelation('blueprint', $blueprint);

        $source = $sources->fromVersion($snapshot);

        return view('blueprints.version-source', [
            'blueprint' => $blueprint,
            'version' => $snapshot,
            'sourceJson' => $sources->pretty($source),
            'openTofuProjection' => $iacProjection->forVersion($snapshot, $source),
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

    private function requireProjectionPermission(Request $request): void
    {
        $permissions = ['blueprints.view', 'blueprints.author', 'blueprints.review'];
        abort_unless($request->user()->hasAnyPermission($permissions), 403);
        $token = $request->attributes->get('api_token');
        abort_if($token && ! collect($permissions)->contains(
            fn (string $permission) => $token->hasPermission($permission)
        ), 403);
    }
}
