<?php

namespace Tests\Unit;

use App\Models\KnowledgeChunk;
use App\Services\Knowledge\RankFusionService;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class Phase3RankFusionTest extends TestCase
{
    #[Test]
    public function it_fuses_one_based_ranks_without_comparing_raw_scores(): void
    {
        $first = $this->chunk(10);
        $shared = $this->chunk(20);
        $semanticOnly = $this->chunk(30);
        $candidate = fn (KnowledgeChunk $chunk, float $score): array => [
            'chunk' => $chunk,
            'score' => $score,
            'reasons' => ['test'],
            'matched_terms' => [],
            'matched_concepts' => [],
        ];

        $result = app(RankFusionService::class)->fuse(
            [$candidate($first, 1000.0), $candidate($shared, 0.01)],
            [
                [...$candidate($shared, 0.9), 'distance' => 0.1],
                [...$candidate($semanticOnly, 0.8), 'distance' => 0.2],
            ],
            60,
            10,
        );

        $this->assertSame([20, 10, 30], array_map(fn (array $item): int => (int) $item['chunk']->id, $result));
        $this->assertEqualsWithDelta((1 / 62) + (1 / 61), $result[0]['fusion_score'], 0.000000001);
        $this->assertSame(2, $result[0]['lexical_rank']);
        $this->assertSame(1, $result[0]['semantic_rank']);
        $this->assertSame([1, 2, 3], array_column($result, 'fusion_rank'));
        $this->assertNull($result[1]['semantic_rank']);
        $this->assertNull($result[2]['lexical_rank']);
    }

    private function chunk(int $id): KnowledgeChunk
    {
        $chunk = new KnowledgeChunk;
        $chunk->setAttribute('id', $id);

        return $chunk;
    }
}
