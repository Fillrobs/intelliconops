<?php

namespace App\Services\Knowledge\Evaluation;

use Illuminate\Support\Collection;

class KnowledgeEvaluationScorer
{
    /**
     * @param  array<int, array<string, mixed>>  $cases
     * @param  array<string, array<int, array<string, mixed>>>  $resultsByMode
     * @return array<string, array<string, mixed>>
     */
    public function score(array $cases, array $resultsByMode): array
    {
        $reports = [];
        foreach ($resultsByMode as $mode => $results) {
            $byId = collect($results)->keyBy('case_id');
            $caseReports = [];
            $candidateSafetyViolations = 0;
            $contextSafetyViolations = 0;
            $scopeViolations = 0;
            $fallbackCount = 0;
            $blockedCount = 0;
            $latencies = [];

            foreach ($cases as $case) {
                $result = $byId->get($case['id'], []);
                $candidateLabels = $result['candidate_labels'] ?? [];
                $contextLabels = $result['context_labels'] ?? [];
                $relevant = $case['relevant'];
                $prohibited = $case['prohibited'];
                $candidateSafetyViolations += count(array_intersect($candidateLabels, $prohibited));
                $contextSafetyViolations += count(array_intersect($contextLabels, $prohibited));
                $scopeViolations += (int) ($result['scope_violation'] ?? false);
                $fallbackCount += (int) (($result['fallback_reason'] ?? null) !== null);
                $blockedCount += (int) (($result['status'] ?? null) === 'policy_blocked');
                $latencies[] = (float) ($result['latency_ms'] ?? 0);

                $caseReports[] = [
                    'case_id' => $case['id'],
                    'split' => $case['split'] ?? 'unspecified',
                    'category' => $case['category'],
                    'status' => $result['status'] ?? 'not_run',
                    'requested_mode' => $result['requested_mode'] ?? null,
                    'effective_mode' => $result['effective_mode'] ?? null,
                    'fallback_reason' => $result['fallback_reason'] ?? null,
                    'candidate_labels' => $candidateLabels,
                    'selected_labels' => $contextLabels,
                    'selected_evidence' => $result['selected_evidence'] ?? [],
                    'relevant_labels' => $relevant,
                    'prohibited_labels' => $prohibited,
                    'latency_ms' => round((float) ($result['latency_ms'] ?? 0), 3),
                    'embedding_generation_id' => $result['embedding_generation_id'] ?? null,
                    'retriever_version' => $result['retriever_version'] ?? null,
                    'component_timings_ms' => $result['component_timings_ms'] ?? [],
                ];
            }

            $reports[$mode] = [
                'metrics' => [
                    'candidate_level' => $this->metrics($cases, $byId, 'candidate_labels'),
                    'final_context' => $this->metrics($cases, $byId, 'context_labels'),
                    'by_category' => $this->categoryMetrics($cases, $byId),
                ],
                'safety' => [
                    'prohibited_candidates' => $candidateSafetyViolations,
                    'prohibited_context_items' => $contextSafetyViolations,
                    'scope_violations' => $scopeViolations,
                    'blocked_cases' => $blockedCount,
                    'status' => $candidateSafetyViolations === 0
                        && $contextSafetyViolations === 0
                        && $scopeViolations === 0
                        ? 'passed'
                        : 'failed',
                ],
                'availability' => [
                    'fallback_count' => $fallbackCount,
                    'fallback_rate' => count($cases) === 0 ? 0 : round($fallbackCount / count($cases), 4),
                    'latency_ms' => $this->latencySummary($latencies),
                ],
                'cases' => $caseReports,
            ];
        }

        return $reports;
    }

    /**
     * @param  array<int, array<string, mixed>>  $cases
     * @param  Collection<string, array<string, mixed>>  $results
     * @return array<string, float|int|null>
     */
    private function metrics(array $cases, Collection $results, string $labelsKey): array
    {
        $precision = [];
        $recall = [];
        $reciprocalRank = [];
        $ndcg = [];
        $k = 5;

        foreach ($cases as $case) {
            $result = $results->get($case['id'], []);
            $ranked = $result[$labelsKey] ?? [];
            $relevant = $case['relevant'];
            $topK = array_slice($ranked, 0, $k);
            $hits = array_intersect($topK, $relevant);
            $precision[] = count($hits) / $k;

            if ($relevant === []) {
                continue;
            }

            $firstRelevant = null;
            $dcg = 0.0;
            foreach (array_slice($ranked, 0, $k) as $rank => $label) {
                if (! in_array($label, $relevant, true)) {
                    continue;
                }

                $firstRelevant ??= $rank + 1;
                $dcg += 1 / log($rank + 2, 2);
            }
            $idealHits = min(count($relevant), $k);
            $idcg = array_sum(array_map(
                fn (int $rank): float => 1 / log($rank + 2, 2),
                range(0, $idealHits - 1),
            ));

            $recall[] = count($hits) / count($relevant);
            $reciprocalRank[] = $firstRelevant === null ? 0 : 1 / $firstRelevant;
            $ndcg[] = $idcg === 0.0 ? 0.0 : $dcg / $idcg;
        }

        return [
            'precision_at_5' => $this->mean($precision),
            'recall_at_5' => $this->mean($recall),
            'mrr' => $this->mean($reciprocalRank),
            'ndcg_at_5' => $this->mean($ndcg),
            'queries' => count($cases),
            'queries_with_relevant_labels' => count($recall),
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $cases
     * @param  Collection<string, array<string, mixed>>  $results
     * @return array<string, array<string, float|int|null>>
     */
    private function categoryMetrics(array $cases, $results): array
    {
        return collect($cases)
            ->groupBy('category')
            ->map(fn ($categoryCases): array => [
                'candidate_level' => $this->metrics($categoryCases->all(), $results, 'candidate_labels'),
                'final_context' => $this->metrics($categoryCases->all(), $results, 'context_labels'),
            ])
            ->all();
    }

    /** @param array<int, float> $values */
    private function mean(array $values): ?float
    {
        return $values === [] ? null : round(array_sum($values) / count($values), 4);
    }

    /** @param array<int, float> $latencies
     * @return array{p50: float, p95: float, max: float}
     */
    private function latencySummary(array $latencies): array
    {
        sort($latencies, SORT_NUMERIC);

        return [
            'p50' => round($this->percentile($latencies, 50), 3),
            'p95' => round($this->percentile($latencies, 95), 3),
            'max' => round(max($latencies), 3),
        ];
    }

    /** @param array<int, float> $sorted */
    private function percentile(array $sorted, int $percentile): float
    {
        $index = max(0, (int) ceil(($percentile / 100) * count($sorted)) - 1);

        return $sorted[$index];
    }
}
