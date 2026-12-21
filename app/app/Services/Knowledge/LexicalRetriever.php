<?php

namespace App\Services\Knowledge;

use App\Models\KnowledgeChunk;
use App\Models\KnowledgeSourceRevision;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class LexicalRetriever
{
    /**
     * @param  array<int, string>  $terms
     * @param  array<int>  $overlayGroupIds
     * @param  array<int, string>  $matchedConcepts
     * @return array<int, array{chunk: KnowledgeChunk, score: float, reasons: array<int, string>, matched_terms: array<int, string>, matched_concepts: array<int, string>}>
     */
    public function retrieve(
        array $terms,
        ?string $provider,
        ?string $osFamily,
        array $overlayGroupIds,
        array $matchedConcepts,
        ?int $maximum = null,
    ): array {
        if ($terms === []) {
            return [];
        }

        $maximum ??= (int) config('knowledge-retrieval.max_candidates', 50);
        $query = $this->eligibleQuery($provider, $osFamily, $overlayGroupIds);

        if (DB::getDriverName() === 'pgsql') {
            // Terms are normalized by KnowledgeAliasResolver. Quoting keeps
            // punctuation such as a hyphen from becoming a websearch operator.
            $websearch = implode(' OR ', array_map(fn (string $term): string => '"'.$term.'"', $terms));
            $chunks = $query
                ->select('knowledge_chunks.*')
                ->selectRaw("ts_rank_cd(search_vector, websearch_to_tsquery('english', ?)) AS lexical_score", [$websearch])
                ->whereRaw("search_vector @@ websearch_to_tsquery('english', ?)", [$websearch])
                ->orderByDesc('lexical_score')
                ->orderBy('knowledge_chunks.id')
                ->limit($maximum)
                ->get();

            return $chunks->values()->map(function (KnowledgeChunk $chunk) use ($terms, $matchedConcepts): array {
                $matchedTerms = $this->matchedTerms($chunk->search_text, $terms);

                return $this->candidate(
                    $chunk,
                    (float) $chunk->getAttribute('lexical_score'),
                    $matchedTerms,
                    $matchedConcepts,
                );
            })->all();
        }

        // SQLite is used by the deterministic test suite. It exercises the
        // same filters and result contract while PostgreSQL owns production FTS.
        return $query
            ->orderBy('knowledge_chunks.id')
            ->limit(500)
            ->get()
            ->map(function (KnowledgeChunk $chunk) use ($terms, $matchedConcepts): array {
                $matchedTerms = $this->matchedTerms($chunk->search_text, $terms);
                $score = array_sum(array_map(
                    fn (string $term): int => min(5, substr_count(mb_strtolower($chunk->search_text), mb_strtolower($term))),
                    $matchedTerms,
                ));

                return $this->candidate($chunk, (float) $score, $matchedTerms, $matchedConcepts);
            })
            ->filter(fn (array $candidate): bool => $candidate['score'] > 0)
            ->sortByDesc('score')
            ->take($maximum)
            ->values()
            ->all();
    }

    /**
     * @param  array<int>  $overlayGroupIds
     * @return Builder<KnowledgeChunk>
     */
    private function eligibleQuery(?string $provider, ?string $osFamily, array $overlayGroupIds): Builder
    {
        return KnowledgeChunk::query()
            ->with(['revision.source'])
            ->where('chunker_version', (string) config('knowledge-retrieval.chunker_version', '1.0.0'))
            ->whereHas('revision', function ($revision) use ($provider, $osFamily, $overlayGroupIds): void {
                $revision->where('state', KnowledgeSourceRevision::APPROVED)
                    ->where(fn ($validity) => $validity->whereNull('valid_from')->orWhere('valid_from', '<=', now()))
                    ->where(fn ($validity) => $validity->whereNull('valid_until')->orWhere('valid_until', '>', now()))
                    ->where(function ($scope) use ($overlayGroupIds): void {
                        $scope->whereNull('rbac_group_id');
                        if ($overlayGroupIds !== []) {
                            $scope->orWhereIn('rbac_group_id', $overlayGroupIds);
                        }
                    })
                    ->when($provider, fn ($scope) => $scope->where(fn ($providerScope) => $providerScope->whereNull('provider')->orWhere('provider', $provider)))
                    ->when($osFamily, fn ($scope) => $scope->where(fn ($osScope) => $osScope->whereNull('os_family')->orWhere('os_family', $osFamily)));
            });
    }

    /** @param array<int, string> $terms
     * @return array<int, string>
     */
    private function matchedTerms(string $searchText, array $terms): array
    {
        $haystack = mb_strtolower($searchText);

        return array_values(array_filter(
            $terms,
            fn (string $term): bool => str_contains($haystack, mb_strtolower($term)),
        ));
    }

    /**
     * @param  array<int, string>  $matchedTerms
     * @param  array<int, string>  $matchedConcepts
     * @return array{chunk: KnowledgeChunk, score: float, reasons: array<int, string>, matched_terms: array<int, string>, matched_concepts: array<int, string>}
     */
    private function candidate(KnowledgeChunk $chunk, float $score, array $matchedTerms, array $matchedConcepts): array
    {
        $reasons = ['approved scoped lexical chunk match'];
        if ($matchedConcepts !== []) {
            $reasons[] = 'governed ontology alias expansion';
        }

        return [
            'chunk' => $chunk,
            'score' => $score,
            'reasons' => $reasons,
            'matched_terms' => array_slice($matchedTerms, 0, 12),
            'matched_concepts' => $matchedConcepts,
        ];
    }
}
