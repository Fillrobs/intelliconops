<?php

namespace App\Http\Controllers;

use App\Models\KnowledgeChunk;
use App\Models\KnowledgeRetrievalEvent;
use App\Models\KnowledgeSourceRevision;
use App\Models\User;
use App\Services\Knowledge\KnowledgeAliasResolver;
use App\Services\Knowledge\KnowledgeScopeResolver;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

class KnowledgeRetrievalController extends Controller
{
    public function index(Request $request): View
    {
        $user = $request->user();
        abort_unless($user instanceof User && $user->hasPermission('knowledge.read'), 403);

        $provider = in_array($request->string('provider')->toString(), ['aws', 'azure', 'gcp', 'mock', 'any'], true)
            ? $request->string('provider')->toString()
            : '';
        $osFamily = in_array($request->string('os_family')->toString(), ['linux', 'windows', 'any'], true)
            ? $request->string('os_family')->toString()
            : '';
        $triggerType = in_array($request->string('trigger_type')->toString(), [
            'blueprint_draft', 'blueprint_revision', 'workflow_composition', 'ai_day2', 'evaluation', 'unknown',
        ], true) ? $request->string('trigger_type')->toString() : '';

        return view('automation-knowledge.retrievals.index', [
            'events' => KnowledgeRetrievalEvent::query()
                ->where('user_id', $user->id)
                ->when($provider === 'any', fn ($query) => $query->whereNull('provider'))
                ->when($provider !== '' && $provider !== 'any', fn ($query) => $query->where('provider', $provider))
                ->when($osFamily === 'any', fn ($query) => $query->whereNull('os_family'))
                ->when($osFamily !== '' && $osFamily !== 'any', fn ($query) => $query->where('os_family', $osFamily))
                ->when($triggerType === 'unknown', fn ($query) => $query->whereNull('trigger_type'))
                ->when($triggerType !== '' && $triggerType !== 'unknown', fn ($query) => $query->where('trigger_type', $triggerType))
                ->latest()
                ->paginate(25)
                ->withQueryString(),
            'filters' => compact('provider', 'osFamily', 'triggerType'),
        ]);
    }

    public function show(
        Request $request,
        KnowledgeRetrievalEvent $event,
        KnowledgeScopeResolver $scopeResolver,
        KnowledgeAliasResolver $aliasResolver,
    ): View {
        $user = $request->user();
        abort_unless($user instanceof User && $user->hasPermission('knowledge.read'), 403);
        abort_unless((int) $event->user_id === (int) $user->id, 404);

        $overlayGroupIds = $scopeResolver->overlayGroupIds(
            $user,
            $event->rbac_group_id,
            $event->target_vm_group_id,
        );
        $trace = $event->candidate_trace ?? [];
        $targetVisible = $scopeResolver->targetIsVisibleTo($user, $event->target_vm_group_id);
        $conceptKeys = collect($trace)
            ->flatMap(fn (array $candidate): array => is_array($candidate['matched_concepts'] ?? null) ? $candidate['matched_concepts'] : [])
            ->filter(fn (mixed $key): bool => is_string($key))
            ->unique()
            ->values()
            ->all();
        $eligibleConceptKeys = $targetVisible && $conceptKeys !== []
            ? $aliasResolver->eligibleConceptKeys($conceptKeys, $overlayGroupIds, $event->provider, $event->os_family)
            : [];
        $selectedIds = collect($event->selected_chunks ?? [])
            ->pluck('chunk_id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();
        $chunkIds = collect($trace)
            ->pluck('chunk_id')
            ->filter(fn (mixed $id): bool => is_numeric($id))
            ->map(fn (mixed $id): int => (int) $id)
            ->unique()
            ->values()
            ->all();

        $chunks = KnowledgeChunk::query()
            ->with('revision')
            ->whereIn('knowledge_chunks.id', $chunkIds)
            ->when(! $targetVisible, fn ($query) => $query->whereRaw('1 = 0'))
            ->whereHas('revision', function ($revision) use ($event, $overlayGroupIds): void {
                $revision->where('state', KnowledgeSourceRevision::APPROVED)
                    ->where(fn ($validity) => $validity->whereNull('valid_from')->orWhere('valid_from', '<=', now()))
                    ->where(fn ($validity) => $validity->whereNull('valid_until')->orWhere('valid_until', '>', now()))
                    ->where(fn ($scope) => $scope->whereNull('rbac_group_id')
                        ->when($overlayGroupIds !== [], fn ($query) => $query->orWhereIn('rbac_group_id', $overlayGroupIds)))
                    ->when($event->provider, fn ($scope) => $scope->where(fn ($provider) => $provider
                        ->whereNull('provider')
                        ->orWhere('provider', $event->provider)))
                    ->when($event->os_family, fn ($scope) => $scope->where(fn ($os) => $os
                        ->whereNull('os_family')
                        ->orWhere('os_family', $event->os_family)));
            })
            ->get()
            ->filter(fn (KnowledgeChunk $chunk): bool => $chunk->rbac_group_id === $chunk->revision?->rbac_group_id)
            ->keyBy('id');

        $candidates = collect($trace)->map(function (array $candidate) use ($chunks, $selectedIds, $eligibleConceptKeys): array {
            $chunk = isset($candidate['chunk_id']) ? $chunks->get((int) $candidate['chunk_id']) : null;
            $revision = $chunk?->revision;
            $available = $chunk && $revision
                && (int) $chunk->knowledge_source_revision_id === (int) ($candidate['source_revision_id'] ?? 0)
                && isset($candidate['chunk_checksum'])
                && hash_equals((string) $candidate['chunk_checksum'], (string) $chunk->checksum);

            return [
                'selected' => in_array((int) ($candidate['chunk_id'] ?? 0), $selectedIds, true),
                'lexical_rank' => $candidate['lexical_rank'] ?? null,
                'lexical_score' => $candidate['lexical_score'] ?? null,
                'semantic_rank' => $candidate['semantic_rank'] ?? null,
                'semantic_score' => $candidate['semantic_score'] ?? null,
                'fusion_rank' => $candidate['fusion_rank'] ?? null,
                'fusion_score' => $candidate['fusion_score'] ?? null,
                'selection_reason' => $candidate['selection_reason'] ?? null,
                'policy_authority' => $available ? ($candidate['policy_authority'] ?? null) : null,
                'validator_key' => $available ? ($candidate['validator_key'] ?? null) : null,
                'reasons' => $available && is_array($candidate['reasons'] ?? null) ? $candidate['reasons'] : [],
                'matched_concepts' => $available && is_array($candidate['matched_concepts'] ?? null)
                    ? array_values(array_intersect($candidate['matched_concepts'], $eligibleConceptKeys))
                    : [],
                'title' => $available ? $revision->title : null,
                'revision' => $available ? (int) $revision->revision : null,
                'heading_path' => $available && is_array($chunk->heading_path) ? $chunk->heading_path : [],
                'content' => $available ? str($chunk->content)->limit(1200, '')->toString() : null,
                'chunk_id' => $candidate['chunk_id'] ?? null,
                'chunk_checksum' => $candidate['chunk_checksum'] ?? null,
                'available' => (bool) $available,
            ];
        });

        return view('automation-knowledge.retrievals.show', [
            'event' => $event,
            'candidates' => $candidates,
            'currentOverlayCount' => count($overlayGroupIds),
        ]);
    }
}
