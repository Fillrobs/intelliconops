<?php

namespace App\Http\Controllers;

use App\Jobs\ExecuteAnsibleStudioOperation;
use App\Models\AiDay2Operation;
use App\Models\Blueprint;
use App\Models\VirtualMachine;
use App\Services\AiDay2Service;
use App\Services\BlueprintDefinitionValidator;
use App\Services\BlueprintWorkflowValidator;
use App\Support\Audit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Throwable;

class AiDay2Controller extends Controller
{
    public function __construct(private AiDay2Service $service) {}

    public function studio(Request $request, VirtualMachine $virtualMachine)
    {
        $virtualMachine->load(['group.members', 'owner', 'cloudAccount']);
        $this->authorize('view', $virtualMachine);

        $operations = $virtualMachine->aiDay2Operations()
            ->with(['user:id,name', 'approver:id,name'])
            ->latest()
            ->take(100)
            ->get();
        $selected = $request->filled('operation')
            ? $operations->firstWhere('id', $request->string('operation')->toString())
            : $operations->first();

        return view('virtual-machines.ansible-studio', [
            'virtualMachine' => $virtualMachine,
            'operations' => $operations,
            'selected' => $selected,
            'accessibility' => $this->service->accessibility($virtualMachine),
            'authoring' => $this->service->configuration(),
            'canManage' => $request->user()->can('manage', $virtualMachine),
        ]);
    }

    public function configuration(): JsonResponse
    {
        return response()->json($this->service->configuration());
    }

    public function operations(VirtualMachine $virtualMachine): JsonResponse
    {
        $virtualMachine->loadMissing('group.members');
        $this->authorize('view', $virtualMachine);
        $operations = $virtualMachine->aiDay2Operations()
            ->with(['user:id,name', 'approver:id,name'])
            ->latest()
            ->take(500)
            ->get()
            ->map(fn (AiDay2Operation $op) => [
                'id' => $op->id,
                'series_id' => $op->series_id,
                'revision' => $op->revision,
                'user' => $op->user?->name ?? 'Unknown',
                'original_prompt' => str($op->original_prompt)->limit(80, '…'),
                'ai_summary' => $op->ai_summary,
                'risk_level' => $op->risk_level,
                'status' => $op->status,
                'requires_approval' => $op->requires_approval,
                'approved_by' => $op->approver?->name,
                'saved_as_template' => $op->saved_as_template,
                'template_label' => $op->template_label,
                'can_generate_remediation' => $op->canGenerateRemediation(),
                'created_at' => $op->created_at?->toIso8601String(),
                'completed_at' => $op->completed_at?->toIso8601String(),
            ]);

        return response()->json(['data' => $operations]);
    }

    public function show(AiDay2Operation $operation): JsonResponse
    {
        $operation->load(['user:id,name', 'approver:id,name', 'artifacts', 'virtualMachine.group.members']);
        $this->authorize('view', $operation->virtualMachine);

        return response()->json([
            ...$this->serializeOperation($operation),
            'vm_name' => $operation->virtualMachine?->name,
        ]);
    }

    public function generate(Request $request, VirtualMachine $virtualMachine): JsonResponse
    {
        $virtualMachine->loadMissing('group.members');
        $this->authorize('manage', $virtualMachine);
        $request->validate([
            'prompt' => ['required', 'string', 'min:5', 'max:2000'],
        ]);

        try {
            $operation = $this->service->generate(
                $virtualMachine,
                $request->input('prompt'),
                $request->user()->id,
            );

            return response()->json([
                'ok' => $operation->status !== 'failed',
                'operation' => $this->serializeOperation($operation),
                'error' => $operation->error_message,
            ], $operation->status === 'failed' ? 422 : 200);
        } catch (Throwable $e) {
            report($e);

            return response()->json([
                'ok' => false,
                'error' => $e->getMessage(),
            ], 503);
        }
    }

    public function preview(Request $request, VirtualMachine $virtualMachine): JsonResponse
    {
        $virtualMachine->loadMissing('group.members');
        $this->authorize('manage', $virtualMachine);
        $data = $request->validate([
            'prompt' => ['required', 'string', 'min:5', 'max:4000'],
        ]);

        try {
            return response()->json([
                'ok' => true,
                'draft' => $this->service->preview($virtualMachine, $data['prompt'], $request->user()),
            ]);
        } catch (Throwable $e) {
            report($e);

            return response()->json(['ok' => false, 'error' => $e->getMessage()], 503);
        }
    }

    public function approve(AiDay2Operation $operation): JsonResponse
    {
        try {
            $operation->loadMissing('virtualMachine.group.members');
            $this->authorize('manage', $operation->virtualMachine);
            $operation = $this->service->approve($operation, request()->user()->id);

            return response()->json(['ok' => true, 'operation' => $this->serializeOperation($operation)]);
        } catch (Throwable $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 422);
        }
    }

    public function execute(AiDay2Operation $operation): JsonResponse
    {
        try {
            $operation->loadMissing('virtualMachine.group.members');
            $this->authorize('manage', $operation->virtualMachine);
            $operation = $this->service->queueExecution($operation);
            ExecuteAnsibleStudioOperation::dispatch($operation->id);

            return response()->json([
                'ok' => true,
                'operation' => $this->serializeOperation($operation),
            ], 202);
        } catch (Throwable $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 422);
        }
    }

    public function cancel(AiDay2Operation $operation): JsonResponse
    {
        try {
            $operation->loadMissing('virtualMachine.group.members');
            $this->authorize('manage', $operation->virtualMachine);
            $operation = $this->service->cancel($operation);

            return response()->json(['ok' => true, 'operation' => $this->serializeOperation($operation)]);
        } catch (Throwable $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 422);
        }
    }

    private function serializeOperation(AiDay2Operation $operation): array
    {
        $operation->loadMissing(['user:id,name', 'approver:id,name', 'artifacts']);

        return [
            'id' => $operation->id,
            'series_id' => $operation->series_id,
            'revision' => $operation->revision,
            'change_note' => $operation->change_note,
            'content_checksum' => $operation->content_checksum,
            'validation_status' => $operation->validation_status,
            'validation_message' => $operation->validation_message,
            'validated_at' => $operation->validated_at?->toIso8601String(),
            'user' => $operation->user?->name,
            'original_prompt' => $operation->original_prompt,
            'ai_summary' => $operation->ai_summary,
            'risk_level' => $operation->risk_level,
            'operation_mode' => $operation->operation_mode,
            'status' => $operation->status,
            'plan_json' => $operation->plan_json,
            'generated_ansible' => $operation->generated_ansible,
            'generated_python' => $operation->generated_python,
            'generated_opentofu' => $operation->generated_opentofu,
            'generated_rollback' => $operation->generated_rollback,
            'rollback_plan_json' => $operation->rollback_plan_json,
            'rag_context' => $operation->rag_context_json,
            'parent_operation_id' => $operation->parent_operation_id,
            'artifact_path' => $operation->artifact_path,
            'artifact_commit' => $operation->artifact_commit,
            'artifacts' => $operation->artifacts->map(fn ($artifact) => [
                'id' => $artifact->id,
                'display_name' => $artifact->display_name,
                'kind' => $artifact->kind,
                'schema_version' => $artifact->schema_version,
                'size_bytes' => $artifact->size_bytes,
                'sha256' => $artifact->sha256,
                'collected_at' => $artifact->collected_at?->toIso8601String(),
                'expires_at' => $artifact->expires_at?->toIso8601String(),
                'requested_by' => $operation->user?->name,
                'source_vm' => $operation->virtualMachine?->name,
                'view_url' => route('ai-day2.artifacts.show', $artifact),
                'download_url' => route('ai-day2.artifacts.download', $artifact),
            ])->values()->all(),
            'requires_approval' => $operation->requires_approval,
            'approved_by' => $operation->approver?->name,
            'approved_at' => $operation->approved_at?->toIso8601String(),
            'started_at' => $operation->started_at?->toIso8601String(),
            'completed_at' => $operation->completed_at?->toIso8601String(),
            'execution_log' => $operation->execution_log,
            'verification_result' => $operation->verification_result,
            'error_message' => $operation->error_message,
            'saved_as_template' => $operation->saved_as_template,
            'template_label' => $operation->template_label,
            'can_generate_remediation' => $operation->canGenerateRemediation(),
            'created_at' => $operation->created_at?->toIso8601String(),
            'progress' => $this->progress($operation),
        ];
    }

    private function progress(AiDay2Operation $operation): array
    {
        $status = $operation->status;
        $operations = collect($operation->plan_json['operations'] ?? [])->values();
        $failed = $status === 'failed';
        $verificationResults = collect($operation->verification_result ?? [])->values();
        $verificationStarted = $verificationResults->isNotEmpty() || in_array($status, ['verifying', 'completed'], true);

        $steps = $operations->map(fn (array $step, int $index) => [
            'label' => $step['description'] ?? 'Ansible operation '.($index + 1),
            'engine' => $step['engine'] ?? 'ansible',
            'state' => $verificationStarted ? 'completed' : ($failed ? 'failed' : ($status === 'running' ? 'running' : 'pending')),
        ])->all();

        foreach (collect($operation->plan_json['verification'] ?? [])->values() as $index => $check) {
            $result = $verificationResults->get($index);
            $steps[] = [
                'label' => $check['description'] ?? 'Verification check '.($index + 1),
                'engine' => 'verification',
                'state' => $result
                    ? (($result['passed'] ?? false) ? 'completed' : 'failed')
                    : ($status === 'verifying' ? 'running' : 'pending'),
            ];
        }

        return [
            'phase' => $status,
            'percent' => match ($status) {
                'queued' => 10,
                'running' => 45,
                'verifying' => 85,
                'completed', 'failed', 'cancelled' => 100,
                default => 0,
            },
            'message' => match ($status) {
                'queued' => 'Queued for the Ansible worker.',
                'running' => 'The worker is applying the Ansible playbook.',
                'verifying' => 'The playbook completed; verification checks are running.',
                'completed' => 'Execution and verification completed.',
                'failed' => $verificationResults->isNotEmpty()
                    ? 'Ansible completed, but one or more verification checks failed.'
                    : ($operation->error_message ?: 'Execution failed.'),
                default => 'This revision has not been queued for execution.',
            },
            'steps' => $steps,
        ];
    }

    public function saveRevision(Request $request, VirtualMachine $virtualMachine)
    {
        $virtualMachine->loadMissing('group.members');
        $this->authorize('manage', $virtualMachine);
        $data = $request->validate([
            'source_operation_id' => ['nullable', 'uuid', 'exists:ai_day2_operations,id'],
            'prompt' => ['required', 'string', 'min:5', 'max:4000'],
            'summary' => ['nullable', 'string', 'max:1000'],
            'risk_level' => ['required', 'in:low,medium,high'],
            'plan_json' => ['required', 'string', 'max:100000'],
            'generated_ansible' => ['required', 'string', 'min:20', 'max:100000'],
            'change_note' => ['nullable', 'string', 'max:500'],
            'regenerate_ansible' => ['nullable', 'boolean'],
        ]);

        try {
            $plan = json_decode($data['plan_json'], true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw ValidationException::withMessages(['plan_json' => 'Plan must be valid JSON.']);
        }
        if (! is_array($plan) || ! is_array($plan['operations'] ?? null)) {
            throw ValidationException::withMessages(['plan_json' => 'Plan must contain an operations array.']);
        }

        $source = filled($data['source_operation_id'] ?? null)
            ? AiDay2Operation::findOrFail($data['source_operation_id'])
            : null;
        $revision = $this->service->saveRevision(
            $virtualMachine,
            $source,
            $data['prompt'],
            $data['summary'] ?? null,
            $data['risk_level'],
            $plan,
            $data['generated_ansible'],
            $data['change_note'] ?? null,
            $request->user()->id,
            $request->boolean('regenerate_ansible'),
        );

        $ansibleWasRegenerated = $revision->generated_ansible !== $data['generated_ansible'];

        return redirect()->route('virtual-machines.ansible-studio', [
            'virtualMachine' => $virtualMachine,
            'operation' => $revision->id,
        ])->with(
            'success',
            "Revision {$revision->revision} saved."
                .($ansibleWasRegenerated ? ' Ansible code was regenerated from the changed Plan.' : '')
                .' Validate it before approval and execution.'
        );
    }

    public function validateRevision(AiDay2Operation $operation)
    {
        $operation->loadMissing('virtualMachine.group.members');
        $this->authorize('manage', $operation->virtualMachine);
        $operation = $this->service->validateRevision($operation);

        return redirect()->route('virtual-machines.ansible-studio', [
            'virtualMachine' => $operation->virtualMachine,
            'operation' => $operation->id,
        ])->with(
            $operation->validation_status === 'passed' ? 'success' : 'error',
            $operation->validation_message,
        );
    }

    // ── Persistence ──────────────────────────────────────────────────────

    public function reExecute(AiDay2Operation $operation): JsonResponse
    {
        try {
            $operation->loadMissing('virtualMachine.group.members');
            $this->authorize('manage', $operation->virtualMachine);
            $newOp = $this->service->reExecute($operation, request()->user()->id);

            return response()->json([
                'ok' => $newOp->status === 'completed',
                'operation' => $this->serializeOperation($newOp),
            ], $newOp->status === 'completed' ? 200 : 422);
        } catch (Throwable $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 422);
        }
    }

    public function generateRemediation(AiDay2Operation $operation): JsonResponse
    {
        try {
            $operation->loadMissing('virtualMachine.group.members');
            $this->authorize('manage', $operation->virtualMachine);
            $remediation = $this->service->generateRemediation($operation, request()->user()->id);

            return response()->json([
                'ok' => $remediation->status !== 'failed',
                'operation' => $this->serializeOperation($remediation),
                'error' => $remediation->error_message,
            ], $remediation->status === 'failed' ? 422 : 201);
        } catch (Throwable $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 422);
        }
    }

    public function createRollback(AiDay2Operation $operation): JsonResponse
    {
        try {
            $operation->loadMissing('virtualMachine.group.members');
            $this->authorize('manage', $operation->virtualMachine);
            $rollback = $this->service->createRollback($operation, request()->user()->id);

            return response()->json(['ok' => true, 'operation' => $this->serializeOperation($rollback)], 201);
        } catch (Throwable $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 422);
        }
    }

    public function saveTemplate(Request $request, AiDay2Operation $operation): JsonResponse
    {
        try {
            $operation->loadMissing('virtualMachine.group.members');
            $this->authorize('manage', $operation->virtualMachine);
            $request->validate(['label' => ['required', 'string', 'max:255']]);

            abort_unless($operation->status === 'completed', 422, 'Only completed operations can be saved as templates.');

            $operation->update([
                'saved_as_template' => true,
                'template_label' => $request->input('label'),
            ]);

            return response()->json(['ok' => true, 'operation' => $this->serializeOperation($operation->fresh())]);
        } catch (Throwable $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 422);
        }
    }

    public function saveBlueprint(Request $request, AiDay2Operation $operation, BlueprintWorkflowValidator $validator): JsonResponse
    {
        try {
            abort_unless($request->user()->isAdministrator(), 403, 'Only administrators can create Blueprint drafts.');
            abort_unless($operation->status === 'completed', 422, 'Only completed operations can be saved as a Blueprint.');
            $data = $request->validate(['label' => ['required', 'string', 'max:255']]);
            $operation->loadMissing(['virtualMachine:id,name,provider', 'user:id,name']);
            $verification = collect($operation->plan_json['verification'] ?? [])->firstWhere('type', 'http');
            $artifactRequests = collect($operation->plan_json['operations'] ?? [])
                ->where('action', 'collect_vm_stats')
                ->map(fn (array $planOperation) => [
                    'kind' => 'vm_facts',
                    'display_name' => $planOperation['spec']['filename'] ?? 'vm_stats.json',
                ])->values()->all();
            $steps = [[
                'key' => 'apply_day2',
                'name' => 'Apply validated Day-2 automation',
                'type' => 'ansible',
                'depends_on' => [],
                'timeout_seconds' => 600,
                'retries' => 1,
                'on_failure' => 'fail',
                'config' => array_filter([
                    'playbook' => $operation->generated_ansible,
                    'artifact_requests' => $artifactRequests ?: null,
                ], fn ($value) => $value !== null),
            ]];
            if ($verification) {
                $steps[] = [
                    'key' => 'verify_day2',
                    'name' => $verification['description'],
                    'type' => 'health_check',
                    'depends_on' => ['apply_day2'],
                    'timeout_seconds' => 60,
                    'retries' => 2,
                    'on_failure' => 'fail',
                    'config' => [
                        'path' => $verification['spec']['path'] ?? '/',
                        'port' => $verification['spec']['port'] ?? 80,
                        'expected_status' => $verification['spec']['expected_status'] ?? 200,
                        'expected_content' => $verification['spec']['expected_content'] ?? null,
                    ],
                ];
            }
            $workflow = $validator->validate(['version' => 1, 'steps' => $steps]);
            $blueprint = Blueprint::create([
                'name' => 'ai-day2-'.strtolower(str_replace('-', '', $operation->id)),
                'label' => $data['label'],
                'category' => 'Automation',
                'description' => 'Draft converted from successful AI Day-2 operation '.$operation->id.'.',
                'origin_context' => [
                    'type' => 'ai_day2',
                    'operation_id' => $operation->id,
                    'prompt' => $operation->original_prompt,
                    'vm_id' => $operation->vm_id,
                    'vm_name' => $operation->virtualMachine?->name,
                    'user_id' => $operation->user_id,
                    'user_name' => $operation->user?->name,
                    'created_at' => $operation->created_at?->toIso8601String(),
                ],
                'version' => '1.0.0',
                'status' => 'draft',
                'governance_required' => true,
                'catalogue_review_required' => true,
                'draft_contributors' => array_values(array_unique(array_filter([$request->user()->id, $operation->user_id]))),
                'provider' => $operation->virtualMachine()->value('provider') ?: 'mock',
                'schema' => ['type' => 'object', 'properties' => [], 'additionalProperties' => false],
                'output_schema' => app(BlueprintDefinitionValidator::class)->emptyOutputSchema(),
                'defaults' => [],
                'ui_hints' => ['order' => []],
                'day2_actions' => [],
                'workflow_definition' => $workflow,
                'requires_approval' => true,
                'icon' => 'bi-stars',
                'last_edited_by' => $request->user()->id,
            ]);
            Audit::record('ai_day2.saved_as_blueprint', $blueprint, null, [
                'source_operation_id' => $operation->id,
                'workflow_checksum' => $validator->checksum($workflow),
            ]);

            return response()->json(['ok' => true, 'blueprint_id' => $blueprint->id, 'url' => route('blueprints.show', $blueprint)], 201);
        } catch (Throwable $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 422);
        }
    }

    public function templates(): JsonResponse
    {
        abort_unless(request()->user()->hasPermission('virtual_machines.view_any'), 403);
        $templates = AiDay2Operation::template()
            ->with('virtualMachine:id,name,provider')
            ->latest('updated_at')
            ->take(100)
            ->get()
            ->map(fn (AiDay2Operation $op) => [
                'id' => $op->id,
                'template_label' => $op->template_label,
                'ai_summary' => $op->ai_summary,
                'risk_level' => $op->risk_level,
                'original_prompt' => $op->original_prompt,
                'vm_name' => $op->virtualMachine?->name,
                'vm_provider' => $op->virtualMachine?->provider,
                'created_at' => $op->created_at?->toIso8601String(),
            ]);

        return response()->json(['data' => $templates]);
    }

    public function deleteTemplate(AiDay2Operation $operation): JsonResponse
    {
        $operation->loadMissing('virtualMachine.group.members');
        $this->authorize('manage', $operation->virtualMachine);
        abort_unless($operation->saved_as_template, 422, 'Not a saved template.');

        $operation->update(['saved_as_template' => false, 'template_label' => null]);

        return response()->json(['ok' => true]);
    }

    public function applyTemplate(Request $request, VirtualMachine $virtualMachine): JsonResponse
    {
        $virtualMachine->loadMissing('group.members');
        $this->authorize('manage', $virtualMachine);
        $request->validate(['template_id' => ['required', 'string', 'exists:ai_day2_operations,id']]);

        $template = AiDay2Operation::findOrFail($request->input('template_id'));
        abort_unless($template->saved_as_template, 422, 'Not a saved template.');

        $operation = $this->service->generate(
            $virtualMachine,
            $template->original_prompt,
            $request->user()->id,
        );

        return response()->json([
            'ok' => $operation->status !== 'failed',
            'operation' => $this->serializeOperation($operation),
            'error' => $operation->error_message,
        ], $operation->status === 'failed' ? 422 : 200);
    }
}
