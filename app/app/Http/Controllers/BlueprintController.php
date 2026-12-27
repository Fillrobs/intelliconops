<?php

namespace App\Http\Controllers;

use App\Models\Blueprint;
use App\Models\BlueprintAiGeneration;
use App\Services\BlueprintCatalogueAccess;
use App\Services\BlueprintDefinitionValidator;
use App\Services\BlueprintDraftAssistant;
use App\Services\BlueprintIacProjectionService;
use App\Services\BlueprintSourceService;
use App\Services\BlueprintWorkflowValidator;
use App\Services\CloudWorker;
use App\Services\IacBlueprintStandardizer;
use App\Services\WorkflowDraftAssistant;
use App\Support\Audit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class BlueprintController extends Controller
{
    public function index(Request $request)
    {
        abort_unless($request->user()->hasPermission('blueprints.view'), 403);
        $token = $request->attributes->get('api_token');
        abort_if($token && ! $token->hasPermission('blueprints.view'), 403);
        $blueprints = Blueprint::with('versions')
            ->orderBy('category')
            ->orderBy('sort_order')
            ->get()
            ->groupBy('category');

        if ($request->expectsJson() || $request->is('api/*')) {
            return response()->json([
                'data' => $blueprints->flatten()->map(fn (Blueprint $blueprint) => [
                    'id' => $blueprint->id,
                    'name' => $blueprint->name,
                    'label' => $blueprint->label,
                    'category' => $blueprint->category,
                    'provider' => $blueprint->provider,
                    'status' => $blueprint->status,
                    'version' => $blueprint->version,
                ])->values(),
            ]);
        }

        return view('blueprints.index', compact('blueprints'));
    }

    public function create(Request $request, BlueprintDraftAssistant $assistant)
    {
        abort_unless($request->user()->hasPermission('blueprints.author'), 403);

        $provider = $request->get('provider', 'azure');
        $schemas = [
            'azure' => [
                'type' => 'object',
                'properties' => [
                    'name' => ['type' => 'string', 'title' => 'VM name'],
                    'size' => ['type' => 'string', 'title' => 'Azure VM size'],
                    'image' => ['type' => 'string', 'title' => 'Image URN'],
                    'os_disk_gb' => ['type' => 'integer', 'title' => 'OS disk (GB)'],
                    'subnet_id' => ['type' => 'string', 'title' => 'Subnet resource ID'],
                    'public_ip' => ['type' => 'boolean', 'title' => 'Public IP'],
                ],
                'required' => ['name', 'size', 'image', 'os_disk_gb', 'subnet_id'],
            ],
            'aws' => [
                'type' => 'object',
                'properties' => [
                    'name' => ['type' => 'string', 'title' => 'VM name'],
                    'size' => ['type' => 'string', 'title' => 'EC2 instance type'],
                    'image' => ['type' => 'string', 'title' => 'AMI ID'],
                    'os_disk_gb' => ['type' => 'integer', 'title' => 'EBS volume (GB)'],
                    'subnet_id' => ['type' => 'string', 'title' => 'Subnet ID'],
                    'public_ip' => ['type' => 'boolean', 'title' => 'Public IP'],
                ],
                'required' => ['name', 'size', 'image', 'os_disk_gb', 'subnet_id'],
            ],
            'gcp' => [
                'type' => 'object',
                'properties' => [
                    'name' => ['type' => 'string', 'title' => 'Instance name'],
                    'size' => ['type' => 'string', 'title' => 'Machine type'],
                    'image' => ['type' => 'string', 'title' => 'Image family'],
                    'os_disk_gb' => ['type' => 'integer', 'title' => 'Boot disk (GB)'],
                    'subnet_id' => ['type' => 'string', 'title' => 'VPC subnet name'],
                    'public_ip' => ['type' => 'boolean', 'title' => 'External IP'],
                ],
                'required' => ['name', 'size', 'image', 'os_disk_gb', 'subnet_id'],
            ],
            'hyperv' => [
                'type' => 'object',
                'properties' => [
                    'name' => ['type' => 'string', 'title' => 'VM name'],
                    'cpu_count' => ['type' => 'integer', 'title' => 'vCPU count'],
                    'memory_mb' => ['type' => 'integer', 'title' => 'Memory (MB)'],
                    'disk_size_gb' => ['type' => 'integer', 'title' => 'Disk (GB)'],
                    'switch_name' => ['type' => 'string', 'title' => 'Virtual switch'],
                    'image' => ['type' => 'string', 'title' => 'ISO / image identifier'],
                    'generation' => ['type' => 'integer', 'title' => 'Generation'],
                    'start_after_create' => ['type' => 'boolean', 'title' => 'Start after create'],
                ],
                'required' => ['name', 'cpu_count', 'memory_mb', 'disk_size_gb', 'switch_name'],
            ],
        ];
        $starterSchema = $schemas[$provider] ?? $schemas['azure'];

        $authoring = $assistant->configuration();
        $providers = $this->providerConfig();

        return view('blueprints.create', [
            'schemaJson' => json_encode($starterSchema, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
            'defaultsJson' => '{}',
            'outputSchemaJson' => json_encode(app(BlueprintDefinitionValidator::class)->emptyOutputSchema(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
            'workflowJson' => json_encode(['version' => 1, 'steps' => []], JSON_PRETTY_PRINT),
            'authoringConfigured' => $authoring['connected'],
            'authoringDriver' => $authoring['driver'],
            'authoringLabel' => $authoring['label'],
            'authoringModel' => $authoring['model'],
            'providers' => $providers,
            'environments' => config('automation-knowledge.environments', []),
        ]);
    }

    private function providerConfig(): array
    {
        $path = config_path('cloud-providers.json');
        if (! file_exists($path)) {
            return [];
        }
        $all = json_decode(file_get_contents($path), true);

        return $all['providers'] ?? [];
    }

    public function store(Request $request, BlueprintDefinitionValidator $definitionValidator, BlueprintWorkflowValidator $workflowValidator, IacBlueprintStandardizer $iacStandardizer)
    {
        abort_unless($request->user()->hasPermission('blueprints.author'), 403);
        $data = $request->validate([
            'name' => ['required', 'regex:/^[a-z][a-z0-9-]{2,63}$/', 'unique:blueprints,name'],
            'label' => ['required', 'string', 'max:128'],
            'category' => ['required', 'string', 'max:64'],
            'description' => ['nullable', 'string', 'max:2000'],
            'version' => ['required', 'regex:/^[0-9]+\.[0-9]+\.[0-9]+$/', 'max:32'],
            'provider' => ['required', Rule::in(array_keys($this->providerConfig()))],
            'icon' => ['nullable', 'string', 'max:50'],
            'requires_approval' => ['nullable', 'boolean'],
            'schema' => ['required', 'string', 'max:100000'],
            'output_schema' => ['nullable', 'string', 'max:100000'],
            'defaults' => ['nullable', 'string', 'max:50000'],
            'workflow_definition' => ['nullable', 'string', 'max:100000'],
            'day2_actions' => ['nullable', 'array'],
            'day2_actions.*' => [Rule::in(['start', 'stop', 'restart', 'delete', 'sync', 'console'])],
            'generation_id' => ['nullable', 'integer', 'exists:blueprint_ai_generations,id'],
        ]);
        $schema = $definitionValidator->decodeSchema($data['schema']);
        $outputSchema = $definitionValidator->decodeOutputSchema($data['output_schema'] ?? null);
        $defaults = $definitionValidator->decodeDefaults($data['defaults'] ?? null, $schema);
        $workflow = blank($data['workflow_definition'] ?? null) ? null : $workflowValidator->decode($data['workflow_definition']);
        if ($workflow !== null) {
            $iacStandardizer->validate([
                'requires_approval' => $request->boolean('requires_approval'),
                'schema' => $schema,
                'defaults' => $defaults,
                'workflow_definition' => $workflow,
            ], $data['provider']);
        }
        $generation = null;
        if (isset($data['generation_id'])) {
            $generation = BlueprintAiGeneration::query()
                ->whereKey($data['generation_id'])
                ->where('user_id', $request->user()->id)
                ->where('status', 'succeeded')
                ->whereNull('blueprint_id')
                ->first();
            if (! $generation) {
                throw ValidationException::withMessages(['generation_id' => 'That generation cannot be attached to this blueprint.']);
            }
        }

        $blueprint = Blueprint::create([
            'name' => $data['name'],
            'label' => $data['label'],
            'category' => $data['category'],
            'description' => $data['description'] ?? null,
            'version' => $data['version'],
            'status' => 'draft',
            'provider' => $data['provider'],
            'icon' => $data['icon'] ?? 'bi-box',
            'requires_approval' => $request->boolean('requires_approval'),
            'schema' => $schema,
            'output_schema' => $outputSchema,
            'defaults' => $defaults,
            'ui_hints' => ['order' => array_keys($schema['properties'])],
            'day2_actions' => array_values($data['day2_actions'] ?? []),
            'workflow_definition' => $workflow,
            'governance_required' => true,
            'catalogue_review_required' => true,
            'draft_contributors' => [$request->user()->id],
            'last_edited_by' => $request->user()->id,
        ]);
        $generation?->update(['blueprint_id' => $blueprint->id]);
        Audit::record('blueprint.created', $blueprint, null, [
            ...$blueprint->only(['id', 'name', 'label', 'category', 'version', 'status', 'provider', 'requires_approval']),
            'workflow_checksum' => $workflowValidator->checksum($workflow),
        ]);

        return redirect()->route('blueprints.show', $blueprint)->with('success', 'Blueprint draft created. Review, validate, and publish it when ready.');
    }

    public function generateBlueprintDraft(Request $request, BlueprintDraftAssistant $assistant)
    {
        abort_unless($request->user()->hasPermission('blueprints.author'), 403);
        $data = $request->validate([
            'prompt' => ['required', 'string', 'min:20', 'max:4000'],
            'provider' => ['required', Rule::in(array_keys($this->providerConfig()))],
            'os_family' => ['required', Rule::in(['linux', 'windows'])],
            'environment' => ['nullable', Rule::in(array_keys(config('automation-knowledge.environments', [])))],
        ]);
        $authoring = $assistant->configuration();
        $generation = BlueprintAiGeneration::create([
            'user_id' => $request->user()->id,
            'generator' => match ($authoring['driver']) {
                'deepseek' => 'deepseek_api',
                'gateway' => 'configured_llm_service',
                default => 'safe_local_assistant',
            },
            'model' => $authoring['model'],
            'prompt_sha256' => hash('sha256', $data['prompt']),
            'status' => 'running',
        ]);

        try {
            $result = $assistant->generate(
                $data['prompt'],
                $data['provider'],
                $data['os_family'],
                $request->user(),
                [
                    'type' => 'blueprint_draft',
                    'id' => (string) $generation->id,
                    'label' => 'New Blueprint draft',
                ],
                function (array $snapshot, string $checksum) use ($generation): void {
                    $generation->update([
                        'llm_request_snapshot' => $snapshot,
                        'llm_request_checksum' => $checksum,
                    ]);
                },
                environment: $data['environment'] ?? null,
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
            $generation->update(['status' => 'failed', 'validation_errors' => $exception->errors()]);
            if ($request->expectsJson()) {
                return response()->json([
                    'message' => 'The generated blueprint did not pass IntelliconOps validation.',
                    'errors' => $exception->errors(),
                ], 422);
            }
            throw $exception;
        } catch (\Throwable $exception) {
            $generation->update(['status' => 'failed', 'validation_errors' => ['generation' => [$exception->getMessage()]]]);
            if ($request->expectsJson()) {
                return response()->json([
                    'message' => 'Blueprint generation failed: '.$exception->getMessage(),
                    'errors' => ['prompt' => [$exception->getMessage()]],
                ], 422);
            }
            throw ValidationException::withMessages(['prompt' => 'Blueprint generation failed: '.$exception->getMessage()]);
        }

        Audit::record('blueprint.ai_draft_generated', $generation, null, [
            'generator' => $result['generator'],
            'model' => $result['model'],
            'prompt_sha256' => $generation->prompt_sha256,
            'knowledge_source_ids' => $generation->knowledge_source_ids,
            'iac_module_refs' => $generation->iac_module_refs,
            'output_checksum' => $result['output_checksum'],
        ]);

        $publicResult = $result;
        unset($publicResult['llm_request_snapshot'], $publicResult['llm_request_checksum']);

        return response()->json([
            ...$publicResult,
            'generation_id' => $generation->id,
            'notice' => ($result['generator'] !== 'safe_local_assistant' ? 'LLM draft generated through the configured API with approved retrieved context.' : 'Safe local starter generated because no LLM service is configured.').' Review every field and task before saving.',
        ]);
    }

    public function show(Request $request, Blueprint $blueprint, BlueprintCatalogueAccess $catalogueAccess, BlueprintSourceService $sources, BlueprintIacProjectionService $iacProjection)
    {
        abort_unless($request->user()->hasPermission('blueprints.view'), 403);
        $token = $request->attributes->get('api_token');
        abort_if($token && ! $token->hasPermission('blueprints.view'), 403);
        $blueprint->load(['versions.creator', 'versions.approvedReview']);
        $version = $blueprint->status === 'draft' ? null : $blueprint->currentVersion;
        $source = $version?->source_bundle !== null ? $sources->fromVersion($version) : $sources->fromBlueprint($blueprint);
        $openTofuProjection = $version
            ? $iacProjection->forVersion($version, $source)
            : $iacProjection->forDraft($blueprint, $source);
        if ($request->expectsJson() || $request->is('api/*')) {
            return response()->json([
                'id' => $blueprint->id,
                'name' => $blueprint->name,
                'label' => $blueprint->label,
                'status' => $blueprint->status,
                'version' => $blueprint->version,
                'provider' => $blueprint->provider,
                'schema' => $blueprint->inputSchema(),
                'output_schema' => $blueprint->output_schema
                    ?? app(BlueprintDefinitionValidator::class)->emptyOutputSchema(),
                'workflow_checksum' => $version?->workflow_checksum,
                'bundle_checksum' => $version?->bundle_checksum,
                'open_tofu' => $openTofuProjection,
            ]);
        }
        $schemaJson = json_encode($blueprint->inputSchema(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        $outputSchemaJson = json_encode($blueprint->output_schema ?? app(BlueprintDefinitionValidator::class)->emptyOutputSchema(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        $workflowJson = json_encode($blueprint->workflow_definition ?? ['version' => 1, 'steps' => []], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        $canManage = auth()->user()->hasPermission('*');
        $canInspectAiRequests = auth()->user()->hasPermission('blueprints.author');
        $eligibleCatalogueGroups = $catalogueAccess->eligibleGroups($blueprint, auth()->user());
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
                ]);
            }
        }

        return view('blueprints.show', compact(
            'blueprint',
            'schemaJson',
            'outputSchemaJson',
            'workflowJson',
            'canManage',
            'canInspectAiRequests',
            'eligibleCatalogueGroups',
            'aiGenerations',
            'openTofuProjection',
        ));
    }

    public function update(Request $request, Blueprint $blueprint)
    {
        abort_unless($request->user()->hasPermission('blueprints.author'), 403);
        abort_unless($blueprint->status === 'draft', 409, 'Only drafts can be edited.');

        $data = $request->validate([
            'label' => ['required', 'string', 'max:128'],
            'description' => ['nullable', 'string', 'max:2000'],
            'icon' => ['nullable', 'string', 'max:50'],
            'requires_approval' => ['boolean'],
            'defaults' => ['nullable', 'json'],
        ]);

        // Parse JSON defaults
        $defaults = [];
        if (! empty($data['defaults'])) {
            $defaults = json_decode($data['defaults'], true);
            if (! is_array($defaults)) {
                return back()->with('error', 'Defaults must be valid JSON.');
            }
        }

        // Merge with existing: keep schema properties, update defaults
        $schema = $blueprint->schema;
        foreach ($defaults as $key => $value) {
            if (isset($schema['properties'][$key])) {
                $schema['properties'][$key]['default'] = $value;
            }
        }

        DB::transaction(function () use ($blueprint, $request, $data, $defaults, $schema) {
            $locked = Blueprint::query()->lockForUpdate()->findOrFail($blueprint->id);
            abort_unless($locked->status === 'draft' && ! $locked->hasPendingReview(), 409, 'Withdraw the pending review before editing.');
            $locked->recordDraftContributor($request->user()->id);
            $locked->update([
                'label' => $data['label'],
                'description' => $data['description'] ?? $blueprint->description,
                'icon' => $data['icon'] ?? $blueprint->icon,
                'requires_approval' => $request->boolean('requires_approval'),
                'defaults' => $defaults,
                'schema' => $schema,
                'revision' => $locked->revision + 1,
                'validation_status' => 'stale',
                'validated_at' => null, 'validated_by' => null,
            ]);
        });

        return back()->with('success', "Blueprint '{$blueprint->label}' updated.");
    }

    public function publish(Request $request, Blueprint $blueprint)
    {
        abort_unless($request->user()->hasPermission('*'), 403);

        if ($blueprint->status === 'draft') {
            return back()->with('error', 'Validate and submit the draft for independent review in Blueprint Studio.');
        }
        abort_unless($blueprint->status === 'deprecated', 409, 'Only a deprecated Blueprint can be restored.');

        DB::transaction(function () use ($blueprint) {
            $locked = Blueprint::query()->lockForUpdate()->findOrFail($blueprint->id);
            abort_unless($locked->status === 'deprecated' && $locked->currentVersion?->approvedReview?->status === 'approved', 409, 'Submit this baseline for independent review through Catalogue Adoption before restoring it.');
            $locked->transitionTo('published');
        });

        return back()->with('success', 'Previously approved Blueprint version restored.');
    }

    public function createDraft(Request $request, Blueprint $blueprint)
    {
        abort_unless($request->user()->hasPermission('blueprints.author'), 403);
        abort_unless(in_array($blueprint->status, ['published', 'deprecated', 'draft']), 409, 'Only an available Blueprint can start a version migration.');
        $data = $request->validate([
            'confirm_version_migration' => ['accepted'],
            'expected_version' => ['required', 'regex:/^[0-9]+\.[0-9]+\.[0-9]+$/', 'max:32'],
        ]);
        abort_unless(hash_equals($blueprint->version, $data['expected_version']), 409, 'The Blueprint version changed. Reload Studio before confirming the migration.');

        $newVersion = DB::transaction(function () use ($blueprint, $request, $data) {
            $locked = Blueprint::query()->lockForUpdate()->findOrFail($blueprint->id);
            $before = $locked->only(['version', 'status', 'revision', 'base_version']);
            if ($locked->status === 'draft') {
                $locked->migrateDraftVersion($data['expected_version'], $request->user()->id);
            } else {
                abort_unless(in_array($locked->status, ['published', 'deprecated'], true), 409, 'The Blueprint cannot migrate from its current state.');
                $nextVersion = $locked->nextMigrationVersion();
                abort_if($locked->versions()->where('version', $nextVersion)->exists(), 422, "Blueprint version {$nextVersion} already exists.");
                $locked->createNewDraft($nextVersion, $request->user()->id);
                $locked->update([
                    'governance_required' => true, 'draft_contributors' => [$request->user()->id],
                    'last_edited_by' => $request->user()->id, 'revision' => $locked->revision + 1,
                    'validation_status' => 'not_validated', 'validated_at' => null, 'validated_by' => null,
                ]);
            }
            Audit::record('blueprint.version_migrated', $locked, $before, [
                ...$locked->only(['version', 'status', 'revision', 'base_version']),
                'confirmed_by' => $request->user()->id,
            ]);

            return $locked->version;
        });

        return redirect()->route('blueprints.studio', $blueprint)
            ->with('success', "Version migration confirmed. Continue editing draft v{$newVersion}; the previous published version remains immutable.");
    }

    public function updateWorkflow(Request $request, Blueprint $blueprint, BlueprintWorkflowValidator $validator)
    {
        abort_unless($request->user()->hasPermission('blueprints.author'), 403);
        abort_unless($blueprint->status === 'draft', 409, 'Create a new draft version before changing executable workflow content.');
        $data = $request->validate(['workflow_definition' => ['required', 'string', 'max:100000']]);
        $definition = $validator->decode($data['workflow_definition']);
        DB::transaction(function () use ($blueprint, $definition, $request, $validator) {
            $locked = Blueprint::query()->lockForUpdate()->findOrFail($blueprint->id);
            abort_unless($locked->status === 'draft' && ! $locked->hasPendingReview(), 409, 'Withdraw the pending review before editing.');
            $before = ['workflow_definition' => $locked->workflow_definition];
            $locked->recordDraftContributor($request->user()->id);
            $locked->update(['workflow_definition' => $definition, 'revision' => $locked->revision + 1, 'validation_status' => 'stale', 'validated_at' => null, 'validated_by' => null]);
            Audit::record('blueprint.workflow_updated', $locked, $before, [
                'workflow_definition' => $definition, 'workflow_checksum' => $validator->checksum($definition),
            ]);
        });

        return back()->with('success', 'Executable workflow saved to this draft. Validate it before publication.');
    }

    public function validateWorkflow(Request $request, Blueprint $blueprint, BlueprintWorkflowValidator $validator, CloudWorker $worker)
    {
        abort_unless($request->user()->hasPermission('*'), 403);
        $data = $request->validate(['workflow_definition' => ['required', 'string', 'max:100000']]);
        $definition = $validator->decode($data['workflow_definition']);
        $result = $worker->validateWorkflow($definition);
        Audit::record('blueprint.workflow_validated', $blueprint, null, [
            'workflow_checksum' => $validator->checksum($definition),
            'result' => $result,
        ]);

        return response()->json($result);
    }

    public function draftWorkflow(Request $request, Blueprint $blueprint, WorkflowDraftAssistant $assistant, BlueprintWorkflowValidator $validator)
    {
        abort_unless($request->user()->hasPermission('*'), 403);
        abort_unless($blueprint->status === 'draft', 409, 'Create a new draft version before generating workflow content.');
        $data = $request->validate(['prompt' => ['required', 'string', 'min:10', 'max:4000']]);
        $definition = $validator->validate($assistant->generate($data['prompt']));
        Audit::record('blueprint.workflow_draft_generated', $blueprint, null, [
            'prompt_sha256' => hash('sha256', $data['prompt']),
            'workflow_checksum' => $validator->checksum($definition),
            'generator' => $assistant->source(),
        ]);

        return response()->json([
            'workflow_definition' => $definition,
            'generator' => $assistant->source(),
            'notice' => ($assistant->source() === 'configured_ai_service' ? 'AI draft generated.' : 'Safe starter draft generated locally because no AI authoring service is configured.').' Review the complete diff and validate it before saving.',
        ]);
    }

    public function deprecate(Blueprint $blueprint)
    {
        abort_unless(auth()->user()->hasPermission('*'), 403);

        try {
            $blueprint->transitionTo('deprecated');
        } catch (\Throwable $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('warning', "Blueprint '{$blueprint->label}' deprecated.");
    }

    public function retire(Blueprint $blueprint)
    {
        abort_unless(auth()->user()->hasPermission('*'), 403);

        try {
            $blueprint->transitionTo('retired');
        } catch (\Throwable $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('warning', "Blueprint '{$blueprint->label}' retired.");
    }
}
