<?php

namespace App\Http\Controllers;

use App\Models\AutomationKnowledgeSource;
use App\Models\RbacGroup;
use App\Models\User;
use App\Services\BlueprintDraftAssistant;
use App\Support\Audit;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AutomationKnowledgeController extends Controller
{
    public function index(Request $request, BlueprintDraftAssistant $assistant)
    {
        abort_unless($request->user()->hasAnyPermission(['knowledge.manage', 'knowledge.approve']), 403);

        $authoring = $assistant->configuration();
        $showArchived = $request->query('view') === 'archived';
        $sources = AutomationKnowledgeSource::with(['creator', 'approver', 'owner', 'rbacGroup', 'currentRevision.owner']);

        if ($showArchived) {
            $sources->onlyTrashed();
        }

        return view('automation-knowledge.index', [
            'sources' => $sources->latest($showArchived ? 'deleted_at' : 'created_at')->get(),
            'showArchived' => $showArchived,
            'activeCount' => AutomationKnowledgeSource::query()->count(),
            'archivedCount' => AutomationKnowledgeSource::onlyTrashed()->count(),
            'sourceTypes' => config('automation-knowledge.source_types', []),
            'dataClassifications' => config('automation-knowledge.data_classifications', []),
            'policyAuthorities' => config('automation-knowledge.policy_authorities', []),
            'environments' => config('automation-knowledge.environments', []),
            'resourceTypes' => config('automation-knowledge.resource_types', []),
            'policyValidators' => config('automation-knowledge.policy_validators', []),
            'owners' => User::query()->where('active', true)->orderBy('name')->get(['id', 'name', 'email']),
            'rbacGroups' => RbacGroup::query()->where('is_active', true)->orderBy('name')->get(['id', 'name']),
            'authoringConfigured' => $authoring['connected'],
            'authoringDriver' => $authoring['driver'],
            'authoringLabel' => $authoring['label'],
            'authoringModel' => $authoring['model'],
        ]);
    }

    public function store(Request $request)
    {
        abort_unless($request->user()->hasPermission('knowledge.manage'), 403);
        $request->merge([
            'source_type' => $request->input('source_type', 'manual_standard'),
            'owner_user_id' => $request->input('owner_user_id', $request->user()->id),
            'data_classification' => $request->input('data_classification', 'unknown'),
            'policy_authority' => $request->input('policy_authority', 'advisory'),
        ]);
        $data = $request->validate([
            'title' => ['required', 'string', 'max:160'],
            'category' => ['required', 'string', 'max:64'],
            'source_type' => ['required', Rule::in(array_keys(config('automation-knowledge.source_types', [])))],
            'owner_user_id' => ['required', Rule::exists('users', 'id')->where('active', true)],
            'rbac_group_id' => ['nullable', Rule::exists('rbac_groups', 'id')->where('is_active', true)],
            'valid_from' => ['nullable', 'date'],
            'valid_until' => ['nullable', 'date'],
            'provider' => ['nullable', 'in:azure,mock,aws,gcp,hyperv'],
            'os_family' => ['nullable', 'in:linux,windows'],
            'environment' => ['nullable', Rule::in(array_keys(config('automation-knowledge.environments', [])))],
            'resource_type' => ['nullable', Rule::in(array_keys(config('automation-knowledge.resource_types', [])))],
            'data_classification' => ['required', Rule::in(array_keys(config('automation-knowledge.data_classifications', [])))],
            'policy_authority' => ['required', Rule::in(array_keys(config('automation-knowledge.policy_authorities', [])))],
            'validator_key' => ['nullable', Rule::in(array_keys(config('automation-knowledge.policy_validators', [])))],
            'tags' => ['nullable', 'string', 'max:1000'],
            'content' => ['required', 'string', 'min:20', 'max:50000'],
        ]);
        if (isset($data['valid_from'], $data['valid_until']) && strtotime($data['valid_until']) <= strtotime($data['valid_from'])) {
            throw ValidationException::withMessages([
                'valid_until' => 'The validity end must be after the validity start.',
            ]);
        }
        $source = AutomationKnowledgeSource::create([
            ...$data,
            'slug' => Str::slug($data['title']).'-'.Str::lower(Str::random(6)),
            'tags' => collect(explode(',', $data['tags'] ?? ''))->map(fn ($tag) => trim($tag))->filter()->unique()->take(30)->values()->all(),
            'checksum' => hash('sha256', $data['content']),
            'is_approved' => false,
            'created_by' => $request->user()->id,
        ]);
        Audit::record('automation_knowledge.created', $source, null, $this->snapshot($source));

        return back()->with('success', 'Knowledge source created in unapproved state. Review it before enabling retrieval.');
    }

    public function toggle(Request $request, AutomationKnowledgeSource $automationKnowledge)
    {
        abort_unless($request->user()->hasPermission('knowledge.approve'), 403);
        $before = $this->snapshot($automationKnowledge);
        $approved = ! $automationKnowledge->is_approved;
        if ($approved && $automationKnowledge->valid_until?->isPast()) {
            throw ValidationException::withMessages(['valid_until' => 'Expired knowledge cannot be approved.']);
        }
        if ($approved && $automationKnowledge->owner && ! $automationKnowledge->owner->active) {
            throw ValidationException::withMessages(['owner_user_id' => 'The knowledge owner must be active before approval.']);
        }
        if ($approved && $automationKnowledge->rbacGroup && ! $automationKnowledge->rbacGroup->is_active) {
            throw ValidationException::withMessages(['rbac_group_id' => 'The RBAC overlay group must be active before approval.']);
        }
        $automationKnowledge->update([
            'is_approved' => $approved,
            'approved_by' => $approved ? $request->user()->id : null,
            'approved_at' => $approved ? now() : null,
        ]);
        Audit::record($approved ? 'automation_knowledge.approved' : 'automation_knowledge.unapproved', $automationKnowledge, $before, $this->snapshot($automationKnowledge->fresh()));

        return back()->with('success', $approved ? 'Knowledge source approved for retrieval.' : 'Knowledge source removed from retrieval.');
    }

    public function destroy(Request $request, AutomationKnowledgeSource $automationKnowledge)
    {
        abort_unless($request->user()->hasPermission('knowledge.manage'), 403);
        $before = $this->snapshot($automationKnowledge);
        $automationKnowledge->delete();
        Audit::record('automation_knowledge.archived', $automationKnowledge, $before, $this->snapshot($automationKnowledge));

        return back()->with('success', 'Knowledge source archived. Its immutable revision history remains available for audit reconstruction.');
    }

    public function restore(Request $request, string $automationKnowledge)
    {
        abort_unless($request->user()->hasPermission('knowledge.manage'), 403);

        $source = AutomationKnowledgeSource::onlyTrashed()
            ->with('currentRevision')
            ->findOrFail($automationKnowledge);
        $before = $this->snapshot($source);
        $source->restore();
        $source->refresh();
        Audit::record('automation_knowledge.restored', $source, $before, $this->snapshot($source));

        return redirect()->route('automation-knowledge.index')
            ->with('success', 'Knowledge source restored for review. Approve it explicitly before it can be used for retrieval.');
    }

    private function snapshot(AutomationKnowledgeSource $source): array
    {
        return [
            ...$source->only(['id', 'title', 'slug', 'category', 'source_type', 'owner_user_id', 'rbac_group_id', 'valid_from', 'valid_until', 'provider', 'os_family', 'environment', 'resource_type', 'data_classification', 'policy_authority', 'validator_key', 'tags', 'checksum', 'is_approved', 'created_by', 'approved_by', 'approved_at']),
            'current_revision_id' => $source->current_revision_id,
            'current_revision' => $source->currentRevision?->revision,
            'revision_state' => $source->currentRevision?->state,
        ];
    }
}
