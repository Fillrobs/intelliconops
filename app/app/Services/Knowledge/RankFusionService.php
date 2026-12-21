<?php

namespace App\Services\Knowledge;

use App\Models\KnowledgeChunk;

class RankFusionService
{
    /**
     * Fuse independently ranked lexical and semantic candidates with reciprocal
     * rank fusion. Raw lexical and semantic scores are retained for evidence,
     * but are never compared with one another.
     *
     * @param  array<int, array<string, mixed>>  $lexical
     * @param  array<int, array<string, mixed>>  $semantic
     * @return array<int, array<string, mixed>>
     */
    public function fuse(array $lexical, array $semantic, ?int $constant = null, ?int $maximum = null): array
    {
        $constant = max(1, $constant ?? (int) config('knowledge-retrieval.rrf.constant', 60));
        $maximum = max(1, min($maximum ?? (int) config('knowledge-retrieval.max_candidates', 50), 500));
        $candidates = [];

        foreach ($lexical as $index => $candidate) {
            $chunk = $candidate['chunk'] ?? null;
            if (! $chunk instanceof KnowledgeChunk) {
                continue;
            }

            $id = (int) $chunk->id;
            $rank = $index + 1;
            $candidates[$id] = [
                ...$candidate,
                'lexical_rank' => $rank,
                'lexical_score' => (float) $candidate['score'],
                'semantic_rank' => null,
                'semantic_score' => null,
                'semantic_distance' => null,
                'fusion_score' => 1 / ($constant + $rank),
            ];
        }

        foreach ($semantic as $index => $candidate) {
            $chunk = $candidate['chunk'] ?? null;
            if (! $chunk instanceof KnowledgeChunk) {
                continue;
            }

            $id = (int) $chunk->id;
            $rank = $index + 1;
            if (! isset($candidates[$id])) {
                $candidates[$id] = [
                    ...$candidate,
                    'matched_terms' => [],
                    'matched_concepts' => [],
                    'lexical_rank' => null,
                    'lexical_score' => null,
                    'fusion_score' => 0.0,
                ];
            } else {
                $candidates[$id]['reasons'] = array_values(array_unique([
                    ...($candidates[$id]['reasons'] ?? []),
                    ...($candidate['reasons'] ?? []),
                ]));
            }

            $candidates[$id]['semantic_rank'] = $rank;
            $candidates[$id]['semantic_score'] = (float) $candidate['score'];
            $candidates[$id]['semantic_distance'] = (float) $candidate['distance'];
            $candidates[$id]['fusion_score'] += 1 / ($constant + $rank);
        }

        $candidates = array_values($candidates);
        usort($candidates, static function (array $left, array $right): int {
            $scoreOrder = $right['fusion_score'] <=> $left['fusion_score'];
            if ($scoreOrder !== 0) {
                return $scoreOrder;
            }

            $leftBestRank = min($left['lexical_rank'] ?? PHP_INT_MAX, $left['semantic_rank'] ?? PHP_INT_MAX);
            $rightBestRank = min($right['lexical_rank'] ?? PHP_INT_MAX, $right['semantic_rank'] ?? PHP_INT_MAX);

            return $leftBestRank <=> $rightBestRank
                ?: (int) $left['chunk']->id <=> (int) $right['chunk']->id;
        });

        return array_map(static fn (array $candidate, int $index): array => [
            ...$candidate,
            'score' => (float) $candidate['fusion_score'],
            'fusion_rank' => $index + 1,
        ], array_slice($candidates, 0, $maximum), array_keys(array_slice($candidates, 0, $maximum)));
    }
}
