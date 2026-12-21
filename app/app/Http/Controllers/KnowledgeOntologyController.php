<?php

namespace App\Http\Controllers;

use App\Models\KnowledgeAssertion;
use App\Models\KnowledgeConcept;
use App\Models\KnowledgeSourceRevision;
use App\Models\User;
use App\Services\Knowledge\KnowledgeOntologyService;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class KnowledgeOntologyController extends Controller
{
    private const VIEW_PERMISSIONS = ['knowledge.manage', 'knowledge.approve', 'knowledge.ontology.manage'];

    public function graph(Request $request)
    {
        abort_unless($request->user()->hasAnyPermission(self::VIEW_PERMISSIONS), 403);

        return view('automation-knowledge.graph', [
            'vocabularyVersion' => (string) config('knowledge-ontology.version'),
            'conceptCount' => KnowledgeConcept::whereIn('state', [KnowledgeConcept::PROPOSED, KnowledgeConcept::APPROVED])->count(),
            'assertionCount' => KnowledgeAssertion::whereIn('state', [KnowledgeAssertion::PROPOSED, KnowledgeAssertion::APPROVED])->count(),
        ]);
    }

    public function review(Request $request)
    {
        abort_unless($request->user()->hasAnyPermission(self::VIEW_PERMISSIONS), 403);

        $conceptRelations = [
            'aliases:id,knowledge_concept_id,alias',
            'creator:id,name,email',
            'rbacGroup:id,name',
            'sourceRevision:id,automation_knowledge_source_id,revision,state,checksum,valid_from,valid_until',
            'sourceRevision.source:id,title',
        ];
        $assertionRelations = [
            'subject:id,key,label,concept_type,state',
            'object:id,key,label,concept_type,state',
            'creator:id,name,email',
            'approver:id,name,email',
            'rbacGroup:id,name',
            'sourceRevision:id,automation_knowledge_source_id,revision,state,checksum,valid_from,valid_until',
            'sourceRevision.source:id,title',
        ];

        return view('automation-knowledge.review', [
            'conceptTypes' => config('knowledge-ontology.concept_types', []),
            'predicates' => config('knowledge-ontology.predicates', []),
            'citableRevisions' => $this->citableRevisions($request->user()),
            'relatableConcepts' => KnowledgeConcept::query()
                ->whereIn('state', [KnowledgeConcept::PROPOSED, KnowledgeConcept::APPROVED])
                ->orderBy('key')
                ->get(['id', 'key', 'label', 'state']),
            'proposedConcepts' => KnowledgeConcept::query()
                ->with($conceptRelations)
                ->where('state', KnowledgeConcept::PROPOSED)
                ->orderBy('created_at')
                ->get(),
            'proposedAssertions' => KnowledgeAssertion::query()
                ->with($assertionRelations)
                ->where('state', KnowledgeAssertion::PROPOSED)
                ->orderBy('created_at')
                ->get(),
            'approvedAssertionCount' => KnowledgeAssertion::query()
                ->where('state', KnowledgeAssertion::APPROVED)
                ->count(),
            'approvedAssertions' => KnowledgeAssertion::query()
                ->with($assertionRelations)
                ->where('state', KnowledgeAssertion::APPROVED)
                ->latest('approved_at')
                ->limit(100)
                ->get(),
        ]);
    }

    public function storeConcept(Request $request, KnowledgeOntologyService $ontology)
    {
        abort_unless($request->user()->hasPermission('knowledge.ontology.manage'), 403);
        $citable = $this->citableRevisions($request->user());
        $data = $request->validate([
            'concept_type' => ['required', Rule::in(array_keys(config('knowledge-ontology.concept_types', [])))],
            'key' => ['required', 'string', 'max:160'],
            'label' => ['required', 'string', 'max:160'],
            'description' => ['nullable', 'string', 'max:2000'],
            'aliases' => ['nullable', 'string', 'max:500'],
            'source_revision_id' => ['required', 'integer', Rule::in($citable->modelKeys())],
        ]);
        $revision = $citable->find((int) $data['source_revision_id']);

        $concept = $ontology->proposeConcept([
            'concept_type' => $data['concept_type'],
            'key' => $data['key'],
            'label' => $data['label'],
            'description' => $data['description'] ?? null,
            'aliases' => explode(',', $data['aliases'] ?? ''),
            'source_revision_id' => $revision->id,
            // ADR 0006: a proposal inherits the scope of the revision it cites.
            'rbac_group_id' => $revision->rbac_group_id,
        ], $request->user());

        return back()->with('success', "Concept [{$concept->key}] proposed for review.");
    }

    public function storeAssertion(Request $request, KnowledgeOntologyService $ontology)
    {
        abort_unless($request->user()->hasPermission('knowledge.ontology.manage'), 403);
        $citable = $this->citableRevisions($request->user());
        $data = $request->validate([
            'subject_concept_id' => ['required', 'integer', 'exists:knowledge_concepts,id'],
            'predicate' => ['required', Rule::in(array_keys(config('knowledge-ontology.predicates', [])))],
            'object_concept_id' => ['required', 'integer', 'exists:knowledge_concepts,id', 'different:subject_concept_id'],
            'confidence' => ['nullable', 'numeric', 'between:0,1'],
            'source_revision_id' => ['required', 'integer', Rule::in($citable->modelKeys())],
        ]);
        $revision = $citable->find((int) $data['source_revision_id']);

        $assertion = $ontology->proposeAssertion([
            'subject_concept_id' => (int) $data['subject_concept_id'],
            'predicate' => $data['predicate'],
            'object_concept_id' => (int) $data['object_concept_id'],
            'confidence' => isset($data['confidence']) ? (float) $data['confidence'] : null,
            'source_revision_id' => $revision->id,
            'rbac_group_id' => $revision->rbac_group_id,
        ], $request->user());
        $assertion->loadMissing(['subject', 'object']);

        return back()->with('success', "Relationship [{$assertion->subject->key} {$assertion->predicate} {$assertion->object->key}] proposed for review.");
    }

    public function approveConcept(Request $request, KnowledgeConcept $concept, KnowledgeOntologyService $ontology)
    {
        $concept = $ontology->approveConcept($concept, $request->user());

        return back()->with('success', "Concept [{$concept->key}] approved.");
    }

    public function rejectConcept(Request $request, KnowledgeConcept $concept, KnowledgeOntologyService $ontology)
    {
        $concept = $ontology->rejectConcept($concept, $request->user());

        return back()->with('success', "Concept proposal [{$concept->key}] declined and retained as deprecated history.");
    }

    public function approveAssertion(Request $request, KnowledgeAssertion $assertion, KnowledgeOntologyService $ontology)
    {
        $assertion->loadMissing(['subject', 'object']);
        $assertion = $ontology->approveAssertion($assertion, $request->user());

        return back()->with('success', "Relationship [{$assertion->subject->key} {$assertion->predicate} {$assertion->object->key}] approved and projected into the graph.");
    }

    public function rejectAssertion(Request $request, KnowledgeAssertion $assertion, KnowledgeOntologyService $ontology)
    {
        $assertion->loadMissing(['subject', 'object']);
        $assertion = $ontology->rejectAssertion($assertion, $request->user());

        return back()->with('success', "Relationship proposal [{$assertion->subject->key} {$assertion->predicate} {$assertion->object->key}] declined.");
    }

    public function withdrawAssertion(Request $request, KnowledgeAssertion $assertion, KnowledgeOntologyService $ontology)
    {
        $assertion->loadMissing(['subject', 'object']);
        $assertion = $ontology->withdrawAssertion($assertion, $request->user());

        return back()->with('success', "Relationship [{$assertion->subject->key} {$assertion->predicate} {$assertion->object->key}] withdrawn from graph traversal.");
    }

    public function graphData(Request $request)
    {
        abort_unless($request->user()->hasAnyPermission(self::VIEW_PERMISSIONS), 403);

        $types = config('knowledge-ontology.concept_types', []);
        $concepts = KnowledgeConcept::query()
            ->with(['rbacGroup:id,name', 'aliases:id,knowledge_concept_id,alias'])
            ->whereIn('state', [KnowledgeConcept::PROPOSED, KnowledgeConcept::APPROVED])
            ->orderBy('key')
            ->get();
        $conceptIds = $concepts->pluck('id')->all();

        $assertions = KnowledgeAssertion::query()
            ->with('rbacGroup:id,name')
            ->whereIn('state', [KnowledgeAssertion::PROPOSED, KnowledgeAssertion::APPROVED])
            ->whereIn('subject_concept_id', $conceptIds)
            ->whereIn('object_concept_id', $conceptIds)
            ->orderBy('id')
            ->get();

        $degrees = [];
        foreach ($assertions as $assertion) {
            $degrees[$assertion->subject_concept_id] = ($degrees[$assertion->subject_concept_id] ?? 0) + 1;
            $degrees[$assertion->object_concept_id] = ($degrees[$assertion->object_concept_id] ?? 0) + 1;
        }

        return response()->json([
            'vocabulary_version' => (string) config('knowledge-ontology.version'),
            'nodes' => $concepts->map(fn (KnowledgeConcept $concept) => [
                'id' => $concept->id,
                'key' => $concept->key,
                'label' => $concept->label,
                'description' => $concept->description,
                'type' => $concept->concept_type,
                'type_label' => $types[$concept->concept_type]['label'] ?? $concept->concept_type,
                'state' => $concept->state,
                'origin' => $concept->origin,
                'origin_version' => $concept->origin_version,
                'scope' => $concept->rbacGroup?->name ?? 'Global',
                'aliases' => $concept->aliases->pluck('alias')->values(),
                'degree' => $degrees[$concept->id] ?? 0,
            ])->values(),
            'links' => $assertions->map(fn (KnowledgeAssertion $assertion) => [
                'id' => $assertion->id,
                'source' => $assertion->subject_concept_id,
                'target' => $assertion->object_concept_id,
                'predicate' => $assertion->predicate,
                'state' => $assertion->state,
                'origin' => $assertion->origin,
                'origin_version' => $assertion->origin_version,
                'scope' => $assertion->rbacGroup?->name ?? 'Global',
            ])->values(),
        ]);
    }

    /**
     * Approved, currently valid revisions the caller may cite: global
     * knowledge plus overlays of their own effective RBAC groups.
     *
     * @return Collection<int, KnowledgeSourceRevision>
     */
    private function citableRevisions(User $user): Collection
    {
        return KnowledgeSourceRevision::query()
            ->with('rbacGroup:id,name')
            ->where('state', KnowledgeSourceRevision::APPROVED)
            ->where(fn ($validity) => $validity->whereNull('valid_from')->orWhere('valid_from', '<=', now()))
            ->where(fn ($validity) => $validity->whereNull('valid_until')->orWhere('valid_until', '>', now()))
            ->when(! $user->hasPermission('*'), fn ($query) => $query->where(fn ($scope) => $scope
                ->whereNull('rbac_group_id')
                ->orWhereIn('rbac_group_id', $user->effectiveRbacGroupIds())))
            ->orderBy('title')
            ->get();
    }
}
