<?php

namespace App\Services\Knowledge;

use App\Models\KnowledgeChunk;

class ContextAssembler
{
    /**
     * @param  array<int, array{chunk: KnowledgeChunk, score: float, reasons: array<int, string>, matched_terms: array<int, string>, matched_concepts: array<int, string>}>  $candidates
     * @param  array<int, array<string, mixed>>  $mandatoryCandidates
     * @return array{evidence: array<int, array<string, mixed>>, context: array<int, array<string, mixed>>, context_checksum: string, diagnostic: ?string}
     */
    public function assemble(array $candidates, ?int $limit = null, array $mandatoryCandidates = []): array
    {
        $limit ??= (int) config('knowledge-retrieval.max_results', 5);
        $perSource = (int) config('knowledge-retrieval.max_chunks_per_source', 2);
        $perChunkCharacters = (int) config('knowledge-retrieval.characters_per_chunk', 3000);
        $remaining = (int) config('knowledge-retrieval.context_characters', 12000);
        $sourceCounts = [];
        $evidence = [];
        $context = [];

        foreach ($mandatoryCandidates as $candidate) {
            $chunk = $candidate['chunk'];
            $revision = $chunk->revision;
            if (! $revision) {
                return $this->blocked('mandatory_context_unavailable');
            }

            $content = (string) $chunk->content;
            if ($content === '' || mb_strlen($content) > $perChunkCharacters || mb_strlen($content) > $remaining) {
                return $this->blocked('mandatory_context_exceeds_budget');
            }

            $item = $this->evidenceItem($candidate, $content, null, 'mandatory');
            $evidence[] = $item;
            $context[] = $item;
            $remaining -= mb_strlen($content);
            $sourceId = (int) $revision->automation_knowledge_source_id;
            $sourceCounts[$sourceId] = ($sourceCounts[$sourceId] ?? 0) + 1;
        }

        $mandatoryChunkIds = array_map(
            static fn (array $candidate): int => (int) $candidate['chunk']->id,
            $mandatoryCandidates,
        );

        foreach ($candidates as $candidateIndex => $candidate) {
            if (count($evidence) >= max($limit, count($mandatoryCandidates)) || $remaining <= 0) {
                break;
            }

            $chunk = $candidate['chunk'];
            if (in_array((int) $chunk->id, $mandatoryChunkIds, true)) {
                continue;
            }
            $revision = $chunk->revision;
            if (! $revision) {
                continue;
            }
            $sourceId = (int) $revision->automation_knowledge_source_id;
            if (($sourceCounts[$sourceId] ?? 0) >= $perSource) {
                continue;
            }

            $content = str($chunk->content)->limit(min($perChunkCharacters, $remaining), '')->toString();
            if ($content === '') {
                continue;
            }
            $remaining -= mb_strlen($content);
            $sourceCounts[$sourceId] = ($sourceCounts[$sourceId] ?? 0) + 1;
            $item = $this->evidenceItem($candidate, $content, $candidateIndex + 1, 'supporting');
            $evidence[] = $item;
            $context[] = $item;
        }

        return [
            'evidence' => $evidence,
            'context' => $context,
            'context_checksum' => hash('sha256', json_encode($context, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)),
            'diagnostic' => null,
        ];
    }

    /** @param array<string, mixed> $candidate
     * @return array<string, mixed>
     */
    private function evidenceItem(array $candidate, string $content, ?int $defaultRank, string $selectionReason): array
    {
        $chunk = $candidate['chunk'];
        $revision = $chunk->revision;
        $sourceId = (int) $revision->automation_knowledge_source_id;
        $retrieval = [
            'selection_reason' => $selectionReason,
            'lexical_rank' => array_key_exists('lexical_rank', $candidate) ? $candidate['lexical_rank'] : $defaultRank,
            'lexical_score' => array_key_exists('lexical_score', $candidate)
                ? $this->rounded($candidate['lexical_score'])
                : ($defaultRank === null ? null : $this->rounded($candidate['score'])),
            'semantic_rank' => $candidate['semantic_rank'] ?? null,
            'semantic_score' => $this->rounded($candidate['semantic_score'] ?? null),
            'semantic_distance' => $this->rounded($candidate['semantic_distance'] ?? null),
            'fusion_rank' => $candidate['fusion_rank'] ?? null,
            'fusion_score' => $this->rounded($candidate['fusion_score'] ?? null),
            'matched_terms' => $candidate['matched_terms'] ?? [],
            'matched_concepts' => $candidate['matched_concepts'] ?? [],
            'reason' => implode('; ', $candidate['reasons'] ?? []),
            'policy_authority' => $candidate['policy_authority'] ?? null,
            'validator_key' => $candidate['validator_key'] ?? null,
        ];
        $revisionTags = $revision->getAttribute('tags');

        return [
            // Compatibility fields allow existing consumers to adopt the
            // common contract before the legacy adapter is removed.
            'id' => $sourceId,
            'source_id' => $sourceId,
            'source_revision_id' => (int) $revision->id,
            'revision' => (int) $revision->revision,
            'chunk_id' => (int) $chunk->id,
            'chunk_ordinal' => (int) $chunk->ordinal,
            'title' => $revision->title,
            'category' => $revision->category,
            'provider' => $revision->provider,
            'os_family' => $revision->os_family,
            'tags' => is_array($revisionTags) ? $revisionTags : [],
            'heading_path' => $chunk->heading_path ?? [],
            'scope' => [
                'rbac_group_id' => $revision->rbac_group_id,
                'provider' => $revision->provider,
                'os_family' => $revision->os_family,
            ],
            'content' => $content,
            'chunk_checksum' => $chunk->checksum,
            'source_checksum' => $revision->checksum,
            'checksum' => $revision->checksum,
            'excerpt_checksum' => hash('sha256', $content),
            'retrieval' => $retrieval,
        ];
    }

    /** @return array{evidence: array<int, array<string, mixed>>, context: array<int, array<string, mixed>>, context_checksum: string, diagnostic: string} */
    private function blocked(string $diagnostic): array
    {
        return [
            'evidence' => [],
            'context' => [],
            'context_checksum' => hash('sha256', '[]'),
            'diagnostic' => $diagnostic,
        ];
    }

    private function rounded(mixed $value): ?float
    {
        return is_numeric($value) ? round((float) $value, 6) : null;
    }
}
