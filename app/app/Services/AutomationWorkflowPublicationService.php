<?php

namespace App\Services;

use App\Models\AutomationWorkflowVersion;
use App\Models\User;
use App\Support\Audit;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AutomationWorkflowPublicationService
{
    public function __construct(private readonly AutomationWorkflowDefinitionValidator $validator) {}

    public function publish(
        AutomationWorkflowVersion $version,
        User $user,
        ?string $changeLog = null,
    ): AutomationWorkflowVersion {
        if (! $user->hasPermission('*')) {
            throw new AuthorizationException('Only administrators can publish Automation Workflows.');
        }

        return DB::transaction(function () use ($version, $user, $changeLog): AutomationWorkflowVersion {
            $version = AutomationWorkflowVersion::query()->lockForUpdate()->findOrFail($version->id);
            if ($version->status !== AutomationWorkflowVersion::DRAFT) {
                throw ValidationException::withMessages([
                    'automation_workflow_definition' => 'Only a draft Automation Workflow version can be published.',
                ]);
            }

            $validated = $this->validator->validateVersion($version);
            $version->update([
                'definition_checksum' => $validated['checksum'],
                'status' => AutomationWorkflowVersion::PUBLISHED,
                'published_at' => now(),
                'change_log' => $changeLog,
            ]);
            $version->workflow()->update([
                'version' => $version->version,
                'status' => 'published',
                'updated_by' => $user->id,
            ]);
            Audit::record('automation_workflow.published', $version->workflow, null, [
                'automation_workflow_version_id' => $version->id,
                'version' => $version->version,
                'definition_checksum' => $validated['checksum'],
                'step_count' => count($validated['definition']['steps']),
            ]);

            return $version->fresh(['workflow', 'steps.blueprintVersion.blueprint']);
        });
    }
}
