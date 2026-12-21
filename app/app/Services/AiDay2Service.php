<?php

namespace App\Services;

use App\Models\AiDay2Operation;
use App\Models\User;
use App\Models\VirtualMachine;
use App\Services\Knowledge\KnowledgeGroundingService;
use App\Support\Audit;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use JsonException;
use RuntimeException;
use Throwable;

class AiDay2Service
{
    public function __construct(
        private CloudWorker $worker,
        private AiDay2PlanValidator $planValidator,
        private KnowledgeGroundingService $knowledgeGrounding,
        private AiDay2ArtifactRepository $artifactRepository,
        private AiDay2ArtifactService $operationArtifacts,
    ) {}

    // ── Configuration ────────────────────────────────────────────────────────

    public function configuration(): array
    {
        if ($this->deepSeekConfigured()) {
            return [
                'connected' => true,
                'driver' => 'deepseek',
                'label' => 'DeepSeek API',
                'model' => config('services.deepseek.model'),
            ];
        }

        return ['connected' => false, 'driver' => 'none', 'label' => 'Unavailable', 'model' => null];
    }

    // ── Generation ───────────────────────────────────────────────────────────

    public function preview(VirtualMachine $vm, string $prompt, ?User $user = null): array
    {
        abort_unless($this->deepSeekConfigured(), 503, 'DeepSeek is not configured.');

        $vm->loadMissing(['cloudAccount', 'cloudTarget']);
        $context = $this->buildContext($vm);
        $prompt = $this->sanitizePrompt($prompt);
        $knowledge = $this->knowledgeGrounding->ground(
            $prompt,
            $vm->provider,
            'linux',
            $user,
            targetVmGroupId: $vm->vm_group_id,
            trigger: [
                'type' => 'ai_day2',
                'id' => (string) $vm->id,
                'label' => 'AI Day-2 for '.$vm->name,
            ],
            environment: $vm->cloudTarget?->environment,
            resourceType: 'virtual_machine',
        )['context'];
        $plan = $this->planValidator->validate(
            $this->requestPlanFromDeepSeek($prompt, $context, $knowledge),
            $context,
        );
        $rollbackPlan = $this->rollbackPlan($plan);

        return [
            'prompt' => $prompt,
            'summary' => $plan['summary'] ?? null,
            'risk_level' => $plan['risk_level'],
            'mode' => $plan['mode'],
            'plan_json' => $plan,
            'generated_ansible' => $this->ansibleFromPlan($plan, $context),
            'generated_python' => $this->pythonVerificationManifest($plan),
            'generated_opentofu' => $this->opentofuFromPlan($plan, $context),
            'rollback_plan_json' => $rollbackPlan,
            'generated_rollback' => $rollbackPlan['operations'] === [] ? null : $this->ansibleFromPlan($rollbackPlan, $context),
            'rag_context' => $knowledge,
        ];
    }

    public function generate(VirtualMachine $vm, string $prompt, int $userId): AiDay2Operation
    {
        abort_unless($this->deepSeekConfigured(), 503, 'DeepSeek is not configured.');

        $operationId = (string) Str::orderedUuid();
        $operation = AiDay2Operation::create([
            'id' => $operationId,
            'series_id' => $operationId,
            'revision' => 1,
            'change_note' => 'AI-generated initial revision',
            'vm_id' => $vm->id,
            'user_id' => $userId,
            'original_prompt' => $prompt,
            'risk_level' => 'low',
            'status' => 'draft',
            'requires_approval' => true,
        ]);

        try {
            $draft = $this->preview($vm, $prompt, User::findOrFail($userId));
            $plan = $draft['plan_json'];
            $risk = $draft['risk_level'];
            $playbook = $draft['generated_ansible'];

            $operation->update([
                'ai_summary' => $draft['summary'],
                'risk_level' => $risk,
                'plan_json' => $plan,
                'generated_ansible' => $playbook,
                'generated_python' => $draft['generated_python'],
                'generated_opentofu' => $draft['generated_opentofu'],
                'generated_rollback' => $draft['generated_rollback'],
                'rollback_plan_json' => $draft['rollback_plan_json'],
                'rag_context_json' => $draft['rag_context'],
                'operation_mode' => $draft['mode'],
                'status' => 'generated',
                'content_checksum' => $this->checksum(
                    $prompt,
                    $draft['summary'],
                    $plan,
                    $playbook,
                ),
            ]);
            $operation = $this->validateRevision($operation->fresh());
            Audit::record('ai_day2.generated', $operation, null, [
                'vm_id' => $vm->id,
                'risk_level' => $risk,
                'mode' => $draft['mode'],
                'knowledge_source_ids' => collect($draft['rag_context'])->pluck('id')->all(),
                'content_checksum' => $operation->content_checksum,
            ]);
        } catch (Throwable $e) {
            $operation->update([
                'status' => 'failed',
                'error_message' => $e->getMessage(),
            ]);

            return $operation;
        }

        return $operation->fresh();
    }

    // ── Approval ─────────────────────────────────────────────────────────────

    public function approve(AiDay2Operation $operation, int $approverId): AiDay2Operation
    {
        abort_unless($operation->status === 'generated', 422, 'Operation is not awaiting approval.');
        abort_unless($operation->validation_status === 'passed', 422, 'Validate this Ansible revision before approving it.');
        if ($operation->risk_level === 'high') {
            abort_if((int) $operation->user_id === $approverId, 422, 'High-risk operations require approval by a different administrator.');
            $approver = User::findOrFail($approverId);
            abort_unless($approver->isAdministrator(), 403, 'High-risk operations require administrator approval.');
        }

        $operation->update([
            'status' => 'approved',
            'approved_by' => $approverId,
            'approved_at' => now(),
        ]);
        Audit::record('ai_day2.approved', $operation, null, [
            'risk_level' => $operation->risk_level,
            'approved_by' => $approverId,
            'content_checksum' => $operation->content_checksum,
        ]);

        return $operation->fresh();
    }

    // ── Execution ────────────────────────────────────────────────────────────

    public function execute(AiDay2Operation $operation): AiDay2Operation
    {
        abort_unless(
            in_array($operation->status, ['approved', 'queued'], true)
                || ($operation->status === 'generated' && ! $operation->requires_approval),
            422,
            'Approve this validated revision before executing it.'
        );
        abort_unless($operation->validation_status === 'passed', 422, 'Validate this Ansible revision before executing it.');

        $vm = $operation->virtualMachine()->with('cloudAccount')->firstOrFail();
        $accessibility = $this->accessibility($vm);
        abort_unless($accessibility['accessible'], 422, $accessibility['message']);
        $plan = $operation->plan_json ?? [];
        $ansibleOps = collect($plan['operations'] ?? [])
            ->where('engine', 'ansible')
            ->values()
            ->all();

        $unsupportedEngines = collect($plan['operations'] ?? [])->pluck('engine')->unique()->diff(['ansible']);
        abort_if($unsupportedEngines->isNotEmpty(), 422, 'Infrastructure changes must be executed through the separately reviewed OpenTofu saved-plan workflow.');

        if (empty($ansibleOps)) {
            $operation->update(['status' => 'failed', 'error_message' => 'No Ansible operations to execute.']);

            return $operation->fresh();
        }

        $operation->update(['status' => 'running', 'started_at' => now()]);

        try {
            $playbook = $operation->generated_ansible;
            [$ok, $output, $error, $workerArtifacts] = $this->executeAnsiblePlaybook($vm, $playbook, $plan);
            $operation->update(['execution_log' => $output]);

            if (! $ok) {
                $operation->update(['status' => 'failed', 'error_message' => $error]);

                return $operation->fresh();
            }

            $storedArtifacts = [];
            foreach ($workerArtifacts as $workerArtifact) {
                $storedArtifacts[] = $this->operationArtifacts->storeVmFacts($operation, $workerArtifact);
            }
            if ($storedArtifacts !== []) {
                $operation->update([
                    'execution_log' => trim($output)."\n\nStored ".count($storedArtifacts).' private operation artifact(s).',
                ]);
            }

            // Verification
            $operation->update(['status' => 'verifying']);
            $verification = $this->verify($vm, $plan['verification'] ?? [], $operation);
            $verificationPassed = collect($verification)->every(
                fn (array $check) => ($check['passed'] ?? false) === true
            );
            $operation->update([
                'status' => $verificationPassed ? 'completed' : 'failed',
                'completed_at' => now(),
                'verification_result' => $verification,
                'error_message' => $verificationPassed ? null : 'One or more verification checks failed.',
            ]);
            Audit::record('ai_day2.execution_completed', $operation, null, [
                'status' => $verificationPassed ? 'completed' : 'failed',
                'verification' => $verification,
            ]);
        } catch (Throwable $e) {
            $operation->update([
                'status' => 'failed',
                'completed_at' => now(),
                'error_message' => $e->getMessage(),
                'execution_log' => $operation->execution_log."\n\n=== ERROR ===\n".$e->getMessage(),
            ]);
        }

        return $operation->fresh();
    }

    public function queueExecution(AiDay2Operation $operation): AiDay2Operation
    {
        abort_unless(
            $operation->status === 'approved'
                || ($operation->status === 'generated' && ! $operation->requires_approval),
            422,
            'Approve this validated revision before executing it.'
        );
        abort_unless($operation->validation_status === 'passed', 422, 'Validate this Ansible revision before executing it.');

        $vm = $operation->virtualMachine()->with('cloudAccount')->firstOrFail();
        $accessibility = $this->accessibility($vm);
        abort_unless($accessibility['accessible'], 422, $accessibility['message']);

        $operation->update([
            'status' => 'queued',
            'started_at' => null,
            'completed_at' => null,
            'execution_log' => null,
            'verification_result' => null,
            'error_message' => null,
        ]);

        return $operation->fresh();
    }

    public function cancel(AiDay2Operation $operation): AiDay2Operation
    {
        abort_unless(in_array($operation->status, ['draft', 'generated', 'awaiting_approval', 'approved'], true), 422, 'Only an operation that has not started can be cancelled.');
        $operation->update(['status' => 'cancelled']);
        Audit::record('ai_day2.cancelled', $operation);

        return $operation->fresh();
    }

    // ── Re-execution ─────────────────────────────────────────────────────

    public function reExecute(AiDay2Operation $operation, int $userId): AiDay2Operation
    {
        abort_unless(in_array($operation->status, ['completed', 'failed'], true), 422,
            'Only terminal operations can be re-executed.');

        $newId = (string) Str::orderedUuid();
        $newOp = AiDay2Operation::create([
            'id' => $newId,
            'series_id' => $operation->series_id ?: $operation->id,
            'revision' => AiDay2Operation::inSeries($operation->series_id ?: $operation->id)->max('revision') + 1,
            'change_note' => 'Execution copy of revision '.$operation->revision,
            'content_checksum' => $operation->content_checksum,
            'validation_status' => $operation->validation_status,
            'validation_message' => $operation->validation_message,
            'validated_at' => $operation->validated_at,
            'vm_id' => $operation->vm_id,
            'user_id' => $userId,
            'original_prompt' => $operation->original_prompt.' (re-run)',
            'ai_summary' => $operation->ai_summary,
            'risk_level' => $operation->risk_level,
            'plan_json' => $operation->plan_json,
            'generated_ansible' => $operation->generated_ansible,
            'generated_python' => $operation->generated_python,
            'generated_opentofu' => $operation->generated_opentofu,
            'generated_rollback' => $operation->generated_rollback,
            'rollback_plan_json' => $operation->rollback_plan_json,
            'rag_context_json' => $operation->rag_context_json,
            'operation_mode' => $operation->operation_mode,
            'parent_operation_id' => $operation->parent_operation_id,
            'status' => 'approved',
            'requires_approval' => false,
        ]);

        return $this->execute($newOp);
    }

    public function generateRemediation(AiDay2Operation $diagnostic, int $userId): AiDay2Operation
    {
        abort_unless(
            $diagnostic->canGenerateRemediation(),
            422,
            'Remediation requires completed diagnostic evidence that identifies an actionable problem.'
        );

        $evidenceText = collect($diagnostic->verification_result ?? [])
            ->map(fn (array $result) => ($result['description'] ?? $result['type'] ?? 'check').': '.($result['message'] ?? 'no result'))
            ->implode("\n");
        if (blank($evidenceText)) {
            $evidenceText = Str::limit((string) $diagnostic->execution_log, 10000, '');
        }
        $evidence = $this->sanitizePrompt($evidenceText);
        $operation = $this->generate(
            $diagnostic->virtualMachine()->firstOrFail(),
            "Generate a remediation plan for this approved diagnostic result. Do not repeat diagnostics and do not execute automatically.\nOriginal request: {$diagnostic->original_prompt}\nEvidence:\n{$evidence}",
            $userId,
        );
        $operation->update([
            'parent_operation_id' => $diagnostic->id,
            'change_note' => 'Remediation generated from diagnostic operation '.$diagnostic->id,
        ]);

        return $operation->fresh();
    }

    public function createRollback(AiDay2Operation $source, int $userId): AiDay2Operation
    {
        abort_unless(in_array($source->status, ['completed', 'failed'], true), 422, 'Rollback is available only after an execution attempt.');
        abort_unless(filled($source->generated_rollback) && ! empty($source->rollback_plan_json['operations'] ?? []), 422, 'No safe automatic rollback is available for this operation.');

        $id = (string) Str::orderedUuid();
        $operation = AiDay2Operation::create([
            'id' => $id,
            'series_id' => $id,
            'parent_operation_id' => $source->id,
            'revision' => 1,
            'change_note' => 'Rollback draft for operation '.$source->id,
            'vm_id' => $source->vm_id,
            'user_id' => $userId,
            'original_prompt' => 'Rollback: '.$source->original_prompt,
            'ai_summary' => 'Rollback '.$source->ai_summary,
            'risk_level' => 'medium',
            'operation_mode' => 'rollback',
            'status' => 'draft',
            'plan_json' => $source->rollback_plan_json,
            'generated_ansible' => $source->generated_rollback,
            'requires_approval' => true,
        ]);

        return $this->validateRevision($operation);
    }

    public function saveRevision(
        VirtualMachine $vm,
        ?AiDay2Operation $source,
        string $prompt,
        ?string $summary,
        string $riskLevel,
        array $plan,
        string $playbook,
        ?string $changeNote,
        int $userId,
        bool $regeneratePlaybook = false,
    ): AiDay2Operation {
        abort_if($source && (int) $source->vm_id !== (int) $vm->id, 404);

        $vm->loadMissing('cloudAccount');
        $plan['summary'] ??= $summary ?: $prompt;
        $plan['risk_level'] ??= $riskLevel;
        $plan['verification'] ??= [];
        $plan = $this->planValidator->validate($plan, $this->buildContext($vm));
        $riskLevel = $plan['risk_level'];

        if ($regeneratePlaybook || ($source
            && $source->plan_json !== $plan
            && $this->samePlaybook($source->generated_ansible, $playbook))) {
            $playbook = $this->ansibleFromPlan($plan, $this->buildContext($vm));
        }

        $id = (string) Str::orderedUuid();
        $seriesId = $source?->series_id ?: $source?->id ?: $id;
        $revision = ((int) AiDay2Operation::inSeries($seriesId)->max('revision')) + 1;

        return AiDay2Operation::create([
            'id' => $id,
            'series_id' => $seriesId,
            'revision' => max(1, $revision),
            'change_note' => $changeNote ?: ($source ? 'Manual Studio revision' : 'Manual initial revision'),
            'content_checksum' => $this->checksum($prompt, $summary, $plan, $playbook),
            'vm_id' => $vm->id,
            'user_id' => $userId,
            'original_prompt' => $prompt,
            'ai_summary' => $summary,
            'risk_level' => $riskLevel,
            'status' => 'draft',
            'plan_json' => $plan,
            'generated_ansible' => $playbook,
            'generated_python' => $this->pythonVerificationManifest($plan),
            'generated_opentofu' => $this->opentofuFromPlan($plan, $this->buildContext($vm)),
            'generated_rollback' => ($rollback = $this->rollbackPlan($plan))['operations'] === [] ? null : $this->ansibleFromPlan($rollback, $this->buildContext($vm)),
            'rollback_plan_json' => $rollback,
            'operation_mode' => $plan['mode'],
            'requires_approval' => true,
            'validation_status' => 'unvalidated',
        ]);
    }

    public function validateRevision(AiDay2Operation $operation): AiDay2Operation
    {
        abort_unless(in_array($operation->status, ['draft', 'generated', 'failed'], true), 422, 'This revision cannot be validated in its current state.');
        abort_unless(filled($operation->generated_ansible), 422, 'Add an Ansible playbook before validation.');

        $vm = $operation->virtualMachine()->with('cloudAccount')->firstOrFail();
        $rawPlan = $operation->plan_json ?? [];
        $rawPlan['summary'] ??= $operation->ai_summary ?: $operation->original_prompt;
        $rawPlan['risk_level'] ??= $operation->risk_level;
        $rawPlan['verification'] ??= [];
        $validatedPlan = $this->planValidator->validate($rawPlan, $this->buildContext($vm));
        $this->validateAnsiblePolicy($operation->generated_ansible);
        $operation->update([
            'plan_json' => $validatedPlan,
            'risk_level' => $validatedPlan['risk_level'],
            'operation_mode' => $validatedPlan['mode'],
        ]);

        try {
            $result = $this->worker->validateWorkflow([
                'version' => 1,
                'steps' => [[
                    'key' => 'ansible_studio',
                    'name' => 'Ansible Studio revision',
                    'type' => 'ansible',
                    'timeout_seconds' => 600,
                    'config' => ['playbook' => $operation->generated_ansible],
                ]],
            ]);
            $check = collect($result['checks'] ?? [])->firstWhere('key', 'ansible_studio');
            $passed = (bool) ($result['ok'] ?? false) && ($check['status'] ?? null) === 'pass';
            $message = $check['message'] ?? ($passed ? 'Ansible playbook syntax is valid.' : 'Ansible validation failed.');
        } catch (Throwable $exception) {
            $passed = false;
            $message = 'Validation could not complete: '.$exception->getMessage();
        }

        $operation->update([
            'status' => $passed ? 'generated' : 'draft',
            'validation_status' => $passed ? 'passed' : 'failed',
            'validation_message' => $message,
            'validated_at' => now(),
            'approved_by' => null,
            'approved_at' => null,
        ]);

        if ($passed) {
            $operation->refresh();
            $artifact = $this->artifactRepository->persist($operation);
            if ($artifact !== null) {
                $operation->update([
                    'artifact_path' => $artifact['path'],
                    'artifact_commit' => $artifact['commit'],
                ]);
            }
        }
        Audit::record('ai_day2.validated', $operation, null, [
            'validation_status' => $passed ? 'passed' : 'failed',
            'message' => $message,
            'artifact_path' => $operation->artifact_path,
            'artifact_commit' => $operation->artifact_commit,
        ]);

        return $operation->fresh();
    }

    /** @return array{accessible: bool, message: string} */
    public function accessibility(VirtualMachine $vm): array
    {
        $vm->loadMissing('cloudAccount');

        if ($vm->status !== 'running') {
            return ['accessible' => false, 'message' => "Execution is disabled because the VM is currently {$vm->status}. Start it and refresh its state before executing Ansible."];
        }
        if (blank($vm->private_ip)) {
            return ['accessible' => false, 'message' => 'Execution is disabled because the VM has no private IP address.'];
        }
        if (! $vm->cloudAccount?->enabled) {
            return ['accessible' => false, 'message' => 'Execution is disabled because the VM cloud account is not enabled.'];
        }
        if ($vm->provider !== 'mock' && ($vm->cloudAccount->connectivity_state['provisioned'] ?? false) !== true) {
            return ['accessible' => false, 'message' => 'Execution is disabled because private connectivity to this VM is not provisioned.'];
        }

        return ['accessible' => true, 'message' => 'The VM is running and has a configured private automation path.'];
    }

    private function checksum(string $prompt, ?string $summary, array $plan, string $playbook): string
    {
        return hash('sha256', json_encode([
            'prompt' => $prompt,
            'summary' => $summary,
            'plan' => $plan,
            'playbook' => $playbook,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    private function samePlaybook(?string $first, ?string $second): bool
    {
        $normalise = fn (?string $value) => rtrim(str_replace(["\r\n", "\r"], "\n", (string) $value));

        return $normalise($first) === $normalise($second);
    }

    // ── VM Context ───────────────────────────────────────────────────────────

    private function buildContext(VirtualMachine $vm): array
    {
        $account = $vm->cloudAccount;

        return [
            'vm_id' => $vm->id,
            'name' => $vm->name,
            'hostname' => $vm->metadata['hostname'] ?? $vm->name,
            'cloud_provider' => $vm->provider,
            'operating_system' => $this->detectOs($vm),
            'architecture' => $vm->provider === 'aws' && str_starts_with($vm->size ?? '', 't4g') ? 'arm64' : 'x86_64',
            'private_ip' => $vm->private_ip,
            'public_ip' => $vm->public_ip,
            'ssh_available' => (bool) $vm->private_ip,
            'ssh_user' => $this->sshUser($vm),
            'region' => $vm->region,
            'size' => $vm->size,
            'tags' => $vm->network['tags'] ?? ($vm->desired_state['tags'] ?? []),
            'known_open_ports' => array_values(array_filter(
                $vm->network['open_ports'] ?? [],
                fn ($port) => is_int($port) || ctype_digit((string) $port),
            )),
            'installed_software' => array_values(array_filter(
                $vm->metadata['installed_software'] ?? [],
                fn ($package) => is_string($package) && preg_match('/^[a-zA-Z0-9_.+:-]+$/', $package),
            )),
            'existing_network' => [
                'subnet_id' => $vm->network['subnet_id'] ?? null,
                'security_group_ids' => $vm->network['security_group_ids'] ?? [],
            ],
        ];
    }

    private function detectOs(VirtualMachine $vm): string
    {
        $image = $vm->image ?? '';

        if (str_contains($image, 'ubuntu') || str_contains($image, 'Ubuntu')) {
            if (str_contains($image, '24')) {
                return 'Ubuntu 24.04';
            }
            if (str_contains($image, '22')) {
                return 'Ubuntu 22.04';
            }
            if (str_contains($image, '20')) {
                return 'Ubuntu 20.04';
            }

            return 'Ubuntu Linux';
        }

        return 'Linux';  // generic fallback
    }

    private function sshUser(VirtualMachine $vm): string
    {
        return match ($vm->provider) {
            'aws' => 'ubuntu',
            'gcp' => 'intelliconops',
            default => 'intelliconops',
        };
    }

    // ── DeepSeek ─────────────────────────────────────────────────────────────

    private function requestPlanFromDeepSeek(string $prompt, array $context, array $knowledge): array
    {
        $response = Http::withToken(config('services.deepseek.api_key'))
            ->acceptJson()
            ->timeout(120)
            ->post($this->deepSeekEndpoint(), [
                'model' => config('services.deepseek.model'),
                'messages' => [
                    ['role' => 'system', 'content' => $this->systemPrompt()],
                    ['role' => 'user', 'content' => json_encode([
                        'intent' => $prompt,
                        'vm_context' => $context,
                        'approved_knowledge' => $knowledge,
                    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)],
                ],
                'response_format' => ['type' => 'json_object'],
                'max_tokens' => 4096,
                'temperature' => 0.2,
            ]);

        if ($response->failed()) {
            throw new RuntimeException('DeepSeek rejected the Day-2 request (HTTP '.$response->status().').');
        }

        $content = $response->json('choices.0.message.content');
        if (! is_string($content) || blank($content)) {
            throw new RuntimeException('DeepSeek returned an empty response.');
        }

        try {
            $decoded = json_decode($content, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new RuntimeException('DeepSeek returned malformed JSON.');
        }

        if (! is_array($decoded['day2_plan'] ?? null)) {
            throw new RuntimeException('DeepSeek did not return the required day2_plan object.');
        }

        return $decoded['day2_plan'];
    }

    private function systemPrompt(): string
    {
        return <<<'PROMPT'
You are the IntelliconOps Day-2 AI operations planner. Return one valid JSON object with no markdown or commentary.

The object must have a top-level "day2_plan" key containing: summary, risk_level (low/medium/high), operations (array), and verification (array).

Each operation in the operations array must be:
- engine: "ansible" for host configuration, or "opentofu" only for network_security_change.
- description: a short, human-readable description of what it does.
- action: one of install_package, remove_package, service_control, create_file, create_directory, line_in_file, apt_upgrade, restart_failed_services, diagnostic_bundle, diagnostic_command, collect_vm_stats, docker_container, network_security_change.
- spec: detailed parameters:
  For install_package: {"name": "apache2", "state": "present"}
  For remove_package: {"name": "nginx", "state": "absent"}
  For service_control: {"name": "apache2", "state": "started", "enabled": true}
  For create_file: {"path": "/var/www/html/index.html", "content": "<html>...</html>", "owner": "root", "group": "root", "mode": "0644"}
  For create_directory: {"path": "/opt/app", "owner": "root", "group": "root", "mode": "0755"}
  For line_in_file: {"path":"/etc/example.conf","regexp":"^Setting=","line":"Setting=value"}
  For apt_upgrade: {"upgrade":"safe","autoremove":false}
  For diagnostic_bundle: {}
  For diagnostic_command: {"argv":["df","-h"]} (read-only allowlisted diagnostics only)
  For collect_vm_stats: {"filename":"vm_stats.json"}
  For docker_container: {"name":"nginx","image":"nginx:1.27","published_ports":["8080:80"],"restart_policy":"unless-stopped"}
  For network_security_change: {"protocol":"tcp","port":80,"source_cidrs":["0.0.0.0/0"]}

Each verification entry must be:
- type: "service", "http", "port", "file", "artifact", "package", or "command"
- description: human-readable what is being verified
- spec: parameters for the check. For a private VM-facts artifact use {"filename":"vm_stats.json"}; for a remote file check use {"path":"/absolute/remote/path"}.

Important rules:
- Never generate destructive or irreversible operations. Do not generate data deletion, user deletion, disk/partition, routing, or security-disable actions.
- Never include credentials, tokens, private keys, or secrets.
- For Ubuntu/Debian systems, use apt package manager.
- On Ubuntu and Debian the SSH service unit is named "ssh", never "sshd".
- Never emit a free-form shell command. diagnostic_command must use argv and only the documented read-only binaries.
- Use diagnostic_bundle for CPU, memory, disk, I/O, failed-service, socket, and recent-warning investigation.
- When asked to collect VM details such as hostname, IP addresses, OS, architecture, vCPU, RAM, disks, or interfaces into a JSON file, use collect_vm_stats. Do not use a command, create a remote file, select a storage path, or invent values. Default an omitted filename to vm_stats.json and add an artifact verification for that filename.
- Use apt_upgrade for patching and restart_failed_services to recover failed services.
- Use line_in_file or create_file for configuration changes.
- Use docker_container for a requested container deployment.
- Use network_security_change only when the requested outcome needs a cloud ingress rule; it is reviewed and executed in the separate OpenTofu saved-plan workflow.
- Prefer service_control with enabled:true over raw systemctl commands.
- When the user asks to "install" a web server, include the install and the service start/enable.
- When the user asks for content ("show X"), include a create_file for the HTML content.
- When content says "Hello World", create a sensible HTML page.

Example JSON shape:
{"day2_plan":{"summary":"Install and configure Apache","risk_level":"low","operations":[{"engine":"ansible","description":"Install apache2","action":"install_package","spec":{"name":"apache2","state":"present"}},{"engine":"ansible","description":"Enable and start Apache","action":"service_control","spec":{"name":"apache2","state":"started","enabled":true}},{"engine":"ansible","description":"Create index.html with Hello World","action":"create_file","spec":{"path":"/var/www/html/index.html","content":"<!DOCTYPE html>\n<html>\n<body>\n<h1>Hello World!</h1>\n</body>\n</html>\n","owner":"root","group":"root","mode":"0644"}}],"verification":[{"type":"service","description":"Check Apache is running","spec":{"name":"apache2","expected":"running"}},{"type":"http","description":"Verify Hello World response","spec":{"host":"VM_PRIVATE_IP","port":80,"path":"/","expected_status":200,"expected_content":"Hello World"}}]}}
PROMPT;
    }

    private function deepSeekConfigured(): bool
    {
        return filled(config('services.deepseek.api_key'))
            && filled(config('services.deepseek.url'))
            && filled(config('services.deepseek.model'));
    }

    private function deepSeekEndpoint(): string
    {
        $url = rtrim((string) config('services.deepseek.url'), '/');

        return str_ends_with($url, '/chat/completions') ? $url : $url.'/chat/completions';
    }

    private function sanitizePrompt(string $prompt): string
    {
        $prompt = preg_replace('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/u', ' ', $prompt) ?? '';
        $prompt = preg_replace('/(?i)\b(password|passwd|api[_ -]?key|token|secret|private[_ -]?key)\b\s*[:=]\s*\S+/', '$1=[REDACTED]', $prompt) ?? $prompt;
        $prompt = trim($prompt);
        if ($prompt === '') {
            throw new RuntimeException('The Day-2 request is empty after sanitization.');
        }

        return Str::limit($prompt, 4000, '');
    }

    private function validateAnsiblePolicy(string $playbook): void
    {
        $blockedPatterns = [
            '/\bansible\.builtin\.(shell|raw|script):/i',
            '/(^|\n)\s*(shell|raw|script):/i',
            '/\bdelegate_to\s*:\s*(localhost|127\.0\.0\.1)/i',
            '/\bconnection\s*:\s*local\b/i',
            '/\b(no_log\s*:\s*false|ignore_errors\s*:\s*true)\b/i',
            '/\b(rm\s+-|mkfs|fdisk|parted|shutdown|reboot)\b/i',
        ];
        foreach ($blockedPatterns as $pattern) {
            if (preg_match($pattern, $playbook)) {
                throw new RuntimeException('The Ansible revision violates the Day-2 execution policy.');
            }
        }
        if (preg_match('/(?i)(BEGIN [A-Z ]*PRIVATE KEY|AKIA[0-9A-Z]{16}|password\s*:\s*[^{$\s][^\n]*)/', $playbook)) {
            throw new RuntimeException('The Ansible revision appears to contain a credential or private key.');
        }
    }

    /** @return array<string, mixed> */
    private function rollbackPlan(array $plan): array
    {
        $operations = collect($plan['operations'] ?? [])->reverse()->map(function (array $operation) {
            $spec = $operation['spec'] ?? [];

            return match ($operation['action'] ?? null) {
                'install_package' => [
                    'engine' => 'ansible', 'action' => 'remove_package',
                    'description' => 'Remove package installed by this operation',
                    'spec' => ['name' => $spec['name'], 'state' => 'absent'],
                ],
                'create_directory' => null, // ownership of pre-existing directories cannot be inferred safely
                'service_control' => [
                    'engine' => 'ansible', 'action' => 'service_control',
                    'description' => 'Stop service started by this operation',
                    'spec' => ['name' => $spec['name'], 'state' => 'stopped', 'enabled' => false],
                ],
                'docker_container' => [
                    'engine' => 'ansible', 'action' => 'docker_container',
                    'description' => 'Remove container deployed by this operation',
                    'spec' => [...$spec, 'state' => 'absent'],
                ],
                default => null,
            };
        })->filter()->values()->all();

        return [
            'summary' => 'Rollback '.$plan['summary'],
            'risk_level' => $operations === [] ? 'low' : 'medium',
            'requires_approval' => true,
            'mode' => 'rollback',
            'operations' => $operations,
            'verification' => [],
        ];
    }

    private function pythonVerificationManifest(array $plan): ?string
    {
        if (($plan['verification'] ?? []) === []) {
            return null;
        }

        $manifest = json_encode($plan['verification'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        return "# IntelliconOps controlled verification manifest (not an arbitrary remote script)\n"
            ."VERIFICATION_CHECKS = {$manifest}\n";
    }

    private function opentofuFromPlan(array $plan, array $context): ?string
    {
        $operations = collect($plan['operations'] ?? [])->where('engine', 'opentofu')->values();
        if ($operations->isEmpty()) {
            return null;
        }

        $manifest = json_encode([
            'provider' => $context['cloud_provider'],
            'vm_id' => $context['vm_id'],
            'operations' => $operations->all(),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        return "# Controlled OpenTofu intent manifest. Import into the catalog-backed saved-plan workflow; never apply directly.\n"
            .'# '.str_replace("\n", "\n# ", $manifest)."\n";
    }

    // ── Risk ─────────────────────────────────────────────────────────────────

    private function classifyRisk(array $plan): string
    {
        $actions = collect($plan['operations'] ?? [])->pluck('action');
        $highActions = ['kernel_update', 'disk_partition', 'user_delete', 'data_delete'];

        if ($actions->intersect($highActions)->isNotEmpty()) {
            return 'high';
        }
        if ($actions->contains('shell_command')) {
            return 'medium';
        }

        return $plan['risk_level'] ?? 'low';
    }

    // ── Ansible ──────────────────────────────────────────────────────────────

    private function ansibleFromPlan(array $plan, array $context): string
    {
        $ops = $plan['operations'] ?? [];
        $tasks = [];
        foreach ($ops as $op) {
            if (($op['engine'] ?? '') !== 'ansible') {
                continue;
            }
            $tasks[] = $this->ansibleTask($op);
        }

        if (empty($tasks)) {
            return '';
        }

        $tasksYaml = implode("\n\n", $tasks);

        return <<<YAML
---
- name: IntelliconOps AI Day-2 operation
  hosts: all
  gather_facts: false
  become: true
  tasks:

{$tasksYaml}
YAML;
    }

    private function ansibleTask(array $op): string
    {
        $desc = $op['description'] ?? $op['action'];
        $spec = $op['spec'] ?? [];
        $name = $this->yamlScalar($desc);

        return match ($op['action'] ?? '') {
            'install_package' => $this->indent(8, <<<TASK
- name: {$name}
  ansible.builtin.apt:
    name: {$this->yamlScalar($spec['name'])}
    state: present
    update_cache: true
TASK),
            'remove_package' => $this->indent(8, <<<TASK
- name: {$name}
  ansible.builtin.apt:
    name: {$this->yamlScalar($spec['name'])}
    state: absent
    autoremove: true
TASK),
            'service_control' => $this->indent(8, <<<TASK
- name: {$name}
  ansible.builtin.service:
    name: {$this->yamlScalar($spec['name'])}
    state: {$this->yamlScalar($spec['state'])}
    enabled: {$this->yamlBool($spec['enabled'] ?? false)}
TASK),
            'create_file' => $this->ansibleCreateFile($desc, $spec),
            'create_directory' => $this->indent(8, <<<TASK
- name: {$name}
  ansible.builtin.file:
    path: {$this->yamlScalar($spec['path'])}
    state: directory
    owner: {$this->yamlScalar($spec['owner'])}
    group: {$this->yamlScalar($spec['group'])}
    mode: {$this->yamlScalar($spec['mode'])}
TASK),
            'line_in_file' => $this->indent(8, <<<TASK
- name: {$name}
  ansible.builtin.lineinfile:
    path: {$this->yamlScalar($spec['path'])}
    regexp: {$this->yamlScalar($spec['regexp'])}
    line: {$this->yamlScalar($spec['line'])}
    backup: true
TASK),
            'apt_upgrade' => $this->indent(8, <<<TASK
- name: {$name}
  ansible.builtin.apt:
    update_cache: true
    upgrade: {$this->yamlScalar($spec['upgrade'])}
    autoremove: {$this->yamlBool($spec['autoremove'])}
TASK),
            'restart_failed_services' => $this->restartFailedServicesTasks($name),
            'diagnostic_bundle' => $this->diagnosticBundleTasks($desc),
            'diagnostic_command', 'shell_command' => $this->indent(8, <<<TASK
- name: {$name}
  ansible.builtin.command:
    argv: {$this->yamlInline($spec['argv'] ?? [])}
  register: _cmd_output
  changed_when: false
TASK),
            'collect_vm_stats' => $this->collectVmStatsTasks($desc, $spec),
            'docker_container' => $this->indent(8, <<<TASK
- name: {$name}
  community.docker.docker_container:
    name: {$this->yamlScalar($spec['name'])}
    image: {$this->yamlScalar($spec['image'])}
    state: {$this->yamlScalar($spec['state'] ?? 'started')}
    restart_policy: {$this->yamlScalar($spec['restart_policy'])}
    published_ports: {$this->yamlInline($spec['published_ports'])}
TASK),
            default => $this->indent(8, "# Unsupported action: {$op['action']}"),
        };
    }

    private function ansibleCreateFile(string $desc, array $spec): string
    {
        $content = str_replace("\n", "\n      ", $spec['content'] ?? '');

        return $this->indent(8, <<<YAML
- name: {$this->yamlScalar($desc)}
  ansible.builtin.copy:
    dest: {$this->yamlScalar($spec['path'])}
    content: |
      {$content}
    owner: {$this->yamlScalar($spec['owner'])}
    group: {$this->yamlScalar($spec['group'])}
    mode: {$this->yamlScalar($spec['mode'])}
    backup: true
YAML);
    }

    private function restartFailedServicesTasks(string $name): string
    {
        return $this->indent(8, <<<YAML
- name: {$name} - collect service state
  ansible.builtin.service_facts:

- name: {$name}
  ansible.builtin.service:
    name: "{{ item.key | regex_replace('\\.service$', '') }}"
    state: restarted
  loop: "{{ ansible_facts.services | dict2items }}"
  when: item.value.state == 'failed'
YAML);
    }

    private function diagnosticBundleTasks(string $description): string
    {
        $commands = [
            ['label' => 'load', 'argv' => ['uptime']],
            ['label' => 'memory', 'argv' => ['free', '-m']],
            ['label' => 'disk capacity', 'argv' => ['df', '-h']],
            ['label' => 'disk inodes', 'argv' => ['df', '-i']],
            ['label' => 'network sockets', 'argv' => ['ss', '-s']],
            ['label' => 'failed services', 'argv' => ['systemctl', '--failed', '--no-pager']],
            ['label' => 'recent warnings', 'argv' => ['journalctl', '--no-pager', '-p', 'warning', '-n', '100']],
        ];

        return collect($commands)->map(function (array $command) use ($description) {
            $taskName = $this->yamlScalar($description.' — '.$command['label']);
            $argv = $this->yamlInline($command['argv']);

            return $this->indent(8, <<<YAML
- name: {$taskName}
  ansible.builtin.command:
    argv: {$argv}
  register: day2_diagnostics
  changed_when: false
  failed_when: false
YAML);
        })->implode("\n\n");
    }

    private function collectVmStatsTasks(string $description, array $spec): string
    {
        $name = $this->yamlScalar($description);

        return $this->indent(8, <<<YAML
- name: {$name}
  ansible.builtin.setup:
    gather_subset:
      - '!all'
      - min
      - hardware
      - network
      - virtual
  no_log: true
  changed_when: false
YAML);
    }

    private function yamlScalar(mixed $value): string
    {
        return json_encode((string) $value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    private function yamlInline(array $value): string
    {
        return json_encode(array_values($value), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    private function yamlBool(bool $value): string
    {
        return $value ? 'true' : 'false';
    }

    private function indent(int $spaces, string $text): string
    {
        $prefix = str_repeat(' ', $spaces);

        return $prefix.str_replace("\n", "\n".$prefix, $text);
    }

    // ── Execution ────────────────────────────────────────────────────────────

    /**
     * @return array{0: bool, 1: string, 2: string|null, 3: array}
     */
    private function executeAnsiblePlaybook(VirtualMachine $vm, string $playbook, array $plan = []): array
    {
        if (blank($playbook)) {
            return [false, '', 'No Ansible playbook to execute.', []];
        }

        $provider = $vm->provider;
        $remoteUser = $this->sshUser($vm);
        $host = (string) $vm->private_ip;

        if (blank($host)) {
            return [false, '', 'VM has no private IP address.', []];
        }

        try {
            // Use the existing automation execution pipeline
            $result = $this->worker->executeAutomationStepRaw([
                'provider' => $provider,
                'host' => $host,
                'remote_user' => $remoteUser,
                'requires_ssh_key' => true,
                'step' => [
                    'key' => 'ai_day2',
                    'name' => 'AI Day-2 operation',
                    'type' => 'ansible',
                    'timeout_seconds' => 600,
                    'config' => [
                        'playbook' => $playbook,
                        'artifact_requests' => collect($plan['operations'] ?? [])
                            ->where('action', 'collect_vm_stats')
                            ->map(fn (array $operation) => [
                                'kind' => 'vm_facts',
                                'display_name' => $operation['spec']['filename'] ?? 'vm_stats.json',
                            ])->values()->all(),
                    ],
                ],
            ]);

            $ok = (bool) ($result['ok'] ?? false);
            $output = $result['output'] ?? '';

            return [$ok, $output, $ok ? null : ($result['details']['error'] ?? 'Ansible execution failed.'), $result['details']['artifacts'] ?? []];
        } catch (Throwable $e) {
            return [false, $e->getMessage(), $e->getMessage(), []];
        }
    }

    // ── Verification ─────────────────────────────────────────────────────────

    private function verify(VirtualMachine $vm, array $checks, ?AiDay2Operation $operation = null): array
    {
        $results = [];

        foreach ($checks as $check) {
            $type = $check['type'] ?? '';
            $spec = $check['spec'] ?? [];
            $description = $check['description'] ?? $type;

            try {
                match ($type) {
                    'service' => $results[] = $this->verifyService($vm, $spec, $description),
                    'http' => $results[] = $this->verifyHttp($vm, $spec, $description),
                    'port' => $results[] = $this->verifyPort($vm, $spec, $description),
                    'file' => $results[] = $this->verifyFile($vm, $spec, $description),
                    'artifact' => $results[] = $this->verifyArtifact($operation, $spec, $description),
                    'package' => $results[] = $this->verifyPackage($vm, $spec, $description),
                    'command' => $results[] = $this->verifyCommand($vm, $spec, $description),
                    default => $results[] = [
                        'type' => $type,
                        'description' => $description,
                        'passed' => false,
                        'message' => 'Unsupported verification type.',
                    ],
                };
            } catch (Throwable $e) {
                $results[] = [
                    'type' => $type,
                    'description' => $description,
                    'passed' => false,
                    'message' => $e->getMessage(),
                ];
            }
        }

        return $results;
    }

    private function verifyArtifact(?AiDay2Operation $operation, array $spec, string $description): array
    {
        $filename = $spec['filename'] ?? '';
        $artifact = $operation?->artifacts()->where('kind', 'vm_facts')->where('display_name', $filename)->latest()->first();
        $passed = $artifact !== null;

        return [
            'type' => 'artifact',
            'description' => $description,
            'passed' => $passed,
            'message' => $passed
                ? "Stored {$filename} as a private operation artifact ({$artifact->size_bytes} bytes, SHA-256 {$artifact->sha256})."
                : "The private {$filename} operation artifact was not stored.",
        ];
    }

    private function verifyService(VirtualMachine $vm, array $spec, string $description): array
    {
        $name = $spec['name'] ?? '';
        $expected = $spec['expected'] ?? 'running';

        if (! preg_match('/^[a-zA-Z0-9_.@-]+$/', $name) || ! in_array($expected, ['running', 'stopped'], true)) {
            return ['type' => 'service', 'description' => $description, 'passed' => false, 'message' => 'Invalid service verification parameters.'];
        }

        $systemdExpected = $expected === 'running' ? 'active' : 'inactive';

        $playbook = <<<YAML
---
- name: Verify {$name} service
  hosts: all
  gather_facts: false
  tasks:
    - name: Read {$name} service state
      ansible.builtin.command:
        argv: ["systemctl", "is-active", {$this->yamlScalar($name)}]
      register: service_state
      changed_when: false
      failed_when: service_state.stdout != '{$systemdExpected}'
YAML;

        try {
            $result = $this->worker->executeAutomationStepRaw([
                'provider' => $vm->provider,
                'host' => (string) $vm->private_ip,
                'remote_user' => $this->sshUser($vm),
                'requires_ssh_key' => true,
                'step' => [
                    'key' => 'verify_svc_'.$name,
                    'name' => $description,
                    'type' => 'ansible',
                    'timeout_seconds' => 30,
                    'config' => ['playbook' => $playbook],
                ],
            ]);

            $ok = (bool) ($result['ok'] ?? false);

            return [
                'type' => 'service',
                'description' => $description,
                'passed' => $ok,
                'message' => $ok ? "{$name} is {$expected}." : ($result['output'] ?? 'Verification failed.'),
            ];
        } catch (Throwable $e) {
            return ['type' => 'service', 'description' => $description, 'passed' => false, 'message' => $e->getMessage()];
        }
    }

    private function verifyHttp(VirtualMachine $vm, array $spec, string $description): array
    {
        $host = match ($spec['host'] ?? 'VM_PRIVATE_IP') {
            'VM_PUBLIC_IP' => (string) $vm->public_ip,
            'VM_PRIVATE_IP' => (string) $vm->private_ip,
            default => (string) $spec['host'],
        };
        $port = $spec['port'] ?? 80;
        $path = $spec['path'] ?? '/';
        $expectedStatus = $spec['expected_status'] ?? 200;
        $expectedContent = $spec['expected_content'] ?? null;

        try {
            $result = $this->worker->executeAutomationStepRaw([
                'provider' => $vm->provider,
                'host' => (string) $host,
                'remote_user' => $this->sshUser($vm),
                'requires_ssh_key' => true,
                'step' => [
                    'key' => 'verify_http',
                    'name' => $description,
                    'type' => 'health_check',
                    'timeout_seconds' => 30,
                    'config' => [
                        'type' => 'http',
                        'path' => $path,
                        'port' => $port,
                        'expected_status' => $expectedStatus,
                        'expected_content' => $expectedContent,
                    ],
                ],
            ]);

            $ok = (bool) ($result['ok'] ?? false);

            return [
                'type' => 'http',
                'description' => $description,
                'passed' => $ok,
                'message' => $ok
                    ? "HTTP {$expectedStatus} OK".($expectedContent ? ' with expected content.' : '.')
                    : ($result['output'] ?? 'HTTP check failed.'),
            ];
        } catch (Throwable $e) {
            return ['type' => 'http', 'description' => $description, 'passed' => false, 'message' => $e->getMessage()];
        }
    }

    private function verifyPort(VirtualMachine $vm, array $spec, string $description): array
    {
        $port = $spec['port'] ?? 80;
        $expected = $spec['expected'] ?? 'listening';
        $state = $expected === 'listening' ? 'started' : 'stopped';
        $playbook = <<<YAML
---
- name: Verify TCP port {$port}
  hosts: all
  gather_facts: false
  tasks:
    - name: {$this->yamlScalar($description)}
      ansible.builtin.wait_for:
        host: 127.0.0.1
        port: {$port}
        state: {$state}
        timeout: 5
YAML;

        return $this->verificationPlaybook($vm, 'port', $description, 'verify_port_'.$port, $playbook, "Port {$port} is {$expected}.");
    }

    private function verifyFile(VirtualMachine $vm, array $spec, string $description): array
    {
        $path = $this->yamlScalar($spec['path']);
        $checksum = $spec['checksum'] ?? null;
        $checksumAssertion = $checksum
            ? "\n        - file_state.stat.checksum == ".$this->yamlScalar($checksum)
            : '';
        $playbook = <<<YAML
---
- name: Verify managed file
  hosts: all
  gather_facts: false
  tasks:
    - name: Read managed file state
      ansible.builtin.stat:
        path: {$path}
        checksum_algorithm: sha256
      register: file_state
    - name: {$this->yamlScalar($description)}
      ansible.builtin.assert:
        that:
          - file_state.stat.exists
          - file_state.stat.isreg{$checksumAssertion}
YAML;

        return $this->verificationPlaybook($vm, 'file', $description, 'verify_file', $playbook, 'File exists and matches the expected state.');
    }

    private function verifyPackage(VirtualMachine $vm, array $spec, string $description): array
    {
        $name = $this->yamlScalar($spec['name']);
        $assertion = $spec['expected'] === 'installed'
            ? "{$name} in ansible_facts.packages"
            : "{$name} not in ansible_facts.packages";
        $playbook = <<<YAML
---
- name: Verify package state
  hosts: all
  gather_facts: false
  tasks:
    - name: Collect package facts
      ansible.builtin.package_facts:
        manager: auto
    - name: {$this->yamlScalar($description)}
      ansible.builtin.assert:
        that:
          - {$assertion}
YAML;

        return $this->verificationPlaybook($vm, 'package', $description, 'verify_package', $playbook, "Package {$spec['name']} is {$spec['expected']}.");
    }

    private function verifyCommand(VirtualMachine $vm, array $spec, string $description): array
    {
        $expected = $spec['expected_output'] ?? null;
        $assertion = $expected === null ? '' : <<<YAML

    - name: Assert diagnostic output
      ansible.builtin.assert:
        that:
          - {$this->yamlScalar($expected)} in verification_command.stdout
YAML;
        $playbook = <<<YAML
---
- name: Run controlled verification
  hosts: all
  gather_facts: false
  tasks:
    - name: {$this->yamlScalar($description)}
      ansible.builtin.command:
        argv: {$this->yamlInline($spec['argv'])}
      register: verification_command
      changed_when: false{$assertion}
YAML;

        return $this->verificationPlaybook($vm, 'command', $description, 'verify_cmd', $playbook, 'Controlled verification command succeeded.');
    }

    private function verificationPlaybook(VirtualMachine $vm, string $type, string $description, string $key, string $playbook, string $success): array
    {
        try {
            $result = $this->worker->executeAutomationStepRaw([
                'provider' => $vm->provider,
                'host' => (string) $vm->private_ip,
                'remote_user' => $this->sshUser($vm),
                'requires_ssh_key' => true,
                'step' => [
                    'key' => $key,
                    'name' => $description,
                    'type' => 'ansible',
                    'timeout_seconds' => 30,
                    'config' => ['playbook' => $playbook],
                ],
            ]);
            $ok = (bool) ($result['ok'] ?? false);

            return [
                'type' => $type,
                'description' => $description,
                'passed' => $ok,
                'message' => $ok ? $success : ($result['output'] ?? 'Verification failed.'),
            ];
        } catch (Throwable $e) {
            return ['type' => $type, 'description' => $description, 'passed' => false, 'message' => $e->getMessage()];
        }
    }
}
